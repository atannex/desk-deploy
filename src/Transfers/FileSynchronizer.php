<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

use Atannex\DeskDeploy\Contracts\TransferDriver;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Exceptions\TransferException;
use Atannex\DeskDeploy\Security\PathValidator;
use FilesystemIterator;
use SplFileInfo;
use Throwable;

/**
 * Synchronises a local directory to a target directory.
 *
 * Change detection relies on a manifest (path => content hash) that Desk
 * Deploy stores on the target after every successful synchronisation. Only
 * new or changed files are uploaded, and deletions are limited to files that
 * appear in the previous manifest, i.e. files Desk Deploy itself uploaded.
 * Files that were never deployed by Desk Deploy are never deleted.
 */
class FileSynchronizer
{
    public const MANIFEST_VERSION = 1;

    public function __construct(
        private readonly PathValidator $paths,
    ) {}

    /**
     * @param  array<string, true>|null  $allowList  when given, only these relative paths are considered (e.g. git tracked files)
     */
    public function scan(string $root, ExclusionMatcher $matcher, ?array $allowList = null): LocalFileIndex
    {
        $root = rtrim($root, '/');

        if (! is_dir($root)) {
            throw new TransferException(sprintf('Source directory [%s] does not exist.', $root));
        }

        $files = [];
        $excluded = [];
        $symlinks = [];
        $this->walk($root, '', $matcher, $allowList, $files, $excluded, $symlinks);
        ksort($files);

        return new LocalFileIndex($root, $files, $excluded, $symlinks);
    }

    /**
     * @param  array<string, array{hash: string, size: int}>|null  $previousManifest
     * @param  list<string>  $protected  remote paths (gitignore syntax, relative to the target root) that are never written or deleted
     */
    public function plan(LocalFileIndex $index, ?array $previousManifest, array $protected = [], bool $deleteRemoved = false): SyncPlan
    {
        $protection = new ExclusionMatcher(array_map(static fn (string $p): string => '/'.ltrim($p, '/'), $protected));
        $uploads = [];
        $replacements = [];
        $protectedPaths = [];
        $unchanged = 0;

        foreach ($index->files as $file) {
            $path = $file->path;

            if ($protection->isExcluded($path)) {
                $protectedPaths[] = $path;

                continue;
            }

            $previous = $previousManifest[$path] ?? null;

            if ($previous === null) {
                $uploads[] = $file;
            } elseif ($previous['hash'] !== $file->hash || $previous['size'] !== $file->size) {
                $replacements[] = $file;
            } else {
                $unchanged++;
            }
        }

        $deletions = [];

        if ($deleteRemoved && $previousManifest !== null) {
            foreach (array_keys($previousManifest) as $path) {
                if (! isset($index->files[$path]) && ! $protection->isExcluded((string) $path)) {
                    $deletions[] = $this->paths->relative((string) $path);
                }
            }
        }

        return new SyncPlan($uploads, $replacements, $deletions, $unchanged, $index->excluded, $protectedPaths, $index->symlinks);
    }

    /**
     * Executes a plan against $remoteRoot.
     *
     * @param  array{retries?: int, retry_delay?: int, file_permissions?: int|null, directory_permissions?: int|null, atomic_replace?: bool}  $options
     */
    public function apply(SyncPlan $plan, TransferDriver $target, string $remoteRoot, DeploymentLogger $logger, array $options = []): TransferResult
    {
        $started = microtime(true);
        $retries = max(0, (int) ($options['retries'] ?? 3));
        $delay = max(0, (int) ($options['retry_delay'] ?? 2));
        $filePermissions = $options['file_permissions'] ?? null;
        $directoryPermissions = $options['directory_permissions'] ?? null;
        $atomicReplace = (bool) ($options['atomic_replace'] ?? false);
        $applyPermissions = $target->supportsPermissions();
        $retried = 0;

        $files = $plan->filesToTransfer();
        $directories = [];

        foreach ($files as $file) {
            $directory = dirname($file->path);

            while ($directory !== '.' && $directory !== '' && ! isset($directories[$directory])) {
                $directories[$directory] = true;
                $directory = dirname($directory);
            }
        }

        ksort($directories);
        $target->makeDirectory($remoteRoot);

        foreach (array_keys($directories) as $directory) {
            $remote = $this->paths->join($remoteRoot, (string) $directory);
            $retried += $this->retry(fn () => $target->makeDirectory($remote), $retries, $delay, 'create directory '.$remote, $logger);

            if ($applyPermissions && $directoryPermissions !== null) {
                $target->chmod($remote, $directoryPermissions);
            }
        }

        $total = count($files);
        $bytes = 0;

        foreach ($files as $position => $file) {
            $remote = $this->paths->join($remoteRoot, $file->path);

            $retried += $this->retry(function () use ($target, $file, $remote, $atomicReplace): void {
                if (! $atomicReplace) {
                    $target->upload($file->absolutePath, $remote);

                    return;
                }

                // Upload next to the destination and rename over it so that
                // visitors never load a half-written file.
                $temporary = $remote.'.desk-deploy-'.bin2hex(random_bytes(3));

                try {
                    $target->upload($file->absolutePath, $temporary);
                    $target->rename($temporary, $remote);
                } catch (Throwable $exception) {
                    try {
                        $target->delete($temporary);
                    } catch (Throwable) {
                        // The temporary file may not exist; the original error matters.
                    }

                    throw $exception;
                }
            }, $retries, $delay, 'upload '.$file->path, $logger);

            if ($applyPermissions) {
                $mode = $filePermissions ?? (($file->mode & 0111) !== 0 ? 0755 : null);

                if ($mode !== null) {
                    $target->chmod($remote, $mode);
                }
            }

            $bytes += $file->size;
            $logger->progress('Uploading files', $position + 1, $total);
        }

        foreach ($plan->deletions as $path) {
            $remote = $this->paths->assertDeletable($remoteRoot, $this->paths->join($remoteRoot, $path));

            if ($target->exists($remote) && ! $target->isDirectory($remote)) {
                $target->delete($remote);
                $logger->debug('Deleted removed file '.$path);
            }
        }

        return new TransferResult(count($files), count($plan->deletions), $bytes, microtime(true) - $started, $retried);
    }

    /**
     * @return array<string, array{hash: string, size: int}>|null
     */
    public function readManifest(TransferDriver $target, string $path): ?array
    {
        if (! $target->exists($path)) {
            return null;
        }

        $data = json_decode($target->read($path), true);

        if (! is_array($data) || ($data['version'] ?? null) !== self::MANIFEST_VERSION || ! is_array($data['files'] ?? null)) {
            return null;
        }

        $manifest = [];

        foreach ($data['files'] as $file => $entry) {
            // Numeric file names come back as integer keys, hence the cast.
            if (is_array($entry) && is_string($entry['hash'] ?? null) && is_int($entry['size'] ?? null)) {
                $manifest[(string) $file] = ['hash' => $entry['hash'], 'size' => $entry['size']];
            }
        }

        return $manifest;
    }

    /**
     * Records what is now deployed. Paths in $omit (the plan's protected
     * paths) were never uploaded and must not be recorded: otherwise they
     * would count as "unchanged" once they stop being protected.
     *
     * @param  list<string>  $omit  relative paths that were not transferred
     */
    public function writeManifest(TransferDriver $target, string $path, LocalFileIndex $index, string $deploymentId, array $omit = []): void
    {
        $files = array_diff_key($index->manifest(), array_flip($omit));
        $target->makeDirectory($this->paths->parent($path));
        $target->put($path, (string) json_encode([
            'version' => self::MANIFEST_VERSION,
            'deployment_id' => $deploymentId,
            'generated_at' => date(DATE_ATOM),
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return int number of retries that were needed
     */
    private function retry(callable $operation, int $retries, int $delay, string $description, DeploymentLogger $logger): int
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $operation();

                return $attempt;
            } catch (Throwable $exception) {
                if ($attempt >= $retries) {
                    throw new TransferException(sprintf('Failed to %s after %d attempt(s): %s', $description, $attempt + 1, $exception->getMessage()), 0, $exception);
                }

                $logger->warning(sprintf('Retrying %s (%d/%d): %s', $description, $attempt + 1, $retries, $exception->getMessage()));

                if ($delay > 0) {
                    sleep($delay);
                }
            }
        }
    }

    /**
     * @param  array<string, true>|null  $allowList
     * @param  array<string, LocalFile>  $files
     * @param  list<string>  $excluded
     * @param  list<string>  $symlinks
     */
    private function walk(string $root, string $relative, ExclusionMatcher $matcher, ?array $allowList, array &$files, array &$excluded, array &$symlinks): void
    {
        $directory = $relative === '' ? $root : $root.'/'.$relative;
        $entries = iterator_to_array(new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS), false);
        usort($entries, static fn (SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getFilename(), $b->getFilename()));

        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            $path = ($relative === '' ? '' : $relative.'/').$entry->getFilename();

            if ($entry->isLink()) {
                if (! $matcher->isExcluded($path, false)) {
                    // Links are never followed or transferred: they may point outside the project.
                    $symlinks[] = $path;
                }

                continue;
            }

            if ($entry->isDir()) {
                if ($matcher->canPrune($path)) {
                    $excluded[] = $path.'/';

                    continue;
                }

                $this->walk($root, $path, $matcher, $allowList, $files, $excluded, $symlinks);

                continue;
            }

            if (! $entry->isFile()) {
                continue;
            }

            if ($matcher->isExcluded($path) || ($allowList !== null && ! isset($allowList[$path]))) {
                $excluded[] = $path;

                continue;
            }

            $this->paths->relative($path);
            $absolute = $entry->getPathname();
            $hash = hash_file('xxh128', $absolute);

            if ($hash === false) {
                throw new TransferException(sprintf('Unable to read [%s].', $absolute));
            }

            $files[$path] = new LocalFile($path, $absolute, (int) $entry->getSize(), $hash, $entry->getPerms() & 0777);
        }
    }
}
