<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Releases;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\Stages\MaintenanceModeStage;
use Atannex\DeskDeploy\Events\DeploymentRolledBack;
use Atannex\DeskDeploy\Events\RollbackStarted;
use Atannex\DeskDeploy\Exceptions\RollbackException;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

/**
 * Restores an earlier release, either on request (deploy:rollback) or
 * automatically when an activated atomic deployment fails (health check,
 * or an aborting hook / stage after activation).
 *
 * Application rollback and database rollback are separate: the database is
 * only rolled back when explicitly configured AND requested.
 */
class RollbackManager
{
    public function __construct(
        private readonly ReleaseManager $releases,
        private readonly ReleaseRepository $repository,
        private readonly RemoteArtisan $artisan,
        private readonly HookExecutor $hooks,
        private readonly Dispatcher $events,
    ) {}

    /**
     * Resolves the release to roll back to: $id when given, otherwise the
     * newest successful release older than the active one.
     */
    public function resolveTarget(DeploymentContext $context, ?string $id): Release
    {
        $connection = $context->connection();
        $layout = $context->layout;
        $active = $this->activeReleaseId($context);

        if ($id !== null) {
            if (! Release::isValidId($id)) {
                throw new RollbackException(sprintf('[%s] is not a valid release identifier.', $id));
            }

            $release = $this->repository->find($connection, $layout, $id)
                ?? ($context->strategy->name() === 'atomic' && $connection->isDirectory($layout->release($id))
                    ? new Release($id, ReleaseStatus::SUCCEEDED, new \DateTimeImmutable)
                    : null);

            if ($release === null) {
                throw new RollbackException(sprintf('Release [%s] does not exist on the server.', $id));
            }

            if ($release->id === $active) {
                throw new RollbackException(sprintf('Release [%s] is already active.', $id));
            }

            if ($release->status === ReleaseStatus::FAILED) {
                throw new RollbackException(sprintf('Release [%s] failed when it was deployed; refusing to activate it.', $id));
            }

            return $release;
        }

        return $this->repository->previousSuccessful($connection, $layout, $active)
            ?? throw new RollbackException('There is no earlier successful release to roll back to.');
    }

    public function activeReleaseId(DeploymentContext $context): ?string
    {
        if ($context->strategy->name() === 'atomic') {
            return $this->releases->currentReleaseId($context->connection(), $context->layout);
        }

        return $this->repository->active($context->connection(), $context->layout)?->id;
    }

    /**
     * Manual rollback: hooks, optional database rollback, then the strategy
     * specific restore.
     *
     * For non-atomic strategies (git), files change in place while the code
     * is checked out and dependencies are reinstalled, so the application is
     * put into maintenance mode for the duration when maintenance.enabled is
     * set, exactly as a deployment does. Atomic rollbacks switch "current" in
     * one step and only use maintenance mode around a database rollback.
     */
    public function rollback(DeploymentContext $context, Release $target, bool $includeDatabase): void
    {
        $from = $this->activeReleaseId($context);
        $context->previousReleaseId = $from;
        $context->metadata['rollback'] = ['from' => $from, 'to' => $target->id, 'automatic' => false];
        $this->events->dispatch(new RollbackStarted($context->environment->name, $from, $target->id, false));

        $this->hooks->run(HookPoint::BEFORE_ROLLBACK, $context, $this->livePath($context));

        $atomic = $context->strategy->name() === 'atomic';

        if (! $atomic || $includeDatabase) {
            $this->enterMaintenance($context);
        }

        if ($includeDatabase) {
            $this->rollbackDatabase($context);
        }

        $context->release = $target;
        $context->strategy->rollback($context, $target);
        $context->activated = true;

        // save() rather than activate(): an atomic release whose metadata was lost is recorded again.
        $this->repository->save($context->connection(), $context->layout, $target, true);

        if ($from !== null) {
            $previous = $this->repository->find($context->connection(), $context->layout, $from);

            if ($previous !== null) {
                $this->repository->save($context->connection(), $context->layout, $previous->withStatus(ReleaseStatus::ROLLED_BACK));
            }
        }

        $this->leaveMaintenance($context);

        $this->hooks->run(HookPoint::AFTER_ROLLBACK, $context, $this->livePath($context));
        $this->events->dispatch(new DeploymentRolledBack($context->environment->name, $from, $target->id, false));
    }

    /**
     * Automatic rollback after an activated atomic release failed (health
     * check, or a hook/stage that failed after activation).
     *
     * Rollback hooks run, but a failing rollback hook never prevents the
     * previous release from being restored; it is reported as a warning.
     */
    public function restoreAfterFailure(DeploymentContext $context, string $previousId, string $reason): void
    {
        $failed = $context->release();
        $context->metadata['rollback'] = ['from' => $failed->id, 'to' => $previousId, 'automatic' => true];
        $this->events->dispatch(new RollbackStarted($context->environment->name, $failed->id, $previousId, true));
        $context->logger->warning(sprintf('The deployment failed after activation (%s). Restoring release %s.', $reason, $previousId));

        $this->runHookSafely(HookPoint::BEFORE_ROLLBACK, $context);

        $this->releases->activate($context, $previousId);
        $this->repository->save($context->connection(), $context->layout, $failed->withStatus(ReleaseStatus::FAILED));
        $previous = $this->repository->find($context->connection(), $context->layout, $previousId)
            ?? new Release($previousId, ReleaseStatus::SUCCEEDED, new \DateTimeImmutable);
        $this->repository->save($context->connection(), $context->layout, $previous, true);

        $context->metadata['rolled_back_to'] = $previousId;
        $context->activated = false;

        $this->runHookSafely(HookPoint::AFTER_ROLLBACK, $context);

        $this->events->dispatch(new DeploymentRolledBack($context->environment->name, $failed->id, $previousId, true));
    }

    /**
     * Called when a deployment fails after its release was activated (a
     * failed health check, an aborting after_activate / after_health_check /
     * after_deploy hook, or any other late failure).
     *
     * Atomic: restores the previous release when rollback.automatic allows
     * it. In-place and Git: nothing can be restored automatically, so the
     * situation is reported. Returns true when the previous release was
     * restored. Never throws.
     */
    public function recoverFromFailedActivation(DeploymentContext $context, string $reason): bool
    {
        if (! $context->activated || ($context->metadata['operation'] ?? 'deploy') !== 'deploy' || isset($context->metadata['rolled_back_to'])) {
            return false;
        }

        if ($context->metadata['automatic_rollback_attempted'] ?? false) {
            return false;
        }

        $context->metadata['automatic_rollback_attempted'] = true;

        if ($context->strategy->name() !== 'atomic') {
            $context->warn($context->strategy->name() === 'git'
                ? 'The deployment failed after the new commit was checked out; it remains live. Run "php artisan deploy:rollback '.$context->environment->name.'" to return to the previous release.'
                : 'The deployment failed after the files were replaced; in-place deployments cannot be undone and the new files remain live. Fix the problem and redeploy.');

            return false;
        }

        if (! $context->environment->boolean('rollback.automatic', true)) {
            $context->warn('Automatic rollback is disabled; the failing release remains active.');

            return false;
        }

        if ($context->previousReleaseId === null) {
            $context->warn('No previous release exists, so the failing release could not be rolled back and remains active.');

            return false;
        }

        try {
            $this->restoreAfterFailure($context, $context->previousReleaseId, $reason);

            return true;
        } catch (Throwable $exception) {
            $context->warn('Automatic rollback failed; the failing release may still be active: '.$exception->getMessage());

            return false;
        }
    }

    private function runHookSafely(HookPoint $point, DeploymentContext $context): void
    {
        try {
            $this->hooks->run($point, $context, $this->livePath($context));
        } catch (Throwable $exception) {
            $context->warn(sprintf('%s hook failed during the automatic rollback (the rollback continued): %s', $point->value, $exception->getMessage()));
        }
    }

    private function enterMaintenance(DeploymentContext $context): void
    {
        if (! $context->environment->boolean('maintenance.enabled') || $context->maintenanceEnabled) {
            return;
        }

        if (! $context->can(DeploymentCapability::ARTISAN)) {
            $context->skip('Maintenance mode', 'remote execution is unavailable', 'Enable maintenance mode manually if the rollback requires downtime.');

            return;
        }

        $live = MaintenanceModeStage::liveApplicationPath($context);

        if ($live === null) {
            return;
        }

        $this->artisan->run($context, ['down', ...$context->environment->strings('maintenance.arguments')], $live);
        $context->maintenanceEnabled = true;
    }

    private function leaveMaintenance(DeploymentContext $context): void
    {
        if (! $context->maintenanceEnabled) {
            return;
        }

        $this->artisan->run($context, 'up', $this->livePath($context));
        $context->maintenanceEnabled = false;
    }

    private function rollbackDatabase(DeploymentContext $context): void
    {
        $command = $context->environment->string('migrations.rollback_command');

        if (! $context->environment->boolean('migrations.rollback_database') || $command === null) {
            throw new RollbackException('Database rollback was requested but migrations.rollback_database / migrations.rollback_command are not configured.');
        }

        if (! $context->can(DeploymentCapability::ARTISAN)) {
            throw new RollbackException('Database rollback requires remote execution.');
        }

        $live = $this->livePath($context) ?? throw new RollbackException('No live release found to run the database rollback from.');

        // The newer code holds the migrations being reverted, so it runs the rollback.
        $context->logger->warning('Rolling back the database: php artisan '.$command);
        $this->artisan->run($context, $command, $live);
    }

    private function livePath(DeploymentContext $context): ?string
    {
        try {
            return $context->strategy->name() === 'atomic' ? $context->layout->current() : $context->environment->path();
        } catch (Throwable) {
            return null;
        }
    }
}
