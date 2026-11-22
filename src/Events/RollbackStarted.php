<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

final class RollbackStarted
{
    public function __construct(
        public readonly string $environment,
        public readonly ?string $fromRelease,
        public readonly string $toRelease,
        public readonly bool $automatic,
    ) {}
}
