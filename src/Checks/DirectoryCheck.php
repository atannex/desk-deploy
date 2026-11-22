<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Security\PathValidator;

/**
 * The deployment path, its layout, and the optional public directory.
 */
class DirectoryCheck implements PreflightCheck
{
    public function __construct(
        private readonly PathValidator $paths,
    ) {}

    public function name(): string
    {
        return 'Destination';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        if (! $context->connected() || $context->connection === null) {
            return null;
        }

        $connection = $context->connection;
        $path = $context->environment->path();

        if (! $connection->exists($path)) {
            $parent = $this->paths->parent($path);

            if ($parent !== '.' && $parent !== '/' && ! $connection->isDirectory($parent)) {
                return CheckResult::fail($this->name(), sprintf('Neither [%s] nor its parent directory exist.', $path), 'Create the directory on the server or fix "path".');
            }

            return CheckResult::pass($this->name(), sprintf('[%s] will be created', $path));
        }

        if (! $connection->isDirectory($path)) {
            return CheckResult::fail($this->name(), sprintf('[%s] exists but is not a directory.', $path));
        }

        if ($context->strategy->name() === 'atomic') {
            $current = $context->layout()->current();

            if ($connection->exists($current) && ! $connection->isLink($current)) {
                return CheckResult::fail(
                    $this->name(),
                    sprintf('[%s] is a real directory or file, not a symbolic link.', $current),
                    'Move the existing application away (or deploy to an empty path) before using atomic releases.',
                );
            }
        }

        if ($context->strategy->name() === 'in_place' && $context->environment->publicPath() !== null
            && ! $connection->isDirectory((string) $context->environment->publicPath())) {
            return CheckResult::warn($this->name(), sprintf('Public directory [%s] does not exist yet and will be created.', $context->environment->publicPath()));
        }

        return CheckResult::pass($this->name(), $path);
    }
}
