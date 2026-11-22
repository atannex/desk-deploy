<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Configuration;

use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Illuminate\Contracts\Config\Repository;

/**
 * Resolves environment names to merged EnvironmentConfiguration objects.
 */
class ConfigurationRepository
{
    /** Global sections that every environment inherits and may override. */
    private const INHERITED_SECTIONS = ['build', 'transfer', 'lock'];

    public function __construct(
        private readonly Repository $config,
        private readonly SecretRedactor $redactor,
    ) {}

    public function defaultEnvironment(): string
    {
        $default = $this->config->get('desk-deploy.default');

        return is_string($default) && $default !== '' ? $default : 'production';
    }

    /**
     * @return list<string>
     */
    public function environmentNames(): array
    {
        $environments = $this->config->get('desk-deploy.environments', []);

        return is_array($environments) ? array_map('strval', array_keys($environments)) : [];
    }

    public function has(string $environment): bool
    {
        return in_array($environment, $this->environmentNames(), true);
    }

    public function environment(?string $name = null): EnvironmentConfiguration
    {
        $name ??= $this->defaultEnvironment();
        $environment = $this->config->get('desk-deploy.environments.'.$name);

        if (! is_array($environment)) {
            $available = $this->environmentNames();

            throw new ConfigurationException(sprintf(
                'Deployment environment [%s] is not defined.%s',
                $name,
                $available === [] ? ' No environments are configured in config/desk-deploy.php.' : ' Available: '.implode(', ', $available).'.',
            ));
        }

        $merged = $environment;

        foreach (self::INHERITED_SECTIONS as $section) {
            $global = $this->config->get('desk-deploy.'.$section, []);
            $local = $environment[$section] ?? [];

            $merged[$section] = self::merge(is_array($global) ? $global : [], is_array($local) ? $local : []);
        }

        // Credentials must never reach logs, even when an error message quotes them.
        $this->redactor->registerFromConfig($merged);
        $repository = $merged['git']['repository'] ?? null;
        $this->redactor->registerUrlCredentials(is_string($repository) ? $repository : null);

        return new EnvironmentConfiguration($name, $merged);
    }

    public function storagePath(string $suffix = ''): string
    {
        $base = $this->config->get('desk-deploy.storage_path');
        $base = is_string($base) && $base !== '' ? $base : storage_path('desk-deploy');

        return rtrim($base, '/').($suffix === '' ? '' : '/'.ltrim($suffix, '/'));
    }

    /**
     * Creates the local storage directory with a .gitignore so build
     * workspaces, artifacts, locks and history are never committed.
     */
    public function ensureStorage(): void
    {
        $path = $this->storagePath();

        // Builds, artifacts, locks and history may contain application code
        // and deployment details: private to the deploying user.
        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            return;
        }

        if (! is_file($path.'/.gitignore')) {
            @file_put_contents($path.'/.gitignore', "*\n!.gitignore\n");
        }
    }

    public function historyPath(): string
    {
        $path = $this->config->get('desk-deploy.history.path');

        return is_string($path) && $path !== '' ? $path : $this->storagePath('history');
    }

    public function historyLimit(): int
    {
        return max(1, (int) $this->config->get('desk-deploy.history.limit', 100));
    }

    public function lockStaleAfter(): int
    {
        return max(60, (int) $this->config->get('desk-deploy.lock.stale_after', 3600));
    }

    public function logChannel(): ?string
    {
        $channel = $this->config->get('desk-deploy.logging.channel');

        return is_string($channel) && $channel !== '' ? $channel : null;
    }

    /**
     * Associative arrays merge recursively; lists are replaced wholesale.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $override
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        if (array_is_list($override) && $override !== []) {
            return $override;
        }

        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && ! array_is_list($value) && ! array_is_list($base[$key])) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
