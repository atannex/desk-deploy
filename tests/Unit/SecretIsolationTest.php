<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Drivers\Local\LocalConnection;
use Atannex\DeskDeploy\Process\ChildEnvironment;
use Atannex\DeskDeploy\Process\ProcessRunner;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\TestCase;

class SecretIsolationTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['DESK_DEPLOY_PASSWORD'], $_ENV['APP_DB_SECRET_FIXTURE']);
        ChildEnvironment::flush();

        parent::tearDown();
    }

    public function test_child_processes_do_not_inherit_deployment_credentials_or_application_env(): void
    {
        $directory = $this->temporaryDirectory('env');
        file_put_contents($directory.'/.env', "APP_DB_SECRET_FIXTURE=from-dotenv\n");
        $this->app->useEnvironmentPath($directory);
        ChildEnvironment::flush();

        // Symfony Process inherits $_ENV, which is where dotenv and CI secrets end up.
        $_ENV['DESK_DEPLOY_PASSWORD'] = 'ci-password-value';
        $_ENV['APP_DB_SECRET_FIXTURE'] = 'database-password-value';

        $local = $this->app->make(ProcessRunner::class)->run(['env'], null, ['CI' => '1']);
        $target = (new LocalConnection($directory, new SecretRedactor))->execute(RemoteCommand::make(['env'], $directory));

        foreach ([$local->output, $target->output] as $output) {
            $this->assertStringNotContainsString('DESK_DEPLOY_PASSWORD', $output);
            $this->assertStringNotContainsString('APP_DB_SECRET_FIXTURE', $output);
            $this->assertStringContainsString('PATH=', $output);
        }

        $this->assertStringContainsString('CI=1', $local->output);
    }

    public function test_warnings_and_skipped_operations_are_redacted_before_they_are_stored(): void
    {
        $this->fixtureEnvironment(['connection' => ['password' => 'hunter2-secret-value']]);
        $context = $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions);

        $context->warn('Could not reach server with hunter2-secret-value');
        $context->skip('migrations', 'failed with hunter2-secret-value', 'retry using hunter2-secret-value');

        $this->assertStringNotContainsString('hunter2-secret-value', $context->warnings[0]);
        $this->assertStringNotContainsString('hunter2-secret-value', $context->skipped[0]->reason);
        $this->assertStringNotContainsString('hunter2-secret-value', (string) $context->skipped[0]->manualAction);
    }

    public function test_servers_command_masks_credentials_in_urls(): void
    {
        $this->fixtureEnvironment(['url' => 'https://admin:basic-auth-pass@staging.example.com']);

        $this->artisan('deploy:servers')
            ->doesntExpectOutputToContain('basic-auth-pass')
            ->assertSuccessful();
    }
}
