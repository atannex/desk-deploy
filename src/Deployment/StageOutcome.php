<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

/**
 * What a stage reports back to the pipeline when it did not throw.
 */
final readonly class StageOutcome
{
    /**
     * @param  list<string>  $warnings
     */
    private function __construct(
        public StageStatus $status,
        public ?string $message = null,
        public array $warnings = [],
    ) {}

    public static function passed(?string $message = null): self
    {
        return new self(StageStatus::PASSED, $message);
    }

    /**
     * A stage that did not need to run (disabled, not applicable...).
     */
    public static function skipped(string $reason): self
    {
        return new self(StageStatus::SKIPPED, $reason);
    }

    /**
     * @param  list<string>  $warnings
     */
    public static function warning(string $message, array $warnings = []): self
    {
        return new self(StageStatus::WARNING, $message, $warnings);
    }
}
