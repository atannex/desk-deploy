<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Health;

use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Contracts\HealthCheckInterface;
use Atannex\DeskDeploy\Deployment\DeploymentContext;

/**
 * Confirms the files a Laravel application needs to boot are present.
 */
class FilesystemHealthCheck implements HealthCheckInterface
{
    private const REQUIRED = ['artisan', 'bootstrap/app.php', 'vendor/autoload.php', 'public/index.php'];

    public function name(): string
    {
        return 'Files';
    }

    public function applies(DeploymentContext $context): bool
    {
        return true;
    }

    public function check(DeploymentContext $context): CheckResult
    {
        $connection = $context->connection();
        $missing = [];

        foreach (self::REQUIRED as $file) {
            if (! $connection->exists($context->layout->within($context->applicationPath(), $file))) {
                $missing[] = $file;
            }
        }

        // Remote builds install vendor/ on the server; it may legitimately be missing only when that was skipped.
        if ($missing !== []) {
            return CheckResult::fail($this->name(), 'Missing on the target: '.implode(', ', $missing));
        }

        return CheckResult::pass($this->name(), 'Application files are in place');
    }
}
