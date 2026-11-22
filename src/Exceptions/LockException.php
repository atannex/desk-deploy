<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when the deployment lock cannot be acquired or released.
 */
class LockException extends DeploymentException {}
