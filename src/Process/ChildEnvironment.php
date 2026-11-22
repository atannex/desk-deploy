<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Process;

use Dotenv\Dotenv;
use Throwable;

/**
 * Builds the environment for child processes. Symfony Process inherits the
 * parent's environment, which holds the deploying application's .env (APP_KEY,
 * DB_PASSWORD, ...) and the DESK_DEPLOY_* credentials; neither must reach
 * composer/npm scripts, hooks or a local target application.
 */
final class ChildEnvironment
{
    /** @var list<string>|null */
    private static ?array $applicationKeys = null;

    /**
     * @param  array<string, string>  $environment  explicit variables, which always win
     * @return array<string, string|false>
     */
    public static function for(array $environment = []): array
    {
        $scrubbed = [];

        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $key) {
            if (is_string($key) && str_starts_with($key, 'DESK_DEPLOY_')) {
                $scrubbed[$key] = false;
            }
        }

        foreach (self::applicationKeys() as $key) {
            $scrubbed[$key] = false;
        }

        return array_merge($scrubbed, $environment);
    }

    /**
     * Keys defined in the deploying application's .env file.
     *
     * @return list<string>
     */
    private static function applicationKeys(): array
    {
        if (self::$applicationKeys !== null) {
            return self::$applicationKeys;
        }

        $keys = [];

        try {
            $file = function_exists('app') && app()->bound('path.base') ? app()->environmentFilePath() : null;

            if (is_string($file) && is_file($file)) {
                $keys = array_keys(Dotenv::parse((string) file_get_contents($file)));
            }
        } catch (Throwable) {
            // An unreadable or invalid .env simply contributes no keys.
        }

        return self::$applicationKeys = array_values(array_filter($keys, 'is_string'));
    }

    /**
     * @internal for tests
     */
    public static function flush(): void
    {
        self::$applicationKeys = null;
    }
}
