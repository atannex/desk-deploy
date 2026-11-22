<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Capabilities\CapabilityReport;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\History\DeploymentRecord;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Releases\ReleaseStatus;

/**
 * Snapshot reported by deploy:status.
 */
final readonly class EnvironmentStatus
{
    /**
     * @param  list<Release>  $releases  newest first
     * @param  array<string, mixed>|null  $lock
     */
    public function __construct(
        public EnvironmentConfiguration $environment,
        public ?string $target,
        public ?string $connectionError,
        public ?string $activeRelease,
        public array $releases,
        public CapabilityReport $capabilities,
        public ?DeploymentRecord $lastDeployment,
        public ?array $lock,
    ) {}

    public function previousRelease(): ?Release
    {
        foreach ($this->releases as $release) {
            if ($this->activeRelease !== null && strcmp($release->id, $this->activeRelease) < 0 && $release->status === ReleaseStatus::SUCCEEDED) {
                return $release;
            }
        }

        return null;
    }
}
