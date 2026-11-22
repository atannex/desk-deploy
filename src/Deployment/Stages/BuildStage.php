<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;

final class BuildStage implements PipelineStage
{
    public function __construct(
        private readonly BuildManager $builds,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::BUILD;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $mode = $this->builds->resolveMode($context->environment, $context->options->buildMode);
        $ref = $context->options->commit ?? $context->options->branch;

        $this->hooks->run(HookPoint::BEFORE_BUILD, $context);

        $build = $this->builds->build(
            $context->environment,
            $mode,
            $context->logger,
            'build-'.strtolower(substr($context->id, -10)),
            $ref,
            $context->options->artifact,
            ! $context->options->skipBuild,
        );

        if ($build->directory !== base_path()) {
            $context->temporaryPaths[] = $build->directory;
        }

        $context->build = $build;
        $context->commit = $build->commit;

        $this->hooks->run(HookPoint::AFTER_BUILD, $context);

        return StageOutcome::passed(sprintf('%s build%s', $mode->label(), $build->commit !== null ? ' of '.substr($build->commit, 0, 12) : ''));
    }
}
