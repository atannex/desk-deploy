<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Support;

use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Local filesystem helpers with guarded destructive operations.
 */
class Filesystem
{
    /**
     * Creates a unique directory below $base (which is created when missing).
     */
    public function makeTemporaryDirectory(string $base, string $prefix): string
    {
        $this->ensureDirectory($base);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $path = rtrim($base, '/').'/'.$prefix.'-'.date('YmdHis').'-'.bin2hex(random_bytes(4));

            if (@mkdir($path, 0700)) {
                return $path;
            }
        }

        throw new DeploymentException(sprintf('Unable to create a temporary directory in [%s].', $base));
    }

    public function ensureDirectory(string $path, int $mode = 0755): void
    {
        if (is_dir($path)) {
            return;
        }

        if (! @mkdir($path, $mode, true) && ! is_dir($path)) {
            throw new DeploymentException(sprintf('Unable to create directory [%s].', $path));
        }
    }

    /**
     * Recursively deletes $path, which must live strictly inside $allowedBase.
     * Symbolic links are removed, never followed.
     */
    public function deleteDirectoryWithin(string $allowedBase, string $path): void
    {
        $base = realpath($allowedBase);
        $real = realpath($path);

        if ($real === false) {
            return;
        }

        if ($base === false || $real === $base || ! str_starts_with($real, rtrim($base, '/').'/')) {
            throw new UnsafePathException(sprintf('Refusing to delete [%s]: it is not inside [%s].', $path, $allowedBase));
        }

        $this->deleteTree($real);
    }

    /**
     * Iterates regular files and symlinks below $root as relative paths.
     *
     * @return iterable<string, SplFileInfo>
     */
    public function files(string $root): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = ltrim(substr($file->getPathname(), strlen(rtrim($root, '/'))), '/');

            yield $relative => $file;
        }
    }

    public function writeAtomically(string $path, string $contents): void
    {
        $this->ensureDirectory(dirname($path));
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new DeploymentException(sprintf('Unable to write [%s].', $path));
        }
    }

    private function deleteTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (! @unlink($path)) {
                throw new DeploymentException(sprintf('Unable to delete [%s].', $path));
            }

            return;
        }

        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var SplFileInfo $item */
            $this->deleteTree($item->getPathname());
        }

        if (! @rmdir($path)) {
            throw new DeploymentException(sprintf('Unable to delete directory [%s].', $path));
        }
    }
}
