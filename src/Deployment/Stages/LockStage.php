<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentLock;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;

/**
 * Acquires the deployment lock, then runs before_deploy hooks (deployments only).
 */
final class LockStage implements PipelineStage
{
    public function __construct(
        private readonly DeploymentLock $lock,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::LOCK;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $this->lock->acquire($context);

        // Rollback and cleanup share this stage but are not deployments.
        if (($context->metadata['operation'] ?? 'deploy') === 'deploy') {
            $this->hooks->run(HookPoint::BEFORE_DEPLOY, $context, $context->environment->path());
        }

        return StageOutcome::passed('Lock acquired');
    }
}
