<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Checks\DiagnosticContext;
use Atannex\DeskDeploy\Checks\PreflightManager;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\ConfigurationValidator;
use Atannex\DeskDeploy\Configuration\EnvironmentWriter;
use Atannex\DeskDeploy\Contracts\HealthCheckInterface;
use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Facade\DeskDeploy;
use Atannex\DeskDeploy\Health\HealthCheckRunner;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

final class ConfigurationSafetyTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $environment
     * @return list<string>
     */
    private function errors(array $environment): array
    {
        config()->set('desk-deploy.environments.check', $environment + ['driver' => 'local', 'strategy' => 'in_place']);
        $repository = $this->app->make(ConfigurationRepository::class);

        return $this->app->make(ConfigurationValidator::class)->validate($repository->environment('check'))->errors;
    }

    public function test_application_path_must_not_be_inside_the_public_path(): void
    {
        $errors = $this->errors(['path' => '/home/user/public_html/app', 'public_path' => '/home/user/public_html']);
        $this->assertNotEmpty(array_filter($errors, static fn (string $e): bool => str_contains($e, 'outside "public_path"')), implode("\n", $errors));

        $errors = $this->errors(['path' => '/home/user/app', 'public_path' => '/home/user/app/public_html']);
        $this->assertNotEmpty(array_filter($errors, static fn (string $e): bool => str_contains($e, 'must not be inside "path"')), implode("\n", $errors));

        $errors = $this->errors(['path' => '/home/user/app', 'public_path' => '/home/user/app']);
        $this->assertNotEmpty(array_filter($errors, static fn (string $e): bool => str_contains($e, 'must be different')), implode("\n", $errors));

        $this->assertSame([], array_values(array_filter(
            $this->errors(['path' => '/home/user/app', 'public_path' => '/home/user/public_html']),
            static fn (string $e): bool => str_contains($e, 'public_path'),
        )));
        // Sibling directories that merely share a prefix are fine.
        $this->assertSame([], array_values(array_filter(
            $this->errors(['path' => '/home/user/public_html_app', 'public_path' => '/home/user/public_html']),
            static fn (string $e): bool => str_contains($e, 'public_path'),
        )));
    }

    public function test_private_key_paths_are_not_registered_as_secrets(): void
    {
        $redactor = new SecretRedactor;
        $redactor->registerFromConfig(['connection' => [
            'private_key' => '/home/deploy/.ssh/id_ed25519',
            'passphrase' => 'key-phrase-123',
            'password' => 'p@ssw0rd!',
        ]]);

        $this->assertSame('Private key file [/home/deploy/.ssh/id_ed25519] does not exist.', $redactor->redact('Private key file [/home/deploy/.ssh/id_ed25519] does not exist.'));
        $this->assertSame('******** ********', $redactor->redact('key-phrase-123 p@ssw0rd!'));

        $material = "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ\n-----END OPENSSH PRIVATE KEY-----";
        $inline = new SecretRedactor;
        $inline->registerFromConfig(['connection' => ['private_key' => $material]]);
        $this->assertStringNotContainsString('b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ', $inline->redact('line b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ'));
    }

    public function test_validate_command_redacts_secrets(): void
    {
        config()->set('desk-deploy.environments.check', [
            'driver' => 'local',
            'strategy' => 'in_place',
            'path' => '/tmp/desk-deploy-check',
            'connection' => ['password' => 'Sup3rS3cretValue'],
            'health_check' => ['enabled' => true, 'url' => 'not a url Sup3rS3cretValue'],
        ]);

        $this->artisan('deploy:validate', ['environment' => 'check'])
            ->doesntExpectOutputToContain('Sup3rS3cretValue')
            ->assertFailed();
    }

    public function test_preflight_and_health_check_additions_survive_resolution(): void
    {
        $check = new class implements PreflightCheck
        {
            public function name(): string
            {
                return 'custom';
            }

            public function run(DiagnosticContext $context): ?CheckResult
            {
                return null;
            }
        };
        $this->app->instance($check::class, $check);
        $this->app->make(PreflightManager::class)->add($check::class);
        $this->assertSame($this->app->make(PreflightManager::class), $this->app->make(PreflightManager::class));

        $health = new class implements HealthCheckInterface
        {
            public function name(): string
            {
                return 'custom';
            }

            public function applies(DeploymentContext $context): bool
            {
                return false;
            }

            public function check(DeploymentContext $context): CheckResult
            {
                return CheckResult::pass('custom', 'ok');
            }
        };
        $this->app->make(HealthCheckRunner::class)->add($health);
        $this->assertSame($this->app->make(HealthCheckRunner::class), $this->app->make(HealthCheckRunner::class));
    }

    public function test_facade_docblock_matches_the_manager(): void
    {
        $doc = (string) (new ReflectionClass(DeskDeploy::class))->getDocComment();

        foreach ((new ReflectionClass(DeploymentManager::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->isStatic()) {
                continue;
            }

            $this->assertMatchesRegularExpression('/@method static \S+ '.$method->getName().'\(/', $doc, $method->getName().' is missing from the facade docblock.');
            preg_match('/@method static \S+ '.$method->getName().'\((.*)\)\s*$/m', $doc, $match);

            foreach ($method->getParameters() as $parameter) {
                $this->assertStringContainsString('$'.$parameter->getName(), $match[1] ?? '', sprintf('%s() parameter $%s is missing from the facade docblock.', $method->getName(), $parameter->getName()));
            }

            $type = $method->getReturnType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                $this->assertMatchesRegularExpression('/@method static \\\\?'.preg_quote(ltrim($type->getName(), '\\'), '/').' '.$method->getName().'\(/', $doc);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $environment
     * @return list<string>
     */
    private function warnings(array $environment): array
    {
        config()->set('desk-deploy.environments.check', $environment + ['driver' => 'local', 'strategy' => 'in_place', 'path' => '/tmp/desk-deploy-check']);
        $repository = $this->app->make(ConfigurationRepository::class);

        return $this->app->make(ConfigurationValidator::class)->validate($repository->environment('check'))->warnings;
    }

    public function test_git_repository_credentials_are_registered_and_warned_about(): void
    {
        $warnings = $this->warnings(['strategy' => 'git', 'git' => ['repository' => 'https://bot:ghp_repoTokenValue123@github.com/acme/app.git', 'branch' => 'main']]);

        $this->assertNotEmpty(array_filter($warnings, static fn (string $w): bool => str_contains($w, 'deploy key')), implode("\n", $warnings));
        $redactor = $this->app->make(SecretRedactor::class);
        $this->assertStringNotContainsString('ghp_repoTokenValue123', $redactor->redact('token ghp_repoTokenValue123 leaked'));
    }

    public function test_passwords_too_short_to_mask_are_warned_about(): void
    {
        $warnings = $this->warnings(['connection' => ['password' => 'abc']]);

        $this->assertNotEmpty(array_filter($warnings, static fn (string $w): bool => str_contains($w, 'too short')), implode("\n", $warnings));
    }

    public function test_local_storage_is_private(): void
    {
        $base = sys_get_temp_dir().'/desk-deploy-storage-'.bin2hex(random_bytes(4));
        config()->set('desk-deploy.storage_path', $base);

        try {
            $this->app->make(ConfigurationRepository::class)->ensureStorage();
            $this->assertSame(0700, fileperms($base) & 0777);
        } finally {
            @unlink($base.'/.gitignore');
            @rmdir($base);
        }
    }

    public function test_environment_writer_snippet_handles_empty_ports_and_git(): void
    {
        $writer = $this->app->make(EnvironmentWriter::class);
        $snippet = $writer->snippet('staging', [
            'driver' => 'ssh', 'strategy' => 'git', 'host' => 'example.com', 'port' => 2222, 'username' => 'u',
            'auth' => 'key', 'private_key' => '~/.ssh/id_ed25519', 'path' => '/var/www/app', 'public_path' => null, 'url' => null, 'build' => 'remote',
        ]);

        $this->assertStringContainsString("'port' => (int) (env('DESK_DEPLOY_STAGING_PORT') ?: 2222)", $snippet);
        $this->assertStringContainsString("'repository' => env('DESK_DEPLOY_STAGING_GIT_REPOSITORY')", $snippet);
        $this->assertStringContainsString("'branch' => env('DESK_DEPLOY_STAGING_GIT_BRANCH', 'main')", $snippet);

        $config = eval('return ['.$snippet.'];');
        $this->assertIsArray($config);
        $this->assertSame('main', $config['staging']['git']['branch']);
        $this->assertSame(2222, $config['staging']['connection']['port']);
    }
}
