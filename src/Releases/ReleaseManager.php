<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Releases;

use Atannex\DeskDeploy\Contracts\TransferDriver;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Security\PathValidator;
use DateTimeImmutable;

/**
 * Filesystem operations behind atomic releases: creating release
 * directories, linking shared files, switching "current" and pruning.
 */
class ReleaseManager
{
    /** Directories Laravel expects inside a fresh shared storage directory. */
    private const STORAGE_SKELETON = [
        'app/public',
        'framework/cache/data',
        'framework/sessions',
        'framework/views',
        'logs',
    ];

    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly PathValidator $paths,
    ) {}

    /**
     * Generates an identifier that does not collide with an existing release.
     */
    public function newReleaseId(TransferDriver $target, ReleaseLayout $layout): string
    {
        $base = Release::generateId();
        $id = $base;

        for ($suffix = 2; $target->exists($layout->release($id)) || $this->releases->find($target, $layout, $id) !== null; $suffix++) {
            $id = $base.'-'.$suffix;
        }

        return $id;
    }

    public function currentReleaseId(TransferDriver $target, ReleaseLayout $layout): ?string
    {
        return $layout->releaseIdFromTarget($target->readLink($layout->current()));
    }

    public function createReleaseDirectory(DeploymentContext $context): void
    {
        $connection = $context->connection();
        $connection->makeDirectory($context->layout->releases());
        $connection->makeDirectory($context->layout->release($context->release()->id));
    }

    /**
     * Replaces shared paths inside the release with links into shared/.
     */
    public function linkShared(DeploymentContext $context): void
    {
        $connection = $context->connection();
        $layout = $context->layout;
        $release = $layout->release($context->release()->id);
        $connection->makeDirectory($layout->shared());

        foreach ($context->environment->sharedDirectories() as $directory) {
            $directory = $this->paths->relative($directory);
            $shared = $layout->shared($directory);

            if (! $connection->isDirectory($shared)) {
                $connection->makeDirectory($shared);

                if ($directory === 'storage') {
                    foreach (self::STORAGE_SKELETON as $sub) {
                        $connection->makeDirectory($this->paths->join($shared, $sub));
                    }
                }
            }

            $this->replaceWithLink($connection, $release, $directory, $layout->sharedTarget($directory));
        }

        foreach ($context->environment->sharedFiles() as $file) {
            $file = $this->paths->relative($file);
            $shared = $layout->shared($file);

            if (! $connection->exists($shared)) {
                throw new DeploymentException(sprintf('Shared file [%s] does not exist. Create it on the server or set shared.env_file.', $shared));
            }

            $this->replaceWithLink($connection, $release, $file, $layout->sharedTarget($file));
        }
    }

    /**
     * Points "current" at the release. Returns false when the switch could not be atomic.
     */
    public function activate(DeploymentContext $context, string $id): bool
    {
        $layout = $context->layout;
        $connection = $context->connection();

        if (! $connection->isDirectory($layout->release($id))) {
            throw new DeploymentException(sprintf('Release [%s] does not exist on the server.', $id));
        }

        $atomic = $connection->replaceSymlink($layout->currentTarget($id), $layout->current());
        $context->logger->info(sprintf('current -> releases/%s%s', $id, $atomic ? '' : ' (non-atomic switch)'));

        return $atomic;
    }

    public function markActive(DeploymentContext $context, Release $release): Release
    {
        $release = $release->withStatus(ReleaseStatus::SUCCEEDED)->activated(new DateTimeImmutable);
        $this->releases->save($context->connection(), $context->layout, $release, true);

        return $release;
    }

    /**
     * Removes releases beyond the retention limit. The active release, the
     * release being deployed and anything that is not a release directory
     * are never touched.
     *
     * @return list<string> removed release ids
     */
    public function prune(TransferDriver $target, ReleaseLayout $layout, int $keep, ?string $protect = null): array
    {
        $current = $this->currentReleaseId($target, $layout);
        $metadata = $this->releases->load($target, $layout);
        $directories = [];

        foreach ($target->listDirectory($layout->releases()) as $entry) {
            if ($entry->isDirectory() && Release::isValidId($entry->name)) {
                $directories[] = $entry->name;
            }
        }

        rsort($directories, SORT_STRING);
        $kept = 0;
        $removed = [];

        foreach ($directories as $id) {
            $isProtected = $id === $current || $id === $protect || $id === $metadata['active'];
            // Releases missing from the metadata (e.g. metadata was lost) are treated as good ones.
            $known = $metadata['releases'][$id] ?? null;
            $succeeded = $known === null || $known->status === ReleaseStatus::SUCCEEDED;

            if ($isProtected || ($succeeded && $kept < $keep)) {
                if ($succeeded || $isProtected) {
                    $kept++;
                }

                continue;
            }

            $path = $this->paths->assertDeletable($layout->releases(), $layout->release($id));
            $target->deleteDirectory($path);
            $removed[] = $id;
        }

        if ($removed !== []) {
            $this->releases->forget($target, $layout, $removed);
        }

        return $removed;
    }

    /**
     * Removes a release that failed before it was activated.
     */
    public function discard(DeploymentContext $context, string $id): void
    {
        $layout = $context->layout;

        if ($this->currentReleaseId($context->connection(), $layout) === $id) {
            throw new DeploymentException('Refusing to delete the active release.');
        }

        $path = $this->paths->assertDeletable($layout->releases(), $layout->release($id));
        $context->connection()->deleteDirectory($path);
    }

    private function replaceWithLink(TransferDriver $connection, string $release, string $relative, string $target): void
    {
        $path = $this->paths->join($release, $relative);
        $parent = $this->paths->parent($path);
        $connection->makeDirectory($parent);

        if ($connection->isLink($path)) {
            $connection->delete($path);
        } elseif ($connection->isDirectory($path)) {
            $connection->deleteDirectory($this->paths->assertDeletable($release, $path));
        } elseif ($connection->exists($path)) {
            $connection->delete($path);
        }

        $connection->symlink($target, $path);
    }
}
