<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Exceptions\ArtifactIntegrityException;
use Atannex\DeskDeploy\Exceptions\TransferException;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Support\Duration;
use Throwable;

/**
 * Uploads a single (already validated) zip artifact, verifies its checksum
 * on the server and extracts it into an empty release directory.
 */
class ArtifactUploader
{
    public function upload(DeploymentContext $context, string $artifact, string $checksum, string $destination): void
    {
        $connection = $context->connection();
        $layout = $context->layout;
        $remote = $layout->metadata('uploads/'.$context->release()->id.'.zip');
        $size = (int) filesize($artifact);

        $connection->makeDirectory($layout->metadata('uploads'));
        $context->logger->info(sprintf('Uploading artifact (%s)', Duration::bytes($size)));

        try {
            if ($connection->supportsPermissions()) {
                // The archive holds the whole application; keep it private to
                // the deploy user while it sits on (possibly shared) hosting.
                $connection->put($remote, '');
                $connection->chmod($remote, 0600);
            }

            $connection->upload($artifact, $remote, static function (int $sent) use ($context, $size): void {
                $context->logger->progress('Uploading artifact', min($sent, $size), max(1, $size));
            });

            $this->verifyRemoteChecksum($context, $remote, $checksum);

            $connection->makeDirectory($destination);
            $result = $connection->execute(RemoteCommand::make(['unzip', '-q', '-o', $remote, '-d', $destination]), $context->environment->commandTimeout());

            if (! $result->successful()) {
                throw new TransferException('Extracting the artifact on the server failed: '.trim($result->errorOutput ?: $result->output));
            }
        } finally {
            try {
                $connection->delete($remote);
            } catch (Throwable $exception) {
                $context->warn('Could not remove the uploaded artifact '.$remote.': '.$exception->getMessage());
            }
        }
    }

    private function verifyRemoteChecksum(DeploymentContext $context, string $remote, string $expected): void
    {
        $result = $this->tryCommand($context, RemoteCommand::make(['sha256sum', $remote]));

        if ($result === null || ! $result->successful()) {
            $result = $this->tryCommand($context, RemoteCommand::make([$context->environment->phpBinary(), '-r', 'echo hash_file("sha256", $argv[1]);', $remote]));
        }

        if ($result === null || ! $result->successful()) {
            $context->warn('The uploaded artifact checksum could not be verified on the server (neither sha256sum nor PHP CLI is usable); the transfer protocol integrity checks still apply.');

            return;
        }

        $actual = strtolower(trim(explode(' ', trim($result->output))[0]));

        if (! hash_equals(strtolower($expected), $actual)) {
            throw new ArtifactIntegrityException('The uploaded artifact checksum does not match the local artifact. The upload was corrupted; nothing was extracted.');
        }

        $context->logger->debug('Remote artifact checksum verified: '.$actual);
    }

    private function tryCommand(DeploymentContext $context, RemoteCommand $command): ?ProcessResult
    {
        try {
            return $context->connection()->execute($command, 120);
        } catch (Throwable) {
            return null;
        }
    }
}
