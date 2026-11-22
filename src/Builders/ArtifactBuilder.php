<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

use Atannex\DeskDeploy\Exceptions\ArtifactIntegrityException;
use Atannex\DeskDeploy\Exceptions\BuildException;
use Atannex\DeskDeploy\Security\ArtifactIntegrityVerifier;
use Atannex\DeskDeploy\Support\Filesystem;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;
use Atannex\DeskDeploy\Transfers\FileSynchronizer;
use Atannex\DeskDeploy\Transfers\LocalFileIndex;
use ZipArchive;

/**
 * Packages a build directory into a zip artifact with a SHA-256 sidecar file,
 * and safely extracts artifacts.
 */
class ArtifactBuilder
{
    public function __construct(
        private readonly FileSynchronizer $synchronizer,
        private readonly ArtifactIntegrityVerifier $verifier,
        private readonly Filesystem $files,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata  stored as the archive comment
     */
    public function package(string $directory, ExclusionMatcher $matcher, string $output, array $metadata = []): Artifact
    {
        return $this->packageIndex($this->synchronizer->scan($directory, $matcher), $output, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function packageIndex(LocalFileIndex $index, string $output, array $metadata = []): Artifact
    {
        if ($index->count() === 0) {
            throw new BuildException('Nothing to package: every file was excluded.');
        }

        $this->files->ensureDirectory(dirname($output));
        @unlink($output);

        $zip = new ZipArchive;

        if ($zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new BuildException(sprintf('Unable to create artifact [%s].', $output));
        }

        foreach ($index->files as $file) {
            $relative = $file->path;

            if (! $zip->addFile($file->absolutePath, $relative)) {
                $zip->close();
                @unlink($output);

                throw new BuildException(sprintf('Unable to add [%s] to the artifact.', $relative));
            }

            $zip->setExternalAttributesName($relative, ZipArchive::OPSYS_UNIX, (0100000 | $file->mode) << 16);
        }

        $zip->setArchiveComment((string) json_encode(['generator' => 'atannex/desk-deploy', 'created_at' => date(DATE_ATOM)] + $metadata, JSON_UNESCAPED_SLASHES));

        if (! $zip->close()) {
            @unlink($output);

            throw new BuildException(sprintf('Unable to write artifact [%s].', $output));
        }

        // The archive contains the complete application (including vendor/
        // and any committed configuration): keep it private to this user.
        @chmod($output, 0600);

        // The same checks as for artifacts deployed with build mode
        // "artifact": no links, no unsafe paths, no environment files.
        try {
            $this->verifier->inspect($output);
        } catch (\Throwable $exception) {
            @unlink($output);

            throw $exception;
        }

        $checksum = $this->verifier->checksum($output);
        file_put_contents($output.'.sha256', $checksum.'  '.basename($output).PHP_EOL);

        return new Artifact($output, $checksum, $index->count(), $index->totalBytes());
    }

    /**
     * Validates and extracts an artifact into an empty directory.
     */
    public function extract(string $artifact, string $destination, bool $rejectEnvironmentFiles = true): void
    {
        $this->verifier->inspect($artifact, $rejectEnvironmentFiles);
        $this->files->ensureDirectory($destination);

        $zip = new ZipArchive;

        if ($zip->open($artifact, ZipArchive::RDONLY) !== true) {
            throw new ArtifactIntegrityException(sprintf('Unable to open artifact [%s].', $artifact));
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $target = rtrim($destination, '/').'/'.ltrim($name, '/');

                if (str_ends_with($name, '/')) {
                    $this->files->ensureDirectory($target);

                    continue;
                }

                $this->files->ensureDirectory(dirname($target));
                $stream = $zip->getStream($name);

                if ($stream === false || file_put_contents($target, $stream) === false) {
                    throw new ArtifactIntegrityException(sprintf('Unable to extract [%s].', $name));
                }

                fclose($stream);

                $opsys = 0;
                $attributes = 0;

                if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX && ($attributes >> 16) !== 0) {
                    @chmod($target, ($attributes >> 16) & 0777);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(string $artifact): array
    {
        $zip = new ZipArchive;

        if ($zip->open($artifact, ZipArchive::RDONLY) !== true) {
            return [];
        }

        $comment = $zip->getArchiveComment();
        $zip->close();

        $data = json_decode((string) $comment, true);

        return is_array($data) ? $data : [];
    }
}
