<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Drivers\Local\LocalConnection;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Exceptions\ProcessFailedException;
use Atannex\DeskDeploy\Health\HttpHealthCheck;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookManager;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\TestCase;
use Illuminate\Support\Facades\Http;

final class HooksAndHealthTest extends TestCase
{
    public function test_hook_definitions_are_parsed(): void
    {
        config()->set('desk-deploy.environments.production.hooks', [
            'after_activate' => ['php artisan queue:restart', ['run' => ['php', 'artisan', 'horizon:terminate'], 'on_failure' => 'continue', 'timeout' => 30]],
            'before_build' => ['npm', 'run', 'lint'],
            'after_deploy' => [['run' => 'curl -fsS https://example.com/ping && echo ok', 'shell' => true, 'on' => 'local']],
        ]);
        $environment = $this->app->make(ConfigurationRepository::class)->environment('production');
        $hooks = $this->app->make(HookManager::class);

        $activate = $hooks->hooks($environment, HookPoint::AFTER_ACTIVATE);
        $this->assertCount(2, $activate);
        $this->assertSame(['php', 'artisan', 'queue:restart'], $activate[0]->arguments);
        $this->assertSame('remote', $activate[0]->location);
        $this->assertTrue($activate[1]->continueOnFailure);
        $this->assertSame(30, $activate[1]->timeout);

        $build = $hooks->hooks($environment, HookPoint::BEFORE_BUILD);
        $this->assertSame([['npm', 'run', 'lint']], array_map(fn ($h) => $h->arguments, $build));
        $this->assertSame('local', $build[0]->location);

        $deploy = $hooks->hooks($environment, HookPoint::AFTER_DEPLOY);
        $this->assertSame('curl -fsS https://example.com/ping && echo ok', $deploy[0]->shell);
        $this->assertSame([], $hooks->validate($environment));
    }

    public function test_shell_syntax_requires_explicit_opt_in(): void
    {
        config()->set('desk-deploy.environments.production.hooks', ['after_deploy' => ['echo ok && reboot']]);

        $this->expectException(ConfigurationException::class);
        $this->app->make(HookManager::class)->hooks($this->app->make(ConfigurationRepository::class)->environment('production'), HookPoint::AFTER_DEPLOY);
    }

    public function test_hooks_run_with_deployment_variables_and_failure_policies(): void
    {
        $app = $this->fixtureEnvironment(['hooks' => [
            'after_deploy' => [
                ['run' => ['sh', '-c', 'echo "$DESK_DEPLOY_ENVIRONMENT:$DESK_DEPLOY_STRATEGY" > hook.txt']],
                ['run' => ['false'], 'on_failure' => 'continue'],
            ],
            'on_failure' => [['run' => ['false']]],
        ]]);
        mkdir($app->target, 0755, true);

        $context = $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions);
        $context->connection = new LocalConnection($app->target, new SecretRedactor);
        $context->capabilities->set(DeploymentCapability::REMOTE_EXECUTION, true);
        $executor = $this->app->make(HookExecutor::class);

        $executor->run(HookPoint::AFTER_DEPLOY, $context, $app->target);
        $this->assertSame("testing:atomic\n", file_get_contents($app->target.'/hook.txt'));
        $this->assertCount(1, $context->warnings);

        $this->expectException(ProcessFailedException::class);
        $executor->run(HookPoint::ON_FAILURE, $context, $app->target);
    }

    public function test_remote_hooks_are_reported_when_execution_is_unavailable(): void
    {
        $app = $this->fixtureEnvironment(['hooks' => ['after_deploy' => ['php artisan queue:restart']]]);
        mkdir($app->target, 0755, true);
        $context = $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions);
        $context->connection = new LocalConnection($app->target, new SecretRedactor, allowExecution: false);

        $this->app->make(HookExecutor::class)->run(HookPoint::AFTER_DEPLOY, $context, $app->target);

        $this->assertCount(1, $context->skipped);
        $this->assertStringContainsString('queue:restart', $context->skipped[0]->operation);
    }

    public function test_http_health_check_retries_until_healthy(): void
    {
        $this->fixtureEnvironment(['url' => 'https://app.test', 'health_check' => ['url' => '/up', 'retries' => 3, 'interval' => 0, 'expected_content' => 'OK']]);
        Http::fakeSequence('https://app.test/up')->push('down', 503)->push('starting', 200)->push('OK', 200);

        $context = $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions);
        $check = $this->app->make(HttpHealthCheck::class);

        $this->assertSame('https://app.test/up', $check->url($context->environment));
        $result = $check->check($context);

        $this->assertFalse($result->failed(), $result->message);
        Http::assertSentCount(3);
    }

    public function test_http_health_check_fails_after_retries(): void
    {
        $this->fixtureEnvironment(['health_check' => ['url' => 'https://app.test/health', 'retries' => 2, 'interval' => 0]]);
        Http::fake(['*' => Http::response('error', 500)]);

        $context = $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions);
        $result = $this->app->make(HttpHealthCheck::class)->check($context);

        $this->assertTrue($result->failed());
        $this->assertStringContainsString('HTTP 500 (expected 200)', $result->message);
        Http::assertSentCount(2);
    }
}
