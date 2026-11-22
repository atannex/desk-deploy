<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Console\Concerns\RendersDeployment;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

class DeployCommand extends Command
{
    use RendersDeployment;

    protected $signature = 'deploy
        {environment? : The environment (target) to deploy to}
        {--force : Skip the confirmation prompt and break stale locks}
        {--dry-run : Show what would be deployed without changing anything}
        {--build= : Build mode override: local, ci, remote or artifact}
        {--strategy= : Strategy override: atomic, in_place or git}
        {--branch= : Branch to deploy (git strategy, or local builds from git)}
        {--commit= : Commit to deploy (git strategy, or local builds from git)}
        {--artifact= : Prebuilt artifact for --build=artifact}
        {--skip-build : Do not run composer/node; deploy sources as they are}
        {--skip-migrations : Do not run database migrations}
        {--skip-health-check : Do not run health checks (the deployment is then unverified)}';

    protected $description = 'Deploy the application to a configured environment';

    /** @var list<string> */
    protected $aliases = ['desk-deploy'];

    public function handle(DeploymentManager $manager): int
    {
        $name = $this->argument('environment');
        $name = is_string($name) ? $name : null;

        try {
            $environment = $manager->environment($name);
        } catch (DeploymentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $options = new DeploymentOptions(
            dryRun: (bool) $this->option('dry-run'),
            force: (bool) $this->option('force'),
            buildMode: $this->stringOption('build'),
            strategy: $this->stringOption('strategy'),
            branch: $this->stringOption('branch'),
            commit: $this->stringOption('commit'),
            artifact: $this->stringOption('artifact'),
            skipBuild: (bool) $this->option('skip-build'),
            skipMigrations: (bool) $this->option('skip-migrations'),
            skipHealthCheck: (bool) $this->option('skip-health-check'),
            interactive: $this->input->isInteractive(),
        );

        $this->header($options->dryRun ? 'DESK DEPLOY — DRY RUN' : 'DESK DEPLOY', $environment->with(array_filter(['strategy' => $options->strategy])), $options->buildMode ?? $environment->buildMode());

        if (! $options->dryRun && ! $options->force && $environment->requiresConfirmation()) {
            if (! $this->input->isInteractive()) {
                $this->components->error(sprintf('Deploying to [%s] requires confirmation. Re-run with --force in non-interactive sessions.', $environment->name));

                return self::FAILURE;
            }

            if (! $this->confirm(sprintf('Deploy to %s?', $environment->name), false)) {
                $this->components->warn('Deployment cancelled.');

                return self::FAILURE;
            }
        }

        /** @var DeploymentContext|null $context */
        $context = null;
        $this->trapSignals(function () use (&$context): void {
            $context?->cancel();
            $this->newLine();
            $this->components->warn('Cancelling after the current stage...');
        });

        $result = $manager->deploy($name, $options, new ConsoleObserver($this, $this->output), $context);

        if ($options->dryRun) {
            $this->renderPlan($result);
            $planned = $context?->metadata['planned'] ?? [];

            if (is_array($planned) && $planned !== []) {
                $this->newLine();
                $this->line('<options=bold>Operations</>');

                foreach ($planned as $line) {
                    $this->line('  - '.OutputFormatter::escape((string) $line));
                }
            }

            foreach ((array) ($context?->metadata['plan_notes'] ?? []) as $note) {
                $this->line('<fg=gray>  Note: '.OutputFormatter::escape((string) $note).'</>');
            }
        }

        $this->summary($result);

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }

    private function trapSignals(callable $handler): void
    {
        if (extension_loaded('pcntl')) {
            $this->trap([SIGINT, SIGTERM], $handler);
        }
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
