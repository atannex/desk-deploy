<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Configuration;

final readonly class ValidationResult
{
    /**
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $errors = [],
        public array $warnings = [],
    ) {}

    public function passes(): bool
    {
        return $this->errors === [];
    }
}
