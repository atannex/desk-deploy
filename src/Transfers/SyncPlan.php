<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

/**
 * What a synchronisation will do (or did). Produced before any change is
 * made so it can be shown during dry runs.
 */
final class SyncPlan
{
    /**
     * @param  list<LocalFile>  $uploads  files that do not exist on the target yet
     * @param  list<LocalFile>  $replacements  files whose content changed
     * @param  list<string>  $deletions  remote relative paths that will be deleted
     * @param  list<string>  $excluded  local paths excluded by patterns
     * @param  list<string>  $protected  local paths not uploaded because the remote path is protected
     * @param  list<string>  $symlinks  local symbolic links that are never transferred
     */
    public function __construct(
        public readonly array $uploads,
        public readonly array $replacements,
        public readonly array $deletions,
        public readonly int $unchanged,
        public readonly array $excluded,
        public readonly array $protected = [],
        public readonly array $symlinks = [],
        public readonly bool $usesArchive = false,
    ) {}

    public function transferBytes(): int
    {
        return array_sum(array_map(static fn (LocalFile $file): int => $file->size, [...$this->uploads, ...$this->replacements]));
    }

    public function totalFiles(): int
    {
        return count($this->uploads) + count($this->replacements) + $this->unchanged;
    }

    /**
     * @return list<LocalFile>
     */
    public function filesToTransfer(): array
    {
        return [...$this->uploads, ...$this->replacements];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'upload' => count($this->uploads),
            'replace' => count($this->replacements),
            'delete' => count($this->deletions),
            'unchanged' => $this->unchanged,
            'excluded' => count($this->excluded),
            'protected' => count($this->protected),
            'symlinks_skipped' => count($this->symlinks),
            'total_files' => $this->totalFiles(),
            'transfer_bytes' => $this->transferBytes(),
            'archive' => $this->usesArchive,
        ];
    }
}
