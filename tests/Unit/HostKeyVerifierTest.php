<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Exceptions\HostKeyVerificationException;
use Atannex\DeskDeploy\Security\HostKeyVerifier;
use Atannex\DeskDeploy\Support\Filesystem;
use PHPUnit\Framework\TestCase;

final class HostKeyVerifierTest extends TestCase
{
    private string $key;

    private string $otherKey;

    private string $file;

    protected function setUp(): void
    {
        $this->key = 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).str_repeat('A', 32));
        $this->otherKey = 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).str_repeat('B', 32));
        $this->file = sys_get_temp_dir().'/desk-deploy-known-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function verifier(): HostKeyVerifier
    {
        return new HostKeyVerifier(new Filesystem);
    }

    public function test_fingerprint_matches_openssh_format(): void
    {
        $blob = base64_decode(explode(' ', $this->key)[1]);

        $this->assertSame('SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '='), $this->verifier()->fingerprintOf($this->key));
    }

    public function test_pinned_fingerprints(): void
    {
        $verifier = $this->verifier();
        $fingerprint = $verifier->fingerprintOf($this->key);

        $this->assertSame($fingerprint, $verifier->verify('h', 22, $this->key, ['SHA256:nope', $fingerprint], null, true));

        $this->expectException(HostKeyVerificationException::class);
        $this->expectExceptionMessage('HOST KEY MISMATCH');
        $verifier->verify('h', 22, $this->otherKey, [$fingerprint], null, true);
    }

    public function test_unknown_hosts_are_rejected_in_strict_mode_only(): void
    {
        $verifier = $this->verifier();
        $this->assertNotEmpty($verifier->verify('h', 22, $this->key, [], $this->file, false));

        $this->expectException(HostKeyVerificationException::class);
        $this->expectExceptionMessage('not trusted yet');
        $verifier->verify('h', 22, $this->key, [], $this->file, true);
    }

    public function test_trusted_keys_and_mismatches_in_known_hosts(): void
    {
        $verifier = $this->verifier();
        $verifier->trust($this->file, 'example.com', 2222, $this->key);

        $this->assertStringStartsWith('[example.com]:2222 ssh-ed25519 ', (string) file_get_contents($this->file));
        $this->assertSame('trusted', $verifier->status($this->file, 'example.com', 2222, $this->key));
        $this->assertSame('mismatch', $verifier->status($this->file, 'example.com', 2222, $this->otherKey));
        $this->assertSame('unknown', $verifier->status($this->file, 'example.com', 22, $this->key));
        $this->assertSame(0600, fileperms($this->file) & 0777);

        $this->expectException(HostKeyVerificationException::class);
        $this->expectExceptionMessage('differs from the key recorded');
        $verifier->verify('example.com', 2222, $this->otherKey, [], $this->file, false);
    }

    public function test_hashed_known_hosts_entries(): void
    {
        $salt = random_bytes(20);
        $hash = hash_hmac('sha1', 'secure.example.com', $salt, true);
        file_put_contents($this->file, sprintf("|1|%s|%s %s\n", base64_encode($salt), base64_encode($hash), $this->key));

        $this->assertSame('trusted', $this->verifier()->status($this->file, 'secure.example.com', 22, $this->key));
    }

    public function test_revoked_keys_are_rejected(): void
    {
        file_put_contents($this->file, "@revoked h {$this->key}\nh {$this->key}\n");

        $this->expectException(HostKeyVerificationException::class);
        $this->expectExceptionMessage('@revoked');
        $this->verifier()->verify('h', 22, $this->key, [], $this->file, true);
    }

    public function test_pinned_status_reports_match_and_mismatch(): void
    {
        $verifier = $this->verifier();
        $fingerprint = $verifier->fingerprintOf($this->key);

        $this->assertNull($verifier->pinnedStatus($this->key, null));
        $this->assertNull($verifier->pinnedStatus($this->key, ''));
        $this->assertSame('match', $verifier->pinnedStatus($this->key, 'SHA256:nope, '.substr($fingerprint, 7)));
        $this->assertSame('match', $verifier->pinnedStatus($this->key, [$fingerprint.'=']));
        $this->assertSame('mismatch', $verifier->pinnedStatus($this->otherKey, $fingerprint));
    }

    public function test_host_key_file_suggestion_follows_the_key_type(): void
    {
        $this->assertSame('/etc/ssh/ssh_host_ed25519_key.pub', HostKeyVerifier::hostKeyFile('ssh-ed25519'));
        $this->assertSame('/etc/ssh/ssh_host_rsa_key.pub', HostKeyVerifier::hostKeyFile('ssh-rsa'));
        $this->assertSame('/etc/ssh/ssh_host_ecdsa_key.pub', HostKeyVerifier::hostKeyFile('ecdsa-sha2-nistp256'));
        $this->assertSame('/etc/ssh/ssh_host_dsa_key.pub', HostKeyVerifier::hostKeyFile('ssh-dss'));
        $this->assertNull(HostKeyVerifier::hostKeyFile('unknown-type'));
    }
}
