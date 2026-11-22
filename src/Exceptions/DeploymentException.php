<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

use RuntimeException;

/**
 * Base exception for every failure raised by Desk Deploy.
 *
 * Messages must never contain credentials: callers are expected to pass
 * already-redacted text (see SecretRedactor) when wrapping foreign errors.
 */
class DeploymentException extends RuntimeException {}
