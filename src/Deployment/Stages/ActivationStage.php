<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Atannex\DeskDeploy\Releases\ReleaseManager;

/**
 * Makes the new code live: switches "current" for atomic deployments (files
 * are already live for in-place and Git deployments), then lifts
 * maintenance mode.
 */
final class ActivationStage implements PipelineStage
{
    public function __construct(
        private readonly ReleaseManager $releases,
        private readonly RemoteArtisan $artisan,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::ACTIVATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $this->hooks->run(HookPoint::BEFORE_ACTIVATE, $context);
        $warnings = [];

        if ($context->strategy->name() === 'atomic') {
            $atomic = $this->releases->activate($context, $context->release()->id);

            if (! $atomic) {
                $warnings[] = 'The server does not support atomic link replacement; "current" was switched with a brief gap.';
            }

            $message = 'current -> releases/'.$context->release()->id;
        } else {
            $message = 'Files are live';
        }

        $context->activated = true;

        if ($context->maintenanceEnabled) {
            $this->artisan->run($context, 'up');
            $context->maintenanceEnabled = false;
            $message .= '; maintenance mode lifted';
        }

        $this->hooks->run(HookPoint::AFTER_ACTIVATE, $context);

        return $warnings === [] ? StageOutcome::passed($message) : StageOutcome::warning($message, $warnings);
    }
}
