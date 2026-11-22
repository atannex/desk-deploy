<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Throwable;

/**
 * PHP extensions needed locally (by Desk Deploy) and remotely (by Laravel).
 */
class ExtensionCheck implements PreflightCheck
{
    private const LARAVEL_EXTENSIONS = ['ctype', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pdo', 'session', 'tokenizer', 'dom'];

    public function name(): string
    {
        return 'PHP extensions';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        $required = ['zip', 'json', 'openssl'];

        if (in_array($context->environment->driver(), ['ftp', 'ftps'], true)) {
            $required[] = 'curl';
        }

        $missingLocal = array_values(array_filter($required, static fn (string $e): bool => ! extension_loaded($e)));

        if ($missingLocal !== []) {
            return CheckResult::fail($this->name(), 'Missing local PHP extensions: '.implode(', ', $missingLocal));
        }

        if (! $context->connected() || ! $context->capabilities?->has(DeploymentCapability::ARTISAN)) {
            return CheckResult::pass($this->name(), 'Local extensions available (remote extensions not checked)');
        }

        try {
            $result = $context->connection?->execute(RemoteCommand::make([$context->environment->phpBinary(), '-m']), 30);
        } catch (Throwable) {
            $result = null;
        }

        if ($result === null || ! $result->successful()) {
            return CheckResult::warn($this->name(), 'Unable to list remote PHP extensions.');
        }

        $loaded = array_map('strtolower', array_map('trim', explode("\n", $result->output)));
        $missing = array_values(array_diff(self::LARAVEL_EXTENSIONS, $loaded));

        if ($missing !== []) {
            return CheckResult::fail($this->name(), 'The server PHP is missing extensions Laravel requires: '.implode(', ', $missing));
        }

        return CheckResult::pass($this->name(), 'Local and remote extensions available');
    }
}
