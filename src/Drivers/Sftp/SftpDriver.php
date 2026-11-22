<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Sftp;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Drivers\Ssh\PhpseclibConnection;
use Atannex\DeskDeploy\Drivers\Ssh\SshDriver;

/**
 * SFTP targets (shared hosting, chrooted accounts). File transfer is always
 * available; command execution is used when the account allows it and is
 * detected at runtime, never assumed.
 *
 * Set connection.execute to false to never attempt remote commands.
 */
class SftpDriver extends SshDriver
{
    public function name(): string
    {
        return 'sftp';
    }

    public function createConnection(EnvironmentConfiguration $environment): ConnectionInterface
    {
        return new PhpseclibConnection(
            $environment->array('connection'),
            $this->factory,
            $this->hostKeys,
            $this->redactor,
            $this->knownHostsFile($environment),
            $environment->boolean('connection.execute', true),
            'sftp',
        );
    }

    public function requiresRemoteExecution(): bool
    {
        return false;
    }
}
