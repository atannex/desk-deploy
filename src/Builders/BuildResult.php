<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

/**
 * The deployable output of a build: a directory of files and, optionally, a
 * verified zip artifact of the same content.
 */
final readonly class BuildResult
{
    public function __construct(
        public BuildMode $mode,
        public string $directory,
        public ?string $artifactPath = null,
        public ?string $checksum = null,
        public ?string $commit = null,
        public int $fileCount = 0,
        public int $totalBytes = 0,
    ) {}
}
