<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

use Atannex\DeskDeploy\Deployment\DeploymentResult;

/**
 * Dispatched when a deployment failed, was cancelled, or failed and was
 * automatically rolled back ($result->type "deploy"), and when a manual
 * rollback failed ($result->type "rollback").
 */
final class DeploymentFailed
{
    public function __construct(public readonly DeploymentResult $result) {}
}
