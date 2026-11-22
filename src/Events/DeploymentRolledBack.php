<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

/**
 * Dispatched when a rollback (manual or automatic) has restored a release.
 */
final class DeploymentRolledBack
{
    public function __construct(
        public readonly string $environment,
        public readonly ?string $fromRelease,
        public readonly string $toRelease,
        public readonly bool $automatic,
    ) {}
}
