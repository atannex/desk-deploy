<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests;

use Atannex\DeskDeploy\DeskDeployServiceProvider;
use Atannex\DeskDeploy\Tests\Fixtures\FixtureApplication;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function getPackageProviders($app): array
    {
        return [DeskDeployServiceProvider::class];
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            if (is_dir($directory)) {
                File::deleteDirectory($directory);
            }
        }

        parent::tearDown();
    }

    protected function temporaryDirectory(string $name = 'test'): string
    {
        $path = sys_get_temp_dir().'/desk-deploy-tests/'.$name.'-'.bin2hex(random_bytes(5));
        mkdir($path, 0755, true);
        $this->temporaryDirectories[] = $path;

        return realpath($path) ?: $path;
    }

    /**
     * Creates a fixture Laravel application, points base_path() at it and
     * configures a "local" environment deploying into a temporary target.
     *
     * @param  array<string, mixed>  $environment
     */
    protected function fixtureEnvironment(array $environment = [], string $name = 'testing'): FixtureApplication
    {
        $app = FixtureApplication::create($this->temporaryDirectory('app'));
        $target = $this->temporaryDirectory('target').'/site';

        $this->app->setBasePath($app->path);
        config()->set('desk-deploy.storage_path', $this->temporaryDirectory('storage'));
        config()->set('desk-deploy.history.path', config('desk-deploy.storage_path').'/history');
        config()->set('desk-deploy.default', $name);
        config()->set('desk-deploy.environments.'.$name, array_replace_recursive([
            'driver' => 'local',
            'strategy' => 'atomic',
            'path' => $target,
            'confirm' => false,
            'shared' => ['files' => ['.env'], 'directories' => ['storage'], 'env_file' => '.env.production'],
            'health_check' => ['enabled' => true, 'url' => null, 'artisan' => true],
            'build' => ['mode' => 'ci'],
        ], $environment));

        $app->target = $target;

        return $app;
    }
}
