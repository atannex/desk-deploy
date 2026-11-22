<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Hooks;

use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Exceptions\ProcessFailedException;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\ProcessRunner;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Throwable;

/**
 * Runs the hooks configured for a hook point.
 *
 * Remote hooks run in the application directory on the target (the new
 * release for atomic deployments). Local hooks run in the project directory.
 * Every hook receives DESK_DEPLOY_* environment variables describing the
 * deployment (plus DESK_DEPLOY_ROLLBACK_* during rollbacks). Hooks run
 * only at their documented points and only when configured.
 */
class HookExecutor
{
    public function __construct(
        private readonly HookManager $hooks,
        private readonly ProcessRunner $runner,
        private readonly SecretRedactor $redactor,
    ) {}

    public function run(HookPoint $point, DeploymentContext $context, ?string $remoteDirectory = null): void
    {
        foreach ($this->hooks->hooks($context->environment, $point) as $hook) {
            $context->logger->info(sprintf('Running %s hook (%s): %s', $point->value, $hook->location, $hook->display()));

            try {
                $result = $hook->location === 'local'
                    ? $this->runLocal($hook, $context)
                    : $this->runRemote($hook, $context, $remoteDirectory);
            } catch (Throwable $exception) {
                $this->handleFailure($hook, $context, $exception->getMessage());

                continue;
            }

            if (trim($result->output) !== '') {
                $context->logger->debug(trim($result->output));
            }

            if (! $result->successful()) {
                $this->handleFailure($hook, $context, ProcessFailedException::fromResult($result, ucfirst(str_replace('_', ' ', $point->value)).' hook')->getMessage());
            }
        }
    }

    private function runLocal(DeploymentHook $hook, DeploymentContext $context): ProcessResult
    {
        $environment = $this->environment($context);

        if ($hook->shell !== null) {
            $context->logger->warning('Running a shell hook; its contents are executed by /bin/sh as configured.');

            return $this->runner->run(['/bin/sh', '-c', $hook->shell], base_path(), $environment, (float) $hook->timeout);
        }

        return $this->runner->run($hook->arguments, base_path(), $environment, (float) $hook->timeout);
    }

    private function runRemote(DeploymentHook $hook, DeploymentContext $context, ?string $remoteDirectory): ProcessResult
    {
        if (! $context->connection()->canExecute()) {
            $context->skip(
                sprintf('%s hook "%s"', $hook->point->value, $hook->display()),
                'remote execution is unavailable on this target',
                'Run it manually on the server.',
            );

            return new ProcessResult($hook->display(), 0, '');
        }

        $directory = $remoteDirectory ?? $this->defaultDirectory($context);
        $command = $hook->shell !== null
            ? RemoteCommand::shell($hook->shell, $directory, $this->environment($context))
            : RemoteCommand::make($this->resolvePhp($hook->arguments, $context), $directory, $this->environment($context));

        return $context->connection()->execute($command, $hook->timeout);
    }

    /**
     * DESK_DEPLOY_* variables, plus the rollback being performed (if any):
     * DESK_DEPLOY_ROLLBACK_FROM, DESK_DEPLOY_ROLLBACK_TO and
     * DESK_DEPLOY_ROLLBACK_AUTOMATIC ("1" or "0").
     *
     * @return array<string, string>
     */
    private function environment(DeploymentContext $context): array
    {
        $environment = $context->hookEnvironment();
        $rollback = $context->metadata['rollback'] ?? null;

        if (is_array($rollback)) {
            $environment += array_filter([
                'DESK_DEPLOY_ROLLBACK_FROM' => is_string($rollback['from'] ?? null) ? $rollback['from'] : '',
                'DESK_DEPLOY_ROLLBACK_TO' => is_string($rollback['to'] ?? null) ? $rollback['to'] : '',
                'DESK_DEPLOY_ROLLBACK_AUTOMATIC' => ($rollback['automatic'] ?? false) === true ? '1' : '0',
            ], static fn (string $value): bool => $value !== '');
        }

        return $environment;
    }

    /**
     * "php artisan ..." uses the environment's configured PHP binary.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private function resolvePhp(array $arguments, DeploymentContext $context): array
    {
        if ($arguments[0] === 'php') {
            $arguments[0] = $context->environment->phpBinary();
        }

        return $arguments;
    }

    private function defaultDirectory(DeploymentContext $context): string
    {
        if ($context->release !== null || $context->strategy->name() !== 'atomic') {
            return $context->applicationPath();
        }

        return $context->environment->path();
    }

    private function handleFailure(DeploymentHook $hook, DeploymentContext $context, string $message): void
    {
        // Exception messages may carry command lines or output; never let them leave unredacted.
        $message = $this->redactor->redact($message);

        if ($hook->continueOnFailure) {
            $context->warn(sprintf('%s hook failed (continuing as configured): %s', $hook->point->value, $message));

            return;
        }

        throw new ProcessFailedException($message);
    }
}
