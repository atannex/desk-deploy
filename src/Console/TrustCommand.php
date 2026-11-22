<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Drivers\Ssh\PhpseclibConnection;
use Atannex\DeskDeploy\Drivers\Ssh\SshDriver;
use Atannex\DeskDeploy\Security\HostKeyVerifier;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Illuminate\Console\Command;
use Throwable;

/**
 * Secure first-connection workflow: shows the server fingerprint and only
 * records it after the operator confirmed it (or it matches --fingerprint).
 */
class TrustCommand extends Command
{
    protected $signature = 'deploy:trust
        {environment? : The SSH/SFTP environment}
        {--fingerprint= : Expected SHA256 fingerprint (required in non-interactive sessions)}';

    protected $description = 'Verify and trust the SSH host key of a deployment server';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:trust'];

    public function handle(ConfigurationRepository $configuration, DriverManager $drivers, HostKeyVerifier $verifier, SecretRedactor $redactor): int
    {
        try {
            $environment = $configuration->environment(is_string($this->argument('environment')) ? $this->argument('environment') : null);
            $driver = $drivers->driver($environment->driver());

            if (! $driver instanceof SshDriver) {
                $this->components->error('Host keys only apply to the ssh and sftp drivers.');

                return self::FAILURE;
            }

            $connection = $driver->createConnection($environment);

            if (! $connection instanceof PhpseclibConnection) {
                $this->components->error('This driver does not expose SSH host keys.');

                return self::FAILURE;
            }

            $key = $connection->fetchHostKey();
        } catch (Throwable $exception) {
            $this->components->error($redactor->redact($exception->getMessage()));

            return self::FAILURE;
        }

        $host = (string) $environment->host();
        $port = $environment->integer('connection.port', 22);
        $fingerprint = $verifier->fingerprintOf($key);
        [$type] = $verifier->parseKey($key);
        $knownHosts = $driver->knownHostsFile($environment);

        $this->newLine();
        $this->components->twoColumnDetail('Server', $host.':'.$port);
        $this->components->twoColumnDetail('Key type', $type);
        $this->components->twoColumnDetail('Fingerprint', '<options=bold>'.$fingerprint.'</>');
        $this->components->twoColumnDetail('Known hosts file', $knownHosts);
        $this->newLine();

        $pinned = $verifier->pinnedStatus($key, $environment->get('connection.host_key'));

        if ($pinned === 'match') {
            $this->components->info('This host key matches the pinned connection.host_key; deployments verify it against that value.');

            return self::SUCCESS;
        }

        if ($pinned === 'mismatch') {
            $this->components->error(sprintf('The key presented by %s does NOT match the pinned connection.host_key. Deployments will be refused. If the server key legitimately changed, update connection.host_key after verifying the new fingerprint out of band. Otherwise this may be a man-in-the-middle attack.', $host));

            return self::FAILURE;
        }

        $status = $verifier->status($knownHosts, $host, $port, $key);

        if ($status === 'trusted') {
            $this->components->info('This host key is already trusted.');

            return self::SUCCESS;
        }

        if ($status === 'mismatch') {
            $this->components->error(sprintf('A DIFFERENT key for %s is already recorded in %s. If the server key legitimately changed, remove the old entry first. Otherwise this may be a man-in-the-middle attack.', $host, $knownHosts));

            return self::FAILURE;
        }

        $expected = $this->option('fingerprint');

        if (is_string($expected) && $expected !== '') {
            $expected = str_starts_with($expected, 'SHA256:') ? $expected : 'SHA256:'.$expected;

            if (! hash_equals(rtrim($expected, '='), $fingerprint)) {
                $this->components->error('The server fingerprint does NOT match --fingerprint. The host key was not trusted.');

                return self::FAILURE;
            }
        } elseif (! $this->input->isInteractive()) {
            $this->components->error('Pass --fingerprint to trust a host key in non-interactive sessions.');

            return self::FAILURE;
        } else {
            $hostKeyFile = HostKeyVerifier::hostKeyFile($type);
            $this->line('Compare this fingerprint with the one shown by your hosting provider'.($hostKeyFile === null ? '.' : ' or by running'));

            if ($hostKeyFile !== null) {
                $this->line(sprintf('<fg=gray>  ssh-keygen -lf %s</> on the server.', $hostKeyFile));
            }

            if (! $this->confirm('Does the fingerprint match?', false)) {
                $this->components->warn('The host key was not trusted.');

                return self::FAILURE;
            }
        }

        $verifier->trust($knownHosts, $host, $port, $key);
        $this->components->info(sprintf('Trusted %s (%s). Alternatively pin it with connection.host_key = "%s".', $host, $fingerprint, $fingerprint));

        return self::SUCCESS;
    }
}
