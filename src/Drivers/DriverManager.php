<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers;

use Atannex\DeskDeploy\Contracts\DeploymentDriver;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * Registry of deployment drivers. Built-in drivers are registered by the
 * service provider; applications can add their own with extend().
 */
class DriverManager
{
    /** @var array<string, Closure(Container): DeploymentDriver> */
    private array $factories = [];

    /** @var array<string, DeploymentDriver> */
    private array $resolved = [];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  Closure(Container): DeploymentDriver  $factory
     */
    public function extend(string $name, Closure $factory): void
    {
        $this->factories[$name] = $factory;
        unset($this->resolved[$name]);
    }

    public function has(string $name): bool
    {
        return isset($this->factories[$name]);
    }

    public function driver(string $name): DeploymentDriver
    {
        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        $factory = $this->factories[$name] ?? throw new ConfigurationException(sprintf(
            'Deployment driver [%s] is not supported. Available drivers: %s.',
            $name,
            implode(', ', $this->names()),
        ));

        return $this->resolved[$name] = $factory($this->container);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->factories);
    }
}
