<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

use Atannex\DeskDeploy\Deployment\DeploymentResult;

/**
 * Dispatched when a deployment or a manual rollback succeeded (possibly with
 * warnings); $result->type is "deploy" or "rollback". Not dispatched for dry runs.
 */
final class DeploymentCompleted
{
    public function __construct(public readonly DeploymentResult $result) {}
}
