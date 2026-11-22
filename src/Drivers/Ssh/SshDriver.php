<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Ssh;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Contracts\DeploymentDriver;
use Atannex\DeskDeploy\Security\HostKeyVerifier;
use Atannex\DeskDeploy\Security\SecretRedactor;

/**
 * SSH targets: remote command execution plus SFTP file transfer.
 * Remote execution is required (VPS, dedicated servers, CloudPanel...).
 */
class SshDriver implements DeploymentDriver
{
    public function __construct(
        protected readonly SftpClientFactory $factory,
        protected readonly HostKeyVerifier $hostKeys,
        protected readonly SecretRedactor $redactor,
        protected readonly ConfigurationRepository $configuration,
    ) {}

    public function name(): string
    {
        return 'ssh';
    }

    public function validate(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        if ($environment->string('connection.host') === null) {
            $errors[] = 'connection.host is required.';
        }

        if ($environment->string('connection.username') === null) {
            $errors[] = 'connection.username is required.';
        }

        $key = $environment->string('connection.private_key');

        if ($key === null && $environment->string('connection.password') === null) {
            $errors[] = 'Configure connection.private_key (recommended) or connection.password.';
        }

        if ($key !== null && ! str_contains($key, '-----BEGIN') && ! str_starts_with($key, 'PuTTY-User-Key-File')) {
            $path = str_starts_with($key, '~/') ? (getenv('HOME') ?: '').substr($key, 1) : $key;

            if (! is_file($path)) {
                $errors[] = sprintf('connection.private_key file [%s] does not exist.', $key);
            }
        }

        $port = $environment->integer('connection.port', 22);

        if ($port < 1 || $port > 65535) {
            $errors[] = sprintf('connection.port [%d] is not a valid port.', $port);
        }

        return $errors;
    }

    public function createConnection(EnvironmentConfiguration $environment): ConnectionInterface
    {
        return new PhpseclibConnection(
            $environment->array('connection'),
            $this->factory,
            $this->hostKeys,
            $this->redactor,
            $this->knownHostsFile($environment),
            $this->allowsExecution(),
        );
    }

    public function requiresRemoteExecution(): bool
    {
        return true;
    }

    public function knownHostsFile(EnvironmentConfiguration $environment): string
    {
        return $environment->string('connection.known_hosts') ?? $this->configuration->storagePath('known_hosts');
    }

    protected function allowsExecution(): bool
    {
        return true;
    }
}
