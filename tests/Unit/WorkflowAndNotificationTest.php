<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentResult;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Events\DeploymentCompleted;
use Atannex\DeskDeploy\Exceptions\WorkflowGenerationException;
use Atannex\DeskDeploy\GitHub\WorkflowGenerator;
use Atannex\DeskDeploy\GitHub\WorkflowOptions;
use Atannex\DeskDeploy\GitHub\WorkflowTemplate;
use Atannex\DeskDeploy\Tests\TestCase;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

final class WorkflowAndNotificationTest extends TestCase
{
    /**
     * @return array<string, array{0: WorkflowTemplate, 1: ?string, 2: bool}>
     */
    public static function workflows(): array
    {
        return [
            'ssh with npm and tests' => [WorkflowTemplate::SSH, 'npm', true],
            'sftp with pnpm' => [WorkflowTemplate::SFTP, 'pnpm', false],
            'artifact with bun' => [WorkflowTemplate::ARTIFACT, 'bun', true],
            'artifact without node' => [WorkflowTemplate::ARTIFACT, null, false],
        ];
    }

    #[DataProvider('workflows')]
    public function test_generates_valid_workflows(WorkflowTemplate $template, ?string $manager, bool $tests): void
    {
        $generator = new WorkflowGenerator;
        $secrets = $generator->secretsFor(new EnvironmentConfiguration('production', ['driver' => 'ssh']), 'DESK_DEPLOY_');
        $yaml = $generator->generate(new WorkflowOptions('production', $template, 'main', '8.3', $manager, $tests, $secrets));
        $data = Yaml::parse($yaml);

        $this->assertSame(['main'], $data['on']['push']['branches'] ?? $data[true]['push']['branches']);
        $this->assertArrayHasKey('workflow_dispatch', $data['on'] ?? $data[true]);
        $this->assertSame($tests, isset($data['jobs']['tests']));

        $deploy = end($data['jobs']['deploy']['steps']);
        $this->assertStringContainsString('php artisan deploy production', $deploy['run']);
        $this->assertSame('${{ secrets.DESK_DEPLOY_PRIVATE_KEY }}', $deploy['env']['DESK_DEPLOY_PRIVATE_KEY']);
        $this->assertStringNotContainsString('__', $yaml);

        if ($manager !== null) {
            $this->assertStringContainsString($manager === 'npm' ? 'npm ci' : $manager.' install --frozen-lockfile', $yaml);
        }
    }

    public function test_rejects_unsafe_values(): void
    {
        $this->expectException(WorkflowGenerationException::class);
        (new WorkflowGenerator)->generate(new WorkflowOptions("prod'; echo pwned", WorkflowTemplate::SSH));
    }

    public function test_git_strategy_workflow_deploys_without_a_build_mode(): void
    {
        $generator = new WorkflowGenerator;
        $environment = new EnvironmentConfiguration('production', ['driver' => 'ssh', 'strategy' => 'git', 'path' => '/srv/app', 'git' => ['branch' => 'main']]);
        $yaml = $generator->generate(new WorkflowOptions(
            'production',
            WorkflowTemplate::GIT,
            packageManager: 'npm',
            secrets: $generator->secretsFor($environment, 'DESK_DEPLOY_'),
            variables: $generator->variablesFor($environment, 'DESK_DEPLOY_'),
            strategy: 'git',
        ));
        $data = Yaml::parse($yaml);

        $deploy = end($data['jobs']['deploy']['steps']);
        $this->assertStringContainsString('php artisan deploy production', $deploy['run']);
        $this->assertStringNotContainsString('--build', $yaml);
        $this->assertStringNotContainsString('deploy:build', $yaml);
        $this->assertStringNotContainsString('npm', $yaml);
        $this->assertStringContainsString('--commit="$GITHUB_SHA"', $deploy['run']);
        $this->assertSame('git', $deploy['env']['DESK_DEPLOY_STRATEGY']);
        $this->assertSame('main', $deploy['env']['DESK_DEPLOY_GIT_BRANCH']);
    }

    public function test_git_strategy_is_refused_for_build_templates(): void
    {
        $this->expectException(WorkflowGenerationException::class);
        $this->expectExceptionMessage('git');

        (new WorkflowGenerator)->generate(new WorkflowOptions('production', WorkflowTemplate::SSH, strategy: 'git'));
    }

    public function test_ssh_secrets_include_the_password(): void
    {
        $secrets = (new WorkflowGenerator)->secretsFor(new EnvironmentConfiguration('production', ['driver' => 'ssh']), 'DESK_DEPLOY_');

        $this->assertContains('DESK_DEPLOY_PASSWORD', $secrets);
        $this->assertContains('DESK_DEPLOY_PRIVATE_KEY', $secrets);
    }

    public function test_missing_port_secret_falls_back_to_the_configured_port(): void
    {
        $generator = new WorkflowGenerator;
        $environment = new EnvironmentConfiguration('production', ['driver' => 'ftps', 'connection' => ['port' => 0]]);
        $yaml = $generator->generate(new WorkflowOptions(
            'production',
            WorkflowTemplate::SFTP,
            secrets: $generator->secretsFor($environment, 'DESK_DEPLOY_'),
            secretDefaults: $generator->secretDefaultsFor($environment, 'DESK_DEPLOY_'),
        ));

        $this->assertStringContainsString("DESK_DEPLOY_PORT: \${{ secrets.DESK_DEPLOY_PORT || '21' }}", $yaml);
        $this->assertSame(['DESK_DEPLOY_PORT' => '2222'], $generator->secretDefaultsFor(new EnvironmentConfiguration('p', ['driver' => 'ssh', 'connection' => ['port' => 2222]]), 'DESK_DEPLOY_'));
    }

    public function test_empty_port_variable_falls_back_to_the_default_port(): void
    {
        $_ENV['DESK_DEPLOY_PORT'] = $_SERVER['DESK_DEPLOY_PORT'] = '';
        putenv('DESK_DEPLOY_PORT=');

        try {
            $config = require __DIR__.'/../../config/desk-deploy.php';
        } finally {
            unset($_ENV['DESK_DEPLOY_PORT'], $_SERVER['DESK_DEPLOY_PORT']);
            putenv('DESK_DEPLOY_PORT');
        }

        $this->assertSame(22, $config['environments']['production']['connection']['port']);
    }

    public function test_non_secret_settings_are_exported_as_plain_values(): void
    {
        $generator = new WorkflowGenerator;
        $environment = new EnvironmentConfiguration('production', [
            'driver' => 'sftp', 'strategy' => 'in_place', 'path' => '/home/acme/app', 'public_path' => '/home/acme/public_html',
            'url' => 'https://acme.example.com', 'health_check' => ['url' => '/up'], 'build' => ['mode' => 'local'],
            'connection' => ['host' => 'secret-host.example.com', 'password' => 'hunter2'],
        ]);
        $variables = $generator->variablesFor($environment, 'DESK_DEPLOY_');

        $this->assertSame([
            'DESK_DEPLOY_DRIVER' => 'sftp',
            'DESK_DEPLOY_STRATEGY' => 'in_place',
            'DESK_DEPLOY_PATH' => '/home/acme/app',
            'DESK_DEPLOY_PUBLIC_PATH' => '/home/acme/public_html',
            'DESK_DEPLOY_URL' => 'https://acme.example.com',
            'DESK_DEPLOY_HEALTH_URL' => '/up',
            'DESK_DEPLOY_BUILD' => 'local',
        ], $variables);

        $secrets = $generator->secretsFor($environment, 'DESK_DEPLOY_');
        $yaml = $generator->generate(new WorkflowOptions('production', WorkflowTemplate::SFTP, secrets: $secrets, variables: $variables));
        $deploy = end(Yaml::parse($yaml)['jobs']['deploy']['steps']);

        $this->assertSame('/home/acme/public_html', $deploy['env']['DESK_DEPLOY_PUBLIC_PATH']);
        $this->assertSame('/up', $deploy['env']['DESK_DEPLOY_HEALTH_URL']);
        $this->assertSame('${{ secrets.DESK_DEPLOY_HOST }}', $deploy['env']['DESK_DEPLOY_HOST']);
        $this->assertStringNotContainsString('hunter2', $yaml);
        $this->assertStringNotContainsString('secret-host', $yaml);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: list<string>}>
     */
    public static function unsafeVariables(): array
    {
        return [
            'secret-looking name' => [['DESK_DEPLOY_PASSWORD' => 'x'], []],
            'name that is also a secret' => [['DESK_DEPLOY_HOST' => 'x'], ['DESK_DEPLOY_HOST']],
            'expression injection' => [['DESK_DEPLOY_PATH' => '${{ secrets.OTHER }}'], []],
            'multi-line value' => [['DESK_DEPLOY_PATH' => "/a\n/b"], []],
            'credentials in a URL' => [['DESK_DEPLOY_URL' => 'https://user:pw@example.com'], []],
        ];
    }

    /**
     * @param  array<string, string>  $variables
     * @param  list<string>  $secrets
     */
    #[DataProvider('unsafeVariables')]
    public function test_rejects_unsafe_plain_variables(array $variables, array $secrets): void
    {
        $this->expectException(WorkflowGenerationException::class);

        (new WorkflowGenerator)->generate(new WorkflowOptions('production', WorkflowTemplate::SSH, secrets: $secrets, variables: $variables));
    }

    public function test_artifact_build_uses_the_target_environment(): void
    {
        $yaml = (new WorkflowGenerator)->generate(new WorkflowOptions('staging', WorkflowTemplate::ARTIFACT));

        $this->assertStringContainsString('php artisan deploy:build staging --mode=ci', $yaml);
    }

    public function test_node_steps_use_the_configured_commands(): void
    {
        $yaml = (new WorkflowGenerator)->generate(new WorkflowOptions(
            'production',
            WorkflowTemplate::SSH,
            packageManager: 'yarn',
            installCommand: ['yarn', 'install', '--immutable'],
            buildCommand: ['yarn', 'run', 'build:production', '--mode', 'with space'],
        ));
        $steps = array_column(Yaml::parse($yaml)['jobs']['deploy']['steps'], 'run', 'name');

        $this->assertSame('yarn install --immutable', $steps['Install frontend dependencies']);
        $this->assertSame("yarn run build:production --mode 'with space'", $steps['Build frontend assets']);
        $this->assertStringNotContainsString('yarn run build'."\n", $yaml);
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function unsafeNodeCommands(): array
    {
        return [
            'expression injection' => [['npm', 'run', '${{ github.event.head_commit.message }}']],
            'new line' => [['npm', "run\nbuild"]],
            'unsafe executable' => [['npm;curl', 'run']],
            'empty' => [[]],
        ];
    }

    /**
     * @param  list<string>  $command
     */
    #[DataProvider('unsafeNodeCommands')]
    public function test_rejects_unsafe_node_commands(array $command): void
    {
        $this->expectException(WorkflowGenerationException::class);

        (new WorkflowGenerator)->generate(new WorkflowOptions('production', WorkflowTemplate::SSH, packageManager: 'npm', buildCommand: $command));
    }

    public function test_checkouts_do_not_persist_the_github_token(): void
    {
        foreach (WorkflowTemplate::cases() as $template) {
            $data = Yaml::parse((new WorkflowGenerator)->generate(new WorkflowOptions('production', $template, runTests: true, strategy: $template === WorkflowTemplate::GIT ? 'git' : null)));

            foreach ($data['jobs'] as $job) {
                foreach ($job['steps'] as $step) {
                    if (str_starts_with((string) ($step['uses'] ?? ''), 'actions/checkout@')) {
                        $this->assertFalse($step['with']['persist-credentials'] ?? true, $template->value);
                    }
                }
            }
        }
    }

    public function test_webhook_notification_is_sent_for_completed_deployments(): void
    {
        config()->set('desk-deploy.notifications.webhook_url', 'https://hooks.example.com/deploy');
        Http::fake(['*' => Http::response('ok')]);

        $result = new DeploymentResult('id1', 'deploy', 'production', 'ssh', 'atomic', 'local', DeploymentStatus::SUCCEEDED, new DateTimeImmutable('-90 seconds'), new DateTimeImmutable, '20261121180000');
        event(new DeploymentCompleted($result));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://hooks.example.com/deploy'
            && str_contains((string) $request['text'], 'production: Deployment successful — release 20261121180000')
            && $request['deployment']['status'] === 'succeeded');
    }

    public function test_webhook_failures_never_break_deployments(): void
    {
        config()->set('desk-deploy.notifications.webhook_url', 'https://hooks.example.com/deploy');
        Http::fake(['*' => Http::response('nope', 500)]);

        event(new DeploymentCompleted(new DeploymentResult('id', 'deploy', 'production', 'ssh', 'atomic', 'local', DeploymentStatus::SUCCEEDED, new DateTimeImmutable, new DateTimeImmutable)));

        Http::assertSentCount(1);
    }

    public function test_webhook_failure_logs_never_contain_the_webhook_url(): void
    {
        $url = 'https://hooks.example.com/services/T000/B000/s3cr3tW3bh00kT0k3n';
        config()->set('desk-deploy.notifications.webhook_url', $url);
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host for '.$url));
        Log::spy();

        event(new DeploymentCompleted(new DeploymentResult('id', 'deploy', 'production', 'ssh', 'atomic', 'local', DeploymentStatus::SUCCEEDED, new DateTimeImmutable, new DateTimeImmutable)));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'webhook notification failed')
            && ! str_contains($message, 's3cr3tW3bh00kT0k3n'));
    }
}
