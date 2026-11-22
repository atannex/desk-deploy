<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Ssh;

use phpseclib3\Net\SFTP;

/**
 * Creates phpseclib clients. Exists so tests can substitute the network layer.
 */
class SftpClientFactory
{
    public function make(string $host, int $port, int $timeout): SFTP
    {
        return new SFTP($host, $port, $timeout);
    }
}
