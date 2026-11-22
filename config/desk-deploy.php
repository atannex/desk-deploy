<?php

/*
|--------------------------------------------------------------------------
| Desk Deploy
|--------------------------------------------------------------------------
|
| One deployment interface, multiple drivers (local, ssh, sftp, ftp, ftps),
| multiple strategies (atomic, in_place, git) and one deployment lifecycle.
|
| Credentials must come from environment variables (or CI secrets). Never
| commit passwords, passphrases or private keys to this file.
|
| Lists (such as "exclude") defined inside an environment REPLACE the global
| list; associative arrays are merged key by key.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Default environment
    |--------------------------------------------------------------------------
    |
    | Used when "php artisan deploy" is called without an environment name.
    |
    */

    'default' => env('DESK_DEPLOY_ENVIRONMENT', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Environments (deployment targets)
    |--------------------------------------------------------------------------
    |
    | driver:   local | ssh | sftp | ftp | ftps
    | strategy: atomic   - releases/ + shared/ + "current" symlink (VPS, dedicated, CloudPanel)
    |           in_place - files synchronised into "path" (shared hosting, cPanel)
    |           git      - fetch + checkout inside "path" on the server (requires git + ssh)
    |
    | "php artisan deploy:init" inserts new environments below the marker.
    |
    */

    'environments' => [

        'production' => [
            'driver' => env('DESK_DEPLOY_DRIVER', 'ssh'),
            'strategy' => env('DESK_DEPLOY_STRATEGY', 'atomic'),

            // Ask for confirmation before deploying (skip with --force).
            'confirm' => true,

            'connection' => [
                'host' => env('DESK_DEPLOY_HOST'),
                'port' => (int) (env('DESK_DEPLOY_PORT') ?: 22),
                'username' => env('DESK_DEPLOY_USERNAME'),

                // Password authentication (SSH/SFTP/FTP).
                'password' => env('DESK_DEPLOY_PASSWORD'),

                // Private key authentication: a path to the key OR the key contents (CI secrets).
                'private_key' => env('DESK_DEPLOY_PRIVATE_KEY'),
                'passphrase' => env('DESK_DEPLOY_PASSPHRASE'),

                'timeout' => (int) env('DESK_DEPLOY_TIMEOUT', 30),
                // Extra connection attempts for transient network errors (never for host key problems).
                'retries' => 2,

                // SFTP/local: set to false to never run remote commands, even if the account allows it.
                'execute' => true,

                // SSH host key verification. Trust a server with "php artisan deploy:trust",
                // or pin its fingerprint(s) here: "SHA256:..." (comma separated).
                'host_key' => env('DESK_DEPLOY_HOST_KEY'),
                // An OpenSSH known_hosts file. Defaults to the package's own file in storage_path.
                'known_hosts' => env('DESK_DEPLOY_KNOWN_HOSTS'),
                // Never disable this for production servers.
                'strict_host_key_checking' => true,

                // FTP / FTPS only.
                'passive' => true,
                'verify_peer' => true,
                // CA bundle for FTPS servers using a private certificate authority.
                'ca_file' => null,
                // FTPS on port 990 (implicit TLS) instead of AUTH TLS (explicit, the default).
                'implicit_tls' => false,
                // Use the non-standard SITE CHMOD command to apply transfer permissions.
                'permissions' => false,
            ],

            // Deployment root on the server. Atomic: holds releases/, shared/ and current.
            'path' => env('DESK_DEPLOY_PATH', '/var/www/app'),

            // In-place only: a separate web root (e.g. ~/public_html) that receives the
            // contents of public/. index.php is rewritten to load the application from "path".
            'public_path' => null,

            // Public URL, used by the HTTP health check and generated workflows.
            'url' => env('DESK_DEPLOY_URL'),

            // Remote executables (when remote execution is available).
            'php' => env('DESK_DEPLOY_PHP', 'php'),
            'composer' => env('DESK_DEPLOY_COMPOSER', 'composer'),

            // Force capabilities on or off when detection is not appropriate,
            // e.g. ['composer' => false] to never run composer remotely.
            'capabilities' => [],

            // Remote command timeout in seconds.
            'command_timeout' => 600,

            'releases' => [
                // Successful releases kept on the server (atomic). The active release is never removed.
                'keep' => 5,
            ],

            'shared' => [
                // Linked from shared/ into every atomic release.
                'files' => ['.env'],
                'directories' => ['storage'],
                // Optional local file uploaded to shared/.env (atomic) or .env (in_place) on
                // every deployment, e.g. '.env.production' (relative to the project). Never packaged.
                'env_file' => null,
                // Octal permissions for the uploaded .env (e.g. 0640). Null keeps the server default;
                // make sure the PHP process user can still read it.
                'env_permissions' => null,
            ],

            'migrations' => [
                'enabled' => true,
                'command' => 'migrate --force',
                // Applications are rolled back; databases are not. Migrations are never reverted
                // automatically unless this is set to true AND a rollback command is configured.
                'rollback_database' => false,
                'rollback_command' => null,
                // Ask before running migrations in interactive sessions.
                'require_confirmation' => false,
            ],

            'maintenance' => [
                // Put the application in maintenance mode around migrations/activation.
                'enabled' => false,
                'arguments' => ['--retry=60'],
            ],

            'optimize' => [
                'enabled' => true,
                'commands' => ['optimize'],
            ],

            // Create public/storage -> storage/app/public.
            'storage_link' => true,

            'health_check' => [
                'enabled' => true,
                // Absolute URL or a path appended to "url". Laravel 11+ ships /up.
                'url' => env('DESK_DEPLOY_HEALTH_URL'),
                'expected_status' => 200,
                'expected_content' => null,
                'timeout' => 10,
                'retries' => 3,
                'interval' => 5,
                'verify_ssl' => true,
                // Run "php artisan --version" in the new release (requires remote execution).
                'artisan' => true,
            ],

            'rollback' => [
                // Atomic deployments only: restore the previous release when health checks fail.
                'automatic' => true,
            ],

            // Hook commands. Each entry is a string, an argv array, or
            // ['run' => '...', 'on' => 'remote'|'local', 'timeout' => 60, 'on_failure' => 'abort'|'continue', 'shell' => false]
            // Remote hooks run inside the release directory; local hooks inside the project.
            'hooks' => [
                // 'after_activate' => ['php artisan queue:restart'],
            ],

            'git' => [
                'repository' => env('DESK_DEPLOY_GIT_REPOSITORY'),
                'remote' => 'origin',
                'branch' => env('DESK_DEPLOY_GIT_BRANCH', 'main'),
                // Uncommitted changes on the server abort a git deployment unless this is true.
                'discard_local_changes' => false,
            ],
        ],

        // desk-deploy:environments

    ],

    /*
    |--------------------------------------------------------------------------
    | Build
    |--------------------------------------------------------------------------
    |
    | mode:   local    - copy the project to an isolated workspace and build there
    |         ci       - the checkout is already built (CI ran composer/npm); package it as-is
    |         remote   - upload sources and run composer (and node) on the server
    |         artifact - deploy a prebuilt artifact (--artifact=path or artifact.path)
    | source: working_tree - the files on disk (local mode)
    |         git          - "git archive" of HEAD, --branch or --commit (local mode)
    |
    */

    'build' => [
        'mode' => env('DESK_DEPLOY_BUILD', 'local'),
        'source' => 'working_tree',
        'timeout' => 900,

        // Optional env file copied into the build workspace as .env while building (Vite reads
        // VITE_* variables from it). It is removed before packaging and never deployed.
        'env_file' => null,

        'php' => [
            'enabled' => true,
            'command' => 'composer',
            'arguments' => [
                'install',
                '--no-dev',
                '--prefer-dist',
                '--optimize-autoloader',
                '--no-interaction',
                '--no-progress',
            ],
        ],

        'node' => [
            // true, false, or "auto" (enabled when package.json has a "build" script).
            'enabled' => 'auto',
            // npm, pnpm, yarn or bun. Null detects it from the lock file.
            'package_manager' => null,
            // Null uses the package manager's defaults (e.g. "npm ci" / "npm run build").
            'install_command' => null,
            'build_command' => null,
        ],

        'artifact' => [
            'format' => 'zip',
            // Prebuilt artifact for build mode "artifact".
            'path' => env('DESK_DEPLOY_ARTIFACT'),
            // Expected SHA-256. When null, a "<artifact>.sha256" file next to the artifact is used.
            'checksum' => env('DESK_DEPLOY_ARTIFACT_CHECKSUM'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Transfer
    |--------------------------------------------------------------------------
    |
    | Patterns use .gitignore syntax: "/x" anchors to the project root, "x/"
    | matches directories, "*" and "**" are globs.
    |
    | Whatever these lists say, .git/, .env and .env.* files (at any depth,
    | except .env.example), auth.json, .npmrc, .git-credentials, .netrc and
    | the files named by shared.env_file, build.env_file,
    | connection.private_key and connection.known_hosts are never deployed
    | or packaged. An environment's own "exclude" list REPLACES this one, so
    | copy the credential patterns below when you override it.
    |
    */

    'transfer' => [
        'exclude' => [
            '.git/',
            '.github/',
            '.idea/',
            '.vscode/',
            '.fleet/',
            '.DS_Store',
            'node_modules/',
            '/.env',
            '/.env.*',
            '**/.env',
            '**/.env.*',
            // Credentials and keys. auth.json/.npmrc/.yarnrc.yml are still copied into
            // the private build workspace so Composer and npm can reach private registries.
            'auth.json',
            '.npmrc',
            '.yarnrc.yml',
            '.git-credentials',
            '.netrc',
            '.htpasswd',
            '*.pem',
            '*.key',
            'id_rsa*',
            'id_ed25519*',
            'id_ecdsa*',
            '/tests/',
            '/.phpunit.cache/',
            '/.phpunit.result.cache',
            '/storage/**',
            '/bootstrap/cache/config.php',
            '/bootstrap/cache/routes-*.php',
            '/bootstrap/cache/events.php',
            '/public/hot',
            '/public/storage',
        ],

        // Re-include paths matched by "exclude".
        'include' => [
            '/.env.example',
            '/storage/**/.gitignore',
            // CA bundles shipped by packages (e.g. composer/ca-bundle) are not secrets.
            '/vendor/**/*.pem',
        ],

        // Remote paths that are never overwritten or deleted by in-place deployments.
        'protected' => [
            '.env',
            'storage/',
            '.desk-deploy/',
        ],

        // Skip files ignored by git when collecting sources (local build, working_tree).
        'respect_gitignore' => false,

        // In-place: delete files that a previous Desk Deploy deployment uploaded and that no
        // longer exist locally. Files Desk Deploy never uploaded are never touched.
        'delete_removed_files' => false,

        // Upload a single zip and extract it remotely when unzip is available ("auto"),
        // always transfer file by file (false), or require extraction (true).
        'archive' => 'auto',

        'retries' => 3,
        'retry_delay' => 2,

        // Octal permissions applied to uploaded files/directories where supported, e.g. 0644 / 0755.
        'file_permissions' => null,
        'directory_permissions' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Locking
    |--------------------------------------------------------------------------
    |
    | A lock is held locally and on the target for the duration of a
    | deployment. Locks older than "stale_after" seconds may be broken with
    | --force.
    |
    */

    'lock' => [
        'stale_after' => 3600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Local storage, history and logging
    |--------------------------------------------------------------------------
    */

    'storage_path' => storage_path('desk-deploy'),

    'history' => [
        'path' => storage_path('desk-deploy/history'),
        'limit' => 100,
    ],

    'logging' => [
        // A channel from config/logging.php. Null uses the default channel.
        'channel' => env('DESK_DEPLOY_LOG_CHANNEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | A JSON webhook (compatible with Slack/Discord/Mattermost incoming hooks)
    | notified when deployments and manual rollbacks finish. "events" selects
    | which outcomes are sent:
    |   completed    a deployment succeeded (possibly with warnings)
    |   failed       a deployment or a manual rollback failed / was cancelled
    |   rolled_back  a deployment failed and was rolled back automatically,
    |                or a manual rollback (deploy:rollback) succeeded
    | The payload's deployment.type is "deploy" or "rollback". For anything
    | richer, listen to the Desk Deploy events in your application.
    |
    */

    'notifications' => [
        'webhook_url' => env('DESK_DEPLOY_WEBHOOK_URL'),
        'events' => ['completed', 'failed', 'rolled_back'],
    ],

];
