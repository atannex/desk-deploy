<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Security;

use Atannex\DeskDeploy\Exceptions\UnsafePathException;

/**
 * Normalises POSIX-style target paths and guarantees they stay inside the
 * directory they are meant to live in.
 *
 * Remote paths are never resolved against the remote filesystem here; the
 * validator works purely on the path string so that it behaves identically
 * for SSH, SFTP, FTP and local targets.
 */
final class PathValidator
{
    /**
     * Collapses duplicate slashes and "." segments. Any ".." segment, NUL byte
     * or backslash is rejected rather than resolved.
     */
    public function normalize(string $path): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new UnsafePathException('Paths must be non-empty and must not contain NUL bytes.');
        }

        if (str_contains($path, '\\')) {
            throw new UnsafePathException(sprintf('Path [%s] contains a backslash, which is not allowed.', $path));
        }

        $absolute = str_starts_with($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new UnsafePathException(sprintf('Path [%s] contains a parent directory reference.', $path));
            }

            $segments[] = $segment;
        }

        $normalized = implode('/', $segments);

        if ($absolute) {
            return '/'.$normalized;
        }

        if ($normalized === '') {
            return '.';
        }

        return $normalized;
    }

    /**
     * Validates a path that must be relative to some base (archive entries,
     * synchronised files, release sub-paths).
     */
    public function relative(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            throw new UnsafePathException(sprintf('Path [%s] must be relative.', $path));
        }

        $normalized = $this->normalize($path);

        if ($normalized === '.') {
            throw new UnsafePathException('A relative path must not be empty.');
        }

        return $normalized;
    }

    public function join(string $base, string ...$parts): string
    {
        $base = $this->normalize($base);
        $path = $base;

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $path = ($path === '/' ? '' : rtrim($path, '/')).'/'.$this->relative($part);
        }

        if ($base === '.') {
            $path = ltrim(substr($path, 1), '/');
        }

        return $this->within($base, $path);
    }

    /**
     * Ensures $path equals $base or lives below it and returns the normalised path.
     */
    public function within(string $base, string $path): string
    {
        $base = $this->normalize($base);
        $path = $this->normalize($path);

        if ($base === '.' || $base === '/') {
            return $path;
        }

        if ($path !== $base && ! str_starts_with($path, $base.'/')) {
            throw new UnsafePathException(sprintf('Path [%s] is outside of the allowed directory [%s].', $path, $base));
        }

        return $path;
    }

    /**
     * Guards destructive operations: the target must be strictly below the
     * base directory and must not be a filesystem root.
     */
    public function assertDeletable(string $base, string $path): string
    {
        $path = $this->within($base, $path);

        if ($path === $this->normalize($base) || in_array($path, ['/', '.', '~'], true)) {
            throw new UnsafePathException(sprintf('Refusing to delete [%s]: it is not strictly inside [%s].', $path, $base));
        }

        return $path;
    }

    public function parent(string $path): string
    {
        $path = $this->normalize($path);
        $parent = dirname($path);

        return $parent === '' ? '.' : $parent;
    }
}
