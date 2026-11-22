<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

final readonly class CheckResult
{
    public function __construct(
        public string $name,
        public CheckStatus $status,
        public string $message,
        public ?string $hint = null,
    ) {}

    public static function pass(string $name, string $message): self
    {
        return new self($name, CheckStatus::PASS, $message);
    }

    public static function warn(string $name, string $message, ?string $hint = null): self
    {
        return new self($name, CheckStatus::WARN, $message, $hint);
    }

    public static function fail(string $name, string $message, ?string $hint = null): self
    {
        return new self($name, CheckStatus::FAIL, $message, $hint);
    }

    public function failed(): bool
    {
        return $this->status === CheckStatus::FAIL;
    }
}
