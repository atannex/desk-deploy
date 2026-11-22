<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Contracts\DeploymentObserver;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Psr\Log\LoggerInterface;

/**
 * Structured, redacted logging for one deployment. Entries go to the
 * configured Laravel log channel, to the live observer (console) and are kept
 * in memory for the deployment record.
 */
final class DeploymentLogger
{
    private const MAX_ENTRIES = 1000;

    /** @var list<array{time: string, level: string, message: string}> */
    private array $entries = [];

    private ?DeploymentObserver $observer = null;

    /** @var array<string, string> */
    private array $context = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly SecretRedactor $redactor,
    ) {}

    public function observe(?DeploymentObserver $observer): void
    {
        $this->observer = $observer;
    }

    /**
     * @param  array<string, string>  $context
     */
    public function withContext(array $context): void
    {
        $this->context = $context;
    }

    public function redact(string $text): string
    {
        return $this->redactor->redact($text);
    }

    public function debug(string $message): void
    {
        $this->log('debug', $message);
    }

    public function info(string $message): void
    {
        $this->log('info', $message);
    }

    public function warning(string $message): void
    {
        $this->log('warning', $message);
    }

    public function error(string $message): void
    {
        $this->log('error', $message);
    }

    public function progress(string $label, int $current, int $total): void
    {
        $this->observer?->progress($label, $current, $total);
    }

    /**
     * @return list<array{time: string, level: string, message: string}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    private function log(string $level, string $message): void
    {
        $message = $this->redactor->redact($message);

        if (count($this->entries) < self::MAX_ENTRIES) {
            $this->entries[] = ['time' => date(DATE_ATOM), 'level' => $level, 'message' => $message];
        }

        $this->logger->log($level, '[desk-deploy] '.$message, $this->context);
        $this->observer?->message($level, $message);
    }
}
