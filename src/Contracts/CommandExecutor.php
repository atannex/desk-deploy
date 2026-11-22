<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;

interface CommandExecutor
{
    /** Whether commands can be executed on the target at all. */
    public function canExecute(): bool;

    /**
     * Runs a command and returns its result without throwing on a non-zero
     * exit code. Throws CapabilityUnavailableException when execution is
     * not supported.
     */
    public function execute(RemoteCommand $command, ?int $timeout = null): ProcessResult;
}
