<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Events;

final class DeploymentStarted
{
    public function __construct(
        public readonly string $deploymentId,
        public readonly string $environment,
        public readonly string $driver,
        public readonly string $strategy,
        public readonly bool $dryRun,
    ) {}
}
