<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Capabilities;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\PathValidator;
use Throwable;

/**
 * Probes a connected target to find out what it can actually do.
 *
 * Nothing is inferred from the driver name alone: an SFTP account may or may
 * not allow commands, a shell may or may not have composer, and a server may
 * forbid symbolic links. Configured overrides (environment "capabilities")
 * always win over detection.
 */
class CapabilityDetector
{
    public function __construct(
        private readonly PathValidator $paths,
    ) {}

    /**
     * @param  bool  $allowWrites  false skips probes that write to the target (dry runs)
     */
    public function detect(ConnectionInterface $connection, EnvironmentConfiguration $environment, bool $allowWrites = true): CapabilityReport
    {
        $report = new CapabilityReport;
        $report->set(DeploymentCapability::FILE_TRANSFER, true);

        $canExecute = $this->safely(fn (): bool => $connection->canExecute());
        $report->set(DeploymentCapability::REMOTE_EXECUTION, $canExecute, $canExecute ? null : 'The account cannot run commands (SFTP/FTP only).');

        $this->detectSymlinks($report, $connection, $environment, $allowWrites);
        $report->set(DeploymentCapability::FILE_PERMISSIONS, $connection->supportsPermissions());

        if ($canExecute) {
            $this->detectTools($report, $connection, $environment);
        } else {
            foreach ([DeploymentCapability::COMPOSER, DeploymentCapability::ARTISAN, DeploymentCapability::GIT, DeploymentCapability::NODE, DeploymentCapability::ARCHIVE_EXTRACTION] as $capability) {
                $report->set($capability, false, 'Requires remote command execution.');
            }
        }

        $report->set(DeploymentCapability::MAINTENANCE_MODE, $report->has(DeploymentCapability::ARTISAN));
        $report->set(DeploymentCapability::STORAGE_LINK, $report->has(DeploymentCapability::SYMLINKS), $report->has(DeploymentCapability::SYMLINKS) ? null : 'Symbolic links are not available.');
        $report->set(
            DeploymentCapability::ATOMIC_RELEASES,
            $report->isKnown(DeploymentCapability::SYMLINKS) ? $report->has(DeploymentCapability::SYMLINKS) : null,
            $report->has(DeploymentCapability::SYMLINKS) ? null : 'Atomic releases need symbolic links.',
        );
        $report->set(DeploymentCapability::HEALTH_CHECK, $environment->string('health_check.url') !== null && $environment->boolean('health_check.enabled', true));

        foreach ($environment->capabilityOverrides() as $name => $available) {
            $capability = DeploymentCapability::tryFrom($name);

            if ($capability !== null) {
                $report->set($capability, $available, 'Configured override.');
            }
        }

        return $report;
    }

    private function detectSymlinks(CapabilityReport $report, ConnectionInterface $connection, EnvironmentConfiguration $environment, bool $allowWrites): void
    {
        if (! $connection->supportsSymlinks()) {
            $report->set(DeploymentCapability::SYMLINKS, false, 'The protocol does not support symbolic links.');

            return;
        }

        if (! $allowWrites) {
            $report->set(DeploymentCapability::SYMLINKS, null, 'Not probed during a dry run.');

            return;
        }

        $root = $environment->path();
        $directory = $this->paths->join($root, '.desk-deploy');
        $link = $this->paths->join($directory, 'symlink-probe-'.bin2hex(random_bytes(4)));

        try {
            $connection->makeDirectory($directory);
            $connection->symlink('.', $link);
            $works = $connection->isLink($link);
            $connection->delete($link);
            $report->set(DeploymentCapability::SYMLINKS, $works, $works ? null : 'Symbolic link could not be created.');
        } catch (Throwable $exception) {
            $report->set(DeploymentCapability::SYMLINKS, false, 'Symbolic link probe failed: '.$exception->getMessage());
        }
    }

    private function detectTools(CapabilityReport $report, ConnectionInterface $connection, EnvironmentConfiguration $environment): void
    {
        $php = $environment->phpBinary();
        $timeout = 30;

        $phpWorks = $this->succeeds($connection, RemoteCommand::make([$php, '-r', 'echo PHP_VERSION;']), $timeout);
        $report->set(DeploymentCapability::ARTISAN, $phpWorks, $phpWorks ? null : sprintf('PHP CLI [%s] is not available.', $php));

        $composer = $environment->composerBinary();
        $composerWorks = $this->succeeds($connection, RemoteCommand::make([$composer, '--version', '--no-interaction']), $timeout);
        $report->set(DeploymentCapability::COMPOSER, $composerWorks, $composerWorks ? null : sprintf('Composer [%s] is not available.', $composer));

        $git = $this->succeeds($connection, RemoteCommand::make(['git', '--version']), $timeout);
        $report->set(DeploymentCapability::GIT, $git, $git ? null : 'git is not installed.');

        $node = $this->succeeds($connection, RemoteCommand::make(['node', '--version']), $timeout);
        $report->set(DeploymentCapability::NODE, $node, $node ? null : 'Node.js is not installed.');

        $unzip = $this->succeeds($connection, RemoteCommand::make(['unzip', '-v']), $timeout);
        $report->set(DeploymentCapability::ARCHIVE_EXTRACTION, $unzip, $unzip ? 'unzip' : 'unzip is not installed.');
    }

    private function succeeds(ConnectionInterface $connection, RemoteCommand $command, int $timeout): bool
    {
        return $this->safely(fn (): bool => $connection->execute($command, $timeout)->successful());
    }

    /**
     * @param  callable(): bool  $probe
     */
    private function safely(callable $probe): bool
    {
        try {
            return $probe();
        } catch (Throwable) {
            return false;
        }
    }
}
