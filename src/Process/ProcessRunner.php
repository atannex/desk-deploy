<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Process;

use Atannex\DeskDeploy\Exceptions\ProcessFailedException;
use Atannex\DeskDeploy\Security\CommandValidator;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs local processes as argument arrays (never through a shell) with
 * timeouts, exit code validation and redacted output.
 */
class ProcessRunner
{
    public function __construct(
        private readonly SecretRedactor $redactor,
        private readonly CommandValidator $validator,
    ) {}

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     * @param  (callable(string): void)|null  $onOutput
     */
    public function run(
        array $command,
        ?string $workingDirectory = null,
        array $environment = [],
        ?float $timeout = 300.0,
        ?callable $onOutput = null,
    ): ProcessResult {
        $this->validator->assertExecutable($command[0] ?? '');

        $process = new Process($command, $workingDirectory, ChildEnvironment::for($environment), null, $timeout);
        $display = $this->redactor->redact(implode(' ', array_map(RemoteCommand::quote(...), $command)));
        $started = microtime(true);
        $timedOut = false;

        try {
            $process->run(function (string $type, string $buffer) use ($onOutput): void {
                if ($onOutput !== null) {
                    $onOutput($this->redactor->redact($buffer));
                }
            });
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        }

        return new ProcessResult(
            command: $display,
            exitCode: $timedOut ? 124 : ($process->getExitCode() ?? 1),
            output: $this->redactor->redact($process->getOutput()),
            errorOutput: $this->redactor->redact($process->getErrorOutput()),
            duration: microtime(true) - $started,
            timedOut: $timedOut,
        );
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     * @param  (callable(string): void)|null  $onOutput
     */
    public function mustRun(
        array $command,
        ?string $workingDirectory = null,
        array $environment = [],
        ?float $timeout = 300.0,
        ?callable $onOutput = null,
        string $context = 'Command',
    ): ProcessResult {
        $result = $this->run($command, $workingDirectory, $environment, $timeout, $onOutput);

        if (! $result->successful()) {
            throw ProcessFailedException::fromResult($result, $context);
        }

        return $result;
    }

    public function find(string $executable): ?string
    {
        if (str_contains($executable, '/')) {
            return is_file($executable) && is_executable($executable) ? $executable : null;
        }

        return (new ExecutableFinder)->find($executable);
    }
}
