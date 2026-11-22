<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Hooks;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Security\CommandValidator;

/**
 * Parses and validates hook definitions from configuration.
 *
 * Accepted forms for each entry of hooks.<point>:
 *   'php artisan queue:restart'
 *   ['php', 'artisan', 'queue:restart']
 *   ['run' => 'php artisan queue:restart', 'on' => 'remote', 'timeout' => 120, 'on_failure' => 'continue']
 *   ['run' => 'cd x && make', 'shell' => true]   // explicit opt-in to a shell
 */
class HookManager
{
    public function __construct(
        private readonly CommandValidator $validator,
    ) {}

    /**
     * @return list<DeploymentHook>
     */
    public function hooks(EnvironmentConfiguration $environment, HookPoint $point): array
    {
        $definitions = $environment->get('hooks.'.$point->value, []);

        if ($definitions === null || $definitions === []) {
            return [];
        }

        if (! is_array($definitions)) {
            $definitions = [$definitions];
        }

        // A single argv array ['php', 'artisan', ...] rather than a list of hooks.
        if (array_is_list($definitions) && array_filter($definitions, 'is_string') === $definitions && $this->looksLikeArgv($definitions)) {
            $definitions = [$definitions];
        }

        $hooks = [];

        foreach ($definitions as $index => $definition) {
            $hooks[] = $this->parse($point, $definition, sprintf('hooks.%s.%s', $point->value, $index));
        }

        return $hooks;
    }

    /**
     * Validates every configured hook and returns error messages.
     *
     * @return list<string>
     */
    public function validate(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        foreach (array_keys($environment->array('hooks')) as $name) {
            if (HookPoint::tryFrom((string) $name) === null) {
                $errors[] = sprintf('Unknown hook [%s]. Valid hooks: %s.', $name, implode(', ', array_map(fn (HookPoint $p) => $p->value, HookPoint::cases())));
            }
        }

        foreach (HookPoint::cases() as $point) {
            try {
                $this->hooks($environment, $point);
            } catch (\Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        return $errors;
    }

    private function parse(HookPoint $point, mixed $definition, string $key): DeploymentHook
    {
        $options = is_array($definition) && ! array_is_list($definition) ? $definition : ['run' => $definition];
        $run = $options['run'] ?? null;
        $location = (string) ($options['on'] ?? $point->defaultLocation());
        $shell = (bool) ($options['shell'] ?? false);
        $onFailure = (string) ($options['on_failure'] ?? 'abort');

        if (! in_array($location, ['local', 'remote'], true)) {
            throw new ConfigurationException(sprintf('%s: "on" must be "local" or "remote".', $key));
        }

        if (! in_array($onFailure, ['abort', 'continue'], true)) {
            throw new ConfigurationException(sprintf('%s: "on_failure" must be "abort" or "continue".', $key));
        }

        if (! is_string($run) && ! is_array($run)) {
            throw new ConfigurationException(sprintf('%s: a hook needs a command ("run").', $key));
        }

        if ($shell) {
            if (! is_string($run) || trim($run) === '') {
                throw new ConfigurationException(sprintf('%s: shell hooks must be a non-empty string.', $key));
            }

            return new DeploymentHook($point, [], $run, $location, $this->timeout($options), $onFailure === 'continue');
        }

        try {
            /** @var string|list<string> $run */
            $arguments = $this->validator->arguments($run);
        } catch (\Throwable $exception) {
            throw new ConfigurationException(sprintf('%s: %s', $key, $exception->getMessage()), 0, $exception);
        }

        return new DeploymentHook($point, $arguments, null, $location, $this->timeout($options), $onFailure === 'continue');
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    private function timeout(array $options): int
    {
        return max(1, (int) ($options['timeout'] ?? 300));
    }

    /**
     * Distinguishes ['php', 'artisan', 'x'] (one hook) from ['php artisan x', 'php artisan y'] (two hooks).
     *
     * @param  list<string>  $definitions
     */
    private function looksLikeArgv(array $definitions): bool
    {
        foreach ($definitions as $definition) {
            if (str_contains(trim($definition), ' ')) {
                return false;
            }
        }

        return count($definitions) > 1;
    }
}
