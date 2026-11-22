<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Atannex\DeskDeploy\Releases\ReleaseManager;
use Throwable;

/**
 * Marks the release successful and active, runs after_deploy hooks, then
 * applies release retention.
 */
final class FinalizeStage implements PipelineStage
{
    public function __construct(
        private readonly ReleaseManager $releases,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::FINALIZATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $context->release = $this->releases->markActive($context, $context->release());
        $message = 'Release '.$context->release->id.' recorded';

        // Hooks run before pruning: if an aborting after_deploy hook fails, the
        // previous release must still exist so it can be restored.
        $this->hooks->run(HookPoint::AFTER_DEPLOY, $context);

        if ($context->strategy->name() === 'atomic') {
            // The release is live and verified; failing to remove old releases must not undo it.
            try {
                $removed = $this->releases->prune($context->connection(), $context->layout, $context->environment->keepReleases(), $context->release->id);
            } catch (Throwable $exception) {
                return StageOutcome::warning($message, ['Old releases could not be removed: '.$exception->getMessage().' Run "php artisan deploy:cleanup" later.']);
            }

            if ($removed !== []) {
                $message .= sprintf('; removed %d old release(s)', count($removed));
            }
        }

        return StageOutcome::passed($message);
    }
}
