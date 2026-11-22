<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Releases;

use Atannex\DeskDeploy\Contracts\TransferDriver;

/**
 * Release metadata stored on the target in .desk-deploy/releases.json.
 *
 * Keeping it on the server (rather than only on the deploying machine) lets
 * rollbacks and status checks work from any machine or CI runner.
 */
class ReleaseRepository
{
    private const FILE = 'releases.json';

    /**
     * @return array{active: string|null, releases: array<string, Release>}
     */
    public function load(TransferDriver $target, ReleaseLayout $layout): array
    {
        $path = $layout->metadata(self::FILE);

        if (! $target->exists($path)) {
            return ['active' => null, 'releases' => []];
        }

        $data = json_decode($target->read($path), true);
        $releases = [];

        foreach (is_array($data['releases'] ?? null) ? $data['releases'] : [] as $entry) {
            $release = is_array($entry) ? Release::fromArray($entry) : null;

            if ($release !== null) {
                $releases[$release->id] = $release;
            }
        }

        ksort($releases);
        $active = is_string($data['active'] ?? null) && isset($releases[$data['active']]) ? $data['active'] : null;

        return ['active' => $active, 'releases' => $releases];
    }

    /**
     * @return list<Release> newest first
     */
    public function all(TransferDriver $target, ReleaseLayout $layout): array
    {
        return array_reverse(array_values($this->load($target, $layout)['releases']));
    }

    public function find(TransferDriver $target, ReleaseLayout $layout, string $id): ?Release
    {
        return $this->load($target, $layout)['releases'][$id] ?? null;
    }

    public function active(TransferDriver $target, ReleaseLayout $layout): ?Release
    {
        $metadata = $this->load($target, $layout);

        return $metadata['active'] === null ? null : $metadata['releases'][$metadata['active']];
    }

    public function save(TransferDriver $target, ReleaseLayout $layout, Release $release, bool $activate = false): void
    {
        $metadata = $this->load($target, $layout);
        $metadata['releases'][$release->id] = $release;

        if ($activate) {
            $metadata['active'] = $release->id;
        }

        $this->write($target, $layout, $metadata);
    }

    public function activate(TransferDriver $target, ReleaseLayout $layout, string $id): void
    {
        $metadata = $this->load($target, $layout);

        if (isset($metadata['releases'][$id])) {
            $metadata['active'] = $id;
            $this->write($target, $layout, $metadata);
        }
    }

    /**
     * @param  list<string>  $ids
     */
    public function forget(TransferDriver $target, ReleaseLayout $layout, array $ids): void
    {
        $metadata = $this->load($target, $layout);

        foreach ($ids as $id) {
            if ($id !== $metadata['active']) {
                unset($metadata['releases'][$id]);
            }
        }

        $this->write($target, $layout, $metadata);
    }

    /**
     * The most recent successful release before $id (the rollback target).
     */
    public function previousSuccessful(TransferDriver $target, ReleaseLayout $layout, ?string $id): ?Release
    {
        foreach ($this->all($target, $layout) as $release) {
            if ($release->status === ReleaseStatus::SUCCEEDED && ($id === null || strcmp($release->id, $id) < 0)) {
                return $release;
            }
        }

        return null;
    }

    /**
     * @param  array{active: string|null, releases: array<string, Release>}  $metadata
     */
    private function write(TransferDriver $target, ReleaseLayout $layout, array $metadata): void
    {
        ksort($metadata['releases']);
        $target->makeDirectory($layout->metadata());

        $temporary = $layout->metadata(self::FILE.'.'.bin2hex(random_bytes(3)));
        $target->put($temporary, (string) json_encode([
            'active' => $metadata['active'],
            'updated_at' => date(DATE_ATOM),
            'releases' => array_values(array_map(static fn (Release $r): array => $r->toArray(), $metadata['releases'])),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $target->rename($temporary, $layout->metadata(self::FILE));
    }
}
