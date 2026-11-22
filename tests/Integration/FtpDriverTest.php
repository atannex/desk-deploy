<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Integration;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Exceptions\CapabilityUnavailableException;
use Atannex\DeskDeploy\Exceptions\ConnectionException;
use Atannex\DeskDeploy\Tests\Fixtures\TestServer;
use Atannex\DeskDeploy\Tests\TestCase;

/**
 * Real FTP and FTPS round trips against a local pyftpdlib server.
 * Opt-in: export DESK_DEPLOY_TEST_PYTHON=/path/to/python (with pyftpdlib + pyopenssl).
 */
final class FtpDriverTest extends TestCase
{
    private ?TestServer $server = null;

    private string $root = '';

    private string $certificate = '';

    protected function setUp(): void
    {
        parent::setUp();

        $python = TestServer::python('pyftpdlib, OpenSSL');

        if ($python === null || trim((string) shell_exec('command -v openssl')) === '') {
            $this->markTestSkipped('Set DESK_DEPLOY_TEST_PYTHON to a Python with pyftpdlib and pyopenssl to run FTP integration tests.');
        }

        $this->root = $this->temporaryDirectory('ftp-root');
        $tls = str_contains($this->name(), 'ftps');
        $arguments = [$this->root, 'deployer', 'ftp-secret-123', $tls ? 'tls' : 'plain'];

        if ($tls) {
            $this->certificate = $this->temporaryDirectory('cert').'/server.pem';
            shell_exec(sprintf(
                'openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=127.0.0.1" -addext "subjectAltName=IP:127.0.0.1" -keyout %1$s -out %1$s 2>/dev/null',
                escapeshellarg($this->certificate),
            ));
            $arguments[] = $this->certificate;
        }

        $this->server = TestServer::start($python, 'ftp_server.py', $arguments);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    private function configure(string $driver, array $connection = []): void
    {
        $this->fixtureEnvironment([
            'driver' => $driver,
            'strategy' => 'in_place',
            'path' => 'site',
            'shared' => ['env_file' => null],
            'connection' => array_replace([
                'host' => '127.0.0.1',
                'port' => $this->server?->port,
                'username' => 'deployer',
                'password' => 'ftp-secret-123',
                'timeout' => 10,
            ], $connection),
        ]);
    }

    public function test_ftp_file_operations(): void
    {
        $this->configure('ftp');
        $environment = $this->app->make(ConfigurationRepository::class)->environment('testing');
        $connection = $this->app->make(DriverManager::class)->driver('ftp')->createConnection($environment);
        $connection->connect();

        $connection->makeDirectory('site/a/b');
        $connection->put('site/a/b/file name.txt', 'hello ftp');
        $this->assertSame('hello ftp', $connection->read('site/a/b/file name.txt'));
        $this->assertTrue($connection->exists('site/a/b/file name.txt'));
        $this->assertTrue($connection->isDirectory('site/a'));
        $this->assertFalse($connection->exists('site/missing.txt'));

        $connection->put('site/a/tmp.txt', 'v2');
        $connection->rename('site/a/tmp.txt', 'site/a/b/file name.txt');
        $this->assertSame('v2', file_get_contents($this->root.'/site/a/b/file name.txt'));

        $this->assertSame(['b:dir'], array_map(static fn ($e) => $e->name.':'.$e->type, $connection->listDirectory('site/a')));

        $connection->deleteDirectory('site/a');
        $this->assertDirectoryDoesNotExist($this->root.'/site/a');
        $this->assertFalse($connection->canExecute());

        $this->expectException(CapabilityUnavailableException::class);
        $connection->symlink('x', 'site/y');
    }

    public function test_in_place_deployment_over_ftp(): void
    {
        $this->configure('ftp');
        $manager = $this->app->make(DeploymentManager::class);

        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertSame(DeploymentStatus::COMPLETED_WITH_WARNINGS, $first->status, (string) $first->error);
        $this->assertFileExists($this->root.'/site/app/Models/User.php');
        $this->assertFileDoesNotExist($this->root.'/site/.env');
        $this->assertFileExists($this->root.'/site/.desk-deploy/manifest.json');
        $this->assertContains('Storage symlink creation', array_map(static fn ($s) => $s->operation, $first->skipped));
        $this->assertTrue(collect($first->warnings)->contains(fn (string $w): bool => str_contains($w, 'unencrypted')));

        $second = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($second->successful(), (string) $second->error);
        $this->assertSame(0, count($second->plan?->filesToTransfer() ?? [1]));
    }

    public function test_wrong_ftp_credentials_are_reported_without_leaking_them(): void
    {
        $this->configure('ftp', ['password' => 'not-the-password']);
        $environment = $this->app->make(ConfigurationRepository::class)->environment('testing');
        $connection = $this->app->make(DriverManager::class)->driver('ftp')->createConnection($environment);

        try {
            $connection->connect();
            $this->fail('Login should fail.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('authentication failed', $exception->getMessage());
            $this->assertStringNotContainsString('not-the-password', $exception->getMessage());
        }
    }

    public function test_ftps_rejects_untrusted_certificates_and_accepts_a_trusted_ca(): void
    {
        $this->configure('ftps');
        $environment = $this->app->make(ConfigurationRepository::class)->environment('testing');
        $driver = $this->app->make(DriverManager::class)->driver('ftps');

        try {
            $driver->createConnection($environment)->connect();
            $this->fail('A self-signed certificate must not be trusted by default.');
        } catch (ConnectionException $exception) {
            $this->assertStringContainsString('certificate', $exception->getMessage());
        }

        $connection = $driver->createConnection($environment->with(['connection.ca_file' => $this->certificate]));
        $connection->connect();
        $connection->put('secure.txt', 'over tls');
        $this->assertSame('over tls', file_get_contents($this->root.'/secure.txt'));
        $connection->disconnect();
    }
}
