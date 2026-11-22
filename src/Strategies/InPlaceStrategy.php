<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Strategies;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\Stages;
use Atannex\DeskDeploy\Exceptions\RollbackException;
use Atannex\DeskDeploy\Releases\Release;

/**
 * Synchronises the build into the live directory. Designed for shared
 * hosting: works over SFTP/FTPS/FTP without shell access, symlinks, Composer
 * or Node on the server. Every operation the target cannot perform is
 * reported as a manual action instead of being assumed to have run.
 */
class InPlaceStrategy extends AbstractStrategy
{
    public function name(): string
    {
        return 'in_place';
    }

    public function requiredCapabilities(EnvironmentConfiguration $environment): array
    {
        return [DeploymentCapability::FILE_TRANSFER];
    }

    public function stages(DeploymentContext $context): array
    {
        return $this->make([
            Stages\ValidateConfigurationStage::class,
            Stages\ConnectStage::class,
            Stages\PreflightStage::class,
            Stages\LockStage::class,
            Stages\BuildStage::class,
            Stages\PrepareReleaseStage::class,
            Stages\MaintenanceModeStage::class,
            Stages\TransferStage::class,
            Stages\SharedConfigurationStage::class,
            Stages\DependencyStage::class,
            Stages\MigrationStage::class,
            Stages\OptimizeStage::class,
            Stages\StorageLinkStage::class,
            Stages\ActivationStage::class,
            Stages\HealthCheckStage::class,
            Stages\FinalizeStage::class,
        ]);
    }

    public function supportsRollback(): bool
    {
        return false;
    }

    public function rollback(DeploymentContext $context, Release $target): void
    {
        throw new RollbackException('In-place deployments overwrite files and cannot be rolled back reliably.');
    }
}
