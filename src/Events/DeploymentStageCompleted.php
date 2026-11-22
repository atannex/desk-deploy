<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

use Atannex\DeskDeploy\Deployment\StageResult;

/**
 * Dispatched after every stage, whatever its status (passed, warning, skipped or failed).
 */
final class DeploymentStageCompleted
{
    public function __construct(
        public readonly string $deploymentId,
        public readonly string $environment,
        public readonly StageResult $result,
    ) {}
}
