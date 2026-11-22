<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Local;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Contracts\DeploymentDriver;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Security\SecretRedactor;

/**
 * Deploys into a directory on this machine.
 *
 * The destination must be explicit and absolute, and it may not overlap the
 * running Laravel project in either direction, so a misconfiguration can
 * never overwrite the application that is performing the deployment.
 */
class LocalDriver implements DeploymentDriver
{
    public function __construct(
        private readonly SecretRedactor $redactor,
    ) {}

    public function name(): string
    {
        return 'local';
    }

    public function validate(EnvironmentConfiguration $environment): array
    {
        $path = $environment->string('path');

        if ($path === null) {
            return ['The local driver requires an explicit "path" destination.'];
        }

        if (! str_starts_with($path, '/')) {
            return [sprintf('The local driver requires an absolute path, [%s] given.', $path)];
        }

        $destination = $this->resolve($path);
        $project = $this->resolve(base_path());

        if ($destination === $project
            || str_starts_with($destination.'/', $project.'/')
            || str_starts_with($project.'/', $destination.'/')) {
            return [sprintf('The local destination [%s] overlaps the current Laravel project [%s]. Choose a directory outside of the project.', $path, base_path())];
        }

        return [];
    }

    public function createConnection(EnvironmentConfiguration $environment): ConnectionInterface
    {
        $errors = $this->validate($environment);

        if ($errors !== []) {
            throw new ConfigurationException(implode(' ', $errors));
        }

        return new LocalConnection($environment->path(), $this->redactor, $environment->boolean('connection.execute', true));
    }

    public function requiresRemoteExecution(): bool
    {
        return false;
    }

    /**
     * Resolves symlinks of the longest existing prefix so that overlap checks
     * cannot be bypassed with links or relative segments.
     */
    private function resolve(string $path): string
    {
        $suffix = [];

        while (! file_exists($path) && $path !== dirname($path)) {
            array_unshift($suffix, basename($path));
            $path = dirname($path);
        }

        $real = realpath($path) ?: $path;

        return rtrim($real.($suffix === [] ? '' : '/'.implode('/', $suffix)), '/');
    }
}
