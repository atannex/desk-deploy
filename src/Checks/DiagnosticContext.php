<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Capabilities\CapabilityReport;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Contracts\DeploymentStrategy;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Releases\ReleaseLayout;
use Throwable;

/**
 * Everything a preflight/doctor check may inspect.
 */
final class DiagnosticContext
{
    private ?string $remotePhpVersion = null;

    private bool $remotePhpVersionResolved = false;

    public function __construct(
        public readonly EnvironmentConfiguration $environment,
        public readonly DeploymentStrategy $strategy,
        public readonly BuildMode $buildMode,
        public readonly ?ConnectionInterface $connection = null,
        public readonly ?CapabilityReport $capabilities = null,
        public readonly ?string $connectionError = null,
        public readonly bool $allowWrites = true,
        public readonly bool $usesGitRef = false,
    ) {}

    public function layout(): ReleaseLayout
    {
        return new ReleaseLayout($this->environment->path());
    }

    public function connected(): bool
    {
        return $this->connection !== null && $this->connection->isConnected();
    }

    public function remotePhpVersion(): ?string
    {
        if ($this->remotePhpVersionResolved) {
            return $this->remotePhpVersion;
        }

        $this->remotePhpVersionResolved = true;

        if (! $this->connected() || ! $this->capabilities?->has(DeploymentCapability::ARTISAN)) {
            return null;
        }

        try {
            $result = $this->connection?->execute(RemoteCommand::make([$this->environment->phpBinary(), '-r', 'echo PHP_VERSION;']), 30);
            $this->remotePhpVersion = $result !== null && $result->successful() ? trim($result->output) : null;
        } catch (Throwable) {
            $this->remotePhpVersion = null;
        }

        return $this->remotePhpVersion;
    }
}
