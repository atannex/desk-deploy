<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Feature;

use Atannex\DeskDeploy\Contracts\DeploymentRepository;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\DeskDeployServiceProvider;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Facade\DeskDeploy;
use Atannex\DeskDeploy\Strategies\StrategyManager;
use Atannex\DeskDeploy\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;

final class CommandsTest extends TestCase
{
    public function test_service_provider_registers_services_commands_and_config(): void
    {
        $this->assertSame('production', config('desk-deploy.default'));
        $this->assertSame(['local', 'ssh', 'sftp', 'ftp', 'ftps'], $this->app->make(DriverManager::class)->names());
        $this->assertSame(['atomic', 'in_place', 'git'], $this->app->make(StrategyManager::class)->names());
        $this->assertInstanceOf(DeploymentManager::class, DeskDeploy::getFacadeRoot());
        $this->assertInstanceOf(DeploymentRepository::class, $this->app->make(DeploymentRepository::class));

        $commands = array_keys($this->app->make(Kernel::class)->all());

        foreach (['deploy', 'deploy:install', 'deploy:init', 'deploy:build', 'deploy:rollback', 'deploy:status', 'deploy:history', 'deploy:doctor', 'deploy:validate', 'deploy:servers', 'deploy:cleanup', 'deploy:trust', 'desk-deploy'] as $command) {
            $this->assertContains($command, $commands);
        }
    }

    public function test_publish_tags_are_registered(): void
    {
        $groups = ServiceProvider::publishableGroups();

        $this->assertContains('desk-deploy-config', $groups);
        $this->assertContains('desk-deploy-workflows', $groups);
        $this->assertContains(config_path('desk-deploy.php'), ServiceProvider::pathsToPublish(DeskDeployServiceProvider::class, 'desk-deploy-config'));
        $this->assertContains(base_path('.github/desk-deploy-workflows'), ServiceProvider::pathsToPublish(DeskDeployServiceProvider::class, 'desk-deploy-workflows'));
    }

    public function test_install_publishes_the_configuration(): void
    {
        $configPath = config_path('desk-deploy.php');
        @unlink($configPath);
        config()->set('desk-deploy.storage_path', $this->temporaryDirectory('storage'));

        try {
            $this->artisan('deploy:install', ['--no-init' => true])
                ->expectsOutputToContain('Published config/desk-deploy.php')
                ->assertSuccessful();

            $this->assertFileExists($configPath);
            $this->assertFileExists(config('desk-deploy.storage_path').'/.gitignore');

            $this->artisan('deploy:install', ['--no-init' => true])->expectsOutputToContain('left untouched')->assertSuccessful();
        } finally {
            @unlink($configPath);
        }
    }

    public function test_init_adds_an_environment_and_generates_a_workflow(): void
    {
        $app = $this->fixtureEnvironment();
        mkdir($app->path.'/config');
        copy(__DIR__.'/../../config/desk-deploy.php', $app->path.'/config/desk-deploy.php');
        file_put_contents($app->path.'/.env', "APP_NAME=Fixture\n");

        $this->artisan('deploy:init', [
            'environment' => 'staging',
            '--driver' => 'sftp', '--host' => 'staging.example.com', '--port' => '22', '--username' => 'deployer',
            '--auth' => 'key', '--private-key' => '/home/me/.ssh/id_ed25519', '--path' => '/home/deployer/app',
            '--strategy' => 'in_place', '--public-path' => '/home/deployer/public_html', '--url' => 'https://staging.example.com',
            '--build' => 'local', '--github' => true, '--workflow' => 'sftp', '--write-env' => true, '--no-interaction' => true,
        ])->assertSuccessful();

        $config = require $app->path.'/config/desk-deploy.php';
        $this->assertSame('sftp', $config['environments']['staging']['driver']);
        $this->assertSame('/home/deployer/public_html', $config['environments']['staging']['public_path']);

        $env = (string) file_get_contents($app->path.'/.env');
        $this->assertStringContainsString('DESK_DEPLOY_STAGING_HOST=staging.example.com', $env);
        $this->assertStringNotContainsString('PASSWORD', $env);
        $this->assertStringNotContainsString('PASSPHRASE', $env);

        $workflow = (string) file_get_contents($app->path.'/.github/workflows/deploy.yml');
        $this->assertStringContainsString('php artisan deploy staging --build=ci', $workflow);
        $this->assertStringContainsString('DESK_DEPLOY_STAGING_PRIVATE_KEY: ${{ secrets.DESK_DEPLOY_STAGING_PRIVATE_KEY }}', $workflow);
        $this->assertStringNotContainsString('/home/me/.ssh', $workflow);

        // Existing workflow files are not overwritten without --force.
        $this->artisan('deploy:init', ['environment' => 'staging', '--driver' => 'sftp', '--host' => 'h', '--username' => 'u', '--auth' => 'key', '--private-key' => '/k', '--path' => '/p', '--strategy' => 'in_place', '--build' => 'local', '--github' => true, '--workflow' => 'sftp', '--no-interaction' => true])
            ->expectsOutputToContain('already exists')
            ->assertFailed();
    }

    public function test_init_generates_a_git_workflow_for_git_environments(): void
    {
        $app = $this->fixtureEnvironment();
        mkdir($app->path.'/config');
        copy(__DIR__.'/../../config/desk-deploy.php', $app->path.'/config/desk-deploy.php');
        file_put_contents($app->path.'/package.json', '{"scripts":{"build":"vite build"}}');

        $this->artisan('deploy:init', [
            'environment' => 'staging',
            '--driver' => 'ssh', '--host' => 'staging.example.com', '--username' => 'deployer', '--auth' => 'password',
            '--path' => '/srv/app', '--strategy' => 'git', '--github' => true, '--workflow' => 'ssh', '--no-interaction' => true,
        ])->assertSuccessful();

        $workflow = (string) file_get_contents($app->path.'/.github/workflows/deploy.yml');
        $this->assertStringContainsString('php artisan deploy staging --commit="$GITHUB_SHA" --force --no-interaction -v', $workflow);
        $this->assertStringNotContainsString('--build', $workflow);
        $this->assertStringNotContainsString('run build', $workflow);
        $this->assertStringContainsString('DESK_DEPLOY_STAGING_PASSWORD: ${{ secrets.DESK_DEPLOY_STAGING_PASSWORD }}', $workflow);
        $this->assertStringContainsString("DESK_DEPLOY_STAGING_STRATEGY: 'git'", $workflow);
    }

    public function test_init_exports_the_resolved_settings_of_an_existing_environment(): void
    {
        $app = $this->fixtureEnvironment();
        mkdir($app->path.'/config');
        copy(__DIR__.'/../../config/desk-deploy.php', $app->path.'/config/desk-deploy.php');
        config()->set('desk-deploy.environments.production', array_replace_recursive((array) config('desk-deploy.environments.production'), [
            'driver' => 'sftp', 'strategy' => 'in_place', 'path' => '/home/acme/app', 'public_path' => '/home/acme/public_html',
            'url' => 'https://acme.example.com', 'health_check' => ['url' => '/up'],
            'connection' => ['port' => 2222, 'password' => 'hunter2-secret'],
        ]));
        config()->set('desk-deploy.build.node.enabled', true);
        config()->set('desk-deploy.build.node.package_manager', 'pnpm');
        config()->set('desk-deploy.build.node.build_command', 'pnpm run build:prod');
        file_put_contents($app->path.'/package.json', '{"scripts":{"build":"vite build"}}');

        $this->artisan('deploy:init', ['environment' => 'production', '--github' => true, '--workflow' => 'artifact', '--no-interaction' => true])
            ->assertSuccessful();

        $workflow = (string) file_get_contents($app->path.'/.github/workflows/deploy.yml');
        $this->assertStringContainsString("DESK_DEPLOY_DRIVER: 'sftp'", $workflow);
        $this->assertStringContainsString("DESK_DEPLOY_STRATEGY: 'in_place'", $workflow);
        $this->assertStringContainsString("DESK_DEPLOY_PUBLIC_PATH: '/home/acme/public_html'", $workflow);
        $this->assertStringContainsString("DESK_DEPLOY_HEALTH_URL: '/up'", $workflow);
        $this->assertStringContainsString("DESK_DEPLOY_PORT: \${{ secrets.DESK_DEPLOY_PORT || '2222' }}", $workflow);
        $this->assertStringContainsString('php artisan deploy:build production --mode=ci', $workflow);
        $this->assertStringContainsString('run: pnpm run build:prod', $workflow);
        $this->assertStringNotContainsString('hunter2-secret', $workflow);
    }

    public function test_servers_and_validate(): void
    {
        $this->fixtureEnvironment();

        $this->artisan('deploy:servers')->expectsOutputToContain('testing (default)')->assertSuccessful();
        $this->artisan('deploy:validate', ['environment' => 'testing'])->expectsOutputToContain('[testing] configuration is valid')->assertSuccessful();

        config()->set('desk-deploy.environments.broken', ['driver' => 'ssh', 'strategy' => 'atomic', 'path' => '/srv/app']);
        $this->artisan('deploy:validate', ['environment' => 'broken'])->expectsOutputToContain('connection.host is required')->assertFailed();
        $this->artisan('deploy:validate', ['--all' => true])->assertFailed();
        $this->artisan('deploy:validate', ['environment' => 'missing'])->assertFailed();
    }

    public function test_deploy_requires_confirmation_in_non_interactive_sessions(): void
    {
        $app = $this->fixtureEnvironment(['confirm' => true]);

        $this->artisan('deploy', ['environment' => 'testing', '--no-interaction' => true])
            ->expectsOutputToContain('requires confirmation')
            ->assertFailed();

        $this->assertDirectoryDoesNotExist($app->target.'/releases');
    }

    public function test_deploy_command_end_to_end_then_status_history_rollback_cleanup(): void
    {
        $app = $this->fixtureEnvironment(['confirm' => true, 'transfer' => ['archive' => false]]);

        $this->artisan('deploy', ['environment' => 'testing'])
            ->expectsConfirmation('Deploy to testing?', 'yes')
            ->expectsOutputToContain('Activating release')
            ->expectsOutputToContain('DEPLOYMENT SUCCESSFUL')
            ->assertSuccessful();

        $this->artisan('deploy', ['environment' => 'testing', '--force' => true])->assertSuccessful();

        $history = $this->app->make(DeploymentRepository::class)->forEnvironment('testing');
        $this->assertCount(2, $history);
        $this->assertSame('succeeded', $history[0]->status);
        $this->assertStringNotContainsString('production-secret', (string) json_encode($history[0]->toArray()));

        $this->artisan('deploy:history', ['environment' => 'testing'])->expectsOutputToContain($history[0]->id)->assertSuccessful();
        $this->artisan('deploy:history', ['environment' => 'testing', '--id' => $history[1]->id])->expectsOutputToContain('"stages"')->assertSuccessful();

        $this->artisan('deploy:status', ['environment' => 'testing'])
            ->expectsOutputToContain((string) $history[0]->releaseId)
            ->expectsOutputToContain('Symbolic links')
            ->assertSuccessful();

        $this->artisan('deploy:rollback', ['environment' => 'testing', '--no-interaction' => true])->expectsOutputToContain('Rollbacks require confirmation')->assertFailed();
        $this->artisan('deploy:rollback', ['environment' => 'testing', '--force' => true])
            ->expectsOutputToContain('database was not changed')
            ->assertSuccessful();
        $this->assertSame('releases/'.$history[1]->releaseId, readlink($app->target.'/current'));

        config()->set('desk-deploy.environments.testing.releases.keep', 1);
        $this->artisan('deploy:cleanup', ['environment' => 'testing', '--hours' => 0])->assertSuccessful();
        $this->assertSame([$history[1]->releaseId], array_map('basename', glob($app->target.'/releases/*') ?: []));
    }

    public function test_dry_run_prints_the_plan(): void
    {
        $app = $this->fixtureEnvironment(['strategy' => 'in_place', 'connection' => ['execute' => false], 'shared' => ['env_file' => null]]);

        $this->artisan('deploy', ['environment' => 'testing', '--dry-run' => true])
            ->expectsOutputToContain('Transfer plan')
            ->expectsOutputToContain('Migrations (migrate --force): NOT POSSIBLE (remote execution unavailable)')
            ->expectsOutputToContain('DRY RUN COMPLETED')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($app->target);
    }

    public function test_doctor_reports_pass_warn_and_fail(): void
    {
        $this->fixtureEnvironment();

        $this->artisan('deploy:doctor', ['environment' => 'testing'])
            ->expectsOutputToContain('Connected to local://')
            ->expectsOutputToContain('No blocking problems found')
            ->assertSuccessful();

        config()->set('desk-deploy.environments.testing.shared.env_file', 'missing.env');
        $this->artisan('deploy:doctor', ['environment' => 'testing'])
            ->expectsOutputToContain('FAIL')
            ->assertFailed();
    }

    public function test_build_command_creates_a_checksummed_artifact(): void
    {
        $this->fixtureEnvironment();
        $output = $this->temporaryDirectory('build').'/app.zip';

        $this->artisan('deploy:build', ['environment' => 'testing', '--mode' => 'ci', '--output' => $output])
            ->expectsOutputToContain('SHA-256')
            ->assertSuccessful();

        $this->assertFileExists($output);
        $this->assertSame(hash_file('sha256', $output), explode(' ', (string) file_get_contents($output.'.sha256'))[0]);

        $zip = new \ZipArchive;
        $zip->open($output);
        $this->assertNotFalse($zip->locateName('app/Models/User.php'));
        $this->assertFalse($zip->locateName('.env'));
        $this->assertFalse($zip->locateName('.env.production'));
        $zip->close();

        $this->artisan('deploy:build', ['environment' => 'testing', '--mode' => 'remote'])->assertFailed();
    }

    public function test_trust_rejects_non_ssh_drivers(): void
    {
        $this->fixtureEnvironment();

        Artisan::call('deploy:trust', ['environment' => 'testing', '--no-interaction' => true]);
        $this->assertStringContainsString('only apply to the ssh and sftp drivers', Artisan::output());
    }
}
