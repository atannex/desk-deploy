<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;
use Atannex\DeskDeploy\Transfers\FileSynchronizer;

/**
 * Dry run: computes what a deployment would transfer and which operations
 * would run or be impossible, without building or changing anything.
 */
final class PlanStage implements PipelineStage
{
    public function __construct(
        private readonly BuildManager $builds,
        private readonly FileSynchronizer $synchronizer,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::PLAN;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $environment = $context->environment;
        $mode = $this->builds->resolveMode($environment, $context->options->buildMode);
        $notes = [];

        if ($context->strategy->name() === 'git') {
            $context->metadata['planned'] = $this->operations($context);

            return StageOutcome::passed('Git deployment: the server fetches and checks out '.($context->options->commit ?? $context->options->branch ?? $environment->string('git.branch', 'main')));
        }

        if ($mode === BuildMode::ARTIFACT) {
            $build = $this->builds->build($environment, $mode, $context->logger, 'plan-'.strtolower(substr($context->id, -10)), null, $context->options->artifact);
            $context->temporaryPaths[] = $build->directory;
            $matcher = $this->builds->matcher($environment);
            $source = $build->directory;
        } else {
            $source = base_path();
            $excludes = $environment->strings('transfer.exclude');

            if ($mode !== BuildMode::CI) {
                // vendor/ and node_modules/ are rebuilt in the workspace and not representative here.
                $excludes = [...$excludes, '/vendor/', 'node_modules/'];
                $notes[] = 'vendor/ and compiled assets are produced during the build and are not part of this estimate';
            }

            $matcher = new ExclusionMatcher($excludes, $environment->strings('transfer.include'), [...$this->builds->forcedExcludes($source, $environment), ...BuildManager::ALWAYS_EXCLUDED], excludeEnvironmentFiles: true);
        }

        $index = $this->synchronizer->scan($source, $matcher);

        // Mirrors TransferStage: atomic deployments upload everything into a
        // fresh release; every other file-transfer strategy synchronises into
        // the live directory with the manifest, protected paths and deletions.
        $synchronizes = $context->strategy->name() !== 'atomic';

        $previous = $synchronizes
            ? $this->synchronizer->readManifest($context->connection(), $context->layout->metadata('manifest.json'))
            : null;

        $context->plan = $this->synchronizer->plan(
            $index,
            $previous,
            $synchronizes ? $environment->strings('transfer.protected') : [],
            $synchronizes && $environment->boolean('transfer.delete_removed_files'),
        );

        if ($synchronizes && $previous === null) {
            $notes[] = 'no previous Desk Deploy manifest on the server: every file would be uploaded';
        }

        $context->metadata['planned'] = $this->operations($context);
        $context->metadata['plan_notes'] = $notes;

        return StageOutcome::passed(sprintf('%d files would be transferred', count($context->plan->filesToTransfer())));
    }

    /**
     * @return list<string>
     */
    private function operations(DeploymentContext $context): array
    {
        $environment = $context->environment;
        $exec = $context->can(DeploymentCapability::ARTISAN);
        $operations = [];

        $describe = static fn (string $operation, bool $enabled, bool $possible, string $reason = 'remote execution unavailable'): string => match (true) {
            ! $enabled => $operation.': disabled',
            $possible => $operation.': would run',
            default => $operation.': NOT POSSIBLE ('.$reason.')',
        };

        $operations[] = $describe('Maintenance mode', $environment->boolean('maintenance.enabled'), $exec);
        $operations[] = $describe('Migrations ('.(is_string($command = $environment->get('migrations.command', 'migrate --force')) ? $command : implode(' ', (array) $command)).')', $environment->boolean('migrations.enabled', true) && ! $context->options->skipMigrations, $exec);
        $operations[] = $describe('Optimization', $environment->boolean('optimize.enabled', true), $exec);

        $symlinks = $context->capabilities->isKnown(DeploymentCapability::SYMLINKS)
            ? $context->can(DeploymentCapability::SYMLINKS)
            : $context->connection()->supportsSymlinks();
        $operations[] = $describe('Storage link', $environment->boolean('storage_link', true), $symlinks, 'symbolic links unavailable');
        $operations[] = $describe('Health checks', $environment->boolean('health_check.enabled', true) && ! $context->options->skipHealthCheck, true);

        if ($context->strategy->name() === 'atomic') {
            $operations[] = sprintf('Release retention: keep %d releases', $environment->keepReleases());
        }

        return $operations;
    }
}
