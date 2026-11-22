<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;

/**
 * Runs database migrations with the new code, before activation.
 *
 * Migrations change shared state: they are never reverted automatically,
 * even when the application release is rolled back.
 */
final class MigrationStage implements PipelineStage
{
    public function __construct(
        private readonly RemoteArtisan $artisan,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::MIGRATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $environment = $context->environment;

        if (! $environment->boolean('migrations.enabled', true)) {
            return StageOutcome::skipped('Migrations are disabled');
        }

        if ($context->options->skipMigrations) {
            $context->warn('Migrations were skipped (--skip-migrations). Run them before the new code depends on schema changes.');

            return StageOutcome::skipped('--skip-migrations');
        }

        /** @var string|list<string> $command */
        $command = $environment->get('migrations.command', 'migrate --force');
        $display = is_array($command) ? implode(' ', $command) : $command;

        if (! $context->can(DeploymentCapability::ARTISAN)) {
            $context->skip('Database migrations', 'remote execution is unavailable', sprintf('Run "php artisan %s" using your hosting terminal.', $display));

            return StageOutcome::skipped('Remote execution unavailable');
        }

        if ($environment->boolean('migrations.require_confirmation')) {
            $confirmed = $context->options->force
                || ($context->options->interactive && $context->observer?->confirm(sprintf('Run "php artisan %s" on %s?', $display, $environment->name)) === true);

            if (! $confirmed) {
                throw new DeploymentException('Migrations require confirmation (migrations.require_confirmation). Confirm interactively or re-run with --force.');
            }
        }

        $this->hooks->run(HookPoint::BEFORE_MIGRATE, $context);
        $this->artisan->run($context, $command);
        $this->hooks->run(HookPoint::AFTER_MIGRATE, $context);

        return StageOutcome::passed('php artisan '.$display);
    }
}
