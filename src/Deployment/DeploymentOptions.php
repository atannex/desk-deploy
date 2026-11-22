<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

/**
 * Per-run options (usually coming from the deploy command line).
 */
final readonly class DeploymentOptions
{
    public function __construct(
        public bool $dryRun = false,
        public bool $force = false,
        public ?string $buildMode = null,
        public ?string $strategy = null,
        public ?string $branch = null,
        public ?string $commit = null,
        public ?string $artifact = null,
        public bool $skipBuild = false,
        public bool $skipMigrations = false,
        public bool $skipHealthCheck = false,
        public bool $interactive = false,
    ) {}
}
