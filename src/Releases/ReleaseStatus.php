<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Releases;

enum ReleaseStatus: string
{
    case PENDING = 'pending';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case ROLLED_BACK = 'rolled_back';
}
