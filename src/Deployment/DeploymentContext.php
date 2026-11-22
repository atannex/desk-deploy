<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Builders\BuildResult;
use Atannex\DeskDeploy\Capabilities\CapabilityReport;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Contracts\DeploymentObserver;
use Atannex\DeskDeploy\Contracts\DeploymentStrategy;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Releases\ReleaseLayout;
use Atannex\DeskDeploy\Transfers\SyncPlan;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Mutable state shared by the stages of one deployment (or rollback).
 */
final class DeploymentContext
{
    public readonly string $id;

    public readonly DateTimeImmutable $startedAt;

    public readonly ReleaseLayout $layout;

    public ?ConnectionInterface $connection = null;

    public CapabilityReport $capabilities;

    public ?Release $release = null;

    public ?string $previousReleaseId = null;

    public ?BuildResult $build = null;

    public ?string $commit = null;

    public ?SyncPlan $plan = null;

    public bool $activated = false;

    public bool $maintenanceEnabled = false;

    public bool $lockAcquired = false;

    /** @var list<StageResult> */
    public array $stages = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var list<SkippedOperation> */
    public array $skipped = [];

    /** @var list<string> Local paths removed when the deployment ends. */
    public array $temporaryPaths = [];

    /** @var array<string, mixed> */
    public array $metadata = [];

    private bool $cancelled = false;

    public function __construct(
        public EnvironmentConfiguration $environment,
        public readonly DeploymentOptions $options,
        public readonly DeploymentStrategy $strategy,
        public readonly DeploymentLogger $logger,
        public readonly ?DeploymentObserver $observer = null,
    ) {
        $this->id = (string) Str::ulid();
        $this->startedAt = new DateTimeImmutable;
        $this->layout = new ReleaseLayout($environment->path());
        $this->capabilities = new CapabilityReport;
    }

    public function connection(): ConnectionInterface
    {
        return $this->connection ?? throw new DeploymentException('The deployment target is not connected.');
    }

    public function release(): Release
    {
        return $this->release ?? throw new DeploymentException('No release has been prepared for this deployment.');
    }

    public function build(): BuildResult
    {
        return $this->build ?? throw new DeploymentException('The application has not been built.');
    }

    /**
     * Directory in which the application code lives on the target for this
     * deployment: the new release for atomic deployments, the deployment
     * path otherwise.
     */
    public function applicationPath(): string
    {
        if ($this->strategy->name() === 'atomic') {
            return $this->layout->release($this->release()->id);
        }

        return $this->environment->path();
    }

    public function can(DeploymentCapability $capability): bool
    {
        return $this->capabilities->has($capability);
    }

    public function warn(string $message): void
    {
        // Warnings reach results, events, webhooks and the console, not only the log.
        $this->warnings[] = $this->logger->redact($message);
        $this->logger->warning($message);
    }

    /**
     * Records a configured operation that could not run on this target.
     */
    public function skip(string $operation, string $reason, ?string $manualAction = null): void
    {
        $this->skipped[] = new SkippedOperation(
            $operation,
            $this->logger->redact($reason),
            $manualAction === null ? null : $this->logger->redact($manualAction),
        );
        $this->logger->warning(sprintf('%s was not executed: %s', $operation, $reason));
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function driverName(): string
    {
        return $this->environment->driver();
    }

    /**
     * Variables exported to hook commands.
     *
     * @return array<string, string>
     */
    public function hookEnvironment(): array
    {
        return array_filter([
            'DESK_DEPLOY_ID' => $this->id,
            'DESK_DEPLOY_ENVIRONMENT' => $this->environment->name,
            'DESK_DEPLOY_STRATEGY' => $this->strategy->name(),
            'DESK_DEPLOY_PATH' => $this->environment->path(),
            'DESK_DEPLOY_RELEASE' => $this->release->id ?? '',
            'DESK_DEPLOY_PREVIOUS_RELEASE' => $this->previousReleaseId ?? '',
            'DESK_DEPLOY_COMMIT' => $this->commit ?? '',
        ], static fn (string $value): bool => $value !== '');
    }
}
