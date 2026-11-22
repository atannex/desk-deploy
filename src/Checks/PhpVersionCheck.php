<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Support\Version;

/**
 * Local PHP version, and the remote PHP CLI version compared with the PHP
 * that built the vendor directory.
 */
class PhpVersionCheck implements PreflightCheck
{
    public const MINIMUM = '8.3.0';

    public function name(): string
    {
        return 'PHP version';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        if (! Version::satisfies(PHP_VERSION, self::MINIMUM)) {
            return CheckResult::fail($this->name(), sprintf('Local PHP %s is older than the required %s.', PHP_VERSION, self::MINIMUM));
        }

        $remote = $context->remotePhpVersion();

        if ($remote === null) {
            return CheckResult::pass($this->name(), sprintf('Local PHP %s (remote PHP CLI not checked)', PHP_VERSION));
        }

        if (! Version::satisfies($remote, '8.2.0')) {
            return CheckResult::fail($this->name(), sprintf('Remote PHP CLI %s is too old for Laravel 12+.', $remote), 'Set "php" in the environment to a newer PHP binary, e.g. /usr/bin/php8.3.');
        }

        $local = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

        if ($context->buildMode !== BuildMode::REMOTE && ! Version::satisfies($remote, $local.'.0')) {
            return CheckResult::warn(
                $this->name(),
                sprintf('Dependencies are built with PHP %s but the server runs PHP %s.', $local, $remote),
                sprintf('Pin composer\'s platform (composer config platform.php %s) or build with the server\'s PHP version.', $remote),
            );
        }

        return CheckResult::pass($this->name(), sprintf('Local PHP %s, remote PHP %s', PHP_VERSION, $remote));
    }
}
