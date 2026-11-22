<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Integration;

use Atannex\DeskDeploy\Capabilities\CapabilityDetector;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Drivers\Ssh\PhpseclibConnection;
use Atannex\DeskDeploy\Exceptions\ConnectionException;
use Atannex\DeskDeploy\Exceptions\HostKeyVerificationException;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\HostKeyVerifier;
use Atannex\DeskDeploy\Support\Filesystem;
use Atannex\DeskDeploy\Tests\Fixtures\FixtureApplication;
use Atannex\DeskDeploy\Tests\Fixtures\TestServer;
use Atannex\DeskDeploy\Tests\TestCase;

/**
 * Real SSH/SFTP round trips against a local asyncssh server.
 * Opt-in: export DESK_DEPLOY_TEST_PYTHON=/path/to/python (with asyncssh).
 */
final class SshSftpDriverTest extends TestCase
{
    private ?TestServer $server = null;

    private string $keys = '';

    protected function setUp(): void
    {
        parent::setUp();

        $python = TestServer::python('asyncssh');

        if ($python === null || trim((string) shell_exec('command -v ssh-keygen')) === '') {
            $this->markTestSkipped('Set DESK_DEPLOY_TEST_PYTHON to a Python with asyncssh to run SSH integration tests.');
        }

        $this->keys = $this->temporaryDirectory('keys');
        shell_exec(sprintf('ssh-keygen -q -t ed25519 -N "" -f %s/host_key', escapeshellarg($this->keys)));
        shell_exec(sprintf('ssh-keygen -q -t ed25519 -N "" -f %s/client_key', escapeshellarg($this->keys)));
        shell_exec(sprintf('ssh-keygen -q -t ed25519 -N "secret-passphrase" -f %s/protected_key', escapeshellarg($this->keys)));
        file_put_contents($this->keys.'/authorized_keys', file_get_contents($this->keys.'/client_key.pub').file_get_contents($this->keys.'/protected_key.pub'));

        $mode = str_contains($this->name(), 'sftp_only') ? 'sftp-only' : 'exec';
        $this->server = TestServer::start($python, 'ssh_server.py', [$this->keys.'/host_key', $this->keys.'/authorized_keys', 'correct-horse-battery', $mode]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  array<string, mixed>  $environment
     */
    private function configure(array $connection = [], array $environment = []): FixtureApplication
    {
        return $this->fixtureEnvironment(array_replace_recursive([
            'driver' => 'ssh',
            'connection' => array_replace([
                'host' => '127.0.0.1',
                'port' => $this->server?->port,
                'username' => get_current_user(),
                'private_key' => $this->keys.'/client_key',
                'host_key' => $this->fingerprint(),
                'timeout' => 10,
            ], $connection),
        ], $environment));
    }

    private function fingerprint(): string
    {
        $public = explode(' ', trim((string) file_get_contents($this->keys.'/host_key.pub')));

        return (new HostKeyVerifier(new Filesystem))->fingerprintOf($public[0].' '.$public[1]);
    }

    private function connection(): PhpseclibConnection
    {
        $environment = $this->app->make(ConfigurationRepository::class)->environment('testing');
        $connection = $this->app->make(DriverManager::class)->driver($environment->driver())->createConnection($environment);
        $this->assertInstanceOf(PhpseclibConnection::class, $connection);

        return $connection;
    }

    public function test_unknown_host_keys_are_rejected(): void
    {
        $this->configure(['host_key' => null]);

        $this->expectException(HostKeyVerificationException::class);
        $this->expectExceptionMessage('not trusted yet');

        $this->connection()->connect();
    }

    public function test_a_mismatching_pinned_fingerprint_is_rejected(): void
    {
        $this->configure(['host_key' => 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']);

        $this->expectException(HostKeyVerificationException::class);
        $this->expectExceptionMessage('HOST KEY MISMATCH');

        $this->connection()->connect();
    }

    public function test_known_hosts_trust_workflow(): void
    {
        $knownHosts = $this->temporaryDirectory('known').'/known_hosts';
        $this->configure(['host_key' => null, 'known_hosts' => $knownHosts]);

        $connection = $this->connection();
        $key = $connection->fetchHostKey();
        $verifier = $this->app->make(HostKeyVerifier::class);
        $this->assertSame('unknown', $verifier->status($knownHosts, '127.0.0.1', (int) $this->server?->port, $key));

        $verifier->trust($knownHosts, '127.0.0.1', (int) $this->server?->port, $key);
        $connection->connect();

        $this->assertTrue($connection->isConnected());
        $this->assertSame($this->fingerprint(), $connection->hostKeyFingerprint());
    }

    public function test_key_and_password_authentication(): void
    {
        $this->configure(['private_key' => $this->keys.'/protected_key', 'passphrase' => 'secret-passphrase']);
        $connection = $this->connection();
        $connection->connect();
        $this->assertTrue($connection->canExecute());
        $connection->disconnect();

        $this->configure(['private_key' => null, 'password' => 'correct-horse-battery']);
        $connection = $this->connection();
        $connection->connect();
        $this->assertTrue($connection->isConnected());
        $connection->disconnect();

        $this->configure(['private_key' => null, 'password' => 'wrong-password-value']);

        try {
            $this->connection()->connect();
            $this->fail('Authentication should fail.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('Authentication', $exception->getMessage());
            $this->assertStringNotContainsString('wrong-password-value', $exception->getMessage());
        }
    }

    public function test_file_operations_and_remote_execution(): void
    {
        $this->configure();
        $root = $this->temporaryDirectory('remote');
        $connection = $this->connection();
        $connection->connect();

        $connection->makeDirectory($root.'/a/b/c');
        $connection->put($root.'/a/b/c/file.txt', 'hello');
        $this->assertSame('hello', $connection->read($root.'/a/b/c/file.txt'));

        $local = $this->temporaryDirectory('local').'/upload.bin';
        file_put_contents($local, random_bytes(70_000));
        $connection->upload($local, $root.'/a/upload.bin');
        $this->assertSame(hash_file('sha256', $local), hash_file('sha256', $root.'/a/upload.bin'));

        $names = array_map(static fn ($e) => $e->name.':'.$e->type, $connection->listDirectory($root.'/a'));
        $this->assertSame(['b:dir', 'upload.bin:file'], $names);

        $connection->makeDirectory($root.'/releases/one');
        $connection->makeDirectory($root.'/releases/two');
        $connection->symlink('releases/one', $root.'/current');
        $this->assertSame('releases/one', $connection->readLink($root.'/current'));
        $this->assertTrue($connection->replaceSymlink('releases/two', $root.'/current'));
        $this->assertSame('releases/two', readlink($root.'/current'));

        $connection->rename($root.'/a/upload.bin', $root.'/a/b/c/file.txt');
        $this->assertSame(hash_file('sha256', $local), hash_file('sha256', $root.'/a/b/c/file.txt'));

        $result = $connection->execute(RemoteCommand::make(['printf', '%s', "it's quoted"], $root.'/a'), 10);
        $this->assertTrue($result->successful());
        $this->assertSame("it's quoted", $result->output);

        $failing = $connection->execute(RemoteCommand::make(['sh', '-c', 'echo boom >&2; exit 3']), 10);
        $this->assertSame(3, $failing->exitCode);
        $this->assertStringContainsString('boom', $failing->errorOutput);

        $this->assertNotNull($connection->freeSpace($root));

        $connection->deleteDirectory($root.'/a');
        $this->assertDirectoryDoesNotExist($root.'/a');

        $report = $this->app->make(CapabilityDetector::class)->detect($connection, $this->app->make(ConfigurationRepository::class)->environment('testing')->with(['path' => $root]));
        $this->assertTrue($report->has(DeploymentCapability::REMOTE_EXECUTION));
        $this->assertTrue($report->has(DeploymentCapability::SYMLINKS));
        $this->assertTrue($report->has(DeploymentCapability::ARTISAN));

        $connection->disconnect();
    }

    public function test_atomic_deployment_over_ssh(): void
    {
        $app = $this->configure();

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::SUCCEEDED, $result->status, (string) $result->error.' '.implode(' | ', $result->warnings));
        $release = $app->target.'/releases/'.$result->releaseId;
        $this->assertSame('releases/'.$result->releaseId, readlink($app->target.'/current'));
        $this->assertContains('migrate --force', FixtureApplication::artisanCalls($release));
        $this->assertTrue(is_link($release.'/.env'));
    }

    public function test_sftp_only_accounts_deploy_in_place_and_report_skipped_operations(): void
    {
        $app = $this->configure([], ['driver' => 'sftp', 'strategy' => 'in_place', 'shared' => ['env_file' => null]]);

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::COMPLETED_WITH_WARNINGS, $result->status, (string) $result->error);
        $this->assertFalse($result->capabilities['remote_execution']);
        $this->assertFileExists($app->target.'/app/Models/User.php');
        $this->assertSame([], FixtureApplication::artisanCalls($app->target));
        $this->assertContains('Database migrations', array_map(static fn ($s) => $s->operation, $result->skipped));
    }
}
