<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

use Atannex\DeskDeploy\Deployment\DeploymentStage;

final class DeploymentStageStarted
{
    public function __construct(
        public readonly string $deploymentId,
        public readonly string $environment,
        public readonly DeploymentStage $stage,
    ) {}
}
