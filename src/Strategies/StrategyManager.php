<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Strategies;

use Atannex\DeskDeploy\Contracts\DeploymentStrategy;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Illuminate\Contracts\Container\Container;

class StrategyManager
{
    /** @var array<string, class-string<DeploymentStrategy>|\Closure(Container): DeploymentStrategy> */
    private array $strategies = [
        'atomic' => AtomicStrategy::class,
        'in_place' => InPlaceStrategy::class,
        'git' => GitStrategy::class,
    ];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  class-string<DeploymentStrategy>|\Closure(Container): DeploymentStrategy  $strategy
     */
    public function extend(string $name, string|\Closure $strategy): void
    {
        $this->strategies[$name] = $strategy;
    }

    public function has(string $name): bool
    {
        return isset($this->strategies[$name]);
    }

    public function strategy(string $name): DeploymentStrategy
    {
        $strategy = $this->strategies[$name] ?? throw new ConfigurationException(sprintf(
            'Deployment strategy [%s] is not supported. Available strategies: %s.',
            $name,
            implode(', ', $this->names()),
        ));

        return $strategy instanceof \Closure ? $strategy($this->container) : $this->container->make($strategy);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->strategies);
    }
}
