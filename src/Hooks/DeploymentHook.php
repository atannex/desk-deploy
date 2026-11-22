<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Hooks;

/**
 * One configured hook command.
 */
final readonly class DeploymentHook
{
    /**
     * @param  list<string>  $arguments  argv form (empty when $shell is used)
     */
    public function __construct(
        public HookPoint $point,
        public array $arguments,
        public ?string $shell,
        public string $location,
        public int $timeout,
        public bool $continueOnFailure,
    ) {}

    public function display(): string
    {
        return $this->shell ?? implode(' ', $this->arguments);
    }
}
