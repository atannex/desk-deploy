<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

enum CheckStatus: string
{
    case PASS = 'pass';
    case WARN = 'warn';
    case FAIL = 'fail';
}
