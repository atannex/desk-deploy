<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\RollbackException;
use Atannex\DeskDeploy\Releases\RollbackManager;

final class RollbackStage implements PipelineStage
{
    public function __construct(
        private readonly RollbackManager $rollbacks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::ACTIVATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        if (! $context->strategy->supportsRollback()) {
            throw new RollbackException(sprintf(
                'The %s strategy cannot roll back reliably because files are replaced in place. Redeploy a known good version instead, e.g. "php artisan deploy %s --commit=<sha>" (the commit is exported with git archive; with build.mode "ci", add --build=local or check the commit out in CI first).',
                $context->strategy->name(),
                $context->environment->name,
            ));
        }

        $requested = $context->metadata['rollback_to'] ?? null;
        $target = $this->rollbacks->resolveTarget($context, is_string($requested) ? $requested : null);
        $this->rollbacks->rollback($context, $target, (bool) ($context->metadata['rollback_database'] ?? false));

        return StageOutcome::passed(sprintf('%s -> %s', $context->previousReleaseId ?? 'none', $target->id));
    }
}
