<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

enum StageStatus: string
{
    case PASSED = 'passed';
    case WARNING = 'warning';
    case SKIPPED = 'skipped';
    case FAILED = 'failed';

    public function label(): string
    {
        return strtoupper($this->value);
    }
}
