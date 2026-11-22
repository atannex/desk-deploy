<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\ConfigurationValidator;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\TestCase;

final class ConfigurationTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $environment
     * @return list<string>
     */
    private function errors(array $environment): array
    {
        config()->set('desk-deploy.environments.check', $environment);
        $repository = $this->app->make(ConfigurationRepository::class);

        return $this->app->make(ConfigurationValidator::class)->validate($repository->environment('check'))->errors;
    }

    public function test_environments_inherit_global_sections_and_lists_replace(): void
    {
        config()->set('desk-deploy.environments.staging', [
            'driver' => 'local',
            'path' => '/tmp/x',
            'transfer' => ['exclude' => ['only-this/'], 'retries' => 9],
        ]);

        $environment = $this->app->make(ConfigurationRepository::class)->environment('staging');

        $this->assertSame(['only-this/'], $environment->strings('transfer.exclude'));
        $this->assertSame(9, $environment->integer('transfer.retries'));
        $this->assertSame(config('desk-deploy.transfer.include'), $environment->strings('transfer.include'));
        $this->assertSame('local', $environment->buildMode());
        $this->assertSame(['optimize'], $environment->optimizeCommands());
        $this->assertSame(['.env'], $environment->sharedFiles());
    }

    public function test_unknown_environments_list_the_available_ones(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Available: production');

        $this->app->make(ConfigurationRepository::class)->environment('nope');
    }

    public function test_credentials_from_configuration_are_registered_for_redaction(): void
    {
        config()->set('desk-deploy.environments.production.connection.password', 'pa55-word-x');
        $this->app->make(ConfigurationRepository::class)->environment('production');

        $this->assertSame('********', $this->app->make(SecretRedactor::class)->redact('pa55-word-x'));
    }

    public function test_a_valid_ssh_environment_passes(): void
    {
        $key = tempnam(sys_get_temp_dir(), 'key');

        $this->assertSame([], $this->errors([
            'driver' => 'ssh', 'strategy' => 'atomic', 'path' => '/var/www/app',
            'connection' => ['host' => 'example.com', 'username' => 'deploy', 'private_key' => $key, 'port' => 22],
            'health_check' => ['url' => '/up'], 'url' => 'https://example.com',
        ]));

        @unlink((string) $key);
    }

    public function test_reports_configuration_errors(): void
    {
        $errors = implode("\n", $this->errors([
            'driver' => 'ssh', 'strategy' => 'atomic', 'path' => '/var/../etc',
            'connection' => ['port' => 70000, 'private_key' => '/missing/key'],
            'build' => ['mode' => 'magic'],
            'migrations' => ['command' => 'migrate; rm -rf /'],
            'hooks' => ['after_activate' => ['php artisan queue:restart && reboot'], 'whenever' => ['x']],
            'health_check' => ['url' => '/up'],
            'transfer' => ['file_permissions' => '644'],
        ]));

        foreach (['connection.host is required', 'connection.username is required', 'private_key file [/missing/key] does not exist', 'is not a valid port', 'parent directory reference', 'build.mode [magic] is invalid', 'shell operator [;]', 'shell operator [&]', 'Unknown hook [whenever]', '"url" must be configured', 'transfer.file_permissions'] as $expected) {
            $this->assertStringContainsString($expected, $errors);
        }
    }

    public function test_incompatible_driver_and_strategy(): void
    {
        $errors = implode("\n", $this->errors([
            'driver' => 'ftp', 'strategy' => 'atomic', 'path' => 'public_html',
            'connection' => ['host' => 'h', 'username' => 'u', 'password' => 'p'],
        ]));

        $this->assertStringContainsString('FTP cannot provide', $errors);
        $this->assertStringContainsString('Unknown driver', implode(' ', $this->errors(['driver' => 'rsync', 'strategy' => 'atomic', 'path' => '/x'])));
        $this->assertStringContainsString('must not be the filesystem root', implode(' ', $this->errors(['driver' => 'local', 'strategy' => 'atomic', 'path' => '/'])));
        $this->assertStringContainsString('only supported by the in_place strategy', implode(' ', $this->errors(['driver' => 'local', 'strategy' => 'atomic', 'path' => '/tmp/a', 'public_path' => '/tmp/b'])));
    }

    public function test_warnings_for_insecure_transport(): void
    {
        config()->set('desk-deploy.environments.ftp', ['driver' => 'ftp', 'strategy' => 'in_place', 'path' => 'x', 'connection' => ['host' => 'h', 'username' => 'u', 'password' => 'p', 'port' => 22]]);
        $result = $this->app->make(ConfigurationValidator::class)->validate($this->app->make(ConfigurationRepository::class)->environment('ftp'));

        $this->assertTrue($result->passes());
        $this->assertStringContainsString('unencrypted', implode(' ', $result->warnings));
        $this->assertStringContainsString('FTP normally uses 21', implode(' ', $result->warnings));
    }
}
