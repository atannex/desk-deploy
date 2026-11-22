<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Releases;

use DateTimeImmutable;
use DateTimeInterface;

final readonly class Release
{
    /** Release identifiers are UTC timestamps, optionally suffixed to stay unique. */
    public const ID_PATTERN = '/^\d{14}(-[a-z0-9]{1,8})?$/';

    public function __construct(
        public string $id,
        public ReleaseStatus $status,
        public DateTimeImmutable $createdAt,
        public ?string $deploymentId = null,
        public ?string $commit = null,
        public ?DateTimeImmutable $activatedAt = null,
    ) {}

    public static function generateId(?DateTimeInterface $now = null): string
    {
        $now ??= new DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->format('YmdHis');
    }

    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    public function withStatus(ReleaseStatus $status): self
    {
        return new self($this->id, $status, $this->createdAt, $this->deploymentId, $this->commit, $this->activatedAt);
    }

    public function activated(DateTimeImmutable $at): self
    {
        return new self($this->id, $this->status, $this->createdAt, $this->deploymentId, $this->commit, $at);
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'activated_at' => $this->activatedAt?->format(DATE_ATOM),
            'deployment_id' => $this->deploymentId,
            'commit' => $this->commit,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $id = (string) ($data['id'] ?? '');
        $status = ReleaseStatus::tryFrom((string) ($data['status'] ?? ''));

        if (! self::isValidId($id) || $status === null) {
            return null;
        }

        try {
            $created = new DateTimeImmutable((string) ($data['created_at'] ?? 'now'));
            $activated = isset($data['activated_at']) && is_string($data['activated_at']) ? new DateTimeImmutable($data['activated_at']) : null;
        } catch (\Exception) {
            return null;
        }

        return new self(
            $id,
            $status,
            $created,
            isset($data['deployment_id']) ? (string) $data['deployment_id'] : null,
            isset($data['commit']) ? (string) $data['commit'] : null,
            $activated,
        );
    }
}
