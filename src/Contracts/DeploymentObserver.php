<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageResult;

/**
 * Receives live progress from a running deployment (console output, tests...).
 */
interface DeploymentObserver
{
    public function stageStarted(DeploymentStage $stage, int $position, int $total): void;

    public function stageFinished(StageResult $result, int $position, int $total): void;

    public function message(string $level, string $message): void;

    public function progress(string $label, int $current, int $total): void;

    /** Asks the operator a yes/no question (only called in interactive sessions). */
    public function confirm(string $question): bool;
}
