# Configuration reference

All configuration lives in `config/desk-deploy.php`. This page documents every key, its value in the
published file and, for keys inside an environment, the default the code uses when the key is absent.

- [Configuration reference](#configuration-reference)
  - [How configuration is resolved](#how-configuration-is-resolved)
  - [Top-level keys](#top-level-keys)
  - [Environment keys and code defaults](#environment-keys-and-code-defaults)
    - [Target](#target)
    - [connection](#connection)
    - [Paths and URLs](#paths-and-urls)
    - [Remote executables and capabilities](#remote-executables-and-capabilities)
    - [releases and shared](#releases-and-shared)
    - [migrations](#migrations)
    - [maintenance, optimize and storage\_link](#maintenance-optimize-and-storage_link)
    - [health\_check and rollback](#health_check-and-rollback)
    - [hooks](#hooks)
    - [git](#git)
  - [build](#build)
  - [transfer](#transfer)
  - [lock](#lock)
  - [storage\_path, history and logging](#storage_path-history-and-logging)
  - [notifications](#notifications)
  - [Validation](#validation)
  - [Examples](#examples)
    - [VPS over SSH (atomic)](#vps-over-ssh-atomic)
    - [Shared hosting over SFTP (in-place)](#shared-hosting-over-sftp-in-place)
    - [Shared hosting over FTPS](#shared-hosting-over-ftps)
    - [Git deployment over SSH](#git-deployment-over-ssh)
    - [Local rehearsal](#local-rehearsal)

## How configuration is resolved

When an environment is used, Desk Deploy builds one merged array for it:

1. The environment block `environments.<name>` is taken as-is.
2. The global `build`, `transfer` and `lock` sections are merged with the environment's own `build`,
   `transfer` and `lock` sections (if any). Environment values win.
3. Command line options override the result: `--strategy` replaces `strategy` and `--build` replaces
   `build.mode`.

The merge follows one rule:

> **Lists replace; associative arrays merge key by key.**

A list (a PHP array with sequential numeric keys, such as `transfer.exclude`) defined inside an
environment replaces the global list entirely. An associative array (such as `build.node`) is merged
recursively, so you only specify the keys you want to change.

```php
// Global
'transfer' => [
    'exclude' => ['.git/', 'node_modules/', '/.env', '/tests/', /* ... */],
    'retries' => 3,
],

// Environment
'staging' => [
    // ...
    'transfer' => [
        // REPLACES the global list: re-state every pattern you still need.
        'exclude' => ['.git/', 'node_modules/', '/.env', '/.env.*', '/tests/', '/storage/**', '/docs/'],
        // Merged: retries stays 3, retry_delay becomes 5.
        'retry_delay' => 5,
    ],
    'build' => [
        // Merged: only the package manager changes; enabled, install_command, ... are kept.
        'node' => ['package_manager' => 'pnpm'],
    ],
],
```

Only `build`, `transfer` and `lock` are inherited. Every other key (`connection`, `migrations`,
`health_check`, ...) belongs to the environment alone; when an environment omits a key, the code
default applies, not the value written in the predefined `production` block.

Values whose key name looks sensitive (`password`, `passphrase`, `private_key`, `secret`, `token`,
`api_key`, `access_key`, `credential`, `auth`, ...) are registered with the secret redactor as soon
as the environment is loaded, so they are masked in logs, exceptions, terminal output and history.
`private_key` is registered only when it holds key material (a PEM/PuTTY block or several lines);
a key *path* is not a secret and stays visible, so errors such as `Private key file [...] does not
exist.` name the file. The key file's contents are registered when it is loaded. Credentials in
`git.repository` (`https://user:token@host/...`) and the secret values of an uploaded
`shared.env_file` (`*_PASSWORD`, `*_SECRET`, `*_TOKEN`, `*_KEY`, `*_DSN`, URL passwords) are
registered too. Values shorter than 4 characters cannot be masked; `deploy:validate` warns about
such passwords.

## Top-level keys

| Key             | Published value                                                        | Description                                                                                                                                        |
| --------------- | ---------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `default`       | `env('DESK_DEPLOY_ENVIRONMENT', 'production')`                         | Environment used when a command is run without an environment argument. Falls back to `production` when empty.                                     |
| `environments`  | `['production' => [...]]`                                              | Deployment targets, keyed by name. `deploy:init` inserts new environments at the `// desk-deploy:environments` marker; keep that comment in place. |
| `build`         | see [build](#build)                                                    | Global build settings, inherited by every environment.                                                                                             |
| `transfer`      | see [transfer](#transfer)                                              | Global transfer settings, inherited by every environment.                                                                                          |
| `lock`          | `['stale_after' => 3600]`                                              | Deployment lock settings.                                                                                                                          |
| `storage_path`  | `storage_path('desk-deploy')`                                          | Local working directory.                                                                                                                           |
| `history`       | `['path' => storage_path('desk-deploy/history'), 'limit' => 100]`      | Local deployment history.                                                                                                                          |
| `logging`       | `['channel' => env('DESK_DEPLOY_LOG_CHANNEL')]`                        | Log channel.                                                                                                                                       |
| `notifications` | `['webhook_url' => env('DESK_DEPLOY_WEBHOOK_URL'), 'events' => [...]]` | JSON webhook.                                                                                                                                      |

## Environment keys and code defaults

The "Published" column shows the value in the predefined `production` block. The "Code default"
column is what applies when the key is missing from an environment.

### Target

| Key        | Published                               | Code default | Description                                                                                                                             |
| ---------- | --------------------------------------- | ------------ | --------------------------------------------------------------------------------------------------------------------------------------- |
| `driver`   | `env('DESK_DEPLOY_DRIVER', 'ssh')`      | required     | `local`, `ssh`, `sftp`, `ftp`, `ftps`, or a custom driver. See [Drivers](drivers.md).                                                   |
| `strategy` | `env('DESK_DEPLOY_STRATEGY', 'atomic')` | required     | `atomic`, `in_place`, `git`, or a custom strategy. See [Deployment strategies](deployment-strategies.md).                               |
| `confirm`  | `true`                                  | `false`      | Ask for confirmation before deploying. `--force` skips the prompt; non-interactive sessions fail without `--force` when this is `true`. |

### connection

| Key                        | Published                              | Code default                                                       | Applies to           | Description                                                                                                                                                                                      |
| -------------------------- | -------------------------------------- | ------------------------------------------------------------------ | -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `host`                     | `env('DESK_DEPLOY_HOST')`              | required                                                           | ssh, sftp, ftp, ftps | Server host name or IP.                                                                                                                                                                          |
| `port`                     | `(int) (env('DESK_DEPLOY_PORT') ?: 22)` | `22` (ssh/sftp), `21` (ftp/ftps), `990` (ftps with `implicit_tls`) | remote               | Note that the published block always sets a port, defaulting to 22; set `DESK_DEPLOY_PORT=21` for FTP/FTPS.                                                                                      |
| `username`                 | `env('DESK_DEPLOY_USERNAME')`          | required                                                           | remote               | Login user.                                                                                                                                                                                      |
| `password`                 | `env('DESK_DEPLOY_PASSWORD')`          | `null`                                                             | remote               | Password authentication. Required for FTP/FTPS. For SSH/SFTP it is used only when no `private_key` is set.                                                                                       |
| `private_key`              | `env('DESK_DEPLOY_PRIVATE_KEY')`       | `null`                                                             | ssh, sftp            | Path to a private key (a leading `~/` is expanded with `$HOME`), or the key contents themselves (PEM `-----BEGIN ...` or a PuTTY key), which suits CI secrets. Takes precedence over `password`. |
| `passphrase`               | `env('DESK_DEPLOY_PASSPHRASE')`        | `null`                                                             | ssh, sftp            | Passphrase of the private key.                                                                                                                                                                   |
| `timeout`                  | `(int) env('DESK_DEPLOY_TIMEOUT', 30)` | `30`                                                               | remote               | Connection timeout in seconds. For FTP it is also the time a transfer may stall (below 1 byte/s) before it is aborted.                                                                           |
| `retries`                  | `2`                                    | `2`                                                                | all                  | Extra connection attempts after a connection error (waiting 2 s, 4 s, ... capped at 10 s between attempts). Host key verification failures are never retried.                                    |
| `execute`                  | `true`                                 | `true`                                                             | sftp, local          | Set to `false` to never run remote commands, even when the account allows it. Ignored by the `ssh` driver.                                                                                       |
| `host_key`                 | `env('DESK_DEPLOY_HOST_KEY')`          | `null`                                                             | ssh, sftp            | Pinned fingerprint(s) `SHA256:...`, comma separated or as an array. When set, only these keys are accepted and `known_hosts` is not consulted.                                                   |
| `known_hosts`              | `env('DESK_DEPLOY_KNOWN_HOSTS')`       | `<storage_path>/known_hosts`                                       | ssh, sftp            | OpenSSH `known_hosts` file used for verification and written by `deploy:trust`.                                                                                                                  |
| `strict_host_key_checking` | `true`                                 | `true`                                                             | ssh, sftp            | When `true`, unknown hosts are rejected. A key that differs from a known one is rejected regardless. Never disable for production.                                                               |
| `passive`                  | `true`                                 | `true`                                                             | ftp, ftps            | Passive mode. `false` uses active mode.                                                                                                                                                          |
| `verify_peer`              | `true`                                 | `true`                                                             | ftps                 | Verify the server certificate and host name.                                                                                                                                                     |
| `ca_file`                  | `null`                                 | `null`                                                             | ftps                 | CA bundle for servers using a private certificate authority.                                                                                                                                     |
| `implicit_tls`             | `false`                                | `false`                                                            | ftps                 | Implicit TLS (usually port 990) instead of explicit `AUTH TLS`.                                                                                                                                  |
| `permissions`              | `false`                                | `false`                                                            | ftp, ftps            | Apply transfer permissions with the non-standard `SITE CHMOD` command.                                                                                                                           |

### Paths and URLs

| Key           | Published                                 | Code default | Description                                                                                                                                                                                                                                             |
| ------------- | ----------------------------------------- | ------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `path`        | `env('DESK_DEPLOY_PATH', '/var/www/app')` | required     | Deployment root on the server. Atomic: holds `releases/`, `shared/` and `current`. In-place and Git: the application directory itself. Must not be `/`. The `local` driver requires an absolute path outside the project.                               |
| `public_path` | `null`                                    | `null`       | In-place only: a separate web root (for example `/home/user/public_html`) that receives the contents of `public/`; `index.php` is rewritten to load the application from `path`. See [Shared hosting](shared-hosting.md#separate-web-root-public_path). |
| `url`         | `env('DESK_DEPLOY_URL')`                  | `null`       | Public URL. Base for a relative `health_check.url`.                                                                                                                                                                                                     |

### Remote executables and capabilities

| Key               | Published                                 | Code default | Description                                                                                                                                                                                                                                                                                                                             |
| ----------------- | ----------------------------------------- | ------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `php`             | `env('DESK_DEPLOY_PHP', 'php')`           | `php`        | PHP CLI on the server, e.g. `/usr/bin/php8.3` or `/opt/cpanel/ea-php83/root/usr/bin/php`. Also used for `php` in remote hooks.                                                                                                                                                                                                          |
| `composer`        | `env('DESK_DEPLOY_COMPOSER', 'composer')` | `composer`   | Composer on the server (remote builds and the Git strategy).                                                                                                                                                                                                                                                                            |
| `capabilities`    | `[]`                                      | `[]`         | Force capabilities on or off, e.g. `['composer' => false]`. Overrides always win over detection. Keys: `remote_execution`, `file_transfer`, `symlinks`, `composer`, `artisan`, `git`, `node`, `maintenance_mode`, `atomic_releases`, `file_permissions`, `storage_link`, `health_check`, `archive_extraction`. Values must be booleans. |
| `command_timeout` | `600`                                     | `600`        | Timeout in seconds for remote Artisan, Composer, frontend, Git and `unzip` commands.                                                                                                                                                                                                                                                    |

Overrides change what Desk Deploy believes, not what the server can do: forcing `artisan` to `true`
on an account without remote execution makes the Artisan commands fail instead of being reported as
manual actions. The most useful overrides switch things off, for example `['archive_extraction' => false]`
to upload file by file, or `['artisan' => false]` to never run Artisan remotely.

### releases and shared

| Key                      | Published     | Code default    | Description                                                                                                                                                                                                                |
| ------------------------ | ------------- | --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `releases.keep`          | `5`           | `5` (minimum 1) | Successful releases kept on the server (atomic). The active release is never removed.                                                                                                                                      |
| `shared.files`           | `['.env']`    | `['.env']`      | Files linked from `shared/` into every atomic release. Must exist in `shared/` (or be uploaded with `env_file`).                                                                                                           |
| `shared.directories`     | `['storage']` | `['storage']`   | Directories linked from `shared/` into every atomic release. Created when missing; a new `shared/storage` gets `app/public`, `framework/cache/data`, `framework/sessions`, `framework/views` and `logs`.                   |
| `shared.env_file`        | `null`        | `null`          | Local file (relative to the project or absolute) uploaded on every deployment to `shared/.env` (atomic) or `<path>/.env` (in-place, Git). Uploaded to a temporary name and renamed into place. Never packaged into builds. |
| `shared.env_permissions` | `null`        | `null`          | Octal permissions for the uploaded `.env`, e.g. `0640`. Must be an integer literal. Applied to the still-empty temporary file before the contents are uploaded, so the secrets are never readable with default permissions. Ignored by FTP unless `connection.permissions` is enabled. Make sure the PHP process user can still read the file.                     |

Shared paths must be relative and must not contain `..`.

### migrations

| Key                               | Published           | Code default        | Description                                                                                                                      |
| --------------------------------- | ------------------- | ------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `migrations.enabled`              | `true`              | `true`              | Run migrations during deployments.                                                                                               |
| `migrations.command`              | `'migrate --force'` | `'migrate --force'` | Artisan command, as a string or an argument array. A leading `php artisan` or `artisan` is accepted and stripped.                |
| `migrations.rollback_database`    | `false`             | `false`             | Allow `deploy:rollback --database` to run `rollback_command`. Migrations are never reverted automatically.                       |
| `migrations.rollback_command`     | `null`              | `null`              | Artisan command for database rollbacks, e.g. `'migrate:rollback --force --step=1'`. Required when `rollback_database` is `true`. |
| `migrations.require_confirmation` | `false`             | `false`             | Ask before running migrations. Non-interactive runs fail unless `--force` is given.                                              |

### maintenance, optimize and storage_link

| Key                     | Published        | Code default   | Description                                                                                                                                                              |
| ----------------------- | ---------------- | -------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `maintenance.enabled`   | `false`          | `false`        | Run `php artisan down` on the live application before the risky part of the deployment and `php artisan up` at activation.                                               |
| `maintenance.arguments` | `['--retry=60']` | `[]`           | Extra arguments for `artisan down`, e.g. `['--retry=60', '--refresh=15']`.                                                                                               |
| `optimize.enabled`      | `true`           | `true`         | Run the optimize commands in the new code before activation.                                                                                                             |
| `optimize.commands`     | `['optimize']`   | `['optimize']` | Artisan commands (strings or argument arrays). This is a list, so an environment value replaces it, e.g. `['config:cache', 'route:cache', 'view:cache', 'event:cache']`. |
| `storage_link`          | `true`           | `true`         | Create `public/storage -> ../storage/app/public` with the connection itself (works over SFTP without a shell when the server allows symbolic links).                     |

### health_check and rollback

| Key                             | Published                       | Code default | Description                                                                                                      |
| ------------------------------- | ------------------------------- | ------------ | ---------------------------------------------------------------------------------------------------------------- |
| `health_check.enabled`          | `true`                          | `true`       | Run health checks after activation.                                                                              |
| `health_check.url`              | `env('DESK_DEPLOY_HEALTH_URL')` | `null`       | Absolute URL, or a path appended to `url` (e.g. `/up`, which Laravel 11+ ships). Without it, no HTTP check runs. |
| `health_check.expected_status`  | `200`                           | `200`        | Expected HTTP status. Redirects are not followed, so a `301` to HTTPS fails a `200` expectation.                 |
| `health_check.expected_content` | `null`                          | `null`       | Text the response body must contain.                                                                             |
| `health_check.timeout`          | `10`                            | `10`         | Request timeout in seconds.                                                                                      |
| `health_check.retries`          | `3`                             | `3`          | Number of attempts (minimum 1).                                                                                  |
| `health_check.interval`         | `5`                             | `5`          | Seconds between attempts.                                                                                        |
| `health_check.verify_ssl`       | `true`                          | `true`       | Verify the TLS certificate.                                                                                      |
| `health_check.artisan`          | `true`                          | `true`       | Run `php artisan --version` in the new release (only when the PHP CLI is available remotely).                    |
| `rollback.automatic`            | `true`                          | `true`       | Atomic only: when health checks fail after activation, switch `current` back to the previous release.            |

See [Rollback](rollback.md#automatic-rollback) and [VPS deployment](vps-deployment.md#health-checks).

### hooks

| Key     | Published | Code default | Description                                                            |
| ------- | --------- | ------------ | ---------------------------------------------------------------------- |
| `hooks` | `[]`      | `[]`         | Commands to run at fixed points of the deployment, keyed by hook name. |

Valid hook names: `before_deploy`, `before_build`, `after_build`, `before_upload`, `after_upload`,
`before_migrate`, `after_migrate`, `before_activate`, `after_activate`, `after_health_check`,
`after_deploy`, `on_failure`, `before_rollback`, `after_rollback`. Unknown names fail validation.

Each hook point accepts a single entry or a list of entries. An entry is one of:

```php
'hooks' => [
    // 1. A command string (split into arguments, never passed to a shell)
    'after_activate' => ['php artisan queue:restart'],

    // 2. An argument array
    'after_deploy' => [['php', 'artisan', 'horizon:terminate']],

    // 3. An options array
    'before_migrate' => [
        ['run' => 'php artisan backup:run --only-db', 'on' => 'remote', 'timeout' => 900, 'on_failure' => 'abort'],
    ],

    // 4. An explicit shell command (opt-in)
    'after_upload' => [
        ['run' => 'find bootstrap/cache -name "*.tmp" -delete && echo done', 'shell' => true],
    ],
],
```

| Option       | Default                                                      | Description                                                                |
| ------------ | ------------------------------------------------------------ | -------------------------------------------------------------------------- |
| `run`        | required                                                     | Command string or argument array. Must be a string when `shell` is `true`. |
| `on`         | `local` for `before_build`/`after_build`, `remote` otherwise | Where the command runs.                                                    |
| `timeout`    | `300`                                                        | Seconds (minimum 1).                                                       |
| `on_failure` | `abort`                                                      | `abort` fails the deployment; `continue` records a warning.                |
| `shell`      | `false`                                                      | Run the string with `/bin/sh -c` (local) or the remote login shell.        |

Without `shell`, unquoted shell operators (`;`, `&`, `|`, `` ` ``, `$`, `>`, `<`, `(`, `)`) are
rejected; single and double quotes are honoured for arguments containing spaces. For remote hooks, a
leading `php` is replaced with the environment's `php` binary.

A list that contains only strings without spaces and has more than one element is read as a single
argument array: `['php', 'artisan', 'queue:restart']` is one hook. To configure several one-word
commands, wrap each one: `[['run' => 'whoami'], ['run' => 'uptime']]`.

Where and when each hook runs is described in [Architecture](architecture.md#hooks).

### git

| Key                         | Published                               | Code default                    | Description                                                                                                                                                                                                        |
| --------------------------- | --------------------------------------- | ------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `git.repository`            | `env('DESK_DEPLOY_GIT_REPOSITORY')`     | `null`                          | Repository URL (`https://`, `ssh://`, `git@host:path`, `file://` or an absolute path). Needed for the first deployment, when `path` is not a checkout yet. When set, an existing checkout must track the same URL. |
| `git.remote`                | `'origin'`                              | `'origin'`                      | Remote name.                                                                                                                                                                                                       |
| `git.branch`                | `env('DESK_DEPLOY_GIT_BRANCH', 'main')` | required for the `git` strategy | Branch deployed by default (`--branch` and `--commit` override it).                                                                                                                                                |
| `git.discard_local_changes` | `false`                                 | `false`                         | When `false`, modified tracked files on the server abort a Git deployment. When `true`, they are overwritten.                                                                                                      |

## build

Global section, inherited (and overridable) per environment.

| Key                          | Published                                                                                                | Description                                                                                                                                                                                                                                                                                                              |
| ---------------------------- | -------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `build.mode`                 | `env('DESK_DEPLOY_BUILD', 'local')`                                                                      | `local`, `ci`, `remote` or `artifact`. See [Build modes](deployment-strategies.md#build-modes).                                                                                                                                                                                                                          |
| `build.source`               | `'working_tree'`                                                                                         | `working_tree` (files on disk) or `git` (`git archive` of `HEAD`). `--branch`/`--commit` always build from Git. Local and remote modes only.                                                                                                                                                                             |
| `build.timeout`              | `900`                                                                                                    | Timeout in seconds for each local build command (minimum 60).                                                                                                                                                                                                                                                            |
| `build.env_file`             | `null`                                                                                                   | Local file copied into the build workspace as `.env` while building (for example so Vite can read `VITE_*` variables). Removed before packaging; never deployed.                                                                                                                                                         |
| `build.php.enabled`          | `true`                                                                                                   | Run Composer in local builds (when `composer.json` exists).                                                                                                                                                                                                                                                              |
| `build.php.command`          | `'composer'`                                                                                             | Composer executable for local builds.                                                                                                                                                                                                                                                                                    |
| `build.php.arguments`        | `['install', '--no-dev', '--prefer-dist', '--optimize-autoloader', '--no-interaction', '--no-progress']` | Composer arguments, used for local builds, remote builds and the Git strategy. When empty, `install --no-dev --optimize-autoloader --no-interaction` is used.                                                                                                                                                            |
| `build.node.enabled`         | `'auto'`                                                                                                 | `true`, `false` or `'auto'` (enabled when `package.json` has a `build` script).                                                                                                                                                                                                                                          |
| `build.node.package_manager` | `null`                                                                                                   | `npm`, `pnpm`, `yarn` or `bun`. When `null`, local builds read `packageManager` from `package.json`, then the lock file (`pnpm-lock.yaml`, `bun.lockb`/`bun.lock`, `yarn.lock`, `package-lock.json`), then fall back to `npm`. Remote builds use `npm` when it is not set.                                               |
| `build.node.install_command` | `null`                                                                                                   | Command string or array. Default locally: `npm ci` (with `package-lock.json`, otherwise `npm install`), `pnpm install --frozen-lockfile`, `yarn install --immutable` (with `.yarnrc.yml`) or `--frozen-lockfile`, `bun install --frozen-lockfile`. Default remotely: `npm ci`, or `<manager> install --frozen-lockfile`. |
| `build.node.build_command`   | `null`                                                                                                   | Command string or array. Default: `<manager> run build`.                                                                                                                                                                                                                                                                 |
| `build.artifact.format`      | `'zip'`                                                                                                  | Only `zip` is supported.                                                                                                                                                                                                                                                                                                 |
| `build.artifact.path`        | `env('DESK_DEPLOY_ARTIFACT')`                                                                            | Prebuilt artifact for build mode `artifact` (`--artifact` takes precedence).                                                                                                                                                                                                                                             |
| `build.artifact.checksum`    | `env('DESK_DEPLOY_ARTIFACT_CHECKSUM')`                                                                   | Expected SHA-256. When `null`, the `<artifact>.sha256` file next to the artifact is used. One of the two is required.                                                                                                                                                                                                    |

Local builds run with the environment variable `COMPOSER_NO_INTERACTION=1` for Composer and `CI=1`
for the frontend.

## transfer

Global section, inherited (and overridable) per environment. Patterns use `.gitignore` syntax:

- `/name` anchors the pattern to the project root; a pattern containing a slash is anchored as well;
- `name` without a slash matches at any depth;
- `dir/` matches directories only, and therefore everything below them;
- `*`, `?` and `[abc]` match within one path segment, `**` matches across segments.

A path is excluded when it, or one of its parent directories, matches an `exclude` pattern and the
path itself does not match an `include` pattern.

| Key                              | Published                                                                                                                                                                                                                                                                                                       | Description                                                                                                                                                                             |
| -------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `transfer.exclude`               | `.git/`, `.github/`, `.idea/`, `.vscode/`, `.fleet/`, `.DS_Store`, `node_modules/`, `/.env`, `/.env.*`, `/tests/`, `/.phpunit.cache/`, `/.phpunit.result.cache`, `/storage/**`, `/bootstrap/cache/config.php`, `/bootstrap/cache/routes-*.php`, `/bootstrap/cache/events.php`, `/public/hot`, `/public/storage`, plus `**/.env`, `**/.env.*`, `auth.json`, `.npmrc`, `.yarnrc.yml`, `.git-credentials`, `.netrc`, `.htpasswd`, `*.pem`, `*.key`, `id_rsa*`, `id_ed25519*`, `id_ecdsa*` | Paths never deployed. Regardless of this list (and of `include`), `.git/`, `.env`/`.env.*` at any depth (except `.env.example`), `auth.json`, `.npmrc`, `.git-credentials`, `.netrc` and the project files named by `shared.env_file`, `build.env_file`, `connection.private_key` and `connection.known_hosts` are never deployed or packaged. `auth.json`, `.npmrc` and `.yarnrc.yml` are still copied into the private build workspace for Composer/npm.                                                                                                                                                                   |
| `transfer.include`               | `/.env.example`, `/storage/**/.gitignore`, `/vendor/**/*.pem`                                                                                                                                                                                                                                                                       | Re-includes paths matched by `exclude`.                                                                                                                                                 |
| `transfer.protected`             | `.env`, `storage/`, `.desk-deploy/`                                                                                                                                                                                                                                                                             | In-place (and any non-atomic file strategy): remote paths (relative to `path`) that are never overwritten or deleted, and never recorded in the manifest. Applied identically by dry runs.                                                                                                 |
| `transfer.respect_gitignore`     | `false`                                                                                                                                                                                                                                                                                                         | Skip files ignored by Git when collecting sources from the working tree (requires `git` locally).                                                                                       |
| `transfer.delete_removed_files`  | `false`                                                                                                                                                                                                                                                                                                         | In-place only: delete files that a previous Desk Deploy deployment uploaded and that no longer exist in the build. Files Desk Deploy never uploaded are never touched.                  |
| `transfer.archive`               | `'auto'`                                                                                                                                                                                                                                                                                                        | Atomic only: `'auto'` uploads one zip and extracts it with `unzip` when available, `false` always transfers file by file, `true` requires extraction and fails when `unzip` is missing. |
| `transfer.retries`               | `3`                                                                                                                                                                                                                                                                                                             | Retries per file or directory operation during synchronisation.                                                                                                                         |
| `transfer.retry_delay`           | `2`                                                                                                                                                                                                                                                                                                             | Seconds between retries.                                                                                                                                                                |
| `transfer.file_permissions`      | `null`                                                                                                                                                                                                                                                                                                          | Octal mode applied to uploaded files where the protocol supports it (`0644`). When `null`, files that are executable locally get `0755` and others keep the server default.             |
| `transfer.directory_permissions` | `null`                                                                                                                                                                                                                                                                                                          | Octal mode applied to created directories (`0755`).                                                                                                                                     |

Independently of these patterns, the following are never copied into a build workspace: `/vendor/`,
`node_modules/`, `.git/`, `/bootstrap/cache/*.php`, `/public/hot`, and Desk Deploy's own
`storage_path` when it lies inside the project. Symbolic links in the project are never deployed.

> Because lists replace, an environment that defines its own `exclude` must repeat the default
> patterns it still needs. Dropping `node_modules/`, `/.env` or `/storage/**` from the list would
> deploy them.

## lock

| Key                | Published | Description                                                                                              |
| ------------------ | --------- | -------------------------------------------------------------------------------------------------------- |
| `lock.stale_after` | `3600`    | Seconds after which a lock is considered stale (minimum 60). Stale locks are only broken with `--force`. |

Only the global value is read; a `lock` section inside an environment has no effect.

## storage_path, history and logging

| Key               | Published                             | Description                                                                                                                                              |
| ----------------- | ------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `storage_path`    | `storage_path('desk-deploy')`         | Local directory for build workspaces (`builds/`), artifacts (`artifacts/`), locks (`locks/`) and the default `known_hosts`. Created with a `.gitignore`. |
| `history.path`    | `storage_path('desk-deploy/history')` | Directory holding one `<environment>.json` file per environment.                                                                                         |
| `history.limit`   | `100`                                 | Entries kept per environment (minimum 1).                                                                                                                |
| `logging.channel` | `env('DESK_DEPLOY_LOG_CHANNEL')`      | Channel from `config/logging.php`. `null` uses the default channel. All messages are redacted before they are logged.                                    |

## notifications

| Key                         | Published                                | Description                                                                                                                                                                                                              |
| --------------------------- | ---------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `notifications.webhook_url` | `env('DESK_DEPLOY_WEBHOOK_URL')`         | URL receiving a JSON `POST` when a deployment finishes. Compatible with Slack, Mattermost and Discord incoming webhooks (`text` and `content` fields).                                                                   |
| `notifications.events`      | `['completed', 'failed', 'rolled_back']` | Which outcomes are sent. `completed`: succeeded or completed with warnings. `rolled_back`: a deployment failed after activation (health check, aborting hook) and was rolled back automatically, or a manual `deploy:rollback` succeeded. `failed`: any other failure, including cancellation and failed manual rollbacks. The payload's `deployment.type` is `deploy` or `rollback`. |

Notifications are sent for `deploy` only (not for dry runs, `deploy:rollback` or `deploy:cleanup`).
A failing webhook is logged as a warning and never fails the deployment. The payload (`<mark>` stands
for a check mark or cross mark emoji, depending on the outcome; the error message is appended to
`text` on failure):

```json
{
  "text": "<mark> production: Deployment successful — release 20261121143005 (48.2s)",
  "content": "<mark> production: Deployment successful — release 20261121143005 (48.2s)",
  "deployment": {
    "id": "01JDB5Z3M6R6S8V1W5E4Q2N7XK",
    "environment": "production",
    "status": "succeeded",
    "release": "20261121143005",
    "previous_release": "20261119091512",
    "commit": "4f2a9c81d3e5b7a0c6f1e2d3b4a59687c0d1e2f3",
    "duration": 48.2,
    "warnings": [],
    "manual_actions": [],
    "error": null
  }
}
```

For anything richer (email, chat with formatting, audit logs), listen to the
[events](architecture.md#events).

## Validation

`php artisan deploy:validate [environment]` (or `--all`) checks the configuration without
connecting. The same validation is the first stage of every deployment. It reports:

**Errors** (block the deployment)

- missing or unknown `driver` / `strategy`, and driver-specific requirements (host, username,
  credentials, an existing private key file, a valid port; the `local` driver's absolute, non-overlapping path);
- strategy-specific requirements (`git.branch` for `git`; build modes `ci` and `artifact` are not
  allowed with `git`);
- `atomic` or `git` with `ftp`/`ftps`, and build mode `remote` with `ftp`/`ftps`;
- a missing `path`, `path` or `public_path` equal to `/`, `..` or NUL bytes in paths, `public_path`
  with a strategy other than `in_place`, absolute or traversing shared paths;
- `path` equal to or inside `public_path`, or `public_path` inside `path` (the application, its
  `.env` and `.desk-deploy/` must stay outside the web root; checked when both paths are absolute or
  both relative);
- an invalid `build.mode`, `build.source` or `build.artifact.format`; invalid executable names for
  `build.php.command`, `php` or `composer`;
- invalid Artisan commands (`migrations.command`, `optimize.commands`, `migrations.rollback_command`)
  and invalid `build.node.*_command` values (for example unquoted shell operators);
- unknown hook names and invalid hook definitions;
- an invalid absolute `health_check.url`, or a relative one without `url`;
- `transfer.file_permissions` / `directory_permissions` that are not integers between `0` and `0777`;
  `transfer.archive` other than `'auto'`, `true` or `false`;
- `migrations.rollback_database` enabled without `rollback_command`.

**Warnings**

- the plain `ftp` driver (unencrypted);
- port 22 with an FTP driver;
- `strict_host_key_checking` disabled (SSH/SFTP) or `verify_peer` disabled (FTPS);
- both a password and a private key configured (the key is used);
- `connection.password` or `connection.passphrase` shorter than 4 characters (too short to be masked);
- credentials in `git.repository` (they end up in the server's `.git/config`; use a deploy key).

`deploy:validate` masks registered secrets in every error and warning it prints.

## Examples

### VPS over SSH (atomic)

```php
'production' => [
    'driver' => 'ssh',
    'strategy' => 'atomic',
    'confirm' => true,
    'connection' => [
        'host' => env('DESK_DEPLOY_HOST'),
        'port' => 22,
        'username' => 'deploy',
        'private_key' => env('DESK_DEPLOY_PRIVATE_KEY', '~/.ssh/id_ed25519'),
        'host_key' => env('DESK_DEPLOY_HOST_KEY'),
    ],
    'path' => '/var/www/example.com',
    'url' => 'https://example.com',
    'php' => '/usr/bin/php8.3',
    'releases' => ['keep' => 5],
    'maintenance' => ['enabled' => false],
    'health_check' => ['url' => '/up'],
    'hooks' => [
        'after_activate' => ['php artisan queue:restart'],
    ],
],
```

### Shared hosting over SFTP (in-place)

```php
'shared' => [
    'driver' => 'sftp',
    'strategy' => 'in_place',
    'connection' => [
        'host' => env('DESK_DEPLOY_SHARED_HOST'),
        'port' => (int) (env('DESK_DEPLOY_SHARED_PORT') ?: 22),
        'username' => env('DESK_DEPLOY_SHARED_USERNAME'),
        'password' => env('DESK_DEPLOY_SHARED_PASSWORD'),
        'host_key' => env('DESK_DEPLOY_SHARED_HOST_KEY'),
    ],
    'path' => '/home/acme/laravel',
    'public_path' => '/home/acme/public_html',
    'url' => 'https://acme.example',
    'php' => '/opt/cpanel/ea-php83/root/usr/bin/php',
    'shared' => ['env_file' => '.env.production', 'env_permissions' => 0640],
    'health_check' => ['url' => '/up'],
],
```

### Shared hosting over FTPS

```php
'ftps' => [
    'driver' => 'ftps',
    'strategy' => 'in_place',
    'connection' => [
        'host' => 'ftp.acme.example',
        'port' => 21,
        'username' => env('DESK_DEPLOY_FTPS_USERNAME'),
        'password' => env('DESK_DEPLOY_FTPS_PASSWORD'),
        'passive' => true,
        'verify_peer' => true,
    ],
    'path' => '/laravel',
    'public_path' => '/public_html',
    'url' => 'https://acme.example',
    'shared' => ['env_file' => '.env.production'],
    'health_check' => ['url' => '/up'],
],
```

FTP paths are relative to the account's FTP root.

### Git deployment over SSH

```php
'git' => [
    'driver' => 'ssh',
    'strategy' => 'git',
    'connection' => [
        'host' => env('DESK_DEPLOY_GIT_HOST'),
        'username' => 'deploy',
        'private_key' => env('DESK_DEPLOY_GIT_PRIVATE_KEY'),
        'host_key' => env('DESK_DEPLOY_GIT_HOST_KEY'),
    ],
    'path' => '/var/www/example.com',
    'url' => 'https://example.com',
    'build' => ['mode' => 'remote'],
    'git' => [
        'repository' => 'git@github.com:acme/example.git',
        'branch' => 'main',
    ],
    'maintenance' => ['enabled' => true],
    'health_check' => ['url' => '/up'],
],
```

### Local rehearsal

```php
'rehearsal' => [
    'driver' => 'local',
    'strategy' => 'atomic',
    'path' => '/tmp/desk-deploy-rehearsal',
    'shared' => ['env_file' => '.env'],
    'migrations' => ['enabled' => false],
],
```
