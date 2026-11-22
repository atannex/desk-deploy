<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Throwable;

/**
 * Wraps the (already redacted) exception that failed a pipeline stage.
 */
final class StageFailedException extends DeploymentException
{
    public function __construct(
        public readonly DeploymentStage $stage,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
