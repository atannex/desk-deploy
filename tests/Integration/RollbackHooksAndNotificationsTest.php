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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression tests for rollbacks, hooks that fail after activation, rollback
 * hooks, notifications and redaction.
 */
final class RollbackHooksAndNotificationsTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function postActivationHooks(): array
    {
        return ['after_activate' => ['after_activate'], 'after_health_check' => ['after_health_check'], 'after_deploy' => ['after_deploy']];
    }

    #[DataProvider('postActivationHooks')]
    public function test_an_aborting_hook_after_activation_restores_the_previous_atomic_release(string $point): void
    {
        $flag = $this->temporaryDirectory('flag').'/fail';
        // keep = 1 so that pruning would remove the previous release if it ran before after_deploy.
        $app = $this->fixtureEnvironment([
            'transfer' => ['archive' => false],
            'releases' => ['keep' => 1],
            'hooks' => [$point => [['run' => ['sh', '-c', 'test ! -e '.escapeshellarg($flag)]]]],
        ]);
        Event::fake([DeploymentRolledBack::class, DeploymentFailed::class]);
        $manager = $this->app->make(DeploymentManager::class);
        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($first->successful(), (string) $first->error);

        touch($flag);
        $second = $manager->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::ROLLED_BACK, $second->status, (string) $second->error.' | '.implode(' | ', $second->warnings));
        $this->assertSame($first->releaseId, $second->rolledBackTo);
        $this->assertSame('releases/'.$first->releaseId, readlink($app->target.'/current'));
        Event::assertDispatched(DeploymentRolledBack::class, fn (DeploymentRolledBack $e): bool => $e->automatic && $e->toRelease === $first->releaseId);
        Event::assertDispatched(DeploymentFailed::class);

        $metadata = json_decode((string) file_get_contents($app->target.'/.desk-deploy/releases.json'), true);
        $this->assertSame($first->releaseId, $metadata['active']);
        $statuses = array_column($metadata['releases'], 'status', 'id');
        $this->assertSame('failed', $statuses[$second->releaseId]);
    }

    public function test_an_aborting_hook_after_activation_leaves_the_release_live_when_automatic_rollback_is_disabled(): void
    {
        $flag = $this->temporaryDirectory('flag').'/fail';
        $app = $this->fixtureEnvironment([
            'transfer' => ['archive' => false],
            'rollback' => ['automatic' => false],
            'hooks' => ['after_activate' => [['run' => ['sh', '-c', 'test ! -e '.escapeshellarg($flag)]]]],
        ]);
        $manager = $this->app->make(DeploymentManager::class);
        $this->assertTrue($manager->deploy('testing', new DeploymentOptions(force: true))->successful());

        touch($flag);
        $second = $manager->deploy('testing', new DeploymentOptions(force: true));

        $this->assertSame(DeploymentStatus::FAILED, $second->status);
        $this->assertSame('releases/'.$second->releaseId, readlink($app->target.'/current'));
        $this->assertNotEmpty(array_filter($second->warnings, fn (string $w): bool => str_contains($w, 'remains active')));
    }

    public function test_automatic_rollback_runs_rollback_hooks_and_survives_their_failure(): void
    {
        $log = $this->temporaryDirectory('hooks').'/rollback.log';
        $app = $this->fixtureEnvironment([
            'transfer' => ['archive' => false],
            'hooks' => [
                'before_rollback' => [
                    ['run' => ['sh', '-c', 'echo "before:$DESK_DEPLOY_ROLLBACK_AUTOMATIC:$DESK_DEPLOY_ROLLBACK_TO" >> '.escapeshellarg($log)]],
                    ['run' => ['false']],
                ],
                'after_rollback' => [['run' => ['sh', '-c', 'echo "after:$(basename "$(pwd -P)")" >> '.escapeshellarg($log)]]],
            ],
        ]);
        $manager = $this->app->make(DeploymentManager::class);
        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertTrue($first->successful());

        $_ENV['FIXTURE_ARTISAN_FAIL'] = '--version';

        try {
            $second = $manager->deploy('testing', new DeploymentOptions(force: true));
        } finally {
            unset($_ENV['FIXTURE_ARTISAN_FAIL']);
        }

        $this->assertSame(DeploymentStatus::ROLLED_BACK, $second->status);
        $this->assertSame('releases/'.$first->releaseId, readlink($app->target.'/current'));
        $this->assertSame("before:1:{$first->releaseId}\nafter:{$first->releaseId}\n", file_get_contents($log));
        $this->assertNotEmpty(array_filter($second->warnings, fn (string $w): bool => str_contains($w, 'before_rollback hook failed')));
    }

    public function test_manual_rollbacks_dispatch_completion_events_and_notify_the_webhook(): void
    {
        $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        $manager = $this->app->make(DeploymentManager::class);
        $first = $manager->deploy('testing', new DeploymentOptions(force: true));
        $manager->deploy('testing', new DeploymentOptions(force: true));

        config()->set('desk-deploy.notifications.webhook_url', 'https://hooks.example.com/deploy');
        Http::fake(['*' => Http::response('ok')]);
        $completed = [];
        $failed = [];
        Event::listen(DeploymentCompleted::class, function (DeploymentCompleted $e) use (&$completed): void {
            $completed[] = $e;
        });
        Event::listen(DeploymentFailed::class, function (DeploymentFailed $e) use (&$failed): void {
            $failed[] = $e;
        });

        $rollback = $manager->rollback('testing', null, new DeploymentOptions(force: true));
        $this->assertTrue($rollback->successful(), (string) $rollback->error);
        $this->assertCount(1, $completed);
        $this->assertSame('rollback', $completed[0]->result->type);
        Http::assertSent(fn (Request $request): bool => $request['deployment']['type'] === 'rollback'
            && $request['deployment']['release'] === $first->releaseId
            && str_contains((string) $request['text'], 'Rollback'));

        $again = $manager->rollback('testing', null, new DeploymentOptions(force: true));
        $this->assertFalse($again->successful());
        $this->assertCount(1, $failed);
        $this->assertSame('rollback', $failed[0]->result->type);
        Http::assertSentCount(2);
    }

    public function test_on_failure_hooks_run_when_a_manual_rollback_fails(): void
    {
        $log = $this->temporaryDirectory('hooks').'/failure.log';
        $this->fixtureEnvironment([
            'transfer' => ['archive' => false],
            'hooks' => ['on_failure' => [['run' => ['sh', '-c', 'echo failed >> '.escapeshellarg($log)]]]],
        ]);
        $manager = $this->app->make(DeploymentManager::class);
        $this->assertTrue($manager->deploy('testing', new DeploymentOptions(force: true))->successful());

        $rollback = $manager->rollback('testing', null, new DeploymentOptions(force: true));

        $this->assertFalse($rollback->successful());
        $this->assertSame("failed\n", @file_get_contents($log));
    }

    public function test_in_place_rollback_hint_does_not_require_build_source(): void
    {
        $this->fixtureEnvironment(['strategy' => 'in_place', 'transfer' => ['archive' => false]]);

        $result = $this->app->make(DeploymentManager::class)->rollback('testing', null, new DeploymentOptions(force: true));

        $this->assertFalse($result->successful());
        $this->assertStringContainsString('--commit=<sha>', (string) $result->error);
        $this->assertStringNotContainsString('build.source', (string) $result->error);
    }

    public function test_git_rollback_uses_maintenance_mode_like_a_deployment(): void
    {
        $app = $this->fixtureEnvironment([
            'strategy' => 'git',
            'build' => ['mode' => 'remote'],
            'shared' => ['env_file' => '.env.production'],
            'maintenance' => ['enabled' => true],
        ]);
        config()->set('desk-deploy.environments.testing.composer', $app->fakeComposer());
        $app->initGit();
        config()->set('desk-deploy.environments.testing.git', ['repository' => $app->path, 'branch' => 'main', 'remote' => 'origin']);

        $manager = $this->app->make(DeploymentManager::class);
        $this->assertTrue($manager->deploy('testing', new DeploymentOptions(force: true))->successful());
        $app->commit('routes/web.php', "<?php\n// v2\n");
        $this->assertTrue($manager->deploy('testing', new DeploymentOptions(force: true))->successful());
        file_put_contents($app->target.'/artisan.log', '');

        $rollback = $manager->rollback('testing', null, new DeploymentOptions(force: true));

        $this->assertTrue($rollback->successful(), (string) $rollback->error);
        $calls = FixtureApplication::artisanCalls($app->target);
        $this->assertSame('down', explode(' ', $calls[0])[0], implode(' | ', $calls));
        $this->assertContains('up', $calls);
        $this->assertLessThan(array_search('--version --no-interaction', $calls, true), array_search('up', $calls, true));
        $this->assertFileDoesNotExist($app->target.'/storage/framework/down');
    }

    public function test_hook_failure_warnings_are_redacted(): void
    {
        $this->fixtureEnvironment([
            'transfer' => ['archive' => false],
            'hooks' => ['after_deploy' => [['run' => ['sh', '-c', 'echo "password=hunter2-very-secret" >&2; exit 1'], 'on_failure' => 'continue']]],
        ]);

        $result = $this->app->make(DeploymentManager::class)->deploy('testing', new DeploymentOptions(force: true));

        $this->assertNotEmpty($result->warnings);
        $this->assertStringNotContainsString('hunter2-very-secret', implode("\n", $result->warnings));
    }
}
