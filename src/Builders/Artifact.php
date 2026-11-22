<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

final readonly class Artifact
{
    public function __construct(
        public string $path,
        public string $checksum,
        public int $fileCount,
        public int $uncompressedBytes,
    ) {}
}
