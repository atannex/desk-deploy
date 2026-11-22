<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\DeploymentObserver;
use Atannex\DeskDeploy\Contracts\DeploymentRepository;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\Stages\CleanupStage;
use Atannex\DeskDeploy\Deployment\Stages\ConnectStage;
use Atannex\DeskDeploy\Deployment\Stages\HealthCheckStage;
use Atannex\DeskDeploy\Deployment\Stages\LockStage;
use Atannex\DeskDeploy\Deployment\Stages\PlanStage;
use Atannex\DeskDeploy\Deployment\Stages\PreflightStage;
use Atannex\DeskDeploy\Deployment\Stages\RollbackStage;
use Atannex\DeskDeploy\Deployment\Stages\ValidateConfigurationStage;
use Atannex\DeskDeploy\Events\DeploymentCompleted;
use Atannex\DeskDeploy\Events\DeploymentFailed;
use Atannex\DeskDeploy\Events\DeploymentStarted;
use Atannex\DeskDeploy\Exceptions\DeploymentCancelledException;
use Atannex\DeskDeploy\History\DeploymentRecord;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Atannex\DeskDeploy\Releases\ReleaseManager;
use Atannex\DeskDeploy\Releases\ReleaseRepository;
use Atannex\DeskDeploy\Releases\ReleaseStatus;
use Atannex\DeskDeploy\Releases\RollbackManager;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Strategies\StrategyManager;
use Atannex\DeskDeploy\Support\Filesystem;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Entry point of the deployment engine: deploy, dry run and rollback.
 *
 * Whatever happens inside the pipeline, the lock is released, temporary
 * files are removed, the connection is closed and the outcome is recorded.
 */
class DeploymentManager
{
    public function __construct(
        private readonly Container $container,
        private readonly ConfigurationRepository $configuration,
        private readonly StrategyManager $strategies,
        private readonly DeploymentPipeline $pipeline,
        private readonly DeploymentLock $lock,
        private readonly DeploymentRepository $history,
        private readonly HookExecutor $hooks,
        private readonly ReleaseManager $releases,
        private readonly Filesystem $files,
        private readonly SecretRedactor $redactor,
        private readonly Dispatcher $events,
    ) {}

    public function deploy(?string $environment = null, ?DeploymentOptions $options = null, ?DeploymentObserver $observer = null, ?DeploymentContext &$context = null): DeploymentResult
    {
        $options ??= new DeploymentOptions;
        $context = $this->createContext($environment, $options, $observer);
        $stages = $options->dryRun ? $this->dryRunStages() : $context->strategy->stages($context);

        $this->events->dispatch(new DeploymentStarted($context->id, $context->environment->name, $context->driverName(), $context->strategy->name(), $options->dryRun));
        $context->logger->info(sprintf(
            '%s %s (driver: %s, strategy: %s)',
            $options->dryRun ? 'Dry run for' : 'Deploying',
            $context->environment->name,
            $context->driverName(),
            $context->strategy->name(),
        ));

        try {
            $this->pipeline->run($context, $stages);
            $result = $this->result($context, $this->successStatus($context));
        } catch (Throwable $exception) {
            $result = $this->handleFailure($context, $exception);
        } finally {
            $this->finish($context);
        }

        if (! $options->dryRun) {
            $this->record($context, $result);
            $this->events->dispatch($result->successful() ? new DeploymentCompleted($result) : new DeploymentFailed($result));
        }

        return $result;
    }

    /**
     * Restores a previous release (or $release) of an environment.
     */
    public function rollback(?string $environment = null, ?string $release = null, ?DeploymentOptions $options = null, bool $includeDatabase = false, ?DeploymentObserver $observer = null): DeploymentResult
    {
        $options ??= new DeploymentOptions;
        $context = $this->createContext($environment, $options, $observer);
        $context->metadata['operation'] = 'rollback';
        $context->metadata['rollback_to'] = $release;
        $context->metadata['rollback_database'] = $includeDatabase;

        $stages = $this->make([
            ValidateConfigurationStage::class,
            ConnectStage::class,
            LockStage::class,
            RollbackStage::class,
            HealthCheckStage::class,
        ]);

        try {
            $this->pipeline->run($context, $stages);
            $result = $this->result($context, $this->successStatus($context), 'rollback');
        } catch (Throwable $exception) {
            $message = $this->redactor->redact($exception->getMessage());
            $context->logger->error('Rollback failed: '.$message);
            $this->afterFailedRollback($context);
            $result = $this->result($context, DeploymentStatus::FAILED, 'rollback', $message);
        } finally {
            $this->finish($context);
        }

        $this->record($context, $result);
        // Same events as a deployment (result->type is "rollback"), so listeners and the webhook are notified.
        $this->events->dispatch($result->successful() ? new DeploymentCompleted($result) : new DeploymentFailed($result));

        return $result;
    }

    /**
     * Applies release retention and removes temporary files.
     *
     * @param  int  $artifactMaxAge  local builds/artifacts younger than this (seconds) are kept
     */
    public function cleanup(?string $environment = null, int $artifactMaxAge = 86400, ?DeploymentOptions $options = null, ?DeploymentObserver $observer = null): DeploymentResult
    {
        $options ??= new DeploymentOptions;
        $context = $this->createContext($environment, $options, $observer);
        $context->metadata['operation'] = 'cleanup';
        $context->metadata['artifact_max_age'] = $artifactMaxAge;

        try {
            $this->pipeline->run($context, $this->make([
                ValidateConfigurationStage::class,
                ConnectStage::class,
                LockStage::class,
                CleanupStage::class,
            ]));
            $result = $this->result($context, $this->successStatus($context), 'cleanup');
        } catch (Throwable $exception) {
            $result = $this->result($context, DeploymentStatus::FAILED, 'cleanup', $this->redactor->redact($exception->getMessage()));
        } finally {
            $this->finish($context);
        }

        return $result;
    }

    /**
     * Connects read-only and reports the state of an environment.
     */
    public function status(?string $environment = null): EnvironmentStatus
    {
        $context = $this->createContext($environment, new DeploymentOptions(dryRun: true));
        $connectionError = null;
        $releases = [];
        $active = null;
        $lock = null;

        try {
            $this->container->make(ConnectStage::class)->handle($context);
            $connection = $context->connection();
            $repository = $this->container->make(ReleaseRepository::class);
            $releases = $repository->all($connection, $context->layout);
            $active = $context->strategy->name() === 'atomic'
                ? $this->releases->currentReleaseId($connection, $context->layout)
                : $repository->active($connection, $context->layout)?->id;
            $lock = $this->lock->inspect($connection, $context->layout);
        } catch (Throwable $exception) {
            $connectionError = $this->redactor->redact($exception->getMessage());
        } finally {
            $context->connection?->disconnect();
        }

        return new EnvironmentStatus(
            $context->environment,
            $context->connection?->describe(),
            $connectionError,
            $active,
            $releases,
            $context->capabilities,
            $this->history->latest($context->environment->name),
            $lock,
        );
    }

    public function environment(?string $name = null): EnvironmentConfiguration
    {
        return $this->configuration->environment($name);
    }

    public function createContext(?string $environment, DeploymentOptions $options, ?DeploymentObserver $observer = null): DeploymentContext
    {
        $config = $this->configuration->environment($environment);
        $this->configuration->ensureStorage();

        $overrides = array_filter([
            'strategy' => $options->strategy,
            'build.mode' => $options->buildMode,
        ], static fn (?string $value): bool => $value !== null);

        if ($overrides !== []) {
            $config = $config->with($overrides);
        }

        $logger = new DeploymentLogger($this->logger(), $this->redactor);
        $logger->observe($observer);

        $context = new DeploymentContext($config, $options, $this->strategies->strategy($config->strategy()), $logger, $observer);
        $logger->withContext(['deployment' => $context->id, 'environment' => $config->name]);

        return $context;
    }

    /**
     * @return list<PipelineStage>
     */
    private function dryRunStages(): array
    {
        return $this->make([
            ValidateConfigurationStage::class,
            ConnectStage::class,
            PreflightStage::class,
            PlanStage::class,
        ]);
    }

    private function successStatus(DeploymentContext $context): DeploymentStatus
    {
        if ($context->options->dryRun) {
            return DeploymentStatus::DRY_RUN;
        }

        return $context->skipped === [] && $context->warnings === []
            ? DeploymentStatus::SUCCEEDED
            : DeploymentStatus::COMPLETED_WITH_WARNINGS;
    }

    private function handleFailure(DeploymentContext $context, Throwable $exception): DeploymentResult
    {
        $message = $this->redactor->redact($exception->getMessage());
        $cancelled = $exception instanceof DeploymentCancelledException || $exception->getPrevious() instanceof DeploymentCancelledException;
        $context->logger->error(($cancelled ? 'Deployment cancelled: ' : 'Deployment failed: ').$message);

        if (! $context->options->dryRun) {
            // A failure after activation (health check, aborting after_* hook...) restores the
            // previous atomic release. A cancellation is honoured as-is and never rolls back.
            if ($cancelled && $context->activated) {
                $context->warn('The deployment was cancelled after its release was activated; the new release remains live and unverified.');
            } elseif ($context->connection?->isConnected() ?? false) {
                $this->container->make(RollbackManager::class)->recoverFromFailedActivation($context, $message);
            }

            $this->recover($context);
            $this->runFailureHooks($context);
        }

        $rolledBackTo = $context->metadata['rolled_back_to'] ?? null;

        $status = match (true) {
            $cancelled => DeploymentStatus::CANCELLED,
            is_string($rolledBackTo) => DeploymentStatus::ROLLED_BACK,
            default => DeploymentStatus::FAILED,
        };

        return $this->result($context, $status, 'deploy', $message, is_string($rolledBackTo) ? $rolledBackTo : null);
    }

    /**
     * A failed manual rollback: lift or report maintenance mode, then run on_failure hooks.
     */
    private function afterFailedRollback(DeploymentContext $context): void
    {
        if ($context->connection === null || ! $context->connection->isConnected()) {
            return;
        }

        $this->liftMaintenance($context);
        $this->runFailureHooks($context);
    }

    private function runFailureHooks(DeploymentContext $context): void
    {
        try {
            if ($context->connection?->isConnected() ?? false) {
                $this->hooks->run(HookPoint::ON_FAILURE, $context, $context->environment->path());
            }
        } catch (Throwable $hookFailure) {
            $context->warn('on_failure hook failed: '.$this->redactor->redact($hookFailure->getMessage()));
        }
    }

    /**
     * Builds the result with every warning redacted (warnings may quote command output or exception messages).
     */
    private function result(DeploymentContext $context, DeploymentStatus $status, string $type = 'deploy', ?string $error = null, ?string $rolledBackTo = null): DeploymentResult
    {
        $context->warnings = array_map($this->redactor->redact(...), $context->warnings);

        return DeploymentResult::fromContext($context, $status, $type, $error, $rolledBackTo);
    }

    /**
     * Leaves the target in the safest possible state after a failure.
     */
    private function recover(DeploymentContext $context): void
    {
        $connection = $context->connection;

        if ($connection === null || ! $connection->isConnected()) {
            return;
        }

        $atomic = $context->strategy->name() === 'atomic';

        try {
            // Atomic, not activated: the old release is still live and intact.
            if ($atomic && $context->release !== null && ! $context->activated && ! isset($context->metadata['rolled_back_to'])) {
                $this->releases->discard($context, $context->release->id);
                $context->logger->info('Removed the incomplete release '.$context->release->id.'; the previous release remains live.');
            }

            if ($context->release !== null && $context->release->status === ReleaseStatus::PENDING) {
                $this->container->make(ReleaseRepository::class)
                    ->save($connection, $context->layout, $context->release->withStatus(ReleaseStatus::FAILED));
            }
        } catch (Throwable $exception) {
            $context->warn('Cleaning up the failed release failed: '.$this->redactor->redact($exception->getMessage()));
        }

        $this->liftMaintenance($context);
    }

    /**
     * Atomic: the live release is intact, so maintenance mode is lifted.
     * In-place / Git: files may be partially updated, so it stays on.
     */
    private function liftMaintenance(DeploymentContext $context): void
    {
        if (! $context->maintenanceEnabled) {
            return;
        }

        if ($context->strategy->name() !== 'atomic') {
            $context->warn('The application was left in maintenance mode because files may be partially updated. Fix the problem and redeploy, or run "php artisan up".');

            return;
        }

        try {
            $live = Stages\MaintenanceModeStage::liveApplicationPath($context);

            if ($live !== null) {
                $this->container->make(RemoteArtisan::class)->run($context, 'up', $live);
                $context->maintenanceEnabled = false;
            }
        } catch (Throwable $exception) {
            $context->warn('Could not lift maintenance mode: '.$this->redactor->redact($exception->getMessage()));
        }
    }

    private function finish(DeploymentContext $context): void
    {
        try {
            $this->lock->release($context);
        } catch (Throwable $exception) {
            $context->warn($this->redactor->redact($exception->getMessage()));
        }

        foreach (array_unique($context->temporaryPaths) as $path) {
            try {
                if (is_dir($path)) {
                    $this->files->deleteDirectoryWithin(dirname($path), $path);
                } elseif (is_file($path)) {
                    @unlink($path);
                }
            } catch (Throwable $exception) {
                $context->warn('Could not remove temporary path '.$path.': '.$exception->getMessage());
            }
        }

        try {
            $context->connection?->disconnect();
        } catch (Throwable) {
            // Disconnect failures do not change the outcome.
        }
    }

    private function record(DeploymentContext $context, DeploymentResult $result): void
    {
        try {
            $this->history->record(DeploymentRecord::fromResult($result, $context->logger->entries()));
        } catch (Throwable $exception) {
            $context->logger->error('Deployment history could not be written: '.$exception->getMessage());
        }
    }

    private function logger(): LoggerInterface
    {
        $channel = $this->configuration->logChannel();
        $manager = $this->container->make(LogManager::class);

        return $channel === null ? $manager->driver() : $manager->channel($channel);
    }

    /**
     * @param  list<class-string<PipelineStage>>  $classes
     * @return list<PipelineStage>
     */
    private function make(array $classes): array
    {
        return array_map(fn (string $class): PipelineStage => $this->container->make($class), $classes);
    }
}
