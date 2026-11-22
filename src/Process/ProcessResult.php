<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Process;

/**
 * Outcome of a local or remote command. All text is already redacted.
 */
final readonly class ProcessResult
{
    public function __construct(
        public string $command,
        public int $exitCode,
        public string $output,
        public string $errorOutput = '',
        public float $duration = 0.0,
        public bool $timedOut = false,
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0 && ! $this->timedOut;
    }

    public function combinedOutput(): string
    {
        return trim($this->output.PHP_EOL.$this->errorOutput);
    }
}
