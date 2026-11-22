<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Security\PathValidator;
use Atannex\DeskDeploy\Support\Duration;

class DiskSpaceCheck implements PreflightCheck
{
    private const FAIL_BELOW = 50 * 1024 * 1024;

    private const WARN_BELOW = 500 * 1024 * 1024;

    public function __construct(
        private readonly PathValidator $paths,
    ) {}

    public function name(): string
    {
        return 'Disk space';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        if (! $context->connected() || $context->connection === null) {
            return null;
        }

        $path = $context->environment->path();

        if (! $context->connection->exists($path)) {
            $path = $this->paths->parent($path);
        }

        $free = $context->connection->freeSpace($path);

        if ($free === null) {
            return CheckResult::warn($this->name(), 'Free disk space could not be determined on this target.');
        }

        if ($free < self::FAIL_BELOW) {
            return CheckResult::fail($this->name(), sprintf('Only %s free on the server.', Duration::bytes($free)));
        }

        if ($free < self::WARN_BELOW) {
            return CheckResult::warn($this->name(), sprintf('Only %s free on the server.', Duration::bytes($free)));
        }

        return CheckResult::pass($this->name(), Duration::bytes($free).' free');
    }
}
