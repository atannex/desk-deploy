<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Capabilities\CapabilityReport;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Checks\CheckStatus;
use Atannex\DeskDeploy\Checks\DiagnosticContext;
use Atannex\DeskDeploy\Checks\PhpVersionCheck;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Drivers\Local\LocalConnection;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Strategies\AtomicStrategy;
use Atannex\DeskDeploy\Tests\TestCase;

final class PhpVersionCheckTest extends TestCase
{
    public function test_it_warns_when_the_server_runs_an_older_php_minor_without_a_pin(): void
    {
        $result = $this->check($this->olderMinor(), null);

        $this->assertSame(CheckStatus::WARN, $result->status);
        $this->assertStringContainsString('Dependencies are built with PHP', $result->message);
    }

    public function test_it_passes_when_composer_platform_is_pinned_to_the_server_version(): void
    {
        $remote = $this->olderMinor();
        $result = $this->check($remote, ['config' => ['platform' => ['php' => $remote]]]);

        $this->assertSame(CheckStatus::PASS, $result->status);
        $this->assertStringContainsString('dependencies pinned to PHP '.$remote, $result->message);
    }

    public function test_it_passes_when_the_pin_is_older_than_the_server(): void
    {
        $result = $this->check('8.4.28', ['config' => ['platform' => ['php' => '8.3.0']]]);

        $this->assertSame(CheckStatus::PASS, $result->status);
    }

    public function test_it_warns_when_the_pin_is_newer_than_the_server(): void
    {
        $result = $this->check('8.4.28', ['config' => ['platform' => ['php' => '8.5.0']]]);

        $this->assertSame(CheckStatus::WARN, $result->status);
        $this->assertStringContainsString('pinned to PHP 8.5.0 but the server runs PHP 8.4.28', $result->message);
        $this->assertStringContainsString('composer config platform.php 8.4.28', (string) $result->hint);
    }

    public function test_it_ignores_the_pin_when_dependencies_are_built_on_the_server(): void
    {
        $result = $this->check('8.4.28', ['config' => ['platform' => ['php' => '8.5.0']]], BuildMode::REMOTE);

        $this->assertSame(CheckStatus::PASS, $result->status);
    }

    public function test_it_falls_back_to_the_local_version_when_composer_json_is_unreadable(): void
    {
        $result = $this->check($this->olderMinor(), 'not json');

        $this->assertSame(CheckStatus::WARN, $result->status);
        $this->assertStringContainsString('Dependencies are built with PHP', $result->message);
    }

    /**
     * @param  array<string, mixed>|string|null  $composer
     */
    private function check(string $remotePhp, array|string|null $composer, BuildMode $mode = BuildMode::LOCAL): CheckResult
    {
        $directory = $this->temporaryDirectory('php-check');

        $binary = $directory.'/php';
        file_put_contents($binary, "#!/bin/sh\nprintf '%s' '".$remotePhp."'\n");
        chmod($binary, 0755);

        $composerFile = $directory.'/composer.json';

        if ($composer !== null) {
            file_put_contents($composerFile, is_string($composer) ? $composer : json_encode($composer));
        }

        $connection = new LocalConnection($directory, new SecretRedactor);
        $connection->connect();

        $context = new DiagnosticContext(
            environment: new EnvironmentConfiguration('production', ['driver' => 'local', 'php' => $binary]),
            strategy: $this->app->make(AtomicStrategy::class),
            buildMode: $mode,
            connection: $connection,
            capabilities: (new CapabilityReport)->set(DeploymentCapability::ARTISAN, true),
        );

        $result = (new PhpVersionCheck($composerFile))->run($context);
        $this->assertNotNull($result);

        return $result;
    }

    /**
     * A server version one minor below the PHP running the tests.
     */
    private function olderMinor(): string
    {
        return PHP_MAJOR_VERSION.'.'.(PHP_MINOR_VERSION - 1).'.0';
    }
}
