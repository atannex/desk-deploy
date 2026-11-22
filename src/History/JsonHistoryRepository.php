<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\History;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Contracts\DeploymentRepository;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\Filesystem;

/**
 * Stores deployment history as one JSON file per environment, newest last,
 * trimmed to history.limit entries. Writes are locked and atomic.
 */
class JsonHistoryRepository implements DeploymentRepository
{
    public function __construct(
        private readonly ConfigurationRepository $configuration,
        private readonly Filesystem $files,
        private readonly SecretRedactor $redactor,
    ) {}

    public function record(DeploymentRecord $record): void
    {
        $path = $this->path($record->environment);
        $this->files->ensureDirectory(dirname($path), 0700);

        $lock = fopen($path.'.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new DeploymentException(sprintf('Unable to lock deployment history [%s].', $path));
        }

        try {
            $entries = array_values(array_filter($this->read($path), static fn (array $entry): bool => ($entry['id'] ?? null) !== $record->id));
            $entries[] = $this->redactor->redactArray($record->toArray());
            $entries = array_slice($entries, -$this->configuration->historyLimit());

            $this->files->writeAtomically($path, (string) json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function forEnvironment(string $environment, int $limit = 20): array
    {
        $records = [];

        foreach (array_reverse($this->read($this->path($environment))) as $entry) {
            $record = DeploymentRecord::fromArray($entry);

            if ($record !== null) {
                $records[] = $record;
            }

            if (count($records) >= $limit) {
                break;
            }
        }

        return $records;
    }

    public function latest(string $environment): ?DeploymentRecord
    {
        return $this->forEnvironment($environment, 1)[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private function path(string $environment): string
    {
        return rtrim($this->configuration->historyPath(), '/').'/'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $environment).'.json';
    }
}
