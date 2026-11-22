<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

/**
 * A configured operation that could not be performed on the target, with the
 * manual action the operator must take instead.
 */
final readonly class SkippedOperation
{
    public function __construct(
        public string $operation,
        public string $reason,
        public ?string $manualAction = null,
    ) {}

    /**
     * @return array{operation: string, reason: string, manual_action: string|null}
     */
    public function toArray(): array
    {
        return ['operation' => $this->operation, 'reason' => $this->reason, 'manual_action' => $this->manualAction];
    }
}
