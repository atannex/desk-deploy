<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

/**
 * Raised when an artifact fails checksum or content validation.
 */
class ArtifactIntegrityException extends DeploymentException {}
