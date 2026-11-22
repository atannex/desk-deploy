<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

final readonly class TransferResult
{
    public function __construct(
        public int $uploaded,
        public int $deleted,
        public int $bytes,
        public float $duration,
        public int $retries = 0,
    ) {}
}
