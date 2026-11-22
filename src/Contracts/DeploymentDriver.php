<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;

/**
 * Creates connections for one transport (local, ssh, sftp, ftp, ftps...).
 */
interface DeploymentDriver
{
    public function name(): string;

    /**
     * Returns configuration errors specific to this driver.
     *
     * @return list<string>
     */
    public function validate(EnvironmentConfiguration $environment): array;

    /** Creates an unconnected connection. */
    public function createConnection(EnvironmentConfiguration $environment): ConnectionInterface;

    /** Whether the transport is expected to allow command execution. */
    public function requiresRemoteExecution(): bool;
}
