<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Strategies;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\Stages;
use Atannex\DeskDeploy\Exceptions\RollbackException;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Releases\ReleaseManager;

/**
 * Zero-downtime releases for servers with symbolic links:
 *
 *   releases/{id}  a fresh directory per deployment
 *   shared/        .env and storage shared by all releases
 *   current        symlink switched atomically once the release is ready
 */
class AtomicStrategy extends AbstractStrategy
{
    public function name(): string
    {
        return 'atomic';
    }

    public function requiredCapabilities(EnvironmentConfiguration $environment): array
    {
        return [DeploymentCapability::FILE_TRANSFER, DeploymentCapability::SYMLINKS];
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
            Stages\TransferStage::class,
            Stages\SharedConfigurationStage::class,
            Stages\DependencyStage::class,
            Stages\MaintenanceModeStage::class,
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
        return true;
    }

    public function rollback(DeploymentContext $context, Release $target): void
    {
        $connection = $context->connection();
        $directory = $context->layout->release($target->id);

        if (! $connection->exists($context->layout->within($directory, 'artisan'))) {
            throw new RollbackException(sprintf('Release [%s] is incomplete on the server (artisan is missing); refusing to activate it.', $target->id));
        }

        $this->container->make(ReleaseManager::class)->activate($context, $target->id);
    }
}
