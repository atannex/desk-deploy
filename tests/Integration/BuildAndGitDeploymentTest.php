<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Integration;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\Fixtures\FixtureApplication;
use Atannex\DeskDeploy\Tests\TestCase;
use Psr\Log\NullLogger;

final class BuildAndGitDeploymentTest extends TestCase
{
    private function logger(): DeploymentLogger
    {
        return new DeploymentLogger(new NullLogger, new SecretRedactor);
    }

    public function test_local_build_runs_in_an_isolated_workspace(): void
    {
        $app = $this->fixtureEnvironment(['build' => ['mode' => 'local', 'node' => ['enabled' => false]]]);
        unlink($app->path.'/vendor/autoload.php');
        config()->set('desk-deploy.build.php.command', $app->fakeComposer());

        $builds = $this->app->make(BuildManager::class);
        $environment = $this->app->make(ConfigurationRepository::class)->environment('testing');
        $build = $builds->build($environment, BuildMode::LOCAL, $this->logger(), 'unit');

        $this->assertNotSame($app->path, $build->directory);
        $this->assertFileExists($build->directory.'/vendor/autoload.php');
        $this->assertStringContainsString('install --no-dev', (string) file_get_contents($build->directory.'/composer.log'));
        $this->assertFileDoesNotExist($build->directory.'/.env');
        $this->assertFileDoesNotExist($build->directory.'/node_modules/pkg/index.js');
        // The developer's project is never modified.
        $this->assertFileDoesNotExist($app->path.'/vendor/autoload.php');
        $this->assertFileDoesNotExist($app->path.'/composer.log');

        $packaged = $builds->package($build, $environment, $this->temporaryDirectory('out').'/app.zip');
        $this->assertFileExists($packaged->artifactPath.'.sha256');
        $this->assertSame(hash_file('sha256', (string) $packaged->artifactPath), $packaged->checksum);
    }

    public function test_build_from_a_git_commit_ignores_uncommitted_changes(): void
    {
        $app = $this->fixtureEnvironment(['build' => ['mode' => 'local', 'node' => ['enabled' => false]]]);
        config()->set('desk-deploy.build.php.command', $app->fakeComposer());
        $commit = $app->initGit();
        file_put_contents($app->path.'/routes/web.php', '<?php // uncommitted');

        $environment = $this->app->make(ConfigurationRepository::class)->environment('testing');
        $build = $this->app->make(BuildManager::class)->build($environment, BuildMode::LOCAL, $this->logger(), 'git', $commit);

        $this->assertSame($commit, $build->commit);
        $this->assertSame("<?php\n", file_get_contents($build->directory.'/routes/web.php'));
    }

    public function test_artifact_deployment_verifies_the_checksum(): void
    {
        $app = $this->fixtureEnvironment(['transfer' => ['archive' => false]]);
        $artifact = $this->temporaryDirectory('artifact').'/app.zip';
        $this->artisan('deploy:build', ['environment' => 'testing', '--mode' => 'ci', '--output' => $artifact])->assertSuccessful();

        $manager = $this->app->make(DeploymentManager::class);
        $result = $manager->deploy('testing', new DeploymentOptions(force: true, buildMode: 'artifact', artifact: $artifact));
        $this->assertTrue($result->successful(), (string) $result->error);
        $this->assertFileExists($app->target.'/current/app/Models/User.php');

        file_put_contents($artifact.'.sha256', str_repeat('0', 64));
        $tampered = $manager->deploy('testing', new DeploymentOptions(force: true, buildMode: 'artifact', artifact: $artifact));
        $this->assertSame(DeploymentStatus::FAILED, $tampered->status);
        $this->assertStringContainsString('Checksum mismatch', (string) $tampered->error);
    }

    public function test_git_strategy_deploys_commits_and_rolls_back(): void
    {
        $app = $this->fixtureEnvironment([
            'strategy' => 'git',
            'build' => ['mode' => 'remote'],
            'shared' => ['env_file' => '.env.production'],
        ]);
        config()->set('desk-deploy.environments.testing.composer', $app->fakeComposer());
        $first = $app->initGit();
        config()->set('desk-deploy.environments.testing.git', ['repository' => $app->path, 'branch' => 'main', 'remote' => 'origin']);

        $manager = $this->app->make(DeploymentManager::class);
        $one = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertSame(DeploymentStatus::SUCCEEDED, $one->status, (string) $one->error.' '.implode('|', $one->warnings));
        $this->assertSame($first, $one->commit);
        $this->assertFileExists($app->target.'/vendor/autoload.php');
        $this->assertContains('migrate --force', FixtureApplication::artisanCalls($app->target));

        $second = $app->commit('routes/web.php', "<?php\n// v2\n");
        $two = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertSame($second, $two->commit, (string) $two->error);
        $this->assertSame("<?php\n// v2\n", file_get_contents($app->target.'/routes/web.php'));

        $rollback = $manager->rollback('testing', null, new DeploymentOptions(force: true));
        $this->assertTrue($rollback->successful(), (string) $rollback->error);
        $this->assertSame("<?php\n", file_get_contents($app->target.'/routes/web.php'));

        // Local edits on the server are never discarded silently.
        file_put_contents($app->target.'/routes/web.php', '<?php // hotfix on server');
        $three = $manager->deploy('testing', new DeploymentOptions(force: true));
        $this->assertSame(DeploymentStatus::FAILED, $three->status);
        $this->assertStringContainsString('uncommitted change', (string) $three->error);
        $this->assertSame('<?php // hotfix on server', file_get_contents($app->target.'/routes/web.php'));
    }
}
