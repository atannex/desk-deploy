<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Process;

use Atannex\DeskDeploy\Exceptions\UnsafeCommandException;

/**
 * A command to run on a deployment target.
 *
 * Commands are argument vectors by default. Each connection renders them in
 * the safest form it supports: the local connection executes the argv array
 * directly, SSH connections quote every argument for the remote POSIX shell.
 * Raw shell commands exist only for hooks that explicitly opt into "shell".
 */
final readonly class RemoteCommand
{
    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    private function __construct(
        public array $arguments,
        public ?string $shell,
        public ?string $workingDirectory,
        public array $environment,
    ) {
        foreach (array_keys($environment) as $name) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new UnsafeCommandException(sprintf('[%s] is not a valid environment variable name.', $name));
            }
        }
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public static function make(array $arguments, ?string $workingDirectory = null, array $environment = []): self
    {
        if ($arguments === []) {
            throw new UnsafeCommandException('Remote commands must not be empty.');
        }

        return new self($arguments, null, $workingDirectory, $environment);
    }

    /**
     * Raw shell command. Only used when the user explicitly configured a hook with "shell" => true.
     *
     * @param  array<string, string>  $environment
     */
    public static function shell(string $command, ?string $workingDirectory = null, array $environment = []): self
    {
        if (trim($command) === '') {
            throw new UnsafeCommandException('Remote commands must not be empty.');
        }

        return new self([], $command, $workingDirectory, $environment);
    }

    public function isShell(): bool
    {
        return $this->shell !== null;
    }

    public static function quote(string $argument): string
    {
        if ($argument !== '' && preg_match('/^[A-Za-z0-9_\/.:=,+@%-]+$/', $argument) === 1) {
            return $argument;
        }

        return "'".str_replace("'", "'\\''", $argument)."'";
    }

    /**
     * Renders the command for a POSIX shell (used by SSH targets).
     */
    public function toShellString(): string
    {
        $parts = [];

        if ($this->workingDirectory !== null) {
            $parts[] = 'cd '.self::quote($this->workingDirectory);
        }

        foreach ($this->environment as $name => $value) {
            $parts[] = 'export '.$name.'='.self::quote($value);
        }

        $parts[] = $this->shell ?? implode(' ', array_map(self::quote(...), $this->arguments));

        return implode(' && ', $parts);
    }

    /**
     * Human readable representation for logs (still needs redaction by the caller).
     */
    public function display(): string
    {
        return $this->shell ?? implode(' ', array_map(self::quote(...), $this->arguments));
    }
}
