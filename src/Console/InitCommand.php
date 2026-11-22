<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Builders\BuildWorkspace;
use Atannex\DeskDeploy\Builders\NodeBuilder;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Configuration\EnvironmentWriter;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\GitHub\WorkflowGenerator;
use Atannex\DeskDeploy\GitHub\WorkflowOptions;
use Atannex\DeskDeploy\GitHub\WorkflowTemplate;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Illuminate\Console\Command;
use Psr\Log\NullLogger;
use Throwable;

class InitCommand extends Command
{
    protected $signature = 'deploy:init
        {environment=production : Name of the environment to configure}
        {--driver= : ssh, sftp, ftps, ftp or local}
        {--host= : Server host name}
        {--port= : Server port}
        {--username= : Login user}
        {--auth= : key or password}
        {--private-key= : Path to the private key}
        {--path= : Deployment directory on the server}
        {--public-path= : Separate web root for in-place deployments (e.g. /home/user/public_html)}
        {--url= : Public URL of the application}
        {--strategy= : atomic, in_place or git}
        {--build= : local, ci or remote}
        {--github : Generate .github/workflows/deploy.yml}
        {--workflow= : Workflow template: ssh, sftp or artifact (git environments always use the git template)}
        {--branch=main : Branch that triggers the workflow}
        {--tests : Run the test suite in the workflow before deploying}
        {--write-env : Write the non-secret answers to .env without asking}
        {--force : Overwrite an existing workflow file}';

    protected $description = 'Interactively configure a deployment target (and optionally a GitHub Actions workflow)';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:init'];

    private const DEFAULT_STRATEGY = ['ssh' => 'atomic', 'sftp' => 'in_place', 'ftps' => 'in_place', 'ftp' => 'in_place', 'local' => 'atomic'];

    public function handle(ConfigurationRepository $configuration, EnvironmentWriter $writer, WorkflowGenerator $workflows, NodeBuilder $node, SecretRedactor $redactor): int
    {
        $environment = (string) $this->argument('environment');

        if (preg_match('/^[A-Za-z0-9_-]+$/', $environment) !== 1) {
            $this->components->error('Environment names may only contain letters, numbers, dashes and underscores.');

            return self::FAILURE;
        }

        $configPath = config_path('desk-deploy.php');

        if (! is_file($configPath)) {
            $this->callSilently('vendor:publish', ['--tag' => 'desk-deploy-config']);
            $this->components->info('Published config/desk-deploy.php');
        }

        $configuration->ensureStorage();
        $answers = $this->askQuestions();
        $prefix = $writer->prefix($environment);

        try {
            if ($configuration->has($environment)) {
                $this->components->info(sprintf('Environment [%s] already exists in config/desk-deploy.php; it was not modified. Its values are read from %s* variables.', $environment, $prefix));
            } elseif ($this->input->isInteractive() === false || $this->confirm(sprintf('Add environment [%s] to config/desk-deploy.php?', $environment), true)) {
                $writer->insert($configPath, $environment, $writer->snippet($environment, $answers));
                $this->components->info(sprintf('Added environment [%s] to config/desk-deploy.php', $environment));
            }

            $values = array_filter([
                $prefix.'DRIVER' => $answers['driver'],
                $prefix.'STRATEGY' => $answers['strategy'],
                $prefix.'HOST' => $answers['host'],
                $prefix.'PORT' => $answers['driver'] === 'local' ? null : (string) $answers['port'],
                $prefix.'USERNAME' => $answers['username'],
                $prefix.'PRIVATE_KEY' => $answers['auth'] === 'key' ? $answers['private_key'] : null,
                $prefix.'PATH' => $answers['path'],
                $prefix.'PUBLIC_PATH' => $answers['public_path'],
                $prefix.'URL' => $answers['url'],
                $prefix.'BUILD' => $answers['build'],
            ], static fn (?string $value): bool => $value !== null && $value !== '');

            if ($this->option('write-env') || ($this->input->isInteractive() && $this->confirm('Write these non-secret values to .env?', true))) {
                $writer->writeEnv(base_path('.env'), $values);
                $this->components->info('Updated .env ('.implode(', ', array_keys($values)).')');
            }
        } catch (Throwable $exception) {
            $this->components->error($redactor->redact($exception->getMessage()));

            return self::FAILURE;
        }

        $secrets = $answers['driver'] === 'local' ? [] : ($answers['auth'] === 'key' ? [$prefix.'PASSPHRASE (only if the key has one)'] : [$prefix.'PASSWORD']);

        if ($secrets !== []) {
            $this->newLine();
            $this->components->warn('Set these secrets yourself (they are never written by Desk Deploy): '.implode(', ', $secrets));
        }

        if ($this->option('github') || ($this->input->isInteractive() && $this->confirm('Generate a GitHub Actions workflow?', false))) {
            $result = $this->generateWorkflow($environment, $answers, $prefix, $configuration, $workflows, $node, $redactor);

            if ($result !== self::SUCCESS) {
                return $result;
            }
        }

        $this->newLine();
        $this->line('<options=bold>Next steps</>');

        if (in_array($answers['driver'], ['ssh', 'sftp'], true)) {
            $this->line(sprintf('  php artisan deploy:trust %s      <fg=gray>verify and trust the server host key</>', $environment));
        }

        $this->line(sprintf('  php artisan deploy:doctor %s     <fg=gray>diagnose the target</>', $environment));
        $this->line(sprintf('  php artisan deploy %s --dry-run  <fg=gray>preview the deployment</>', $environment));

        return self::SUCCESS;
    }

    /**
     * @return array{driver: string, strategy: string, host: ?string, port: int, username: ?string, auth: string, private_key: ?string, path: string, public_path: ?string, url: ?string, build: string}
     */
    private function askQuestions(): array
    {
        $driver = $this->choiceOption('driver', 'Target type (driver)', ['ssh', 'sftp', 'ftps', 'ftp', 'local'], 'ssh');
        $remote = $driver !== 'local';

        $host = $remote ? $this->askOption('host', 'Server host') : null;
        $port = $remote ? (int) $this->askOption('port', 'Port', (string) (in_array($driver, ['ftp', 'ftps'], true) ? 21 : 22)) : 22;
        $username = $remote ? $this->askOption('username', 'Username') : null;
        $auth = in_array($driver, ['ssh', 'sftp'], true) ? $this->choiceOption('auth', 'Authentication', ['key', 'password'], 'key') : ($remote ? 'password' : 'none');
        $privateKey = $auth === 'key' ? $this->askOption('private-key', 'Path to the private key', '~/.ssh/id_ed25519') : null;
        $path = (string) $this->askOption('path', 'Deployment path on the server', $driver === 'local' ? '/tmp/desk-deploy-rehearsal' : '/var/www/app');
        $strategy = $this->choiceOption('strategy', 'Deployment strategy', $driver === 'local' || $driver === 'ssh' ? ['atomic', 'in_place', 'git'] : ['in_place'], self::DEFAULT_STRATEGY[$driver]);
        $publicPath = $strategy === 'in_place' ? $this->askOption('public-path', 'Separate public web root (leave empty if the web root is <path>/public)') : null;
        $url = $this->askOption('url', 'Public URL (for health checks)');
        $build = $this->choiceOption('build', 'Build strategy', $strategy === 'git' ? ['remote'] : ['local', 'ci', 'remote'], $strategy === 'git' ? 'remote' : 'local');

        return [
            'driver' => $driver,
            'strategy' => $strategy,
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'auth' => $auth,
            'private_key' => $privateKey,
            'path' => $path,
            'public_path' => $publicPath,
            'url' => $url,
            'build' => $build,
        ];
    }

    /**
     * @param  array{driver: string, strategy: string, host: ?string, port: int, username: ?string, auth: string, private_key: ?string, path: string, public_path: ?string, url: ?string, build: string}  $answers
     */
    private function generateWorkflow(string $environment, array $answers, string $prefix, ConfigurationRepository $configuration, WorkflowGenerator $workflows, NodeBuilder $node, SecretRedactor $redactor): int
    {
        try {
            // An existing environment is described by its resolved configuration; a new one by the answers.
            $config = $configuration->has($environment) ? $configuration->environment($environment) : $this->answersConfiguration($environment, $answers);
        } catch (Throwable $exception) {
            $this->components->error($redactor->redact($exception->getMessage()));

            return self::FAILURE;
        }

        if ($config->driver() === 'local') {
            $this->components->warn('GitHub workflows are not generated for the local driver.');

            return self::SUCCESS;
        }

        $git = $config->strategy() === 'git';

        if ($git) {
            $template = WorkflowTemplate::GIT;
            $requested = $this->option('workflow');

            if (is_string($requested) && $requested !== '' && $requested !== WorkflowTemplate::GIT->value) {
                $this->components->warn(sprintf('The [%s] workflow builds in CI, which the git strategy does not support; the git workflow is generated instead.', $requested));
            }
        } else {
            $template = WorkflowTemplate::from($this->choiceOption(
                'workflow',
                'Workflow',
                array_map(static fn (WorkflowTemplate $t): string => $t->value, WorkflowTemplate::buildTemplates()),
                $config->driver() === 'ssh' ? 'ssh' : 'sftp',
            ));
        }

        $secrets = $workflows->secretsFor($config, $prefix);
        $variables = $workflows->variablesFor($config, $prefix);

        try {
            $manager = null;
            $install = null;
            $build = null;
            $workspace = new BuildWorkspace(base_path(), $config, new DeploymentLogger(new NullLogger, $redactor));

            // The git strategy builds on the server; the runner does not build assets.
            if (! $git && $node->enabled($workspace)) {
                $manager = $node->packageManager($workspace);
                $install = $node->installCommand($workspace, $manager);
                $build = $node->buildCommand($workspace, $manager);
            }

            $yaml = $workflows->generate(new WorkflowOptions(
                $environment,
                $template,
                (string) $this->option('branch'),
                PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
                $manager,
                (bool) $this->option('tests'),
                $secrets,
                variables: $variables,
                secretDefaults: $workflows->secretDefaultsFor($config, $prefix),
                installCommand: $install,
                buildCommand: $build,
                strategy: $config->strategy(),
            ));

            $path = base_path('.github/workflows/deploy.yml');
            $overwrite = (bool) $this->option('force');

            if (is_file($path) && ! $overwrite && $this->input->isInteractive()) {
                $overwrite = $this->confirm('.github/workflows/deploy.yml exists. Overwrite it?', false);
            }

            $workflows->write($path, $yaml, $overwrite);
        } catch (Throwable $exception) {
            $this->components->error($redactor->redact($exception->getMessage()));

            return self::FAILURE;
        }

        $this->components->info('Generated .github/workflows/deploy.yml ('.$template->description().')');
        $this->line('Add these repository (or "'.$environment.'" environment) secrets in GitHub → Settings → Secrets and variables → Actions:');
        $this->components->bulletList($secrets);
        $this->line('<fg=gray>Undefined secrets are passed as empty values (unused credentials may stay undefined; '.$prefix.'PORT falls back to the configured port).</>');

        if (in_array($config->driver(), ['ssh', 'sftp'], true)) {
            $this->line('<fg=gray>For SSH/SFTP set '.$prefix.'HOST_KEY to the server fingerprint shown by "php artisan deploy:trust".</>');
        }

        if ($variables !== []) {
            $this->line('<fg=gray>Non-secret settings written to the workflow as plain values: '.implode(', ', array_keys($variables)).'. Regenerate the workflow after changing them.</>');
        }

        return self::SUCCESS;
    }

    /**
     * The configuration a newly added environment resolves to: the generated
     * block uses the answers as the defaults of its env() calls.
     *
     * @param  array{driver: string, strategy: string, host: ?string, port: int, username: ?string, auth: string, private_key: ?string, path: string, public_path: ?string, url: ?string, build: string}  $answers
     */
    private function answersConfiguration(string $environment, array $answers): EnvironmentConfiguration
    {
        $build = (array) config('desk-deploy.build', []);
        $build['mode'] = $answers['build'];

        return new EnvironmentConfiguration($environment, [
            'driver' => $answers['driver'],
            'strategy' => $answers['strategy'],
            'connection' => ['host' => $answers['host'], 'port' => $answers['port'], 'username' => $answers['username']],
            'path' => $answers['path'],
            'public_path' => $answers['public_path'],
            'url' => $answers['url'],
            'health_check' => ['url' => $answers['url'] !== null ? '/up' : null],
            'build' => $build,
        ]);
    }

    private function askOption(string $option, string $question, ?string $default = null): ?string
    {
        $value = $this->option($option);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (! $this->input->isInteractive()) {
            return $default;
        }

        $answer = $this->ask($question, $default);

        return is_string($answer) && $answer !== '' ? $answer : null;
    }

    /**
     * @param  list<string>  $choices
     */
    private function choiceOption(string $option, string $question, array $choices, string $default): string
    {
        $value = $this->option($option);

        if (is_string($value) && in_array($value, $choices, true)) {
            return $value;
        }

        if (! $this->input->isInteractive()) {
            return $default;
        }

        $answer = $this->choice($question, $choices, $default);

        return is_string($answer) ? $answer : $default;
    }
}
