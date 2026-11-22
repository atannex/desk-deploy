<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Ftp;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Contracts\DeploymentDriver;
use Atannex\DeskDeploy\Security\SecretRedactor;

/**
 * FTP (plain) and FTPS (TLS) targets. Plain FTP sends credentials and files
 * unencrypted and is only offered for hosts that provide nothing better.
 */
class FtpDriver implements DeploymentDriver
{
    public function __construct(
        private readonly SecretRedactor $redactor,
        private readonly bool $tls = false,
    ) {}

    public function name(): string
    {
        return $this->tls ? 'ftps' : 'ftp';
    }

    public function validate(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        if (! extension_loaded('curl')) {
            $errors[] = 'The FTP driver requires the PHP curl extension.';
        }

        foreach (['host', 'username', 'password'] as $key) {
            if ($environment->string('connection.'.$key) === null) {
                $errors[] = sprintf('connection.%s is required for %s.', $key, strtoupper($this->name()));
            }
        }

        return $errors;
    }

    public function createConnection(EnvironmentConfiguration $environment): ConnectionInterface
    {
        return new FtpConnection($environment->array('connection'), $this->tls, $this->redactor);
    }

    public function requiresRemoteExecution(): bool
    {
        return false;
    }
}
