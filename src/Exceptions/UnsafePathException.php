<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when a path escapes its allowed base directory or is otherwise unsafe.
 */
class UnsafePathException extends DeploymentException {}
