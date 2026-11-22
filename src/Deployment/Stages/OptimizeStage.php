<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\StageOutcome;

final class OptimizeStage implements PipelineStage
{
    public function __construct(
        private readonly RemoteArtisan $artisan,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::OPTIMIZATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $commands = $context->environment->optimizeCommands();

        if (! $context->environment->boolean('optimize.enabled', true) || $commands === []) {
            return StageOutcome::skipped('Optimization is disabled');
        }

        if (! $context->can(DeploymentCapability::ARTISAN)) {
            $context->skip(
                'Laravel cache optimization',
                'remote execution is unavailable',
                'Run "php artisan optimize:clear" and then "php artisan optimize" on the server so stale cached configuration is not used.',
            );

            return StageOutcome::skipped('Remote execution unavailable');
        }

        $ran = [];

        foreach ($commands as $command) {
            /** @var string|list<string> $command */
            $this->artisan->run($context, $command);
            $ran[] = is_array($command) ? implode(' ', $command) : $command;
        }

        return StageOutcome::passed(implode(', ', $ran));
    }
}
