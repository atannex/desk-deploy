<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

/**
 * The deployable files found below a local directory after exclusions.
 */
final class LocalFileIndex
{
    /**
     * @param  array<string, LocalFile>  $files  keyed by relative path
     * @param  list<string>  $excluded  relative paths (directories are reported once)
     * @param  list<string>  $symlinks  relative paths of symbolic links that were skipped
     */
    public function __construct(
        public readonly string $root,
        public readonly array $files,
        public readonly array $excluded = [],
        public readonly array $symlinks = [],
    ) {}

    public function totalBytes(): int
    {
        return array_sum(array_map(static fn (LocalFile $file): int => $file->size, $this->files));
    }

    public function count(): int
    {
        return count($this->files);
    }

    /**
     * @return array<string, array{hash: string, size: int}>
     */
    public function manifest(): array
    {
        $manifest = [];

        foreach ($this->files as $file) {
            $manifest[$file->path] = ['hash' => $file->hash, 'size' => $file->size];
        }

        ksort($manifest);

        return $manifest;
    }
}
