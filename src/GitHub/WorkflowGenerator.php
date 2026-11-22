<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\GitHub;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Exceptions\WorkflowGenerationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Generates GitHub Actions workflows that deploy with Desk Deploy.
 *
 * Credentials are only ever written as references to GitHub secrets.
 * Non-secret settings the environment resolves at generation time (driver,
 * strategy, paths, URLs, ...) are written as plain values so that a runner
 * without a .env file deploys the same target. The generated YAML is parsed
 * and structurally validated before it is returned.
 */
class WorkflowGenerator
{
    /** Connection settings provided from GitHub secrets, per driver. */
    private const SECRET_SUFFIXES = [
        'ssh' => ['HOST', 'PORT', 'USERNAME', 'PRIVATE_KEY', 'PASSPHRASE', 'PASSWORD', 'HOST_KEY'],
        'sftp' => ['HOST', 'PORT', 'USERNAME', 'PRIVATE_KEY', 'PASSPHRASE', 'PASSWORD', 'HOST_KEY'],
        'ftp' => ['HOST', 'PORT', 'USERNAME', 'PASSWORD'],
        'ftps' => ['HOST', 'PORT', 'USERNAME', 'PASSWORD'],
    ];

    /** Non-secret settings (configuration key => variable suffix) exported as plain values. */
    private const VARIABLE_SUFFIXES = [
        'driver' => 'DRIVER',
        'strategy' => 'STRATEGY',
        'path' => 'PATH',
        'public_path' => 'PUBLIC_PATH',
        'url' => 'URL',
        'health_check.url' => 'HEALTH_URL',
        'build.mode' => 'BUILD',
        'php' => 'PHP',
        'composer' => 'COMPOSER',
    ];

    /** Additional plain settings for the git strategy. */
    private const GIT_VARIABLE_SUFFIXES = [
        'git.repository' => 'GIT_REPOSITORY',
        'git.branch' => 'GIT_BRANCH',
    ];

    /** Plain variables must never carry names like these; such values belong in secrets. */
    private const SECRET_NAME_PATTERN = '/(PASSWORD|PASSPHRASE|PRIVATE_KEY|SECRET|TOKEN|WEBHOOK_URL|CHECKSUM)$/';

    /** Shell words that need no quoting. */
    private const SAFE_WORD_PATTERN = '/^[A-Za-z0-9_.,:=@%+\/-]+$/';

    public function generate(WorkflowOptions $options): string
    {
        $this->assertSafe('environment', $options->environment, '/^[A-Za-z0-9_-]+$/');
        $this->assertSafe('branch', $options->branch, '/^[A-Za-z0-9._\/-]+$/');
        $this->assertSafe('PHP version', $options->phpVersion, '/^\d+\.\d+$/');

        foreach ($options->secrets as $secret) {
            $this->assertSafe('secret name', $secret, '/^[A-Z][A-Z0-9_]*$/');
        }

        foreach ($options->secretDefaults as $secret => $default) {
            if (! in_array($secret, $options->secrets, true)) {
                throw new WorkflowGenerationException(sprintf('A default is given for [%s], which is not a secret of the workflow.', $secret));
            }

            $this->assertSafe('secret default', $default, '/^[A-Za-z0-9._:\/-]+$/');
        }

        foreach ($options->variables as $name => $value) {
            $this->assertVariable($name, $value, $options);
        }

        if ($options->strategy === 'git' && $options->template !== WorkflowTemplate::GIT) {
            throw new WorkflowGenerationException(sprintf('The git strategy installs dependencies on the server and rejects build modes "ci" and "artifact"; use the git workflow template instead of [%s].', $options->template->value));
        }

        $template = @file_get_contents($options->template->file());

        if ($template === false) {
            throw new WorkflowGenerationException(sprintf('Workflow template [%s] is missing.', $options->template->value));
        }

        $yaml = strtr($template, [
            '__TEST_JOB__' => $options->runTests ? $this->testJob($options) : '',
            '__NEEDS__' => $options->runTests ? '    needs: tests' : '',
            '__NODE_STEPS__' => $this->nodeSteps($options),
            '__VARIABLES__' => $this->variables($options->variables),
            '__SECRETS__' => $this->secrets($options->secrets, $options->secretDefaults),
            '__ENVIRONMENT__' => $options->environment,
            '__BRANCH__' => $options->branch,
            '__PHP_VERSION__' => $options->phpVersion,
        ]);

        $yaml = (string) preg_replace("/\n{3,}/", "\n\n", $yaml);
        $this->validate($yaml, $options);

        return $yaml;
    }

    /**
     * Secret (environment variable) names used by an environment, derived from
     * its driver and the variable prefix used in config/desk-deploy.php.
     *
     * @return list<string>
     */
    public function secretsFor(EnvironmentConfiguration $environment, string $prefix): array
    {
        $suffixes = self::SECRET_SUFFIXES[$environment->driver()] ?? self::SECRET_SUFFIXES['ssh'];

        return array_map(static fn (string $suffix): string => $prefix.$suffix, $suffixes);
    }

    /**
     * Fallbacks for secrets that GitHub would otherwise pass as an empty
     * string when they are not defined: the port resolved at generation time,
     * or the driver's default port.
     *
     * @return array<string, string>
     */
    public function secretDefaultsFor(EnvironmentConfiguration $environment, string $prefix): array
    {
        $port = $environment->integer('connection.port');

        if ($port < 1 || $port > 65535) {
            $port = in_array($environment->driver(), ['ftp', 'ftps'], true) ? 21 : 22;
        }

        return [$prefix.'PORT' => (string) $port];
    }

    /**
     * Non-secret settings of the resolved environment, keyed by the variable
     * names the default and generated configurations read them from.
     *
     * @return array<string, string>
     */
    public function variablesFor(EnvironmentConfiguration $environment, string $prefix): array
    {
        $map = self::VARIABLE_SUFFIXES + ($environment->strategy() === 'git' ? self::GIT_VARIABLE_SUFFIXES : []);
        $variables = [];

        foreach ($map as $key => $suffix) {
            $value = $environment->string($key);

            if ($value !== null) {
                $variables[$prefix.$suffix] = $value;
            }
        }

        return $variables;
    }

    public function write(string $path, string $yaml, bool $overwrite): void
    {
        if (is_file($path) && ! $overwrite) {
            throw new WorkflowGenerationException(sprintf('[%s] already exists. Use --force to overwrite it.', $path));
        }

        if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0755, true) && ! is_dir(dirname($path))) {
            throw new WorkflowGenerationException(sprintf('Unable to create [%s].', dirname($path)));
        }

        if (file_put_contents($path, $yaml) === false) {
            throw new WorkflowGenerationException(sprintf('Unable to write [%s].', $path));
        }
    }

    /**
     * @param  list<string>  $secrets
     * @param  array<string, string>  $defaults
     */
    private function secrets(array $secrets, array $defaults): string
    {
        $lines = array_map(
            static fn (string $name): string => sprintf('          %s: %s', $name, self::secretExpression($name, $defaults[$name] ?? null)),
            $secrets,
        );

        return implode("\n", $lines);
    }

    private static function secretExpression(string $name, ?string $default): string
    {
        return $default === null
            ? sprintf('${{ secrets.%s }}', $name)
            : sprintf("\${{ secrets.%s || '%s' }}", $name, $default);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function variables(array $variables): string
    {
        $lines = [];

        foreach ($variables as $name => $value) {
            $lines[] = sprintf("          %s: '%s'", $name, str_replace("'", "''", $value));
        }

        return implode("\n", $lines);
    }

    private function assertVariable(string $name, string $value, WorkflowOptions $options): void
    {
        $this->assertSafe('variable name', $name, '/^[A-Z][A-Z0-9_]*$/');

        if (preg_match(self::SECRET_NAME_PATTERN, $name) === 1 || in_array($name, $options->secrets, true)) {
            throw new WorkflowGenerationException(sprintf('[%s] must be provided from a GitHub secret, not written into the workflow.', $name));
        }

        if (str_contains($value, '${{') || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new WorkflowGenerationException(sprintf('The value of [%s] must be a single line without GitHub expressions.', $name));
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/?\#]*:[^/?\#]*@#i', $value) === 1 || preg_match('#^https?://[^/?\#]*@#i', $value) === 1) {
            throw new WorkflowGenerationException(sprintf('The value of [%s] contains credentials; provide it from a GitHub secret instead.', $name));
        }
    }

    /**
     * Renders a command as a YAML scalar of shell-quoted words. GitHub
     * expressions, control characters and unsafe executables are rejected.
     *
     * @param  list<string>  $command
     */
    private function command(string $label, array $command): string
    {
        if ($command === []) {
            throw new WorkflowGenerationException(sprintf('The %s must not be empty.', $label));
        }

        $this->assertSafe($label.' executable', $command[0], '/^(?!.*(^|\/)\.\.(\/|$))[A-Za-z0-9_.\/+@~-]+$/');
        $words = [];

        foreach ($command as $word) {
            if (str_contains($word, '${{') || preg_match('/[\x00-\x1F\x7F]/', $word) === 1) {
                throw new WorkflowGenerationException(sprintf('Invalid %s [%s] for workflow generation.', $label, implode(' ', $command)));
            }

            $words[] = preg_match(self::SAFE_WORD_PATTERN, $word) === 1 ? $word : "'".str_replace("'", "'\\''", $word)."'";
        }

        $line = implode(' ', $words);

        // Plain when that round-trips (readable), quoted otherwise.
        try {
            $plain = Yaml::parse('run: '.$line) === ['run' => $line];
        } catch (ParseException) {
            $plain = false;
        }

        return $plain ? $line : Yaml::dump($line);
    }

    private function nodeSteps(WorkflowOptions $options): string
    {
        $manager = $options->packageManager;

        if ($manager === null) {
            return '';
        }

        $this->assertSafe('package manager', $manager, '/^(npm|pnpm|yarn|bun)$/');

        $steps = [];

        if ($manager === 'pnpm') {
            $steps[] = "      - name: Set up pnpm\n        uses: pnpm/action-setup@v4";
        }

        if ($manager === 'bun') {
            $steps[] = "      - name: Set up Bun\n        uses: oven-sh/setup-bun@v2";
            $install = 'bun install --frozen-lockfile';
        } else {
            $steps[] = "      - name: Set up Node.js\n        uses: actions/setup-node@v4\n        with:\n          node-version: 22\n          cache: ".$manager;
            $install = match ($manager) {
                'pnpm' => 'pnpm install --frozen-lockfile',
                'yarn' => 'yarn install --frozen-lockfile',
                default => 'npm ci',
            };
        }

        $install = $options->installCommand === null ? $install : $this->command('install command', $options->installCommand);
        $build = $this->command('build command', $options->buildCommand ?? [$manager, 'run', 'build']);

        $steps[] = "      - name: Install frontend dependencies\n        run: ".$install;
        $steps[] = "      - name: Build frontend assets\n        run: ".$build;

        return "\n".implode("\n\n", $steps)."\n";
    }

    private function testJob(WorkflowOptions $options): string
    {
        return <<<YAML
  tests:
    name: Tests
    runs-on: ubuntu-latest
    timeout-minutes: 20
    steps:
      - name: Checkout
        uses: actions/checkout@v4
        with:
          persist-credentials: false

      - name: Set up PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '{$options->phpVersion}'
          extensions: mbstring, zip, curl, openssl, intl, pdo_sqlite
          coverage: none

      - name: Install dependencies
        run: composer install --prefer-dist --no-interaction --no-progress

      - name: Prepare environment
        run: |
          cp .env.example .env
          php artisan key:generate

      - name: Run tests
        run: php artisan test

YAML;
    }

    private function validate(string $yaml, WorkflowOptions $options): void
    {
        try {
            $data = Yaml::parse($yaml);
        } catch (ParseException $exception) {
            throw new WorkflowGenerationException('The generated workflow is not valid YAML: '.$exception->getMessage());
        }

        if (! is_array($data) || ! isset($data['jobs']['deploy']['steps']) || ! is_array($data['jobs']['deploy']['steps'])) {
            throw new WorkflowGenerationException('The generated workflow has no deploy job.');
        }

        // "on" is parsed as boolean true by YAML 1.1 parsers.
        if (! isset($data['on']) && ! isset($data[true])) {
            throw new WorkflowGenerationException('The generated workflow has no trigger.');
        }

        foreach ($data['jobs'] as $name => $job) {
            if (! is_array($job) || ! isset($job['runs-on'], $job['steps'])) {
                throw new WorkflowGenerationException(sprintf('Job [%s] is incomplete.', $name));
            }
        }

        $deployStep = end($data['jobs']['deploy']['steps']);
        $env = is_array($deployStep) ? ($deployStep['env'] ?? []) : [];

        foreach ((array) $env as $name => $value) {
            $name = (string) $name;

            if (in_array($name, $options->secrets, true)) {
                if ($value !== self::secretExpression($name, $options->secretDefaults[$name] ?? null)) {
                    throw new WorkflowGenerationException(sprintf('Deploy variable [%s] must reference a GitHub secret.', $name));
                }
            } elseif (! array_key_exists($name, $options->variables) || $value !== $options->variables[$name]) {
                throw new WorkflowGenerationException(sprintf('Deploy variable [%s] is neither a GitHub secret nor an expected setting.', $name));
            }
        }

        if (count((array) $env) !== count($options->secrets) + count($options->variables)) {
            throw new WorkflowGenerationException('The deploy step does not expose the expected secrets and settings.');
        }
    }

    private function assertSafe(string $label, string $value, string $pattern): void
    {
        if (preg_match($pattern, $value) !== 1) {
            throw new WorkflowGenerationException(sprintf('Invalid %s [%s] for workflow generation.', $label, $value));
        }
    }
}
