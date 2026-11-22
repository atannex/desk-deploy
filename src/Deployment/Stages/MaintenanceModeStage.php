<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\StageOutcome;

/**
 * Puts the currently live application into maintenance mode (optional).
 * It is brought back up by the activation stage.
 */
final class MaintenanceModeStage implements PipelineStage
{
    public function __construct(
        private readonly RemoteArtisan $artisan,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::MAINTENANCE_MODE;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        if (! $context->environment->boolean('maintenance.enabled')) {
            return StageOutcome::skipped('Maintenance mode is disabled');
        }

        if (! $context->can(DeploymentCapability::ARTISAN)) {
            $context->skip('Maintenance mode', 'remote execution is unavailable', 'Enable maintenance mode manually if the deployment requires downtime.');

            return StageOutcome::skipped('Remote execution unavailable');
        }

        $live = $this->liveApplicationPath($context);

        if ($live === null) {
            return StageOutcome::skipped('No live application yet');
        }

        $this->artisan->run($context, ['down', ...$context->environment->strings('maintenance.arguments')], $live);
        $context->maintenanceEnabled = true;

        return StageOutcome::passed('Application is in maintenance mode');
    }

    public static function liveApplicationPath(DeploymentContext $context): ?string
    {
        $connection = $context->connection();
        $path = $context->strategy->name() === 'atomic' ? $context->layout->current() : $context->environment->path();

        return $connection->exists($context->layout->within($path, 'artisan')) ? $path : null;
    }
}
