<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Builders\BuildWorkspace;
use Atannex\DeskDeploy\Builders\NodeBuilder;
use Atannex\DeskDeploy\Capabilities\CapabilityReport;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Configuration\EnvironmentWriter;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Drivers\Ftp\FtpListingParser;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\Duration;
use Atannex\DeskDeploy\Tests\TestCase;
use Psr\Log\NullLogger;

final class SupportComponentsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $node
     */
    private function workspace(string $path, array $node = []): BuildWorkspace
    {
        return new BuildWorkspace($path, new EnvironmentConfiguration('x', ['build' => ['node' => $node]]), new DeploymentLogger(new NullLogger, new SecretRedactor));
    }

    public function test_node_package_manager_detection(): void
    {
        $node = $this->app->make(NodeBuilder::class);
        $path = $this->temporaryDirectory('node');
        file_put_contents($path.'/package.json', '{"scripts":{"build":"vite build"}}');

        $this->assertTrue($node->enabled($this->workspace($path)));
        $this->assertSame('npm', $node->packageManager($this->workspace($path)));
        $this->assertSame(['npm', 'install'], $node->installCommand($this->workspace($path), 'npm'));

        touch($path.'/package-lock.json');
        $this->assertSame(['npm', 'ci'], $node->installCommand($this->workspace($path), 'npm'));

        touch($path.'/pnpm-lock.yaml');
        $this->assertSame('pnpm', $node->packageManager($this->workspace($path)));
        $this->assertSame(['pnpm', 'run', 'build'], $node->buildCommand($this->workspace($path), 'pnpm'));

        file_put_contents($path.'/package.json', '{"packageManager":"bun@1.1.0","scripts":{}}');
        $this->assertSame('bun', $node->packageManager($this->workspace($path)));
        $this->assertFalse($node->enabled($this->workspace($path)), 'auto: no build script');

        $this->assertSame('yarn', $node->packageManager($this->workspace($path, ['package_manager' => 'yarn'])));
        $this->assertSame(['yarn', 'build:prod'], $node->buildCommand($this->workspace($path, ['build_command' => 'yarn build:prod']), 'yarn'));
    }

    public function test_capability_report(): void
    {
        $report = (new CapabilityReport)
            ->set(DeploymentCapability::SYMLINKS, true)
            ->set(DeploymentCapability::COMPOSER, false, 'not installed')
            ->set(DeploymentCapability::NODE, null);

        $this->assertTrue($report->has(DeploymentCapability::SYMLINKS));
        $this->assertFalse($report->has(DeploymentCapability::NODE));
        $this->assertFalse($report->isKnown(DeploymentCapability::NODE));
        $this->assertSame('not installed', $report->note(DeploymentCapability::COMPOSER));
        $this->assertSame([DeploymentCapability::COMPOSER, DeploymentCapability::GIT], $report->missing([DeploymentCapability::SYMLINKS, DeploymentCapability::COMPOSER, DeploymentCapability::GIT]));
        $this->assertSame($report->toArray(), CapabilityReport::fromArray($report->toArray())->toArray());
    }

    public function test_ftp_listing_parsers(): void
    {
        $mlsd = FtpListingParser::mlsd("type=cdir;modify=20260101000000; .\r\ntype=dir;modify=20260101000000; public\r\ntype=file;size=12;modify=20260102030405; index file.php\r\ntype=OS.unix=symlink;size=4; link\r\n", 'site');
        $this->assertSame(['public:dir:', 'index file.php:file:12', 'link:link:4'], array_map(fn ($e) => $e->name.':'.$e->type.':'.$e->size, $mlsd));
        $this->assertSame('site/index file.php', $mlsd[1]->path);

        $unix = FtpListingParser::unix("drwxr-xr-x   2 user group  4096 Jan 01 10:00 app\n-rw-r--r--   1 user group   120 Mar  3  2025 composer.json\nlrwxrwxrwx   1 user group     7 Jan 01 10:00 current -> releases/1\ntotal 3\n", '/');
        $this->assertSame(['app:dir', 'composer.json:file', 'current:link'], array_map(fn ($e) => $e->name.':'.$e->type, $unix));
        $this->assertSame('/composer.json', $unix[1]->path);
    }

    public function test_environment_writer_inserts_environments_and_env_values(): void
    {
        $writer = $this->app->make(EnvironmentWriter::class);
        $dir = $this->temporaryDirectory('writer');
        copy(__DIR__.'/../../config/desk-deploy.php', $dir.'/desk-deploy.php');

        $snippet = $writer->snippet('staging', [
            'driver' => 'sftp', 'strategy' => 'in_place', 'host' => 'staging.example.com', 'port' => 22, 'username' => 'u',
            'auth' => 'password', 'private_key' => null, 'path' => 'domains/app', 'public_path' => 'public_html', 'url' => 'https://staging.example.com', 'build' => 'local',
        ]);

        $this->assertStringContainsString("env('DESK_DEPLOY_STAGING_PASSWORD')", $snippet);
        $this->assertStringNotContainsString('password\' => \'', $snippet);
        $writer->insert($dir.'/desk-deploy.php', 'staging', $snippet);

        $config = require $dir.'/desk-deploy.php';
        $this->assertSame('in_place', $config['environments']['staging']['strategy']);
        $this->assertSame('public_html', $config['environments']['staging']['public_path']);
        $this->assertArrayHasKey('production', $config['environments']);

        try {
            $writer->insert($dir.'/desk-deploy.php', 'staging', $snippet);
            $this->fail('Existing environments must not be rewritten.');
        } catch (ConfigurationException) {
            $this->addToAssertionCount(1);
        }

        file_put_contents($dir.'/.env', "APP_NAME=Test\nDESK_DEPLOY_STAGING_HOST=old\n");
        $writer->writeEnv($dir.'/.env', ['DESK_DEPLOY_STAGING_HOST' => 'new.example.com', 'DESK_DEPLOY_STAGING_PATH' => 'domains/my app']);
        $this->assertSame("APP_NAME=Test\nDESK_DEPLOY_STAGING_HOST=new.example.com\nDESK_DEPLOY_STAGING_PATH=\"domains/my app\"\n", file_get_contents($dir.'/.env'));

        $this->expectException(ConfigurationException::class);
        $writer->writeEnv($dir.'/.env', ['DESK_DEPLOY_STAGING_PASSWORD' => 'nope']);
    }

    public function test_duration_formatting(): void
    {
        $this->assertSame('250ms', Duration::format(0.25));
        $this->assertSame('2m 31s', Duration::format(151));
        $this->assertSame('1.5 MB', Duration::bytes(1572864));
    }
}
