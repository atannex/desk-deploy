<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when an operation requires a capability the target does not provide.
 */
class CapabilityUnavailableException extends DeploymentException {}
