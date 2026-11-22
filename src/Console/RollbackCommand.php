<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Console\Concerns\RendersDeployment;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Illuminate\Console\Command;

class RollbackCommand extends Command
{
    use RendersDeployment;

    protected $signature = 'deploy:rollback
        {environment? : The environment to roll back}
        {--release= : Release id to restore (defaults to the previous successful release)}
        {--database : Also run migrations.rollback_command (requires migrations.rollback_database)}
        {--skip-health-check : Do not run health checks after the rollback}
        {--force : Skip the confirmation prompt and break stale locks}';

    protected $description = 'Restore a previous release of an environment';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:rollback'];

    public function handle(DeploymentManager $manager): int
    {
        $name = is_string($this->argument('environment')) ? $this->argument('environment') : null;

        try {
            $environment = $manager->environment($name);
        } catch (DeploymentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $release = $this->option('release');
        $release = is_string($release) && $release !== '' ? $release : null;
        $database = (bool) $this->option('database');

        $this->header('DESK DEPLOY — ROLLBACK', $environment);

        if ($database) {
            $this->components->warn('Database rollback runs "'.($environment->string('migrations.rollback_command') ?? 'not configured').'" and may DESTROY DATA. Make sure you have a backup.');
        }

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Rollbacks require confirmation. Re-run with --force in non-interactive sessions.');

                return self::FAILURE;
            }

            if (! $this->confirm(sprintf('Roll back %s to %s?', $environment->name, $release ?? 'the previous release'), false)) {
                return self::FAILURE;
            }
        }

        $result = $manager->rollback(
            $name,
            $release,
            new DeploymentOptions(force: (bool) $this->option('force'), skipHealthCheck: (bool) $this->option('skip-health-check'), interactive: $this->input->isInteractive()),
            $database,
            new ConsoleObserver($this, $this->output),
        );

        $this->summary($result);

        if ($result->successful() && ! $database) {
            $this->line('<fg=gray>The database was not changed. Application and database rollbacks are separate operations.</>');
        }

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }
}
