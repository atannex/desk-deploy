<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Strategies;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\DeploymentStrategy;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Illuminate\Contracts\Container\Container;

abstract class AbstractStrategy implements DeploymentStrategy
{
    public function __construct(
        protected readonly Container $container,
    ) {}

    public function validate(EnvironmentConfiguration $environment): array
    {
        return [];
    }

    /**
     * @param  list<class-string<PipelineStage>>  $classes
     * @return list<PipelineStage>
     */
    protected function make(array $classes): array
    {
        return array_map(fn (string $class): PipelineStage => $this->container->make($class), $classes);
    }
}
