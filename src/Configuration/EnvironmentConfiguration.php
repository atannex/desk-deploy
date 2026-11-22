<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Configuration;

use Illuminate\Support\Arr;

/**
 * The fully merged configuration of one deployment target.
 *
 * Global "build", "transfer" and "lock" sections are merged with the
 * environment's own overrides so that every consumer reads a single array.
 */
final readonly class EnvironmentConfiguration
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        public string $name,
        private array $config,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->config, $key, $default);
    }

    public function string(string $key, ?string $default = null): ?string
    {
        $value = $this->get($key, $default);

        if ($value === null || $value === '') {
            return $default;
        }

        return is_scalar($value) ? (string) $value : $default;
    }

    public function integer(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    public function boolean(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * @param  array<array-key, mixed>  $default  used when the key is not configured at all
     * @return array<array-key, mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->get($key, $default);

        return is_array($value) ? $value : $default;
    }

    /**
     * @param  list<string>  $default  used when the key is not configured at all
     * @return list<string>
     */
    public function strings(string $key, array $default = []): array
    {
        return array_values(array_filter(
            array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $this->array($key, $default)),
            static fn (string $v): bool => $v !== '',
        ));
    }

    public function driver(): string
    {
        return (string) $this->string('driver', '');
    }

    public function strategy(): string
    {
        return (string) $this->string('strategy', '');
    }

    public function path(): string
    {
        return rtrim((string) $this->string('path', ''), '/') ?: '/';
    }

    public function publicPath(): ?string
    {
        $path = $this->string('public_path');

        return $path === null ? null : (rtrim($path, '/') ?: '/');
    }

    public function url(): ?string
    {
        return $this->string('url');
    }

    public function phpBinary(): string
    {
        return (string) $this->string('php', 'php');
    }

    public function composerBinary(): string
    {
        return (string) $this->string('composer', 'composer');
    }

    public function host(): ?string
    {
        return $this->string('connection.host');
    }

    public function commandTimeout(): int
    {
        return max(1, $this->integer('command_timeout', 600));
    }

    public function buildMode(): string
    {
        return (string) $this->string('build.mode', 'local');
    }

    /**
     * @return list<string|list<string>>
     */
    public function optimizeCommands(): array
    {
        /** @var list<string|list<string>> */
        return array_values($this->array('optimize.commands', ['optimize']));
    }

    /**
     * @return list<string>
     */
    public function sharedFiles(): array
    {
        return $this->strings('shared.files', ['.env']);
    }

    /**
     * @return list<string>
     */
    public function sharedDirectories(): array
    {
        return $this->strings('shared.directories', ['storage']);
    }

    public function keepReleases(): int
    {
        return max(1, $this->integer('releases.keep', 5));
    }

    /**
     * @return array<string, bool>
     */
    public function capabilityOverrides(): array
    {
        $overrides = [];

        foreach ($this->array('capabilities') as $key => $value) {
            if (is_string($key) && is_bool($value)) {
                $overrides[$key] = $value;
            }
        }

        return $overrides;
    }

    public function requiresConfirmation(): bool
    {
        return $this->boolean('confirm', false);
    }

    /**
     * Returns a copy with some values replaced (used for command line overrides).
     *
     * @param  array<string, mixed>  $overrides  dot-notation keys
     */
    public function with(array $overrides): self
    {
        $config = $this->config;

        foreach ($overrides as $key => $value) {
            Arr::set($config, $key, $value);
        }

        return new self($this->name, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->config;
    }
}
