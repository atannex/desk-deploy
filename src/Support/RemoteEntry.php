<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Support;

final readonly class RemoteEntry
{
    public function __construct(
        public string $name,
        public string $path,
        public string $type,
        public ?int $size = null,
        public ?int $modifiedAt = null,
    ) {}

    public function isDirectory(): bool
    {
        return $this->type === 'dir';
    }

    public function isFile(): bool
    {
        return $this->type === 'file';
    }

    public function isLink(): bool
    {
        return $this->type === 'link';
    }
}
