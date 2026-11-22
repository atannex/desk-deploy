<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Releases\Release;

interface DeploymentStrategy
{
    public function name(): string;

    /**
     * Capabilities the target must provide for this strategy to work.
     *
     * @return list<DeploymentCapability>
     */
    public function requiredCapabilities(EnvironmentConfiguration $environment): array;

    /**
     * Strategy specific configuration errors.
     *
     * @return list<string>
     */
    public function validate(EnvironmentConfiguration $environment): array;

    /**
     * The ordered stages that make up a deployment with this strategy.
     *
     * @return list<PipelineStage>
     */
    public function stages(DeploymentContext $context): array;

    public function supportsRollback(): bool;

    /**
     * Restores $target (an earlier successful release) as the live version.
     */
    public function rollback(DeploymentContext $context, Release $target): void;
}
