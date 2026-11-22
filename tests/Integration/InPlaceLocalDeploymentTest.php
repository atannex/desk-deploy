<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Integration;

use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Tests\Fixtures\FixtureApplication;
use Atannex\DeskDeploy\Tests\TestCase;

final class InPlaceLocalDeploymentTest extends TestCase
{
    /**
     * Shared hosting simulation: files can be transferred, nothing can be executed.
     *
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

    public function test_shared_hosting_deployment_reports_what_could_not_run(): void
    {
        $app = $this->sharedHosting();
        mkdir($app->target, 0755, true);
        file_put_contents($app->target.'/.env', 'SERVER_ONLY=1');

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::COMPLETED_WITH_WARNINGS, $result->status, (string) $result->error);
        $this->assertFileExists($app->target.'/app/Models/User.php');
        $this->assertFileExists($app->target.'/vendor/autoload.php');
        $this->assertSame('SERVER_ONLY=1', file_get_contents($app->target.'/.env'), 'The server .env must never be overwritten.');
        $this->assertFileDoesNotExist($app->target.'/artisan.log', 'No command may run when execution is unavailable.');

        $operations = array_map(static fn ($s) => $s->operation, $result->skipped);
        $this->assertContains('Database migrations', $operations);
        $this->assertContains('Laravel cache optimization', $operations);

        $actions = array_filter(array_map(static fn ($s) => $s->manualAction, $result->skipped));
        $this->assertNotEmpty(array_filter($actions, static fn ($a) => str_contains((string) $a, 'migrate --force')));
    }

    public function test_only_changed_files_are_uploaded_and_removed_files_are_deleted_when_enabled(): void
    {
        $app = $this->sharedHosting(['transfer' => ['delete_removed_files' => true]]);
        $manager = $this->app->make(DeploymentManager::class);

        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($first->successful(), (string) $first->error);
        $this->assertSame(count($first->plan?->uploads ?? []), $first->plan?->totalFiles());

        // A file the operator created on the server: never deleted.
        file_put_contents($app->target.'/server-note.txt', 'keep me');

        file_put_contents($app->path.'/routes/web.php', "<?php\n// changed\n");
        unlink($app->path.'/app/Models/User.php');

        $second = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($second->successful(), (string) $second->error);
        $this->assertSame([], $second->plan?->uploads);
        $this->assertSame(['routes/web.php'], array_map(static fn ($f) => $f->path, $second->plan->replacements ?? []));
        $this->assertSame(['app/Models/User.php'], $second->plan?->deletions);

        $this->assertSame("<?php\n// changed\n", file_get_contents($app->target.'/routes/web.php'));
        $this->assertFileDoesNotExist($app->target.'/app/Models/User.php');
        $this->assertFileExists($app->target.'/server-note.txt');
    }

    public function test_removed_files_are_kept_unless_deletion_is_enabled(): void
    {
        $app = $this->sharedHosting();
        $manager = $this->app->make(DeploymentManager::class);
        $manager->deploy('testing', new DeploymentOptions(force: true));

        unlink($app->path.'/app/Models/User.php');
        $manager->deploy('testing', new DeploymentOptions(force: true));

        $this->assertFileExists($app->target.'/app/Models/User.php');
    }

    public function test_separate_public_directory_gets_a_rewritten_index(): void
    {
        $app = $this->sharedHosting();
        $public = dirname($app->target).'/public_html';
        config()->set('desk-deploy.environments.testing.public_path', $public);

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertTrue($result->successful(), (string) $result->error);
        $this->assertFileExists($public.'/build/app.js');
        $index = (string) file_get_contents($public.'/index.php');
        $this->assertStringContainsString("__DIR__.'/../site/vendor/autoload.php'", $index);
        $this->assertStringContainsString("__DIR__.'/../site/bootstrap/app.php'", $index);
        // The application copy of index.php is untouched.
        $this->assertStringContainsString("__DIR__.'/../vendor/autoload.php'", (string) file_get_contents($app->target.'/public/index.php'));
        $this->assertTrue(is_link($public.'/storage'));
        $this->assertSame('../site/storage/app/public', readlink($public.'/storage'));
    }

    public function test_in_place_with_remote_execution_runs_maintenance_and_migrations(): void
    {
        $app = $this->sharedHosting(['connection' => ['execute' => true], 'maintenance' => ['enabled' => true, 'arguments' => []]]);
        $manager = $this->app->make(DeploymentManager::class);
        $manager->deploy('testing', new DeploymentOptions(force: true));

        $result = $manager->deploy('testing', new DeploymentOptions(force: true));

        $this->assertTrue($result->successful(), (string) $result->error);
        $calls = FixtureApplication::artisanCalls($app->target);
        $this->assertContains('down', $calls);
        $this->assertContains('migrate --force', $calls);
        $this->assertContains('up', $calls);
        $this->assertFileDoesNotExist($app->target.'/storage/framework/down');
    }

    public function test_dry_run_changes_nothing(): void
    {
        $app = $this->sharedHosting();

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(dryRun: true));

        $this->assertSame(DeploymentStatus::DRY_RUN, $result->status, (string) $result->error);
        $this->assertNotNull($result->plan);
        $this->assertGreaterThan(0, count($result->plan->uploads));
        $this->assertContains('.env', $result->plan->excluded);
        $this->assertDirectoryDoesNotExist($app->target);
        $this->assertDirectoryDoesNotExist(config('desk-deploy.history.path'));
    }

    public function test_in_place_deployments_cannot_be_rolled_back(): void
    {
        $this->sharedHosting();
        $manager = $this->app->make(DeploymentManager::class);
        $manager->deploy('testing', new DeploymentOptions(force: true));

        $result = $manager->rollback('testing', null, new DeploymentOptions(force: true));

        $this->assertFalse($result->successful());
        $this->assertStringContainsString('cannot roll back reliably', (string) $result->error);
    }

    public function test_local_driver_refuses_to_deploy_into_the_project(): void
    {
        $app = $this->fixtureEnvironment();
        config()->set('desk-deploy.environments.testing.path', $app->path.'/public');

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::FAILED, $result->status);
        $this->assertStringContainsString('overlaps the current Laravel project', (string) $result->error);
        $this->assertFileDoesNotExist($app->path.'/public/releases');
    }
}
