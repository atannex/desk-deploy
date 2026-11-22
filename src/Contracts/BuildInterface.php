<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Builders\BuildWorkspace;

/**
 * A build step executed inside a build workspace (composer, node, ...).
 */
interface BuildInterface
{
    public function name(): string;

    /** Whether the step should run for this workspace and configuration. */
    public function enabled(BuildWorkspace $workspace): bool;

    public function build(BuildWorkspace $workspace): void;
}
