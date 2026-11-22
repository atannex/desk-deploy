<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Throwable;

/**
 * Proves the deployment path is writable by writing and removing a probe file.
 */
class PermissionsCheck implements PreflightCheck
{
    public function name(): string
    {
        return 'Write permissions';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        if (! $context->connected() || $context->connection === null || ! $context->allowWrites) {
            return null;
        }

        $connection = $context->connection;
        $layout = $context->layout();
        $probe = $layout->metadata('write-probe-'.bin2hex(random_bytes(4)));

        try {
            $connection->makeDirectory($layout->metadata());
            $connection->put($probe, 'desk-deploy');
            $connection->delete($probe);
        } catch (Throwable $exception) {
            return CheckResult::fail($this->name(), sprintf('Cannot write to [%s]: %s', $context->environment->path(), $exception->getMessage()), 'Check ownership and permissions of the deployment path.');
        }

        return CheckResult::pass($this->name(), 'Deployment path is writable');
    }
}
