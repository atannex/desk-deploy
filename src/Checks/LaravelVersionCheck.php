<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;

class LaravelVersionCheck implements PreflightCheck
{
    public function name(): string
    {
        return 'Laravel version';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        $version = app()->version();
        $major = (int) explode('.', $version)[0];

        if (in_array($major, [12, 13], true)) {
            return CheckResult::pass($this->name(), 'Laravel '.$version);
        }

        return CheckResult::warn($this->name(), sprintf('Laravel %s has not been verified with Desk Deploy (supported: 12, 13).', $version));
    }
}
