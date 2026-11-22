<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when the server host key is unknown or does not match the trusted key.
 */
class HostKeyVerificationException extends DeploymentException {}
