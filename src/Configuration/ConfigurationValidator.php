<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Configuration;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Hooks\HookManager;
use Atannex\DeskDeploy\Security\CommandValidator;
use Atannex\DeskDeploy\Security\PathValidator;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Strategies\StrategyManager;
use Throwable;

/**
 * Validates an environment before any connection is attempted.
 */
class ConfigurationValidator
{
    public function __construct(
        private readonly DriverManager $drivers,
        private readonly StrategyManager $strategies,
        private readonly HookManager $hooks,
        private readonly CommandValidator $commands,
        private readonly PathValidator $paths,
    ) {}

    public function validate(EnvironmentConfiguration $environment): ValidationResult
    {
        $errors = [];
        $warnings = [];

        $driverName = $environment->driver();
        $strategyName = $environment->strategy();

        if ($driverName === '') {
            $errors[] = '"driver" is required (local, ssh, sftp, ftp or ftps).';
        } elseif (! $this->drivers->has($driverName)) {
            $errors[] = sprintf('Unknown driver [%s]. Available: %s.', $driverName, implode(', ', $this->drivers->names()));
        } else {
            array_push($errors, ...$this->drivers->driver($driverName)->validate($environment));
        }

        if ($strategyName === '') {
            $errors[] = '"strategy" is required (atomic, in_place or git).';
        } elseif (! $this->strategies->has($strategyName)) {
            $errors[] = sprintf('Unknown strategy [%s]. Available: %s.', $strategyName, implode(', ', $this->strategies->names()));
        } else {
            array_push($errors, ...$this->strategies->strategy($strategyName)->validate($environment));
        }

        $errors = [...$errors, ...$this->validatePaths($environment)];
        $errors = [...$errors, ...$this->validateBuild($environment)];
        $errors = [...$errors, ...$this->validateCommands($environment)];
        $errors = [...$errors, ...$this->hooks->validate($environment)];
        $errors = [...$errors, ...$this->validateHealthCheck($environment)];
        $errors = [...$errors, ...$this->validateTransfer($environment)];

        if (in_array($strategyName, ['atomic', 'git'], true) && in_array($driverName, ['ftp', 'ftps'], true)) {
            $errors[] = sprintf('The %s strategy needs symbolic links or remote commands, which FTP cannot provide. Use strategy "in_place" with FTP.', $strategyName);
        }

        if ($driverName === 'ftp') {
            $warnings[] = 'Plain FTP transmits credentials and files unencrypted. Prefer SFTP or FTPS.';
        }

        if (in_array($driverName, ['ftp', 'ftps'], true) && $environment->integer('connection.port', 21) === 22) {
            $warnings[] = 'connection.port is 22 (the SSH port) for an FTP driver; FTP normally uses 21.';
        }

        if (in_array($driverName, ['ssh', 'sftp'], true) && ! $environment->boolean('connection.strict_host_key_checking', true)) {
            $warnings[] = 'Strict host key checking is disabled: the server identity is not verified.';
        }

        if ($driverName === 'ftps' && ! $environment->boolean('connection.verify_peer', true)) {
            $warnings[] = 'FTPS certificate verification is disabled: the server identity is not verified.';
        }

        if ($environment->string('connection.password') !== null && $environment->string('connection.private_key') !== null) {
            $warnings[] = 'Both a password and a private key are configured; the private key is used.';
        }

        foreach (['connection.password', 'connection.passphrase'] as $key) {
            $secret = $environment->string($key);

            if ($secret !== null && $secret !== '' && strlen(trim($secret)) < SecretRedactor::MIN_SECRET_LENGTH) {
                $warnings[] = sprintf('%s is too short (fewer than %d characters) to be masked in logs and error messages. Use a longer secret.', $key, SecretRedactor::MIN_SECRET_LENGTH);
            }
        }

        $repository = $environment->string('git.repository');

        $parts = $repository !== null && str_contains($repository, '://') ? parse_url($repository) : false;

        if (is_array($parts) && (isset($parts['pass']) || (isset($parts['user']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)))) {
            $warnings[] = 'git.repository contains credentials (user:token@host). The server stores them in .git/config of the deployment; use an SSH deploy key (git@host:org/repo.git) or a read-only deploy key instead.';
        }

        if ($environment->boolean('migrations.rollback_database') && $environment->string('migrations.rollback_command') === null) {
            $errors[] = 'migrations.rollback_database is enabled but migrations.rollback_command is not set.';
        }

        return new ValidationResult(array_values(array_unique($errors)), $warnings);
    }

    /**
     * @return list<string>
     */
    private function validatePaths(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        foreach (['path' => $environment->string('path'), 'public_path' => $environment->string('public_path')] as $key => $path) {
            if ($path === null) {
                if ($key === 'path') {
                    $errors[] = '"path" (the deployment directory on the server) is required.';
                }

                continue;
            }

            try {
                $normalized = $this->paths->normalize($path);

                if (in_array($normalized, ['/', '.'], true)) {
                    $errors[] = sprintf('"%s" must not be the filesystem root.', $key);
                }
            } catch (Throwable $exception) {
                $errors[] = sprintf('"%s": %s', $key, $exception->getMessage());
            }
        }

        if ($environment->string('public_path') !== null && $environment->strategy() !== 'in_place') {
            $errors[] = '"public_path" is only supported by the in_place strategy. Atomic deployments point the web server at current/public.';
        }

        $errors = [...$errors, ...$this->validatePathSeparation($environment)];

        foreach ([...$environment->sharedFiles(), ...$environment->sharedDirectories()] as $shared) {
            try {
                $this->paths->relative($shared);
            } catch (Throwable $exception) {
                $errors[] = sprintf('Shared path [%s]: %s', $shared, $exception->getMessage());
            }
        }

        return $errors;
    }

    /**
     * The application directory (with .env, storage/ and .desk-deploy/) must
     * never be reachable through the web root, and publishing the web root
     * must never overwrite application files.
     *
     * @return list<string>
     */
    private function validatePathSeparation(EnvironmentConfiguration $environment): array
    {
        $path = $environment->string('path');
        $public = $environment->string('public_path');

        if ($path === null || $public === null) {
            return [];
        }

        try {
            $path = rtrim($this->paths->normalize($path), '/');
            $public = rtrim($this->paths->normalize($public), '/');
        } catch (Throwable) {
            return []; // Reported by validatePaths().
        }

        if (str_starts_with($path, '/') !== str_starts_with($public, '/')) {
            // One relative (to the login directory), one absolute: nesting cannot be decided here.
            return [];
        }

        if ($path === $public) {
            return ['"path" and "public_path" must be different directories: the application (including .env and .desk-deploy/) must live outside the web root.'];
        }

        if (str_starts_with($path.'/', $public.'/')) {
            return [sprintf('"path" [%s] must be outside "public_path" [%s]: otherwise .env, storage/ and the .desk-deploy/ metadata are reachable through the web root.', $path, $public)];
        }

        if (str_starts_with($public.'/', $path.'/')) {
            return [sprintf('"public_path" [%s] must not be inside "path" [%s]: publishing the web root would overwrite application files. Use separate directories such as ~/app and ~/public_html.', $public, $path)];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function validateBuild(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        if (BuildMode::tryFrom($environment->buildMode()) === null) {
            $errors[] = sprintf('build.mode [%s] is invalid. Use local, ci, remote or artifact.', $environment->buildMode());
        }

        if (! in_array($environment->string('build.source', 'working_tree'), ['working_tree', 'git'], true)) {
            $errors[] = 'build.source must be "working_tree" or "git".';
        }

        if ($environment->string('build.artifact.format', 'zip') !== 'zip') {
            $errors[] = 'build.artifact.format: only "zip" is supported.';
        }

        if ($environment->buildMode() === 'remote' && $environment->driver() !== '' && in_array($environment->driver(), ['ftp', 'ftps'], true)) {
            $errors[] = 'Build mode "remote" needs remote command execution, which FTP cannot provide.';
        }

        try {
            $this->commands->assertExecutable((string) $environment->string('build.php.command', 'composer'));
            $this->commands->assertExecutable($environment->phpBinary());
            $this->commands->assertExecutable($environment->composerBinary());
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateCommands(EnvironmentConfiguration $environment): array
    {
        $errors = [];
        $artisan = [$environment->get('migrations.command', 'migrate --force'), ...$environment->optimizeCommands()];

        if ($environment->string('migrations.rollback_command') !== null) {
            $artisan[] = $environment->string('migrations.rollback_command');
        }

        foreach ($artisan as $command) {
            try {
                if (! is_string($command) && ! is_array($command)) {
                    throw new \InvalidArgumentException('Artisan commands must be strings or argument arrays.');
                }

                /** @var string|list<string> $command */
                $this->commands->artisan($command);
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        foreach (['build.node.install_command', 'build.node.build_command'] as $key) {
            $command = $environment->get($key);

            if ($command !== null) {
                try {
                    /** @var string|list<string> $command */
                    $this->commands->arguments($command);
                } catch (Throwable $exception) {
                    $errors[] = sprintf('%s: %s', $key, $exception->getMessage());
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateHealthCheck(EnvironmentConfiguration $environment): array
    {
        $url = $environment->string('health_check.url');

        if ($url === null || ! $environment->boolean('health_check.enabled', true)) {
            return [];
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return filter_var($url, FILTER_VALIDATE_URL) === false ? [sprintf('health_check.url [%s] is not a valid URL.', $url)] : [];
        }

        if ($environment->url() === null) {
            return [sprintf('health_check.url [%s] is relative, so "url" must be configured.', $url)];
        }

        $status = $environment->integer('health_check.expected_status', 200);

        return $status < 100 || $status > 599 ? ['health_check.expected_status must be an HTTP status code.'] : [];
    }

    /**
     * @return list<string>
     */
    private function validateTransfer(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        foreach (['file_permissions', 'directory_permissions'] as $key) {
            $value = $environment->get('transfer.'.$key);

            if ($value !== null && (! is_int($value) || $value < 0 || $value > 0777)) {
                $errors[] = sprintf('transfer.%s must be an octal integer such as 0644.', $key);
            }
        }

        if (! in_array($environment->get('transfer.archive', 'auto'), ['auto', true, false], true)) {
            $errors[] = 'transfer.archive must be "auto", true or false.';
        }

        return $errors;
    }
}
