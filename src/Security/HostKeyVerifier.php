<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Security;

use Atannex\DeskDeploy\Exceptions\HostKeyVerificationException;
use Atannex\DeskDeploy\Support\Filesystem;

/**
 * Verifies SSH server host keys against pinned fingerprints and/or an
 * OpenSSH known_hosts file (plain or hashed host entries).
 *
 * Unknown hosts are rejected unless strict checking is explicitly disabled;
 * a key that differs from a known one is always rejected.
 */
class HostKeyVerifier
{
    public function __construct(
        private readonly Filesystem $files,
    ) {}

    /**
     * @param  string  $serverKey  "type base64" as returned by phpseclib
     * @param  list<string>  $pinnedFingerprints  "SHA256:..." values
     * @return string the verified fingerprint
     */
    public function verify(string $host, int $port, string $serverKey, array $pinnedFingerprints, ?string $knownHostsFile, bool $strict): string
    {
        [$type, $blob] = $this->parseKey($serverKey);
        $fingerprint = $this->fingerprint($blob);

        if ($pinnedFingerprints !== []) {
            foreach ($pinnedFingerprints as $pinned) {
                if (hash_equals($this->normalizeFingerprint($pinned), $fingerprint)) {
                    return $fingerprint;
                }
            }

            throw new HostKeyVerificationException(sprintf(
                'HOST KEY MISMATCH for %s: the server presented %s key %s, which does not match the configured host_key. This may indicate a man-in-the-middle attack. If the server key legitimately changed, update host_key.',
                $this->hostLabel($host, $port), $type, $fingerprint,
            ));
        }

        $known = $knownHostsFile !== null ? $this->knownKeys($knownHostsFile, $host, $port) : [];

        foreach ($known as [$knownType, $knownBlob]) {
            if ($knownType === '@revoked' && hash_equals($knownBlob, $blob)) {
                throw new HostKeyVerificationException(sprintf('The host key of %s (%s) is marked as @revoked in %s.', $this->hostLabel($host, $port), $fingerprint, $knownHostsFile));
            }
        }

        $known = array_values(array_filter($known, static fn (array $entry): bool => $entry[0] !== '@revoked'));

        if ($known !== []) {
            foreach ($known as [$knownType, $knownBlob]) {
                if (hash_equals($knownBlob, $blob)) {
                    return $fingerprint;
                }
            }

            throw new HostKeyVerificationException(sprintf(
                'HOST KEY MISMATCH for %s: the server presented %s key %s, which differs from the key recorded in %s. This may indicate a man-in-the-middle attack. If the key legitimately changed, remove the old entry and run "php artisan deploy:trust".',
                $this->hostLabel($host, $port), $type, $fingerprint, $knownHostsFile,
            ));
        }

        if ($strict) {
            throw new HostKeyVerificationException(sprintf(
                'The host key of %s is not trusted yet (%s %s). Verify the fingerprint with your provider, then run "php artisan deploy:trust <environment>" or set connection.host_key.',
                $this->hostLabel($host, $port), $type, $fingerprint,
            ));
        }

        return $fingerprint;
    }

    /**
     * Whether $serverKey is "trusted", "unknown" or a "mismatch" for this host in the known_hosts file.
     */
    public function status(string $knownHostsFile, string $host, int $port, string $serverKey): string
    {
        $blob = $this->parseKey($serverKey)[1];
        $known = array_values(array_filter($this->knownKeys($knownHostsFile, $host, $port), static fn (array $e): bool => $e[0] !== '@revoked'));

        if ($known === []) {
            return 'unknown';
        }

        foreach ($known as [, $knownBlob]) {
            if (hash_equals($knownBlob, $blob)) {
                return 'trusted';
            }
        }

        return 'mismatch';
    }

    /**
     * Compares $serverKey with a pinned connection.host_key value (a
     * fingerprint, a comma separated list or an array of fingerprints).
     *
     * @param  mixed  $pinned  the raw configuration value
     * @return 'match'|'mismatch'|null null when nothing is pinned
     */
    public function pinnedStatus(string $serverKey, mixed $pinned): ?string
    {
        $fingerprints = self::pinnedFingerprints($pinned);

        if ($fingerprints === []) {
            return null;
        }

        $fingerprint = $this->fingerprintOf($serverKey);

        foreach ($fingerprints as $candidate) {
            if (hash_equals($this->normalizeFingerprint($candidate), $fingerprint)) {
                return 'match';
            }
        }

        return 'mismatch';
    }

    /**
     * @param  mixed  $pinned  connection.host_key as configured
     * @return list<string>
     */
    public static function pinnedFingerprints(mixed $pinned): array
    {
        $values = match (true) {
            is_array($pinned) => array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $pinned),
            is_string($pinned) => explode(',', $pinned),
            default => [],
        };

        return array_values(array_filter(array_map('trim', $values), static fn (string $value): bool => $value !== ''));
    }

    /**
     * The OpenSSH public host key file holding a key of $type on a typical
     * server, used to tell operators how to verify a fingerprint out of band.
     */
    public static function hostKeyFile(string $type): ?string
    {
        $name = match (true) {
            $type === 'ssh-ed25519', str_starts_with($type, 'ssh-ed25519-cert') => 'ed25519',
            $type === 'ssh-rsa', str_starts_with($type, 'rsa-sha2-'), str_starts_with($type, 'ssh-rsa-cert') => 'rsa',
            str_starts_with($type, 'ecdsa-sha2-') => 'ecdsa',
            $type === 'ssh-dss', str_starts_with($type, 'ssh-dss-cert') => 'dsa',
            default => null,
        };

        return $name === null ? null : '/etc/ssh/ssh_host_'.$name.'_key.pub';
    }

    /**
     * OpenSSH style fingerprint: "SHA256:" + unpadded base64 of sha256(key blob).
     */
    public function fingerprint(string $blob): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    public function fingerprintOf(string $serverKey): string
    {
        return $this->fingerprint($this->parseKey($serverKey)[1]);
    }

    /**
     * Appends the key to a known_hosts file (used by deploy:trust).
     */
    public function trust(string $knownHostsFile, string $host, int $port, string $serverKey): void
    {
        [$type, $blob] = $this->parseKey($serverKey);
        $line = sprintf('%s %s %s', $this->hostPattern($host, $port), $type, base64_encode($blob));

        $this->files->ensureDirectory(dirname($knownHostsFile), 0700);

        if (file_put_contents($knownHostsFile, $line.PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new HostKeyVerificationException(sprintf('Unable to write known hosts file [%s].', $knownHostsFile));
        }

        @chmod($knownHostsFile, 0600);
    }

    /**
     * @return array{0: string, 1: string} key type and raw blob
     */
    public function parseKey(string $serverKey): array
    {
        $parts = preg_split('/\s+/', trim($serverKey)) ?: [];
        $blob = isset($parts[1]) ? base64_decode($parts[1], true) : false;

        if (count($parts) < 2 || $blob === false || strlen($blob) < 4) {
            throw new HostKeyVerificationException('The server presented a malformed host key.');
        }

        // The blob embeds the canonical key type ("ssh-rsa" even when signed with rsa-sha2-256).
        $length = unpack('N', substr($blob, 0, 4));
        $type = is_array($length) ? substr($blob, 4, (int) $length[1]) : '';

        return [$type !== '' && preg_match('/^[a-z0-9@.-]+$/', $type) === 1 ? $type : $parts[0], $blob];
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function knownKeys(string $file, string $host, int $port): array
    {
        if (! is_file($file)) {
            return [];
        }

        $keys = [];
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $pattern = $this->hostPattern($host, $port);

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $fields = preg_split('/\s+/', $line) ?: [];

            // Marker lines (@revoked, @cert-authority) are not supported as trust anchors.
            if (str_starts_with($fields[0] ?? '', '@')) {
                if ($fields[0] === '@revoked' && isset($fields[1], $fields[2], $fields[3]) && $this->hostMatches($fields[1], $pattern)) {
                    $blob = base64_decode($fields[3], true);

                    if ($blob !== false) {
                        $keys[] = ['@revoked', $blob];
                    }
                }

                continue;
            }

            if (count($fields) < 3 || ! $this->hostMatches($fields[0], $pattern)) {
                continue;
            }

            $blob = base64_decode($fields[2], true);

            if ($blob !== false) {
                $keys[] = [$fields[1], $blob];
            }
        }

        return $keys;
    }

    private function hostMatches(string $hosts, string $pattern): bool
    {
        foreach (explode(',', $hosts) as $candidate) {
            if (str_starts_with($candidate, '|1|')) {
                [, , $salt, $hash] = array_pad(explode('|', $candidate), 4, '');
                $saltBytes = base64_decode($salt, true);
                $expected = base64_decode($hash, true);

                if ($saltBytes !== false && $expected !== false && hash_equals($expected, hash_hmac('sha1', $pattern, $saltBytes, true))) {
                    return true;
                }
            } elseif (strcasecmp($candidate, $pattern) === 0) {
                return true;
            }
        }

        return false;
    }

    private function hostPattern(string $host, int $port): string
    {
        return $port === 22 ? $host : sprintf('[%s]:%d', $host, $port);
    }

    private function hostLabel(string $host, int $port): string
    {
        return $host.':'.$port;
    }

    private function normalizeFingerprint(string $fingerprint): string
    {
        $fingerprint = trim($fingerprint);

        return str_starts_with($fingerprint, 'SHA256:') ? rtrim($fingerprint, '=') : 'SHA256:'.rtrim($fingerprint, '=');
    }
}
