<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Transfers\SyncPlan;
use DateTimeImmutable;

/**
 * Immutable summary of a finished deployment, rollback or dry run.
 */
final readonly class DeploymentResult
{
    /**
     * @param  list<StageResult>  $stages
     * @param  list<string>  $warnings
     * @param  list<SkippedOperation>  $skipped
     * @param  array<string, bool|null>  $capabilities
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $environment,
        public string $driver,
        public string $strategy,
        public ?string $buildMode,
        public DeploymentStatus $status,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $finishedAt,
        public ?string $releaseId = null,
        public ?string $previousReleaseId = null,
        public ?string $commit = null,
        public array $stages = [],
        public array $warnings = [],
        public array $skipped = [],
        public ?string $error = null,
        public ?string $rolledBackTo = null,
        public array $capabilities = [],
        public ?SyncPlan $plan = null,
    ) {}

    public static function fromContext(DeploymentContext $context, DeploymentStatus $status, string $type = 'deploy', ?string $error = null, ?string $rolledBackTo = null): self
    {
        return new self(
            id: $context->id,
            type: $type,
            environment: $context->environment->name,
            driver: $context->driverName(),
            strategy: $context->strategy->name(),
            buildMode: $context->build?->mode->value ?? $context->environment->buildMode(),
            status: $status,
            startedAt: $context->startedAt,
            finishedAt: new DateTimeImmutable,
            releaseId: $context->release?->id,
            previousReleaseId: $context->previousReleaseId,
            commit: $context->commit,
            stages: $context->stages,
            warnings: $context->warnings,
            skipped: $context->skipped,
            error: $error,
            rolledBackTo: $rolledBackTo,
            capabilities: $context->capabilities->toArray(),
            plan: $context->plan,
        );
    }

    public function successful(): bool
    {
        return $this->status->successful();
    }

    public function duration(): float
    {
        return (float) $this->finishedAt->format('U.u') - (float) $this->startedAt->format('U.u');
    }
}
