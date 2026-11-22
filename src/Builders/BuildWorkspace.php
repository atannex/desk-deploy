<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;

/**
 * A directory in which build steps run, with the configuration they need.
 */
final readonly class BuildWorkspace
{
    public function __construct(
        public string $path,
        public EnvironmentConfiguration $environment,
        public DeploymentLogger $logger,
    ) {}

    public function timeout(): float
    {
        return (float) max(60, $this->environment->integer('build.timeout', 900));
    }

    public function has(string $relative): bool
    {
        return file_exists($this->path.'/'.$relative);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function json(string $relative): ?array
    {
        if (! $this->has($relative)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($this->path.'/'.$relative), true);

        return is_array($data) ? $data : null;
    }
}
