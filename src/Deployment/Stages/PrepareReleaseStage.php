<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Releases\ReleaseManager;
use Atannex\DeskDeploy\Releases\ReleaseRepository;
use Atannex\DeskDeploy\Releases\ReleaseStatus;
use DateTimeImmutable;

/**
 * Allocates a release identifier, records it as pending and (for atomic
 * deployments) creates its directory.
 */
final class PrepareReleaseStage implements PipelineStage
{
    public function __construct(
        private readonly ReleaseManager $releases,
        private readonly ReleaseRepository $repository,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::RELEASE_PREPARATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $connection = $context->connection();
        $layout = $context->layout;
        $connection->makeDirectory($context->environment->path());

        $context->previousReleaseId = $context->strategy->name() === 'atomic'
            ? $this->releases->currentReleaseId($connection, $layout)
            : $this->repository->active($connection, $layout)?->id;

        $release = new Release(
            $this->releases->newReleaseId($connection, $layout),
            ReleaseStatus::PENDING,
            new DateTimeImmutable,
            $context->id,
            $context->commit,
        );

        $context->release = $release;
        $this->repository->save($connection, $layout, $release);

        if ($context->strategy->name() === 'atomic') {
            $this->releases->createReleaseDirectory($context);

            return StageOutcome::passed('releases/'.$release->id);
        }

        return StageOutcome::passed('Release '.$release->id);
    }
}
