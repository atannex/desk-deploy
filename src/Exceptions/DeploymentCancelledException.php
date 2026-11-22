<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when a deployment is cancelled (for example with Ctrl+C) between stages.
 */
final class DeploymentCancelledException extends DeploymentException {}
