<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Support\RemoteEntry;

/**
 * Filesystem operations on a deployment target.
 *
 * Every method throws a TransferException (or a subclass of
 * DeploymentException) on failure; none of them fail silently.
 */
interface TransferDriver
{
    public function exists(string $path): bool;

    public function isDirectory(string $path): bool;

    public function isLink(string $path): bool;

    /** Creates the directory and any missing parents. Succeeds if it already exists. */
    public function makeDirectory(string $path): void;

    public function put(string $path, string $contents): void;

    /**
     * @param  (callable(int $bytesSent): void)|null  $progress
     */
    public function upload(string $localPath, string $remotePath, ?callable $progress = null): void;

    public function read(string $path): string;

    /** Deletes a file or symbolic link. */
    public function delete(string $path): void;

    /** Recursively deletes a directory. Callers must validate the path first. */
    public function deleteDirectory(string $path): void;

    /**
     * @return list<RemoteEntry>
     */
    public function listDirectory(string $path): array;

    /** Renames a path, replacing the destination where the protocol allows it. */
    public function rename(string $from, string $to): void;

    public function supportsPermissions(): bool;

    public function chmod(string $path, int $mode): void;

    public function supportsSymlinks(): bool;

    public function symlink(string $target, string $link): void;

    public function readLink(string $path): ?string;

    /**
     * Points $link at $target, replacing an existing link as atomically as the
     * protocol allows. Returns false when the replacement could not be atomic.
     */
    public function replaceSymlink(string $target, string $link): bool;

    /** Free bytes on the filesystem holding $path, or null when unknown. */
    public function freeSpace(string $path): ?int;
}
