<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Health;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Contracts\HealthCheckInterface;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Process\RemoteCommand;

/**
 * Boots the deployed application with "php artisan --version".
 */
class ArtisanHealthCheck implements HealthCheckInterface
{
    public function name(): string
    {
        return 'Artisan';
    }

    public function applies(DeploymentContext $context): bool
    {
        return $context->environment->boolean('health_check.artisan', true) && $context->can(DeploymentCapability::ARTISAN);
    }

    public function check(DeploymentContext $context): CheckResult
    {
        $result = $context->connection()->execute(
            RemoteCommand::make([$context->environment->phpBinary(), 'artisan', '--version', '--no-interaction'], $context->applicationPath()),
            60,
        );

        if (! $result->successful()) {
            return CheckResult::fail($this->name(), 'The application failed to boot: '.trim($result->errorOutput ?: $result->output));
        }

        return CheckResult::pass($this->name(), trim($result->output));
    }
}
