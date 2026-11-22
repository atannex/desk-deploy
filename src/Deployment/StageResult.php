<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

final readonly class StageResult
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public DeploymentStage $stage,
        public StageStatus $status,
        public float $duration,
        public ?string $message = null,
        public array $warnings = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'stage' => $this->stage->value,
            'status' => $this->status->value,
            'duration' => round($this->duration, 3),
            'message' => $this->message,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $stage = DeploymentStage::tryFrom((string) ($data['stage'] ?? ''));
        $status = StageStatus::tryFrom((string) ($data['status'] ?? ''));

        if ($stage === null || $status === null) {
            return null;
        }

        return new self(
            $stage,
            $status,
            (float) ($data['duration'] ?? 0),
            isset($data['message']) ? (string) $data['message'] : null,
            array_values(array_map('strval', (array) ($data['warnings'] ?? []))),
        );
    }
}
