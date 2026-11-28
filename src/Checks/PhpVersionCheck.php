<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Support\Version;

/**
 * Local PHP version, and the remote PHP CLI version compared with the PHP
 * that built the vendor directory. When composer.json pins config.platform.php,
 * Composer resolves dependencies for that version, so it is compared instead.
 */
class PhpVersionCheck implements PreflightCheck
{
    public const MINIMUM = '8.3.0';

    public function __construct(
        private readonly ?string $composerFile = null,
    ) {}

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

        $pinned = $this->platformPin();

        if ($pinned !== null && $context->buildMode !== BuildMode::REMOTE) {
            if (! Version::satisfies($remote, $pinned)) {
                return CheckResult::warn(
                    $this->name(),
                    sprintf('Composer\'s platform is pinned to PHP %s but the server runs PHP %s.', $pinned, $remote),
                    sprintf('Lower the pin (composer config platform.php %s) and run composer update.', $remote),
                );
            }

            return CheckResult::pass($this->name(), sprintf('Local PHP %s, remote PHP %s (dependencies pinned to PHP %s)', PHP_VERSION, $remote, $pinned));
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

    /**
     * The PHP version pinned with config.platform.php in the project's composer.json.
     */
    private function platformPin(): ?string
    {
        $file = $this->composerFile ?? base_path('composer.json');

        if (! is_file($file)) {
            return null;
        }

        $composer = json_decode((string) file_get_contents($file), true);
        $pin = is_array($composer) ? ($composer['config']['platform']['php'] ?? null) : null;

        return is_string($pin) && Version::extract($pin) !== null ? $pin : null;
    }
}
