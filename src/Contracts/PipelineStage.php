<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;

/**
 * One step of the deployment pipeline.
 */
interface PipelineStage
{
    public function stage(): DeploymentStage;

    /**
     * Performs the stage. Throw to fail the deployment; return an outcome to
     * report success, a skip, or completion with warnings.
     */
    public function handle(DeploymentContext $context): StageOutcome;
}
