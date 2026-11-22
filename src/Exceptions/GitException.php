<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when a Git operation fails or would destroy uncommitted changes.
 */
class GitException extends DeploymentException {}
