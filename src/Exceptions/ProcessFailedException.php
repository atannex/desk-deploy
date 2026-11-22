<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Exceptions;

use Atannex\DeskDeploy\Process\ProcessResult;

/**
 * Raised when a local or remote command exits unsuccessfully or times out.
 */
class ProcessFailedException extends DeploymentException
{
    public function __construct(
        string $message,
        public readonly ?ProcessResult $result = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResult(ProcessResult $result, string $context = 'Command'): self
    {
        $tail = trim($result->errorOutput !== '' ? $result->errorOutput : $result->output);
        $lines = array_slice(preg_split('/\R/', $tail) ?: [], -15);

        $message = $result->timedOut
            ? sprintf('%s timed out: %s', $context, $result->command)
            : sprintf('%s failed with exit code %d: %s', $context, $result->exitCode, $result->command);

        if ($lines !== [] && $lines !== ['']) {
            $message .= PHP_EOL.implode(PHP_EOL, $lines);
        }

        return new self($message, $result);
    }
}
