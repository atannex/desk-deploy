<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Deployment\DeploymentContext;

interface HealthCheckInterface
{
    public function name(): string;

    /** Whether the check is configured and can run for this deployment. */
    public function applies(DeploymentContext $context): bool;

    public function check(DeploymentContext $context): CheckResult;
}
