<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Support\PathResolver;

/**
 * Creates public/storage -> storage/app/public with the connection itself, so
 * it also works on SFTP-only accounts that allow symbolic links.
 */
final class StorageLinkStage implements PipelineStage
{
    public function __construct(
        private readonly PathResolver $resolver,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::STORAGE_LINK;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        if (! $context->environment->boolean('storage_link', true)) {
            return StageOutcome::skipped('Storage link is disabled');
        }

        if (! $context->can(DeploymentCapability::SYMLINKS)) {
            $context->skip(
                'Storage symlink creation',
                'symbolic links are not supported on this target',
                'Create the public/storage link from your hosting control panel, or serve uploaded files through a route.',
            );

            return StageOutcome::skipped('Symbolic links unavailable');
        }

        $app = $context->applicationPath();
        $links = [[$context->layout->within($app, 'public/storage'), '../storage/app/public']];

        $public = $context->environment->publicPath();

        if ($context->strategy->name() === 'in_place' && $public !== null) {
            $links[] = [
                $context->layout->within($public, 'storage'),
                $this->resolver->relative($public, $context->layout->within($context->environment->path(), 'storage/app/public')),
            ];
        }

        $created = [];
        $warnings = [];

        foreach ($links as [$link, $target]) {
            $outcome = $this->link($context, $link, $target);
            $outcome === null ? $created[] = $link : $warnings[] = $outcome;
        }

        return $warnings === []
            ? StageOutcome::passed(implode(', ', $created))
            : StageOutcome::warning('Some storage links were not created', $warnings);
    }

    private function link(DeploymentContext $context, string $link, string $target): ?string
    {
        $connection = $context->connection();

        if ($connection->isLink($link)) {
            if ($connection->readLink($link) === $target) {
                return null;
            }

            $connection->delete($link);
        } elseif ($connection->exists($link)) {
            return sprintf('[%s] exists and is not a symbolic link; it was left untouched.', $link);
        }

        $connection->makeDirectory(dirname($link));
        $connection->symlink($target, $link);

        return null;
    }
}
