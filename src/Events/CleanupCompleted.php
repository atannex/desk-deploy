<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

final class CleanupCompleted
{
    /**
     * @param  list<string>  $removedReleases
     */
    public function __construct(
        public readonly string $environment,
        public readonly array $removedReleases,
        public readonly int $removedArtifacts,
    ) {}
}
