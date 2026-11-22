<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Strategies;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\Stages;
use Atannex\DeskDeploy\Drivers\Git\GitClient;
use Atannex\DeskDeploy\Exceptions\RollbackException;
use Atannex\DeskDeploy\Releases\Release;

/**
 * Deploys by fetching and checking out a commit inside the deployment path
 * on the server, then installing dependencies there.
 */
class GitStrategy extends AbstractStrategy
{
    public function name(): string
    {
        return 'git';
    }

    public function requiredCapabilities(EnvironmentConfiguration $environment): array
    {
        return [DeploymentCapability::REMOTE_EXECUTION, DeploymentCapability::GIT, DeploymentCapability::COMPOSER];
    }

    public function validate(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        if ($environment->string('git.branch') === null) {
            $errors[] = 'git.branch is required for the git strategy.';
        }

        if (! in_array($environment->buildMode(), ['remote', 'local'], true)) {
            $errors[] = 'The git strategy installs dependencies on the server; build.mode "ci" and "artifact" do not apply to it.';
        }

        return $errors;
    }

    public function stages(DeploymentContext $context): array
    {
        return $this->make([
            Stages\ValidateConfigurationStage::class,
            Stages\ConnectStage::class,
            Stages\PreflightStage::class,
            Stages\LockStage::class,
            Stages\PrepareReleaseStage::class,
            Stages\MaintenanceModeStage::class,
            Stages\GitCheckoutStage::class,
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
        return true;
    }

    public function rollback(DeploymentContext $context, Release $target): void
    {
        if ($target->commit === null) {
            throw new RollbackException(sprintf('Release [%s] has no recorded commit to return to.', $target->id));
        }

        $environment = $context->environment;
        $git = new GitClient($context->connection(), $environment->path(), $environment->commandTimeout());
        $git->checkout($target->commit, $environment->boolean('git.discard_local_changes'));
        $context->commit = $target->commit;

        $artisan = $this->container->make(RemoteArtisan::class);
        $arguments = array_map('strval', $environment->array('build.php.arguments'));
        $artisan->composer($context, $arguments === [] ? ['install', '--no-dev', '--optimize-autoloader', '--no-interaction'] : $arguments);

        if ($environment->boolean('optimize.enabled', true)) {
            foreach ($environment->optimizeCommands() as $command) {
                /** @var string|list<string> $command */
                $artisan->run($context, $command);
            }
        }
    }
}
