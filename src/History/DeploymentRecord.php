<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\History;

use Atannex\DeskDeploy\Deployment\DeploymentResult;
use Atannex\DeskDeploy\Deployment\StageResult;
use DateTimeImmutable;

/**
 * A persisted deployment, rollback or cleanup. Contains no credentials.
 */
final readonly class DeploymentRecord
{
    /**
     * @param  list<array<string, mixed>>  $stages
     * @param  list<string>  $warnings
     * @param  list<array<string, string|null>>  $skipped
     * @param  list<array{time: string, level: string, message: string}>  $log
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $environment,
        public string $driver,
        public string $strategy,
        public ?string $buildMode,
        public string $status,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $finishedAt,
        public float $duration,
        public ?string $releaseId,
        public ?string $previousReleaseId,
        public ?string $commit,
        public array $stages,
        public array $warnings,
        public array $skipped,
        public ?string $error,
        public ?string $rolledBackTo,
        public string $user,
        public array $log = [],
    ) {}

    /**
     * @param  list<array{time: string, level: string, message: string}>  $log
     */
    public static function fromResult(DeploymentResult $result, array $log = []): self
    {
        return new self(
            $result->id,
            $result->type,
            $result->environment,
            $result->driver,
            $result->strategy,
            $result->buildMode,
            $result->status->value,
            $result->startedAt,
            $result->finishedAt,
            round($result->duration(), 3),
            $result->releaseId,
            $result->previousReleaseId,
            $result->commit,
            array_map(static fn (StageResult $s): array => $s->toArray(), $result->stages),
            $result->warnings,
            array_map(static fn ($s): array => $s->toArray(), $result->skipped),
            $result->error,
            $result->rolledBackTo,
            self::currentUser(),
            $log,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'environment' => $this->environment,
            'driver' => $this->driver,
            'strategy' => $this->strategy,
            'build_mode' => $this->buildMode,
            'status' => $this->status,
            'started_at' => $this->startedAt->format(DATE_ATOM),
            'finished_at' => $this->finishedAt->format(DATE_ATOM),
            'duration' => $this->duration,
            'release' => $this->releaseId,
            'previous_release' => $this->previousReleaseId,
            'commit' => $this->commit,
            'stages' => $this->stages,
            'warnings' => $this->warnings,
            'skipped' => $this->skipped,
            'error' => $this->error,
            'rolled_back_to' => $this->rolledBackTo,
            'user' => $this->user,
            'log' => $this->log,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        try {
            return new self(
                (string) $data['id'],
                (string) ($data['type'] ?? 'deploy'),
                (string) $data['environment'],
                (string) ($data['driver'] ?? ''),
                (string) ($data['strategy'] ?? ''),
                isset($data['build_mode']) ? (string) $data['build_mode'] : null,
                (string) $data['status'],
                new DateTimeImmutable((string) $data['started_at']),
                new DateTimeImmutable((string) $data['finished_at']),
                (float) ($data['duration'] ?? 0),
                isset($data['release']) ? (string) $data['release'] : null,
                isset($data['previous_release']) ? (string) $data['previous_release'] : null,
                isset($data['commit']) ? (string) $data['commit'] : null,
                array_values(array_filter((array) ($data['stages'] ?? []), 'is_array')),
                array_values(array_map('strval', (array) ($data['warnings'] ?? []))),
                array_values(array_filter((array) ($data['skipped'] ?? []), 'is_array')),
                isset($data['error']) ? (string) $data['error'] : null,
                isset($data['rolled_back_to']) ? (string) $data['rolled_back_to'] : null,
                (string) ($data['user'] ?? 'unknown'),
                array_values(array_filter((array) ($data['log'] ?? []), 'is_array')),
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private static function currentUser(): string
    {
        $actor = getenv('GITHUB_ACTOR');

        return $actor !== false && $actor !== '' ? 'github:'.$actor : get_current_user().'@'.(gethostname() ?: 'unknown');
    }
}
