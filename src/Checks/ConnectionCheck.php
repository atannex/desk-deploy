<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Drivers\Ssh\PhpseclibConnection;

class ConnectionCheck implements PreflightCheck
{
    public function name(): string
    {
        return 'Connection';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        if ($context->connectionError !== null) {
            return CheckResult::fail($this->name(), $context->connectionError);
        }

        if (! $context->connected()) {
            return CheckResult::fail($this->name(), 'Not connected.');
        }

        $message = 'Connected to '.$context->connection?->describe();

        if ($context->connection instanceof PhpseclibConnection && $context->connection->hostKeyFingerprint() !== null) {
            $message .= ' (host key '.$context->connection->hostKeyFingerprint().')';
        }

        if ($context->environment->driver() === 'ftp') {
            return CheckResult::warn($this->name(), $message, 'Plain FTP sends credentials and files unencrypted. Use SFTP or FTPS when your host supports it.');
        }

        if (! $context->environment->boolean('connection.strict_host_key_checking', true) && in_array($context->environment->driver(), ['ssh', 'sftp'], true)) {
            return CheckResult::warn($this->name(), $message, 'Strict host key checking is disabled; man-in-the-middle attacks are not detected.');
        }

        return CheckResult::pass($this->name(), $message);
    }
}
