<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when a connection to the deployment target cannot be established or is lost.
 */
class ConnectionException extends DeploymentException {}
