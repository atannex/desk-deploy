<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Checks\DiagnosticContext;

/**
 * A diagnostic used by preflight (before deploying) and by deploy:doctor.
 */
interface PreflightCheck
{
    public function name(): string;

    /**
     * Returns null when the check does not apply to the given context.
     */
    public function run(DiagnosticContext $context): ?CheckResult;
}
