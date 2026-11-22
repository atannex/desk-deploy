<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Integration;

use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Events\DeploymentCompleted;
use Atannex\DeskDeploy\Events\DeploymentFailed;
use Atannex\DeskDeploy\Events\DeploymentRolledBack;
use Atannex\DeskDeploy\Tests\Fixtures\FixtureApplication;
use Atannex\DeskDeploy\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

final class AtomicLocalDeploymentTest extends TestCase
{
    /**
     * @return array<string, array{0: bool|string}>
     */
    public static function transferModes(): array
    {
        return ['file by file' => [false], 'archive' => ['auto']];
    }

    #[DataProvider('transferModes')]
    public function test_it_deploys_an_atomic_release(bool|string $archive): void
    {
        if ($archive === 'auto' && trim((string) shell_exec('command -v unzip')) === '') {
            $this->markTestSkipped('unzip is not installed.');
        }

        $app = $this->fixtureEnvironment(['transfer' => ['archive' => $archive]]);
        Event::fake([DeploymentCompleted::class]);

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::SUCCEEDED, $result->status, (string) $result->error.' '.implode(' | ', $result->warnings));
        $release = $app->target.'/releases/'.$result->releaseId;

        $this->assertDirectoryExists($release);
        $this->assertTrue(is_link($app->target.'/current'));
        $this->assertSame('releases/'.$result->releaseId, readlink($app->target.'/current'));

        // Deployed application files.
        $this->assertFileExists($release.'/app/Models/User.php');
        $this->assertFileExists($release.'/public/build/app.js');
        $this->assertFileExists($release.'/vendor/autoload.php');
        $this->assertFileExists($release.'/.env.example');

        // Never deployed.
        $this->assertFileDoesNotExist($release.'/tests/ExampleTest.php');
        $this->assertFileDoesNotExist($release.'/node_modules/pkg/index.js');
        $this->assertFileDoesNotExist($release.'/.git/HEAD');
        $this->assertFileDoesNotExist($release.'/bootstrap/cache/config.php');
        $this->assertFileDoesNotExist($app->target.'/shared/storage/logs/laravel.log');
        $this->assertFileDoesNotExist($app->target.'/shared/storage/app/public/local-upload.jpg');

        // Shared configuration.
        $this->assertTrue(is_link($release.'/.env'));
        $this->assertSame("APP_ENV=production\nAPP_KEY=base64:production-secret\n", file_get_contents($release.'/.env'));
        $this->assertTrue(is_link($release.'/storage'));
        $this->assertDirectoryExists($app->target.'/shared/storage/framework/sessions');
        $this->assertTrue(is_link($release.'/public/storage'));
        $this->assertDirectoryExists($release.'/public/storage');

        // Remote Artisan commands really ran inside the release.
        $calls = FixtureApplication::artisanCalls($release);
        $this->assertContains('migrate --force', $calls);
        $this->assertContains('optimize', $calls);
        $this->assertContains('--version --no-interaction', $calls);

        $this->assertNotContains('.env', array_map('basename', glob($app->target.'/.desk-deploy/*') ?: []));
        $metadata = json_decode((string) file_get_contents($app->target.'/.desk-deploy/releases.json'), true);
        $this->assertSame($result->releaseId, $metadata['active']);
        $this->assertFileDoesNotExist($app->target.'/.desk-deploy/deploy.lock');

        Event::assertDispatched(DeploymentCompleted::class);
    }

    public function test_second_deployment_keeps_previous_release_and_prunes_old_ones(): void
    {
        $app = $this->fixtureEnvironment(['releases' => ['keep' => 2], 'transfer' => ['archive' => false]]);
        $manager = $this->app->make(DeploymentManager::class);

        $ids = [];

        for ($i = 0; $i < 3; $i++) {
            $result = $manager->deploy('testing', new DeploymentOptions(force: true));
            $this->assertTrue($result->successful(), (string) $result->error);
            $ids[] = $result->releaseId;
        }

        $this->assertCount(3, array_unique($ids));
        $this->assertSame($ids[1], $result->previousReleaseId);
        $remaining = array_map('basename', glob($app->target.'/releases/*') ?: []);
        sort($remaining);
        $this->assertSame([$ids[1], $ids[2]], $remaining);
    }

    public function test_failed_migration_discards_the_release_and_keeps_the_live_one(): void
    {
        Event::fake([DeploymentFailed::class]);
        $app = $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        $manager = $this->app->make(DeploymentManager::class);
        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($first->successful());

        $_ENV['FIXTURE_ARTISAN_FAIL'] = 'migrate';

        try {
            $second = $manager->deploy('testing', new DeploymentOptions(force: true));
        } finally {
            unset($_ENV['FIXTURE_ARTISAN_FAIL']);
        }

        $this->assertSame(DeploymentStatus::FAILED, $second->status);
        $this->assertStringContainsString('migrate', (string) $second->error);
        $this->assertSame('releases/'.$first->releaseId, readlink($app->target.'/current'));
        $this->assertDirectoryDoesNotExist($app->target.'/releases/'.$second->releaseId);
        $this->assertFileDoesNotExist($app->target.'/.desk-deploy/deploy.lock');
        Event::assertDispatched(DeploymentFailed::class);
    }

    public function test_failed_health_check_rolls_back_automatically(): void
    {
        $app = $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        $manager = $this->app->make(DeploymentManager::class);
        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($first->successful());

        Event::fake([DeploymentRolledBack::class]);
        $_ENV['FIXTURE_ARTISAN_FAIL'] = '--version';

        try {
            $second = $manager->deploy('testing', new DeploymentOptions(force: true));
        } finally {
            unset($_ENV['FIXTURE_ARTISAN_FAIL']);
        }

        $this->assertSame(DeploymentStatus::ROLLED_BACK, $second->status);
        $this->assertSame($first->releaseId, $second->rolledBackTo);
        $this->assertSame('releases/'.$first->releaseId, readlink($app->target.'/current'));
        Event::assertDispatched(DeploymentRolledBack::class, fn (DeploymentRolledBack $e): bool => $e->automatic && $e->toRelease === $first->releaseId);

        $metadata = json_decode((string) file_get_contents($app->target.'/.desk-deploy/releases.json'), true);
        $this->assertSame($first->releaseId, $metadata['active']);
    }

    public function test_manual_rollback_restores_the_previous_release(): void
    {
        $app = $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        $manager = $this->app->make(DeploymentManager::class);
        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $second = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($second->successful());

        $rollback = $manager->rollback('testing', null, new DeploymentOptions(force: true));

        $this->assertTrue($rollback->successful(), (string) $rollback->error);
        $this->assertSame($first->releaseId, $rollback->releaseId);
        $this->assertSame('releases/'.$first->releaseId, readlink($app->target.'/current'));

        // Rolling back again goes nowhere older than the first release.
        $again = $manager->rollback('testing', null, new DeploymentOptions(force: true));
        $this->assertFalse($again->successful());
        $this->assertStringContainsString('no earlier successful release', (string) $again->error);
    }

    public function test_before_deploy_hooks_do_not_run_for_rollback_or_cleanup(): void
    {
        $counter = $this->temporaryDirectory('hooks').'/before_deploy.log';
        $this->fixtureEnvironment([
            'transfer' => ['archive' => false],
            'hooks' => ['before_deploy' => [['run' => ['sh', '-c', 'echo run >> '.escapeshellarg($counter)]]]],
        ]);
        $manager = $this->app->make(DeploymentManager::class);

        $manager->deploy('testing', new DeploymentOptions(force: true));
        $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($manager->rollback('testing', null, new DeploymentOptions(force: true))->successful());
        $this->assertTrue($manager->cleanup('testing', 0, new DeploymentOptions(force: true))->successful());

        $this->assertSame(2, substr_count((string) file_get_contents($counter), 'run'));
    }

    public function test_a_held_lock_blocks_a_concurrent_deployment(): void
    {
        $app = $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        mkdir($app->target.'/.desk-deploy', 0755, true);
        file_put_contents($app->target.'/.desk-deploy/deploy.lock', json_encode(['id' => 'other', 'owner' => 'ci@runner', 'acquired_at' => time()]));

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::FAILED, $result->status);
        $this->assertStringContainsString('already being deployed', (string) $result->error);
        // The other deployment's lock is untouched.
        $this->assertSame('other', json_decode((string) file_get_contents($app->target.'/.desk-deploy/deploy.lock'), true)['id']);
    }

    public function test_a_stale_lock_is_broken_only_with_force(): void
    {
        $app = $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        mkdir($app->target.'/.desk-deploy', 0755, true);
        file_put_contents($app->target.'/.desk-deploy/deploy.lock', json_encode(['id' => 'old', 'owner' => 'gone', 'acquired_at' => time() - 7200]));

        $manager = $this->app->make(DeploymentManager::class);
        $this->assertFalse($manager->deploy('testing', new DeploymentOptions(force: false))->successful());
        $this->assertTrue($manager->deploy('testing', new DeploymentOptions(force: true))->successful());
    }
}
