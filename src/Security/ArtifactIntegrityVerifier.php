<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Security;

use Atannex\DeskDeploy\Exceptions\ArtifactIntegrityException;
use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;
use ZipArchive;

/**
 * Verifies artifact checksums and validates archive contents before they are
 * extracted anywhere: no absolute paths, no parent directory references, no
 * symbolic links, no environment files, and a bounded uncompressed size.
 */
final class ArtifactIntegrityVerifier
{
    /** Unix file type bits stored in the upper half of a zip entry's external attributes. */
    private const S_IFMT = 0170000;

    private const S_IFLNK = 0120000;

    public function __construct(
        private readonly PathValidator $paths = new PathValidator,
        private readonly int $maxUncompressedBytes = 4 * 1024 * 1024 * 1024,
    ) {}

    public function checksum(string $path): string
    {
        $hash = is_file($path) ? hash_file('sha256', $path) : false;

        if ($hash === false) {
            throw new ArtifactIntegrityException(sprintf('Unable to read artifact [%s].', $path));
        }

        return $hash;
    }

    public function verifyChecksum(string $path, string $expected): void
    {
        $expected = strtolower(trim(explode(' ', trim($expected))[0]));

        if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            throw new ArtifactIntegrityException('The expected artifact checksum is not a valid SHA-256 hash.');
        }

        if (! hash_equals($expected, $this->checksum($path))) {
            throw new ArtifactIntegrityException(sprintf('Checksum mismatch for artifact [%s]. The file is corrupted or has been tampered with.', basename($path)));
        }
    }

    /**
     * Reads the expected checksum from the "<artifact>.sha256" sidecar file.
     */
    public function sidecarChecksum(string $artifact): ?string
    {
        $sidecar = $artifact.'.sha256';

        if (! is_file($sidecar)) {
            return null;
        }

        $contents = trim((string) file_get_contents($sidecar));

        return $contents === '' ? null : explode(' ', $contents)[0];
    }

    /**
     * Validates every entry of a zip archive.
     *
     * @param  bool  $rejectEnvironmentFiles  false for raw source archives (git archive), which are filtered later
     * @return array{files: int, bytes: int}
     */
    public function inspect(string $path, bool $rejectEnvironmentFiles = true): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ArtifactIntegrityException(sprintf('[%s] is not a readable zip archive.', basename($path)));
        }

        try {
            $files = 0;
            $bytes = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat === false ? '' : (string) $stat['name'];

                try {
                    $relative = $this->paths->relative(rtrim($name, '/'));
                } catch (UnsafePathException $exception) {
                    throw new ArtifactIntegrityException(sprintf('Artifact entry [%s] is unsafe: %s', $name, $exception->getMessage()));
                }

                $opsys = 0;
                $attributes = 0;

                if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX
                    && ((($attributes >> 16) & self::S_IFMT) === self::S_IFLNK)) {
                    throw new ArtifactIntegrityException(sprintf('Artifact entry [%s] is a symbolic link; links are not allowed in artifacts.', $name));
                }

                if ($rejectEnvironmentFiles && preg_match(ExclusionMatcher::ENVIRONMENT_FILE, $relative) === 1) {
                    throw new ArtifactIntegrityException(sprintf('Artifact contains [%s]. Environment files must never be packaged; use shared.env_file instead.', $relative));
                }

                if (! str_ends_with($name, '/')) {
                    $files++;
                    $bytes += (int) ($stat['size'] ?? 0);
                }
            }

            if ($bytes > $this->maxUncompressedBytes) {
                throw new ArtifactIntegrityException('Artifact expands to more than the allowed uncompressed size.');
            }

            return ['files' => $files, 'bytes' => $bytes];
        } finally {
            $zip->close();
        }
    }
}
