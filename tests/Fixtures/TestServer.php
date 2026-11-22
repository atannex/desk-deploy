<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Fixtures;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Starts the Python test servers in tests/Fixtures/servers.
 *
 * They are opt-in: set DESK_DEPLOY_TEST_PYTHON to a Python interpreter that
 * has asyncssh (SSH/SFTP) and pyftpdlib + pyopenssl (FTP/FTPS) installed.
 */
final class TestServer
{
    private function __construct(
        private readonly Process $process,
        public readonly int $port,
    ) {}

    public static function python(string $module): ?string
    {
        $python = getenv('DESK_DEPLOY_TEST_PYTHON') ?: ($_ENV['DESK_DEPLOY_TEST_PYTHON'] ?? null);

        if (! is_string($python) || $python === '' || ! is_executable($python)) {
            return null;
        }

        $check = new Process([$python, '-c', 'import '.$module]);
        $check->run();

        return $check->isSuccessful() ? $python : null;
    }

    /**
     * @param  list<string>  $arguments
     */
    public static function start(string $python, string $script, array $arguments): self
    {
        $port = self::freePort();
        $process = new Process([$python, dirname(__DIR__).'/Fixtures/servers/'.$script, (string) $port, ...$arguments]);
        $process->setTimeout(null);
        $process->start();

        $deadline = microtime(true) + 15;

        while (! str_contains($process->getOutput(), 'ready')) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $process->stop(0);

                throw new RuntimeException('Test server did not start: '.$process->getErrorOutput());
            }

            usleep(50_000);
        }

        return new self($process, $port);
    }

    public function stop(): void
    {
        $this->process->stop(1);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw new RuntimeException('No free port.');
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
