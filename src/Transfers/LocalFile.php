<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

final readonly class LocalFile
{
    public function __construct(
        public string $path,
        public string $absolutePath,
        public int $size,
        public string $hash,
        public int $mode,
    ) {}
}
