<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\HealthCheckException;
use Atannex\DeskDeploy\Health\HealthCheckRunner;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;

/**
 * A deployment is only successful once its health checks pass. For atomic
 * deployments a failure makes the DeploymentManager restore the previous
 * release automatically (see RollbackManager::recoverFromFailedActivation()).
 */
final class HealthCheckStage implements PipelineStage
{
    public function __construct(
        private readonly HealthCheckRunner $checks,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::HEALTH_CHECK;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        if ($context->options->skipHealthCheck) {
            $context->warn('Health checks were skipped (--skip-health-check); the deployment was not verified.');

            return StageOutcome::skipped('--skip-health-check');
        }

        if (! $context->environment->boolean('health_check.enabled', true)) {
            return StageOutcome::skipped('Health checks are disabled');
        }

        $results = $this->checks->run($context);
        $failed = array_values(array_filter($results, static fn ($r): bool => $r->failed()));

        if ($failed !== []) {
            // DeploymentManager restores the previous atomic release (RollbackManager::recoverFromFailedActivation()).
            throw new HealthCheckException($failed[0]->name.': '.$failed[0]->message);
        }

        $this->hooks->run(HookPoint::AFTER_HEALTH_CHECK, $context);

        return StageOutcome::passed(implode(', ', array_map(static fn ($r): string => $r->name, $results)).' passed');
    }
}
