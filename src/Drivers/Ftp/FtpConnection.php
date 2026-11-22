<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Ftp;

use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Exceptions\CapabilityUnavailableException;
use Atannex\DeskDeploy\Exceptions\ConnectionException;
use Atannex\DeskDeploy\Exceptions\TransferException;
use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\RemoteEntry;
use CurlHandle;

/**
 * FTP and FTPS connection built on libcurl.
 *
 * libcurl is used instead of PHP's ftp extension because it verifies TLS
 * certificates (ftp_ssl_connect() does not). FTPS uses explicit TLS
 * (AUTH TLS) by default; implicit TLS on port 990 is available with
 * connection.implicit_tls. The same handle is reused so the control
 * connection stays open between operations.
 *
 * FTP offers no command execution and no symbolic links: deployments over
 * FTP use the in-place strategy and report the operations they cannot run.
 */
class FtpConnection implements ConnectionInterface
{
    private ?CurlHandle $handle = null;

    /** @var array<string, list<RemoteEntry>> */
    private array $listingCache = [];

    private ?bool $supportsMlsd = null;

    /** Directory the server placed us in after login; relative paths resolve against it. */
    private string $entryPath = '/';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly bool $tls,
        private readonly SecretRedactor $redactor,
    ) {}

    public function connect(): void
    {
        if ($this->handle !== null) {
            return;
        }

        $handle = curl_init();

        if ($handle === false) {
            throw new ConnectionException('Unable to initialise libcurl.');
        }

        $this->handle = $handle;

        try {
            $this->request('/', [CURLOPT_NOBODY => true]);
            $entry = curl_getinfo($handle, CURLINFO_FTP_ENTRY_PATH);
            $this->entryPath = is_string($entry) && str_starts_with($entry, '/') ? $entry : '/';
        } catch (TransferException $exception) {
            $this->disconnect();

            throw new ConnectionException($exception->getMessage(), 0, $exception);
        }
    }

    public function disconnect(): void
    {
        // Releasing the handle closes the control connection.
        $this->handle = null;
        $this->listingCache = [];
    }

    public function isConnected(): bool
    {
        return $this->handle !== null;
    }

    public function describe(): string
    {
        return sprintf('%s://%s@%s:%d', $this->tls ? 'ftps' : 'ftp', (string) ($this->config['username'] ?? ''), $this->host(), $this->port());
    }

    public function canExecute(): bool
    {
        return false;
    }

    public function execute(RemoteCommand $command, ?int $timeout = null): ProcessResult
    {
        throw new CapabilityUnavailableException('FTP connections cannot execute remote commands.');
    }

    public function exists(string $path): bool
    {
        return $this->entry($path) !== null || $this->isDirectory($path);
    }

    public function isDirectory(string $path): bool
    {
        if ($this->isRoot($path)) {
            return true;
        }

        $entry = $this->entry($path);

        return $entry !== null && $entry->isDirectory();
    }

    public function isLink(string $path): bool
    {
        return $this->entry($path)?->isLink() ?? false;
    }

    public function makeDirectory(string $path): void
    {
        if ($this->isDirectory($path)) {
            return;
        }

        // libcurl creates every missing directory while changing into the path.
        $this->request($this->directoryUrlPath($path), [
            CURLOPT_NOBODY => true,
            CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        ]);

        $this->listingCache = [];
    }

    public function put(string $path, string $contents): void
    {
        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new TransferException('Unable to allocate a temporary stream.');
        }

        fwrite($stream, $contents);
        rewind($stream);

        try {
            $this->send($path, $stream, strlen($contents), null);
        } finally {
            fclose($stream);
        }
    }

    public function upload(string $localPath, string $remotePath, ?callable $progress = null): void
    {
        $stream = @fopen($localPath, 'rb');

        if ($stream === false) {
            throw new TransferException(sprintf('Unable to read local file [%s].', $localPath));
        }

        try {
            $this->send($remotePath, $stream, (int) filesize($localPath), $progress);
        } finally {
            fclose($stream);
        }
    }

    public function read(string $path): string
    {
        return $this->request($this->fileUrlPath($path), [CURLOPT_RETURNTRANSFER => true]);
    }

    public function delete(string $path): void
    {
        $entry = $this->entry($path);

        if ($entry === null || $entry->isDirectory()) {
            return;
        }

        $this->command(['DELE '.$this->absolute($path)]);
    }

    public function deleteDirectory(string $path): void
    {
        if ($this->isLink($path)) {
            $this->delete($path);

            return;
        }

        if (! $this->isDirectory($path)) {
            return;
        }

        foreach ($this->listDirectory($path) as $entry) {
            $entry->isDirectory() ? $this->deleteDirectory($entry->path) : $this->command(['DELE '.$this->absolute($entry->path)]);
        }

        $this->command(['RMD '.$this->absolute($path)]);
    }

    public function listDirectory(string $path): array
    {
        $key = rtrim($path, '/') ?: '/';

        if (isset($this->listingCache[$key])) {
            return $this->listingCache[$key];
        }

        if (! $this->isRoot($path)) {
            $parent = $this->entry($path);

            if ($parent === null || ! $parent->isDirectory()) {
                return $this->listingCache[$key] = [];
            }
        }

        $url = $this->directoryUrlPath($path);
        $entries = null;

        if ($this->supportsMlsd !== false) {
            try {
                $entries = FtpListingParser::mlsd($this->request($url, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'MLSD']), $path);
                $this->supportsMlsd = true;
            } catch (TransferException) {
                $this->supportsMlsd = false;
            }
        }

        $entries ??= FtpListingParser::unix($this->request($url, [CURLOPT_RETURNTRANSFER => true]), $path);

        return $this->listingCache[$key] = $entries;
    }

    public function rename(string $from, string $to): void
    {
        $this->command(['RNFR '.$this->absolute($from), 'RNTO '.$this->absolute($to)]);
    }

    public function supportsPermissions(): bool
    {
        // SITE CHMOD is a non-standard extension; only used when explicitly enabled.
        return (bool) ($this->config['permissions'] ?? false);
    }

    public function chmod(string $path, int $mode): void
    {
        $this->command([sprintf('SITE CHMOD %o %s', $mode, $this->absolute($path))]);
    }

    public function supportsSymlinks(): bool
    {
        return false;
    }

    public function symlink(string $target, string $link): void
    {
        throw new CapabilityUnavailableException('FTP does not support symbolic links.');
    }

    public function readLink(string $path): ?string
    {
        return null;
    }

    public function replaceSymlink(string $target, string $link): bool
    {
        throw new CapabilityUnavailableException('FTP does not support symbolic links; atomic releases are not possible.');
    }

    public function freeSpace(string $path): ?int
    {
        return null;
    }

    /**
     * @param  resource  $stream
     */
    private function send(string $path, $stream, int $size, ?callable $progress): void
    {
        $options = [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $stream,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        ];

        if ($progress !== null) {
            $options[CURLOPT_NOPROGRESS] = false;
            $options[CURLOPT_XFERINFOFUNCTION] = static function ($handle, int $downTotal, int $down, int $upTotal, int $up) use ($progress): int {
                $progress($up);

                return 0;
            };
        }

        $this->request($this->fileUrlPath($path), $options);
        unset($this->listingCache[rtrim(dirname($path), '/') ?: '/']);
    }

    /**
     * @param  list<string>  $commands
     */
    private function command(array $commands): void
    {
        foreach ($commands as $command) {
            if (preg_match('/[\r\n]/', $command) === 1) {
                throw new UnsafePathException('FTP paths must not contain line breaks.');
            }
        }

        // libcurl reuses the control connection and its working directory, and
        // QUOTE commands run before any CWD, so commands always use absolute paths.

        $this->request('/', [CURLOPT_NOBODY => true, CURLOPT_QUOTE => $commands]);
        $this->listingCache = [];
    }

    private function entry(string $path): ?RemoteEntry
    {
        if ($this->isRoot($path)) {
            return null;
        }

        $parent = dirname($path);
        $name = basename($path);

        foreach ($this->listDirectory($parent === '.' ? '' : $parent) as $entry) {
            if ($entry->name === $name) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $options
     */
    private function request(string $urlPath, array $options): string
    {
        $handle = $this->handle ?? throw new ConnectionException('Not connected. Call connect() first.');
        curl_reset($handle);

        $timeout = max(1, (int) ($this->config['timeout'] ?? 30));
        $base = [
            CURLOPT_URL => sprintf('%s://%s:%d%s', $this->implicitTls() ? 'ftps' : 'ftp', $this->host(), $this->port(), $urlPath),
            CURLOPT_USERPWD => (string) ($this->config['username'] ?? '').':'.(string) ($this->config['password'] ?? ''),
            CURLOPT_PROTOCOLS => CURLPROTO_FTP | CURLPROTO_FTPS,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            // Abort stalled transfers instead of bounding total time, so large uploads can finish.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $timeout,
            CURLOPT_FTP_USE_EPSV => true,
            CURLOPT_NOSIGNAL => true,
        ];

        if (! ($this->config['passive'] ?? true)) {
            $base[CURLOPT_FTPPORT] = '-';
        }

        if ($this->tls) {
            $verify = (bool) ($this->config['verify_peer'] ?? true);
            $base[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
            $base[CURLOPT_FTPSSLAUTH] = CURLFTPAUTH_TLS;
            $base[CURLOPT_SSL_VERIFYPEER] = $verify;
            $base[CURLOPT_SSL_VERIFYHOST] = $verify ? 2 : 0;

            if (is_string($this->config['ca_file'] ?? null) && $this->config['ca_file'] !== '') {
                $base[CURLOPT_CAINFO] = $this->config['ca_file'];
            }
        }

        curl_setopt_array($handle, $options + $base);
        $result = curl_exec($handle);

        if ($result === false) {
            throw new TransferException($this->describeError($handle, $urlPath));
        }

        return is_string($result) ? $result : '';
    }

    private function describeError(CurlHandle $handle, string $urlPath): string
    {
        $code = curl_errno($handle);
        $reason = match ($code) {
            // Numeric codes: the matching CURLE_* constants are missing from some PHP builds.
            67 => 'authentication failed; check the username and password',
            60 => 'the server TLS certificate could not be verified (set connection.ca_file for private CAs; disabling verify_peer is not recommended)',
            64 => 'the server does not support FTPS (AUTH TLS)',
            CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST, CURLE_OPERATION_TIMEDOUT => 'the server could not be reached',
            default => curl_error($handle),
        };

        $path = rawurldecode(str_replace('/%2F', '/', $urlPath));

        return $this->redactor->redact(sprintf('FTP operation on [%s] failed on %s: %s', $path, $this->describe(), $reason));
    }

    /**
     * Absolute paths are sent as "/%2F..." so libcurl does not treat them as relative to the login directory.
     */
    private function fileUrlPath(string $path): string
    {
        $segments = array_map('rawurlencode', array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== '')));

        return (str_starts_with($path, '/') ? '/%2F' : '/').implode('/', $segments);
    }

    private function directoryUrlPath(string $path): string
    {
        $url = $this->fileUrlPath($path);

        return $url === '/' ? $url : $url.'/';
    }

    private function absolute(string $path): string
    {
        return str_starts_with($path, '/') ? $path : rtrim($this->entryPath, '/').'/'.ltrim($path, '/');
    }

    private function isRoot(string $path): bool
    {
        return in_array(rtrim($path, '/'), ['', '.'], true);
    }

    private function implicitTls(): bool
    {
        return $this->tls && (bool) ($this->config['implicit_tls'] ?? false);
    }

    private function host(): string
    {
        $host = $this->config['host'] ?? null;

        return is_string($host) && $host !== '' ? $host : throw new ConnectionException('connection.host is not configured.');
    }

    private function port(): int
    {
        return (int) ($this->config['port'] ?? ($this->implicitTls() ? 990 : 21));
    }
}
