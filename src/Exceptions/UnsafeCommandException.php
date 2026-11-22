<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when a configured command contains shell syntax or an invalid executable.
 */
class UnsafeCommandException extends DeploymentException {}
