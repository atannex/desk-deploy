<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Security;

use Atannex\DeskDeploy\Exceptions\UnsafeCommandException;

/**
 * Turns configured command strings into argument vectors without ever
 * handing them to a shell.
 *
 * Quoting with '...' and "..." is honoured so that arguments may contain
 * spaces, but unquoted shell operators (pipes, redirects, command chaining,
 * substitutions) are rejected: commands run as argv arrays, so those
 * operators would not behave as the author expects anyway.
 */
final class CommandValidator
{
    private const SHELL_OPERATORS = [';', '&', '|', '`', '$', '>', '<', '(', ')', "\n", "\r"];

    private const EXECUTABLE_PATTERN = '/^(?!.*(^|\/)\.\.(\/|$))[A-Za-z0-9_.\/+@~-]+$/';

    private const ARTISAN_COMMAND_PATTERN = '/^[A-Za-z][A-Za-z0-9:_-]*$/';

    /**
     * @param  string|list<string>  $command
     * @return list<string>
     */
    public function arguments(string|array $command): array
    {
        $arguments = is_array($command) ? $this->fromArray($command) : $this->tokenize($command);

        if ($arguments === []) {
            throw new UnsafeCommandException('Commands must not be empty.');
        }

        $this->assertExecutable($arguments[0]);

        return $arguments;
    }

    /**
     * @return list<string>
     */
    public function tokenize(string $command): array
    {
        $tokens = [];
        $current = '';
        $hasToken = false;
        $quote = null;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];

            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                } elseif ($char === '\\' && $quote === '"' && $i + 1 < $length && in_array($command[$i + 1], ['"', '\\'], true)) {
                    $current .= $command[++$i];
                } else {
                    $current .= $char;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
                $hasToken = true;

                continue;
            }

            if ($char === ' ' || $char === "\t") {
                if ($hasToken) {
                    $tokens[] = $current;
                    $current = '';
                    $hasToken = false;
                }

                continue;
            }

            if (in_array($char, self::SHELL_OPERATORS, true)) {
                throw new UnsafeCommandException(sprintf(
                    'Command [%s] contains the shell operator [%s]. Commands are executed without a shell; quote the argument or split the command into separate entries.',
                    $command,
                    trim($char) === '' ? 'newline' : $char,
                ));
            }

            $current .= $char;
            $hasToken = true;
        }

        if ($quote !== null) {
            throw new UnsafeCommandException(sprintf('Command [%s] has an unterminated quote.', $command));
        }

        if ($hasToken) {
            $tokens[] = $current;
        }

        return $tokens;
    }

    public function assertExecutable(string $executable): void
    {
        if (preg_match(self::EXECUTABLE_PATTERN, $executable) !== 1) {
            throw new UnsafeCommandException(sprintf('[%s] is not a valid executable name or path.', $executable));
        }
    }

    /**
     * Validates an Artisan invocation such as "migrate --force" and returns its arguments.
     *
     * @param  string|list<string>  $command
     * @return list<string>
     */
    public function artisan(string|array $command): array
    {
        $arguments = is_array($command) ? $this->fromArray($command) : $this->tokenize($command);

        // Accept "php artisan migrate" and "artisan migrate" as well as "migrate".
        if (($arguments[0] ?? null) === 'php' && ($arguments[1] ?? null) === 'artisan') {
            $arguments = array_slice($arguments, 2);
        } elseif (($arguments[0] ?? null) === 'artisan') {
            $arguments = array_slice($arguments, 1);
        }

        if ($arguments === [] || preg_match(self::ARTISAN_COMMAND_PATTERN, $arguments[0]) !== 1) {
            throw new UnsafeCommandException(sprintf('[%s] is not a valid Artisan command.', is_array($command) ? implode(' ', $command) : $command));
        }

        return $arguments;
    }

    /**
     * @param  array<array-key, mixed>  $command
     * @return list<string>
     */
    private function fromArray(array $command): array
    {
        $arguments = [];

        foreach ($command as $argument) {
            if (! is_string($argument) && ! is_int($argument)) {
                throw new UnsafeCommandException('Command arguments must be strings.');
            }

            $argument = (string) $argument;

            if (str_contains($argument, "\0")) {
                throw new UnsafeCommandException('Command arguments must not contain NUL bytes.');
            }

            $arguments[] = $argument;
        }

        return $arguments;
    }
}
