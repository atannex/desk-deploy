<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

/**
 * A live connection to a deployment target: filesystem access plus, where the
 * target allows it, command execution.
 */
interface ConnectionInterface extends CommandExecutor, TransferDriver
{
    public function connect(): void;

    public function disconnect(): void;

    public function isConnected(): bool;

    /** Credential-free description such as "sftp://deploy@example.com:22". */
    public function describe(): string;
}
