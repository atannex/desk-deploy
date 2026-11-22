<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Ssh;

use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Exceptions\CapabilityUnavailableException;
use Atannex\DeskDeploy\Exceptions\ConnectionException;
use Atannex\DeskDeploy\Exceptions\TransferException;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\HostKeyVerifier;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\RemoteEntry;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoKeyLoadedException;
use phpseclib3\Net\SFTP;
use Throwable;

/**
 * SSH + SFTP connection implemented with phpseclib, so no ssh/scp/rsync
 * binaries are required on the deploying machine.
 *
 * The host key is verified after key exchange and before any credential is
 * sent to the server.
 */
class PhpseclibConnection implements ConnectionInterface
{
    private ?SFTP $client = null;

    private ?bool $executionAvailable = null;

    private ?string $fingerprint = null;

    /**
     * @param  array<string, mixed>  $config  the environment "connection" section
     */
    public function __construct(
        private readonly array $config,
        private readonly SftpClientFactory $factory,
        private readonly HostKeyVerifier $hostKeys,
        private readonly SecretRedactor $redactor,
        private readonly ?string $knownHostsFile,
        private readonly bool $allowExecution = true,
        private readonly string $scheme = 'ssh',
    ) {}

    public function connect(): void
    {
        if ($this->isConnected()) {
            return;
        }

        $host = $this->host();
        $port = $this->port();
        $client = $this->factory->make($host, $port, $this->timeout());

        try {
            $serverKey = $client->getServerPublicHostKey();
        } catch (Throwable $exception) {
            throw new ConnectionException(sprintf('Unable to connect to %s:%d: %s', $host, $port, $this->redactor->redact($exception->getMessage())), 0, $exception);
        }

        if (! is_string($serverKey) || $serverKey === '') {
            throw new ConnectionException(sprintf('Unable to connect to %s:%d or the server host key signature is invalid.', $host, $port));
        }

        $this->fingerprint = $this->hostKeys->verify(
            $host,
            $port,
            $serverKey,
            $this->pinnedFingerprints(),
            $this->knownHostsFile,
            (bool) ($this->config['strict_host_key_checking'] ?? true),
        );

        $this->authenticate($client);
        $client->disableStatCache();
        $this->client = $client;
    }

    /**
     * Connects only far enough to read the host key (used by deploy:trust).
     */
    public function fetchHostKey(): string
    {
        $client = $this->factory->make($this->host(), $this->port(), $this->timeout());

        try {
            $key = $client->getServerPublicHostKey();
        } catch (Throwable $exception) {
            throw new ConnectionException(sprintf('Unable to connect to %s:%d: %s', $this->host(), $this->port(), $this->redactor->redact($exception->getMessage())), 0, $exception);
        } finally {
            $client->disconnect();
        }

        if (! is_string($key) || $key === '') {
            throw new ConnectionException('The server did not present a valid host key.');
        }

        return $key;
    }

    public function disconnect(): void
    {
        $this->client?->disconnect();
        $this->client = null;
        $this->executionAvailable = null;
    }

    public function isConnected(): bool
    {
        return $this->client !== null && $this->client->isConnected();
    }

    public function describe(): string
    {
        return sprintf('%s://%s@%s:%d', $this->scheme, (string) ($this->config['username'] ?? ''), $this->host(), $this->port());
    }

    public function hostKeyFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    public function canExecute(): bool
    {
        if (! $this->allowExecution) {
            return false;
        }

        if ($this->executionAvailable === null) {
            try {
                $result = $this->execute(RemoteCommand::make(['echo', 'desk-deploy-ok']), 15);
                $this->executionAvailable = $result->successful() && str_contains($result->output, 'desk-deploy-ok');
            } catch (Throwable) {
                $this->executionAvailable = false;
            }
        }

        return $this->executionAvailable;
    }

    public function execute(RemoteCommand $command, ?int $timeout = null): ProcessResult
    {
        if (! $this->allowExecution || $this->executionAvailable === false) {
            throw new CapabilityUnavailableException('Remote command execution is not available on this connection.');
        }

        $client = $this->client();
        $display = $this->redactor->redact($command->display());
        $client->setTimeout($timeout ?? 600);
        $client->enableQuietMode();
        $started = microtime(true);

        try {
            $output = $client->exec($command->toShellString());
        } catch (Throwable $exception) {
            throw new ConnectionException(sprintf('Remote command failed to start (%s): %s', $display, $this->redactor->redact($exception->getMessage())), 0, $exception);
        } finally {
            $client->setTimeout($this->timeout());
        }

        $timedOut = $client->isTimeout();
        $exit = $client->getExitStatus();

        return new ProcessResult(
            $display,
            $timedOut ? 124 : (is_int($exit) ? $exit : 1),
            $this->redactor->redact(is_string($output) ? $output : ''),
            $this->redactor->redact($client->getStdError()),
            microtime(true) - $started,
            $timedOut,
        );
    }

    public function exists(string $path): bool
    {
        return $this->client()->file_exists($path) || $this->client()->is_link($path);
    }

    public function isDirectory(string $path): bool
    {
        return $this->client()->is_dir($path);
    }

    public function isLink(string $path): bool
    {
        return $this->client()->is_link($path);
    }

    public function makeDirectory(string $path): void
    {
        $client = $this->client();

        if ($client->is_dir($path)) {
            return;
        }

        // Another process may have created it concurrently; only then is a failed mkdir acceptable.
        if (! $client->mkdir($path, -1, true) && ! $this->isDirectory($path)) {
            $this->fail('create directory', $path);
        }
    }

    public function put(string $path, string $contents): void
    {
        if (! $this->client()->put($path, $contents)) {
            $this->fail('write', $path);
        }
    }

    public function upload(string $localPath, string $remotePath, ?callable $progress = null): void
    {
        $client = $this->client();

        if ($client->is_link($remotePath)) {
            $client->delete($remotePath, false);
        }

        $callback = $progress === null ? null : static function (int $sent) use ($progress): void {
            $progress($sent);
        };

        if (! $client->put($remotePath, $localPath, SFTP::SOURCE_LOCAL_FILE, -1, -1, $callback)) {
            $this->fail('upload', $remotePath);
        }
    }

    public function read(string $path): string
    {
        $contents = $this->client()->get($path);

        if (! is_string($contents)) {
            $this->fail('read', $path);
        }

        return $contents;
    }

    public function delete(string $path): void
    {
        $client = $this->client();

        if (($client->file_exists($path) || $client->is_link($path)) && ! $client->delete($path, false)) {
            $this->fail('delete', $path);
        }
    }

    public function deleteDirectory(string $path): void
    {
        $client = $this->client();

        if ($client->is_link($path)) {
            $this->delete($path);

            return;
        }

        if ($client->is_dir($path) && ! $client->delete($path, true)) {
            $this->fail('delete directory', $path);
        }
    }

    public function listDirectory(string $path): array
    {
        $raw = $this->client()->rawlist($path);

        if (! is_array($raw)) {
            return [];
        }

        $entries = [];

        foreach ($raw as $name => $attributes) {
            $name = (string) $name;

            if ($name === '.' || $name === '..' || ! is_array($attributes)) {
                continue;
            }

            // SFTP file types: 2 = directory, 3 = symbolic link.
            $type = match ((int) ($attributes['type'] ?? 1)) {
                2 => 'dir',
                3 => 'link',
                default => 'file',
            };

            $entries[] = new RemoteEntry(
                $name,
                rtrim($path, '/').'/'.$name,
                $type,
                isset($attributes['size']) ? (int) $attributes['size'] : null,
                isset($attributes['mtime']) ? (int) $attributes['mtime'] : null,
            );
        }

        usort($entries, static fn (RemoteEntry $a, RemoteEntry $b): int => strcmp($a->name, $b->name));

        return $entries;
    }

    public function rename(string $from, string $to): void
    {
        $client = $this->client();

        try {
            if ($client->posix_rename($from, $to)) {
                return;
            }
        } catch (\RuntimeException) {
            // posix-rename@openssh.com is not supported: fall back below.
        }

        if ($client->file_exists($to) && ! $client->is_dir($to)) {
            $client->delete($to, false);
        }

        if (! $client->rename($from, $to)) {
            $this->fail('rename '.$from.' to', $to);
        }
    }

    public function supportsPermissions(): bool
    {
        return true;
    }

    public function chmod(string $path, int $mode): void
    {
        if ($this->client()->chmod($mode, $path) === false) {
            $this->fail('change permissions of', $path);
        }
    }

    public function supportsSymlinks(): bool
    {
        return true;
    }

    public function symlink(string $target, string $link): void
    {
        if (! $this->client()->symlink($target, $link)) {
            $this->fail('create symbolic link', $link);
        }
    }

    public function readLink(string $path): ?string
    {
        $client = $this->client();

        if (! $client->is_link($path)) {
            return null;
        }

        $target = $client->readlink($path);

        return is_string($target) ? $target : null;
    }

    public function replaceSymlink(string $target, string $link): bool
    {
        $client = $this->client();

        if ($client->is_dir($link) && ! $client->is_link($link)) {
            throw new TransferException(sprintf('[%s] is a real directory, not a symbolic link; refusing to replace it.', $link));
        }

        $temporary = $link.'.desk-deploy-'.bin2hex(random_bytes(3));
        $this->symlink($target, $temporary);

        try {
            if ($client->posix_rename($temporary, $link)) {
                return true;
            }
        } catch (\RuntimeException) {
            // Extension unsupported: try the shell, then a non-atomic swap.
        }

        if ($this->canExecute()) {
            $result = $this->execute(RemoteCommand::make(['mv', '-fT', $temporary, $link]), 30);

            if ($result->successful()) {
                return true;
            }
        }

        // Non-atomic fallback: there is a brief moment without the link.
        $client->delete($link, false);

        if (! $client->rename($temporary, $link)) {
            $client->delete($temporary, false);
            $this->fail('activate symbolic link', $link);
        }

        return false;
    }

    public function freeSpace(string $path): ?int
    {
        try {
            $stats = $this->client()->statvfs($path);
        } catch (Throwable) {
            $stats = false;
        }

        if (is_array($stats)) {
            return (int) $stats['bavail'] * (int) $stats['frsize'];
        }

        if ($this->canExecute()) {
            $result = $this->execute(RemoteCommand::make(['df', '-Pk', $path]), 30);

            if ($result->successful() && preg_match('/\n\S+\s+\d+\s+\d+\s+(\d+)/', $result->output, $matches) === 1) {
                return (int) $matches[1] * 1024;
            }
        }

        return null;
    }

    private function authenticate(SFTP $client): void
    {
        $username = (string) ($this->config['username'] ?? '');
        $privateKey = $this->config['private_key'] ?? null;
        $password = $this->config['password'] ?? null;

        try {
            if (is_string($privateKey) && $privateKey !== '') {
                $authenticated = $client->login($username, $this->loadKey($privateKey));
            } elseif (is_string($password) && $password !== '') {
                $authenticated = $client->login($username, $password);
            } else {
                throw new ConnectionException('No SSH credentials configured: set connection.private_key or connection.password.');
            }
        } catch (ConnectionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new ConnectionException(sprintf('Authentication with %s failed: %s', $this->describe(), $this->redactor->redact($exception->getMessage())), 0, $exception);
        }

        if (! $authenticated) {
            throw new ConnectionException(sprintf('Authentication with %s failed. Check the username and %s.', $this->describe(), is_string($privateKey) && $privateKey !== '' ? 'that the public key is in ~/.ssh/authorized_keys' : 'password'));
        }
    }

    private function loadKey(string $key): PrivateKey
    {
        $contents = $key;

        if (! str_contains($key, '-----BEGIN') && ! str_starts_with($key, 'PuTTY-User-Key-File')) {
            $path = str_starts_with($key, '~/') ? (getenv('HOME') ?: '').substr($key, 1) : $key;
            $contents = is_file($path) ? (string) file_get_contents($path) : throw new ConnectionException(sprintf('Private key file [%s] does not exist.', $key));
        }

        $this->redactor->register($contents);
        $passphrase = $this->config['passphrase'] ?? null;

        try {
            $loaded = PublicKeyLoader::load($contents, is_string($passphrase) && $passphrase !== '' ? $passphrase : false);
        } catch (NoKeyLoadedException) {
            throw new ConnectionException('The private key could not be loaded. Check the key format and passphrase.');
        }

        if (! $loaded instanceof PrivateKey) {
            throw new ConnectionException('The configured key is not a private key.');
        }

        return $loaded;
    }

    /**
     * @return list<string>
     */
    private function pinnedFingerprints(): array
    {
        $pinned = $this->config['host_key'] ?? null;

        if (is_array($pinned)) {
            return array_values(array_filter(array_map('strval', $pinned)));
        }

        return is_string($pinned) && $pinned !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $pinned))))
            : [];
    }

    private function client(): SFTP
    {
        if ($this->client === null) {
            throw new ConnectionException('Not connected. Call connect() first.');
        }

        return $this->client;
    }

    private function host(): string
    {
        $host = $this->config['host'] ?? null;

        return is_string($host) && $host !== '' ? $host : throw new ConnectionException('connection.host is not configured.');
    }

    private function port(): int
    {
        return (int) ($this->config['port'] ?? 22);
    }

    private function timeout(): int
    {
        return max(1, (int) ($this->config['timeout'] ?? 30));
    }

    private function fail(string $operation, string $path): never
    {
        $error = $this->client?->getLastSFTPError();

        throw new TransferException(sprintf('Unable to %s [%s]%s', $operation, $path, is_string($error) && $error !== '' ? ': '.$this->redactor->redact($error) : '.'));
    }
}
