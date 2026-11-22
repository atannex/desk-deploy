<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Local;

use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Exceptions\CapabilityUnavailableException;
use Atannex\DeskDeploy\Exceptions\TransferException;
use Atannex\DeskDeploy\Process\ChildEnvironment;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\RemoteEntry;
use FilesystemIterator;
use SplFileInfo;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * A "target" on the local filesystem. Used to rehearse deployments, for
 * integration tests, and for servers where the deploy command itself runs on
 * the production machine.
 */
class LocalConnection implements ConnectionInterface
{
    private bool $connected = false;

    public function __construct(
        private readonly string $root,
        private readonly SecretRedactor $redactor,
        private readonly bool $allowExecution = true,
    ) {}

    public function connect(): void
    {
        $this->connected = true;
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function describe(): string
    {
        return 'local://'.$this->root;
    }

    public function canExecute(): bool
    {
        return $this->allowExecution;
    }

    public function execute(RemoteCommand $command, ?int $timeout = null): ProcessResult
    {
        if (! $this->allowExecution) {
            throw new CapabilityUnavailableException('Command execution is disabled for this local target.');
        }

        $process = $command->isShell()
            ? Process::fromShellCommandline((string) $command->shell, $command->workingDirectory, ChildEnvironment::for($command->environment))
            : new Process($command->arguments, $command->workingDirectory, ChildEnvironment::for($command->environment));
        $process->setTimeout($timeout);

        $started = microtime(true);
        $timedOut = false;

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        }

        return new ProcessResult(
            $this->redactor->redact($command->display()),
            $timedOut ? 124 : ($process->getExitCode() ?? 1),
            $this->redactor->redact($process->getOutput()),
            $this->redactor->redact($process->getErrorOutput()),
            microtime(true) - $started,
            $timedOut,
        );
    }

    public function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    public function isDirectory(string $path): bool
    {
        return is_dir($path);
    }

    public function isLink(string $path): bool
    {
        return is_link($path);
    }

    public function makeDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new TransferException(sprintf('Unable to create directory [%s].', $path));
        }
    }

    public function put(string $path, string $contents): void
    {
        if (@file_put_contents($path, $contents) === false) {
            throw new TransferException(sprintf('Unable to write [%s].', $path));
        }
    }

    public function upload(string $localPath, string $remotePath, ?callable $progress = null): void
    {
        if (is_link($remotePath)) {
            // Never write through a link that could point outside the target.
            @unlink($remotePath);
        }

        if (! @copy($localPath, $remotePath)) {
            throw new TransferException(sprintf('Unable to copy [%s] to [%s].', $localPath, $remotePath));
        }

        if ($progress !== null) {
            $progress((int) filesize($localPath));
        }
    }

    public function read(string $path): string
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new TransferException(sprintf('Unable to read [%s].', $path));
        }

        return $contents;
    }

    public function delete(string $path): void
    {
        if ((is_file($path) || is_link($path)) && ! @unlink($path)) {
            throw new TransferException(sprintf('Unable to delete [%s].', $path));
        }
    }

    public function deleteDirectory(string $path): void
    {
        if (is_link($path)) {
            $this->delete($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir() && ! $item->isLink()) {
                $this->deleteDirectory($item->getPathname());
            } else {
                $this->delete($item->getPathname());
            }
        }

        if (! @rmdir($path)) {
            throw new TransferException(sprintf('Unable to delete directory [%s].', $path));
        }
    }

    public function listDirectory(string $path): array
    {
        if (! is_dir($path)) {
            return [];
        }

        $entries = [];

        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var SplFileInfo $item */
            $type = $item->isLink() ? 'link' : ($item->isDir() ? 'dir' : 'file');
            $entries[] = new RemoteEntry(
                $item->getFilename(),
                $item->getPathname(),
                $type,
                $type === 'file' ? (int) $item->getSize() : null,
                $type === 'link' ? null : (int) $item->getMTime(),
            );
        }

        usort($entries, static fn (RemoteEntry $a, RemoteEntry $b): int => strcmp($a->name, $b->name));

        return $entries;
    }

    public function rename(string $from, string $to): void
    {
        if (! @rename($from, $to)) {
            throw new TransferException(sprintf('Unable to rename [%s] to [%s].', $from, $to));
        }
    }

    public function supportsPermissions(): bool
    {
        return true;
    }

    public function chmod(string $path, int $mode): void
    {
        if (! @chmod($path, $mode)) {
            throw new TransferException(sprintf('Unable to change permissions of [%s].', $path));
        }
    }

    public function supportsSymlinks(): bool
    {
        return function_exists('symlink');
    }

    public function symlink(string $target, string $link): void
    {
        if (! @symlink($target, $link)) {
            throw new TransferException(sprintf('Unable to create symbolic link [%s] -> [%s].', $link, $target));
        }
    }

    public function readLink(string $path): ?string
    {
        if (! is_link($path)) {
            return null;
        }

        $target = @readlink($path);

        return $target === false ? null : $target;
    }

    public function replaceSymlink(string $target, string $link): bool
    {
        if (is_dir($link) && ! is_link($link)) {
            throw new TransferException(sprintf('[%s] is a real directory, not a symbolic link; refusing to replace it.', $link));
        }

        $temporary = $link.'.desk-deploy-'.bin2hex(random_bytes(3));
        $this->symlink($target, $temporary);

        // rename(2) replaces the old link atomically.
        if (! @rename($temporary, $link)) {
            @unlink($temporary);

            throw new TransferException(sprintf('Unable to activate symbolic link [%s].', $link));
        }

        return true;
    }

    public function freeSpace(string $path): ?int
    {
        while (! file_exists($path) && $path !== dirname($path)) {
            $path = dirname($path);
        }

        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }
}
