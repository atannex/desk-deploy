<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Integration;

use Atannex\DeskDeploy\Builders\ArtifactBuilder;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Deployment\Stages\SharedConfigurationStage;
use Atannex\DeskDeploy\Drivers\Local\LocalConnection;
use Atannex\DeskDeploy\Exceptions\ArtifactIntegrityException;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Strategies\InPlaceStrategy;
use Atannex\DeskDeploy\Strategies\StrategyManager;
use Atannex\DeskDeploy\Tests\Fixtures\FixtureApplication;
use Atannex\DeskDeploy\Tests\TestCase;
use Atannex\DeskDeploy\Transfers\LocalFile;
use Atannex\DeskDeploy\Transfers\LocalFileIndex;
use Symfony\Component\Process\ExecutableFinder;

final class SharedHostingSafetyTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    private function sharedHosting(array $overrides = []): FixtureApplication
    {
        return $this->fixtureEnvironment(array_replace_recursive([
            'strategy' => 'in_place',
            'connection' => ['execute' => false],
            'shared' => ['env_file' => null],
            'transfer' => ['archive' => false],
        ], $overrides));
    }

    public function test_remote_build_publishes_server_built_assets_to_the_public_path(): void
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestSkipped('node is required for the remote frontend build capability probe.');
        }

        $app = $this->sharedHosting([
            'connection' => ['execute' => true],
            'build' => ['mode' => 'remote'],
        ]);
        $public = dirname($app->target).'/public_html';
        $fakeNode = $app->path.'/../fake-node-'.basename($app->path);
        file_put_contents($fakeNode, "#!/bin/sh\nif [ \"\$1\" = \"build\" ]; then mkdir -p public/build && echo 'remote()' > public/build/remote.js; fi\nexit 0\n");
        chmod($fakeNode, 0755);
        file_put_contents($app->path.'/package.json', '{"scripts":{"build":"vite build"}}');

        config()->set('desk-deploy.environments.testing.public_path', $public);
        config()->set('desk-deploy.environments.testing.composer', $app->fakeComposer());
        config()->set('desk-deploy.environments.testing.build.node', [
            'enabled' => true,
            'install_command' => [(string) realpath($fakeNode), 'install'],
            'build_command' => [(string) realpath($fakeNode), 'build'],
        ]);

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertTrue($result->successful(), (string) $result->error);
        $this->assertFileExists($app->target.'/public/build/remote.js');
        $this->assertFileExists($public.'/build/remote.js', 'Assets compiled on the server must reach public_path.');
        $this->assertStringContainsString("__DIR__.'/../site/vendor/autoload.php'", (string) file_get_contents($public.'/index.php'));
    }

    public function test_protected_files_are_not_recorded_in_the_manifest(): void
    {
        $app = $this->sharedHosting(['transfer' => ['protected' => ['.env', 'storage/', '.desk-deploy/', 'routes/web.php']]]);
        $manager = $this->app->make(DeploymentManager::class);

        $this->assertTrue($manager->deploy('testing', new DeploymentOptions(force: true))->successful());
        $this->assertFileDoesNotExist($app->target.'/routes/web.php');

        $manifest = json_decode((string) file_get_contents($app->target.'/.desk-deploy/manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertArrayNotHasKey('routes/web.php', $manifest['files']);

        // Once unprotected, the file must be uploaded instead of being considered unchanged.
        config()->set('desk-deploy.environments.testing.transfer.protected', ['.env', 'storage/', '.desk-deploy/']);
        $second = $manager->deploy('testing', new DeploymentOptions(force: true));

        $this->assertTrue($second->successful(), (string) $second->error);
        $this->assertFileExists($app->target.'/routes/web.php');
    }

    public function test_dry_run_and_real_run_agree_on_protected_paths_for_custom_strategies(): void
    {
        $app = $this->sharedHosting(['transfer' => ['protected' => ['.env', 'storage/', '.desk-deploy/', 'routes/web.php']]]);
        $this->app->make(StrategyManager::class)->extend('custom_sync', fn () => new class($this->app) extends InPlaceStrategy
        {
            public function name(): string
            {
                return 'custom_sync';
            }
        });
        config()->set('desk-deploy.environments.testing.strategy', 'custom_sync');

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(dryRun: true));

        $this->assertSame(DeploymentStatus::DRY_RUN, $result->status, (string) $result->error);
        $this->assertContains('routes/web.php', $result->plan->protected ?? []);
        $this->assertDirectoryDoesNotExist($app->target);
    }

    public function test_env_file_is_never_readable_with_default_permissions(): void
    {
        $app = $this->sharedHosting(['shared' => ['env_file' => '.env.production', 'env_permissions' => 0600]]);
        mkdir($app->target, 0755, true);
        $manager = $this->app->make(DeploymentManager::class);
        $context = $manager->createContext('testing', new DeploymentOptions(force: true));

        $connection = new class($app->target, new SecretRedactor) extends LocalConnection
        {
            /** @var list<int> */
            public array $modesBeforeUpload = [];

            public function upload(string $localPath, string $remotePath, ?callable $progress = null): void
            {
                $this->modesBeforeUpload[] = is_file($remotePath) ? fileperms($remotePath) & 0777 : -1;
                parent::upload($localPath, $remotePath, $progress);
            }
        };
        $context->connection = $connection;

        $previous = umask(0022);

        try {
            $this->app->make(SharedConfigurationStage::class)->handle($context);
        } finally {
            umask($previous);
        }

        $this->assertSame([0600], $connection->modesBeforeUpload, 'The secret content must only be written into a file that is already private.');
        $this->assertSame(0600, fileperms($app->target.'/.env') & 0777);
        $this->assertStringContainsString('production-secret', (string) file_get_contents($app->target.'/.env'));
        $this->assertSame([], glob($app->target.'/.env.desk-deploy-*') ?: []);
    }

    public function test_environment_files_are_never_deployed_even_with_a_custom_exclude_list(): void
    {
        $app = $this->sharedHosting(['transfer' => ['exclude' => ['/tests/'], 'include' => ['/.env']]]);

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertTrue($result->successful(), (string) $result->error);
        $this->assertFileDoesNotExist($app->target.'/.env');
        $this->assertFileDoesNotExist($app->target.'/.env.production');
        $this->assertFileExists($app->target.'/.env.example');
    }

    public function test_credential_files_inside_the_project_are_never_deployed_or_packaged(): void
    {
        $app = $this->sharedHosting([
            'connection' => ['private_key' => 'deploy/keys/id_ed25519', 'known_hosts' => 'deploy/known_hosts'],
            'shared' => ['env_file' => 'secrets/production.env'],
            'build' => ['env_file' => 'secrets/build.env'],
            'transfer' => ['exclude' => ['/tests/'], 'include' => ['auth.json', '.git/']],
        ]);
        foreach (['deploy/keys/id_ed25519' => 'KEY', 'deploy/known_hosts' => 'h', 'secrets/production.env' => "APP_KEY=base64:prodsecretvalue\n", 'secrets/build.env' => "VITE_X=1\n",
            'auth.json' => '{"github-oauth":{}}', '.npmrc' => '//registry/:_authToken=x', '.git-credentials' => 'x', '.netrc' => 'x', 'config/.env' => 'NESTED=1', 'config/.env.local' => 'NESTED=1'] as $file => $contents) {
            @mkdir(dirname($app->path.'/'.$file), 0755, true);
            file_put_contents($app->path.'/'.$file, $contents);
        }

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($result->successful(), (string) $result->error);

        foreach (['deploy/keys/id_ed25519', 'deploy/known_hosts', 'secrets/production.env', 'secrets/build.env', 'auth.json', '.npmrc', '.git-credentials', '.netrc', '.git/HEAD', 'config/.env', 'config/.env.local'] as $file) {
            $this->assertFileDoesNotExist($app->target.'/'.$file, $file.' must never be deployed.');
        }
        $this->assertFileExists($app->target.'/.env.example');
        $this->assertStringContainsString('prodsecretvalue', (string) file_get_contents($app->target.'/.env'));

        $artifact = $this->temporaryDirectory('artifact').'/app.zip';
        $this->artisan('deploy:build', ['environment' => 'testing', '--mode' => 'ci', '--output' => $artifact])->assertSuccessful();
        $zip = new \ZipArchive;
        $zip->open($artifact);
        foreach (['deploy/keys/id_ed25519', 'secrets/production.env', 'auth.json', '.npmrc', 'config/.env'] as $file) {
            $this->assertFalse($zip->locateName($file), $file.' must never be packaged.');
        }
        $zip->close();
        $this->assertSame(0600, fileperms($artifact) & 0777);
    }

    public function test_packaging_rejects_environment_files_at_any_depth(): void
    {
        $app = $this->sharedHosting();
        $output = $this->temporaryDirectory('artifact').'/bad.zip';
        $index = new LocalFileIndex($app->path, [
            'config/.env' => new LocalFile('config/.env', $app->path.'/.env', 10, 'x', 0644),
        ]);

        try {
            $this->app->make(ArtifactBuilder::class)->packageIndex($index, $output);
            $this->fail('Environment files must be rejected.');
        } catch (ArtifactIntegrityException $exception) {
            $this->assertStringContainsString('config/.env', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($output);
    }

    public function test_uploaded_env_values_are_registered_and_parse_errors_hide_values(): void
    {
        $app = $this->sharedHosting(['shared' => ['env_file' => 'secrets/production.env']]);
        mkdir($app->path.'/secrets');
        file_put_contents($app->path.'/secrets/production.env', "APP_ENV=production\nAPP_KEY=base64:uniqueAppKeyValue\nMAIL_PASSWORD=mailSecretValue\nSTRIPE_KEY=sk_live_uniqueStripe\n");
        mkdir($app->target, 0755, true);
        $context = $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions(force: true));
        $context->connection = new LocalConnection($app->target, new SecretRedactor);

        $this->app->make(SharedConfigurationStage::class)->handle($context);

        $redacted = $this->app->make(SecretRedactor::class)->redact('base64:uniqueAppKeyValue mailSecretValue sk_live_uniqueStripe production');
        $this->assertSame('******** ******** ******** production', $redacted);

        file_put_contents($app->path.'/secrets/production.env', "APP_KEY=hunter2 with space\n");

        try {
            $this->app->make(SharedConfigurationStage::class)->handle($context);
            $this->fail('An invalid env file must be rejected.');
        } catch (ConfigurationException $exception) {
            $this->assertStringNotContainsString('hunter2', $exception->getMessage());
            $this->assertStringContainsString('secrets/production.env', $exception->getMessage());
        }
    }
}
