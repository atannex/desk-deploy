# Installation

This guide covers installing Desk Deploy into a Laravel application, the first-time setup and the
files the package creates.

- [Requirements](#requirements)
- [Installing the package](#installing-the-package)
- [Interactive setup with deploy:init](#interactive-setup-with-deployinit)
- [Non-interactive setup](#non-interactive-setup)
- [What gets created](#what-gets-created)
- [Verifying the setup](#verifying-the-setup)
- [Command reference](#command-reference)
- [Upgrading and uninstalling](#upgrading-and-uninstalling)

## Requirements

On the machine that runs `php artisan deploy` (your workstation or a CI runner):

| Requirement | Notes |
| --- | --- |
| PHP 8.3 or newer | Checked by the `PHP version` preflight check. |
| PHP extensions `zip`, `json`, `openssl` | Always required. |
| PHP extension `curl` | Required by Composer for the package; the `ftp`/`ftps` drivers use it for transfers. |
| Laravel 12 or 13 | Other versions produce a `Laravel version` warning. |
| Composer | Only for build mode `local` (dependencies are installed in an isolated workspace). |
| Node.js and a package manager | Only when the frontend is built locally (`build.node.enabled`). |
| `git` | Only when building from a Git ref (`--branch`, `--commit`, `build.source = git`) or when `transfer.respect_gitignore` is enabled. |

SSH, SFTP, FTP and FTPS are implemented in PHP (phpseclib and libcurl), so no `ssh`, `scp`, `rsync`
or `lftp` binaries are required.

On the server, nothing is required beyond file access for the chosen driver. Desk Deploy detects
what the target can do (remote commands, PHP CLI, Composer, Git, Node.js, `unzip`, symbolic links)
and adapts. See [Capability detection](architecture.md#capability-detection).

## Installing the package

```bash
composer require atannex/desk-deploy
php artisan deploy:install
```

The service provider and the `DeskDeploy` facade alias are registered through package discovery.

> Install the package as a regular dependency, not with `--dev`. Deployments from CI typically run
> `composer install --no-dev` before `php artisan deploy`, and the command must exist in that
> checkout.

`deploy:install`:

1. publishes `config/desk-deploy.php` (an existing file is left untouched unless `--force` is passed);
2. creates the local storage directory (`storage/desk-deploy` by default) with a `.gitignore` that
   ignores everything in it;
3. in interactive sessions, asks whether to run `deploy:init` now (skip with `--no-init`).

To publish the configuration manually instead:

```bash
php artisan vendor:publish --tag=desk-deploy-config
```

The GitHub Actions workflow templates can also be published for reference:

```bash
php artisan vendor:publish --tag=desk-deploy-workflows
```

They are copied to `.github/desk-deploy-workflows/`. These are raw templates with placeholders
(`__ENVIRONMENT__`, `__SECRETS__`, ...); use `deploy:init --github` to generate a ready-to-use
workflow. See [GitHub Actions](github-actions.md).

## Interactive setup with deploy:init

```bash
php artisan deploy:init production
```

The environment name defaults to `production`. Names may only contain letters, numbers, dashes and
underscores. The command asks for:

| Question | Choices / default |
| --- | --- |
| Target type (driver) | `ssh` (default), `sftp`, `ftps`, `ftp`, `local` |
| Server host, port, username | Port defaults to 21 for FTP/FTPS and 22 otherwise |
| Authentication (SSH/SFTP only) | `key` (default) or `password`; FTP/FTPS always use a password |
| Path to the private key | Default `~/.ssh/id_ed25519` |
| Deployment path on the server | Default `/var/www/app` (`/tmp/desk-deploy-rehearsal` for `local`) |
| Deployment strategy | `atomic`, `in_place` or `git` for `ssh` and `local`; only `in_place` for `sftp`, `ftp`, `ftps` |
| Separate public web root | Asked for `in_place` only |
| Public URL | Used for health checks and workflows |
| Build strategy | `local` (default), `ci` or `remote`; always `remote` for the `git` strategy |

Then it:

- **Adds the environment to `config/desk-deploy.php`** if it does not exist yet. The new block is
  inserted at the `// desk-deploy:environments` marker. Every value is read from an environment
  variable with your answer as the default, for example `env('DESK_DEPLOY_STAGING_HOST', 'staging.example.com')`.
  The file is linted with `php -l` before it is replaced. An environment that already exists is never
  modified.
- **Writes the non-secret answers to `.env`** (after confirmation, or directly with `--write-env`):
  `*_DRIVER`, `*_STRATEGY`, `*_HOST`, `*_PORT`, `*_USERNAME`, `*_PRIVATE_KEY`, `*_PATH`,
  `*_PUBLIC_PATH`, `*_URL` and `*_BUILD`. Passwords and passphrases are never written to any file;
  the command lists the variables you must set yourself.
- **Optionally generates `.github/workflows/deploy.yml`** (see [GitHub Actions](github-actions.md)).
- Prints the next steps (`deploy:trust`, `deploy:doctor`, `deploy --dry-run`).

### Variable prefixes

The `production` environment uses the `DESK_DEPLOY_` prefix. Any other environment uses
`DESK_DEPLOY_<NAME>_`, with the name upper-cased and non-alphanumeric characters replaced by `_`:

| Environment | Prefix |
| --- | --- |
| `production` | `DESK_DEPLOY_` |
| `staging` | `DESK_DEPLOY_STAGING_` |
| `shared-host` | `DESK_DEPLOY_SHARED_HOST_` |

### The predefined production environment

The published configuration already contains a `production` environment, so `deploy:init production`
does not insert a new block; it reports that the environment exists and only updates `.env`. The
predefined block reads `DESK_DEPLOY_DRIVER`, `DESK_DEPLOY_STRATEGY`, `DESK_DEPLOY_HOST`,
`DESK_DEPLOY_PORT`, `DESK_DEPLOY_USERNAME`, `DESK_DEPLOY_PASSWORD`, `DESK_DEPLOY_PRIVATE_KEY`,
`DESK_DEPLOY_PASSPHRASE`, `DESK_DEPLOY_HOST_KEY`, `DESK_DEPLOY_KNOWN_HOSTS`, `DESK_DEPLOY_TIMEOUT`,
`DESK_DEPLOY_PATH`, `DESK_DEPLOY_URL`, `DESK_DEPLOY_PHP`, `DESK_DEPLOY_COMPOSER`,
`DESK_DEPLOY_HEALTH_URL`, `DESK_DEPLOY_GIT_REPOSITORY` and `DESK_DEPLOY_GIT_BRANCH`.
The build mode comes from the global `build.mode` (`DESK_DEPLOY_BUILD`).

Two details of the predefined block matter for shared hosting:

- `public_path` is hard-coded to `null`. `deploy:init` writes `DESK_DEPLOY_PUBLIC_PATH` to `.env`, but
  the predefined block does not read it. Edit the block to
  `'public_path' => env('DESK_DEPLOY_PUBLIC_PATH'),` (or set the path directly) if you need a separate
  web root.
- `connection.port` defaults to `22`. For FTP or FTPS set `DESK_DEPLOY_PORT=21` (or `990` for implicit
  TLS).

## Non-interactive setup

Every question has an option, so `deploy:init` can be scripted:

```bash
php artisan deploy:init staging \
    --driver=ssh \
    --host=staging.example.com \
    --username=deploy \
    --auth=key \
    --private-key=~/.ssh/id_ed25519 \
    --path=/var/www/staging \
    --strategy=atomic \
    --build=local \
    --url=https://staging.example.com \
    --write-env \
    --no-interaction
```

In a non-interactive session, unanswered questions use their defaults, the environment is inserted
without confirmation and `.env` is only written when `--write-env` is given. Invalid values for choice
options (for example `--strategy=atomic` with `--driver=sftp`) fall back to the default.

The generated block for the example above looks like this:

```php
'staging' => [
    'driver' => env('DESK_DEPLOY_STAGING_DRIVER', 'ssh'),
    'strategy' => env('DESK_DEPLOY_STAGING_STRATEGY', 'atomic'),
    'confirm' => false,
    'connection' => [
        'host' => env('DESK_DEPLOY_STAGING_HOST', 'staging.example.com'),
        'port' => (int) (env('DESK_DEPLOY_STAGING_PORT') ?: 22),
        'username' => env('DESK_DEPLOY_STAGING_USERNAME', 'deploy'),
        'private_key' => env('DESK_DEPLOY_STAGING_PRIVATE_KEY', '~/.ssh/id_ed25519'),
        'passphrase' => env('DESK_DEPLOY_STAGING_PASSPHRASE'),
        'host_key' => env('DESK_DEPLOY_STAGING_HOST_KEY'),
        'strict_host_key_checking' => true,
        'timeout' => 30,
    ],
    'path' => env('DESK_DEPLOY_STAGING_PATH', '/var/www/staging'),
    'url' => env('DESK_DEPLOY_STAGING_URL', 'https://staging.example.com'),
    'build' => ['mode' => env('DESK_DEPLOY_STAGING_BUILD', 'local')],
    'health_check' => ['url' => '/up'],
],
```

`confirm` is `true` only for an environment named `production`. Generated environments only contain
the keys shown; everything else uses the code defaults described in
[Configuration](configuration.md#environment-keys-and-code-defaults).

## What gets created

On the deploying machine, inside `storage_path` (default `storage/desk-deploy`):

```text
storage/desk-deploy/
├── .gitignore        # "*" and "!.gitignore": nothing here is committed
├── artifacts/        # zips created by deploy:build and temporary transfer archives
├── builds/           # isolated build workspaces (removed after each deployment)
├── history/          # one JSON file per environment (deploy:history)
├── locks/            # local deployment locks, one per environment
└── known_hosts       # host keys trusted with deploy:trust (default location)
```

On the server, inside the deployment `path`, a `.desk-deploy/` metadata directory holds
`releases.json`, `deploy.lock` (only while a deployment runs) and, for in-place deployments,
`manifest.json`, `public-manifest.json` and a deny-all `.htaccess`. See
[Deployment strategies](deployment-strategies.md#server-metadata).

## Verifying the setup

```bash
php artisan deploy:validate production     # configuration only, no connection
php artisan deploy:servers                 # list every configured environment
php artisan deploy:trust production        # SSH/SFTP: verify and record the host key
php artisan deploy:doctor production       # local machine, configuration and server
php artisan deploy production --dry-run    # what a deployment would do
```

`deploy:doctor` connects to the server and runs the same checks as the preflight stage. When the
deployment path exists, it also writes and removes a small probe file and a probe symbolic link
inside `<path>/.desk-deploy/` to test permissions and symlink support.

## Command reference

Every command also has a `desk-deploy:*` alias (`deploy` is also available as `desk-deploy`), useful
if another package already defines a `deploy` command.

| Command | Purpose |
| --- | --- |
| `deploy:install [--force] [--no-init]` | Publish the configuration and prepare local storage. |
| `deploy:init [environment=production] [options]` | Configure an environment and optionally a GitHub workflow. |
| `deploy [environment] [options]` | Deploy. |
| `deploy:build [environment] [options]` | Build a checksummed zip artifact. |
| `deploy:rollback [environment] [options]` | Restore an earlier release. |
| `deploy:status [environment]` | Show the active release, recent releases, lock and capabilities. |
| `deploy:history [environment] [--limit=20] [--id=] [--json]` | Show deployments recorded on this machine. |
| `deploy:doctor [environment]` | Diagnose the local machine, the configuration and the server. |
| `deploy:validate [environment] [--all]` | Validate configuration without connecting. |
| `deploy:servers` | List configured environments. |
| `deploy:cleanup [environment] [--hours=24] [--force]` | Apply release retention and remove old local build files. |
| `deploy:trust [environment] [--fingerprint=]` | Verify and trust an SSH host key. |

### deploy

```text
php artisan deploy [environment]
    --force               Skip the confirmation prompt and break stale locks
    --dry-run             Show what would be deployed without changing anything
    --build=MODE          Build mode override: local, ci, remote or artifact
    --strategy=NAME       Strategy override: atomic, in_place or git
    --branch=BRANCH       Branch to deploy (git strategy, or local builds from git)
    --commit=SHA          Commit to deploy (git strategy, or local builds from git)
    --artifact=PATH       Prebuilt artifact for --build=artifact
    --skip-build          Do not run composer/node; deploy sources as they are
    --skip-migrations     Do not run database migrations
    --skip-health-check   Do not run health checks (the deployment is then unverified)
```

When the environment has `confirm => true`, the command asks for confirmation. In non-interactive
sessions it fails unless `--force` is given. With the `pcntl` extension loaded, `Ctrl+C` (SIGINT) or
SIGTERM cancels the deployment after the current stage finishes.

The exit code is `0` for `succeeded`, `completed_with_warnings` and dry runs, and `1` otherwise.

### deploy:build

```text
php artisan deploy:build [environment]
    --mode=MODE           local (isolated workspace) or ci (package the current, already built checkout)
    --output=PATH         Path of the zip to create (a .sha256 file is written next to it)
    --branch=BRANCH       Build from a Git branch instead of the working tree
    --commit=SHA          Build from a Git commit instead of the working tree
    --skip-build          Package sources without running composer/node
```

Without `--output`, the zip is written to `storage/desk-deploy/artifacts/<app-name>-<timestamp>.zip`.
A relative `--output` is resolved against the project root. Only the `local` and `ci` modes are
accepted.

### deploy:rollback

```text
php artisan deploy:rollback [environment]
    --release=ID          Release id to restore (defaults to the previous successful release)
    --database            Also run migrations.rollback_command (requires migrations.rollback_database)
    --skip-health-check   Do not run health checks after the rollback
    --force               Skip the confirmation prompt and break stale locks
```

Rollbacks always require confirmation; non-interactive sessions need `--force`. See
[Rollback](rollback.md).

## Upgrading and uninstalling

After upgrading the package, compare your published `config/desk-deploy.php` with the package's
`config/desk-deploy.php` for new keys. Laravel's `mergeConfigFrom` only fills in missing top-level
keys (`default`, `environments`, `build`, `transfer`, ...); nested keys are not merged. A nested key
that is absent from your file uses the code default listed in [Configuration](configuration.md).

To uninstall, remove the package with Composer and delete `config/desk-deploy.php` and
`storage/desk-deploy/`. Server-side `.desk-deploy/` directories, releases and shared files are left
in place.
