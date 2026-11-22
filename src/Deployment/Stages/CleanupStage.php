<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Events\CleanupCompleted;
use Atannex\DeskDeploy\Releases\ReleaseManager;
use Atannex\DeskDeploy\Support\Filesystem;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * deploy:cleanup - applies release retention on the target (never touching
 * the active release), removes leftover uploads, and deletes local build
 * workspaces and artifacts older than the configured age.
 */
final class CleanupStage implements PipelineStage
{
    public function __construct(
        private readonly ReleaseManager $releases,
        private readonly BuildManager $builds,
        private readonly Filesystem $files,
        private readonly Dispatcher $events,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::FINALIZATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $connection = $context->connection();
        $removed = [];

        if ($context->strategy->name() === 'atomic' && $connection->isDirectory($context->layout->releases())) {
            $removed = $this->releases->prune($connection, $context->layout, $context->environment->keepReleases());
        }

        $uploads = $context->layout->metadata('uploads');

        if ($connection->isDirectory($uploads)) {
            foreach ($connection->listDirectory($uploads) as $entry) {
                if ($entry->isFile() && str_ends_with($entry->name, '.zip')) {
                    $connection->delete($entry->path);
                }
            }
        }

        $maxAge = (int) ($context->metadata['artifact_max_age'] ?? 0);
        $artifacts = $this->removeLocal($this->builds->artifactRoot(), $maxAge) + $this->removeLocal($this->builds->workspaceRoot(), $maxAge);

        $this->events->dispatch(new CleanupCompleted($context->environment->name, $removed, $artifacts));

        return StageOutcome::passed(sprintf(
            '%d release(s) removed%s; %d local build file(s) removed',
            count($removed),
            $removed === [] ? '' : ' ('.implode(', ', $removed).')',
            $artifacts,
        ));
    }

    /**
     * Removes entries of Desk Deploy's own local directories older than $maxAge seconds.
     */
    private function removeLocal(string $root, int $maxAge): int
    {
        if (! is_dir($root)) {
            return 0;
        }

        $count = 0;

        foreach (scandir($root) ?: [] as $name) {
            $path = $root.'/'.$name;

            if ($name === '.' || $name === '..' || is_link($path) || (time() - (int) filemtime($path)) < $maxAge) {
                continue;
            }

            is_dir($path) ? $this->files->deleteDirectoryWithin($root, $path) : @unlink($path);
            $count++;
        }

        return $count;
    }
}
