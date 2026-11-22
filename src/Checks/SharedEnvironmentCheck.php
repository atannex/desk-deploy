<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;

/**
 * The production .env must exist on the target (or be provided through
 * shared.env_file); it is never packaged with the application.
 */
class SharedEnvironmentCheck implements PreflightCheck
{
    public function name(): string
    {
        return 'Environment file';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        $envFile = $context->environment->string('shared.env_file');

        if ($envFile !== null) {
            $local = str_starts_with($envFile, '/') ? $envFile : base_path($envFile);

            return is_file($local)
                ? CheckResult::pass($this->name(), sprintf('%s will be uploaded as the server .env', $envFile))
                : CheckResult::fail($this->name(), sprintf('shared.env_file [%s] does not exist.', $envFile));
        }

        if (! $context->connected() || $context->connection === null) {
            return null;
        }

        $remote = $context->strategy->name() === 'atomic'
            ? $context->layout()->shared('.env')
            : $context->layout()->within($context->environment->path(), '.env');

        if ($context->connection->exists($remote)) {
            return CheckResult::pass($this->name(), $remote);
        }

        $message = sprintf('[%s] does not exist on the server.', $remote);
        $hint = 'Upload your production .env there, or set shared.env_file to a local file (e.g. .env.production).';

        return $context->strategy->name() === 'atomic'
            ? CheckResult::fail($this->name(), $message, $hint)
            : CheckResult::warn($this->name(), $message, $hint);
    }
}
