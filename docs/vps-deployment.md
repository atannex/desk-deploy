# VPS deployment

This guide covers deploying to a server you control (a VPS, a dedicated server, CloudPanel or a
similar panel) with the `ssh` driver and the `atomic` strategy. Every deployment is uploaded into a
new release directory, prepared completely, and made live by switching the `current` symbolic link.

- [Requirements](#requirements)
- [Preparing the server](#preparing-the-server)
- [Configuration](#configuration)
- [First connection: deploy:trust](#first-connection-deploytrust)
- [The shared .env and storage](#the-shared-env-and-storage)
- [Web server configuration](#web-server-configuration)
- [Deploying](#deploying)
- [Health checks](#health-checks)
- [Zero-downtime notes](#zero-downtime-notes)
- [Release retention and cleanup](#release-retention-and-cleanup)
- [Day-to-day commands](#day-to-day-commands)

## Requirements

On the server:

| Requirement | Why |
| --- | --- |
| An SSH account that can run commands | The `ssh` driver requires remote execution. |
| Write access to the deployment `path` (or its parent) | Releases, `shared/` and `.desk-deploy/` are created there. |
| PHP CLI | Migrations, `optimize`, maintenance mode, the `Artisan` health check and remote hooks. Configure the binary with `php` if it is not `php` on the `PATH`. |
| `unzip` (recommended) | The build is uploaded as one archive and extracted remotely. Without it, files are uploaded one by one. |
| Composer | Only for build mode `remote`. With `local`, `ci` or `artifact`, `vendor/` is part of the upload. |

Atomic deployments need symbolic links, which every Linux server supports. Windows servers are not
supported as SSH targets.

## Preparing the server

Create a deployment user and directory (adapt names and paths to your server):

```bash
sudo adduser --disabled-password deploy
sudo mkdir -p /var/www/app
sudo chown deploy:deploy /var/www/app
```

Add the public key of the machine (or CI secret) that deploys to `~deploy/.ssh/authorized_keys`.

PHP-FPM must be able to read the releases and write `shared/storage`. The simplest arrangement is a
PHP-FPM pool that runs as the `deploy` user. Otherwise give the PHP-FPM user group access to
`/var/www/app/shared/storage` after the first deployment has created it, for example with a shared
group and setgid directories.

If `path` already contains an application, move it away first: the preflight `Destination` check
fails when `<path>/current` exists and is a real directory instead of a symbolic link.

## Configuration

```php
'production' => [
    'driver' => 'ssh',
    'strategy' => 'atomic',
    'confirm' => true,
    'connection' => [
        'host' => env('DESK_DEPLOY_HOST'),
        'port' => (int) (env('DESK_DEPLOY_PORT') ?: 22),
        'username' => 'deploy',
        'private_key' => env('DESK_DEPLOY_PRIVATE_KEY', '~/.ssh/id_ed25519'),
        'passphrase' => env('DESK_DEPLOY_PASSPHRASE'),
        'host_key' => env('DESK_DEPLOY_HOST_KEY'),
    ],
    'path' => '/var/www/app',
    'url' => 'https://app.example.com',
    'php' => '/usr/bin/php8.3',
    'releases' => ['keep' => 5],
    'health_check' => ['url' => '/up'],
    'hooks' => [
        'after_activate' => ['php artisan queue:restart'],
    ],
],
```

See [Configuration](configuration.md) for every key and [Drivers: ssh](drivers.md#ssh) for
authentication options.

## First connection: deploy:trust

Desk Deploy verifies the server's host key before any credential is sent. A server that is not known
yet is refused (with `strict_host_key_checking = true`, the default):

```text
The host key of app.example.com is not trusted yet (ssh-ed25519 SHA256:pq4Lx...). Verify the
fingerprint with your provider, then run "php artisan deploy:trust <environment>" or set
connection.host_key.
```

Trust it once from your workstation:

```bash
php artisan deploy:trust production
```

The command connects, shows the key and asks for confirmation:

```text
  Server ................................................ app.example.com:22
  Key type .............................................. ssh-ed25519
  Fingerprint ........................................... SHA256:pq4Lx3...
  Known hosts file ...................................... /home/me/project/storage/desk-deploy/known_hosts

Compare this fingerprint with the one shown by your hosting provider or by running
  ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub on the server.

 Does the fingerprint match? (yes/no) [no]:
```

Compare it through a channel you trust (the provider's console, or `ssh-keygen -lf` on the server for
the key type shown). On confirmation the key is appended to the known hosts file
(`connection.known_hosts`, default `storage/desk-deploy/known_hosts`). The command also prints the
fingerprint so you can pin it instead.

| Situation | Result |
| --- | --- |
| The key is already recorded | `This host key is already trusted.`, exit code 0 |
| A different key is recorded for the host | Error, nothing is changed. Remove the old entry yourself if the key legitimately changed. |
| Non-interactive session without `--fingerprint` | Error: `Pass --fingerprint to trust a host key in non-interactive sessions.` |
| `--fingerprint` does not match | Error, nothing is recorded |

For scripts, pass the expected value (the `SHA256:` prefix is optional):

```bash
php artisan deploy:trust production --fingerprint=SHA256:pq4Lx3...
```

**Pinning instead of known_hosts.** Setting `connection.host_key` (for example through
`DESK_DEPLOY_HOST_KEY`) accepts only the listed fingerprints and ignores `known_hosts`. This is the
better choice for CI runners, where `storage/desk-deploy/` is not part of the checkout. See
[GitHub Actions](github-actions.md#required-secrets) and [Security](security.md#ssh-host-keys).

`deploy:trust` only applies to the `ssh` and `sftp` drivers.

## The shared .env and storage

Atomic releases share `.env` and `storage/` through `shared/`:

```text
/var/www/app
├── current -> releases/20261121143005
├── releases/
├── shared/
│   ├── .env
│   └── storage/
└── .desk-deploy/
```

- `shared/.env` must exist before the first deployment; the preflight `Environment file` check fails
  for atomic deployments when it is missing. Create it on the server, or set `shared.env_file` to a
  local file (for example `.env.production`) that is uploaded on every deployment.
- `shared/storage` is created on the first deployment with `app/public`, `framework/cache/data`,
  `framework/sessions`, `framework/views` and `logs`.
- Add more shared paths with `shared.files` and `shared.directories` (for example a `database.sqlite`
  file or an uploads directory).

The full layout is described in [Deployment strategies: atomic](deployment-strategies.md#atomic).

## Web server configuration

Point the document root at `<path>/current/public`. With nginx and PHP-FPM:

```nginx
server {
    listen 443 ssl;
    http2 on;
    server_name app.example.com;

    root /var/www/app/current/public;
    index index.php;

    # ssl_certificate / ssl_certificate_key ...

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;

        # Resolve the "current" symlink per request so PHP sees the real release path.
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

Using `$realpath_root` instead of `$document_root` is important with symlinked releases: nginx
resolves `current` on each request and passes the real path (`/var/www/app/releases/<id>/public/...`)
to PHP-FPM, so each release has distinct script paths. See [PHP-FPM, OPcache and the realpath
cache](#php-fpm-opcache-and-the-realpath-cache).

With Apache, set `DocumentRoot /var/www/app/current/public` and allow `FollowSymLinks` for the
deployment directory.

Point cron and queue workers at `current` too:

```text
* * * * * cd /var/www/app/current && php artisan schedule:run >> /dev/null 2>&1
```

```ini
; Supervisor
[program:app-worker]
command=php /var/www/app/current/artisan queue:work --sleep=3 --tries=3
user=deploy
```

## Deploying

```bash
php artisan deploy:doctor production       # local machine, configuration and server
php artisan deploy production --dry-run    # plan, no changes
php artisan deploy production
```

A typical run with the default `local` build mode, `unzip` available and maintenance mode disabled:

```text
DESK DEPLOY
────────────────────────────────────────────────────

Environment: production
Driver:      SSH
Strategy:    Atomic
Build:       Local

 Deploy to production? (yes/no) [no]:
 > yes

[1/16] Validating configuration .................... PASSED 8ms
[2/16] Connecting to server ........................ PASSED 1.1s
[3/16] Running preflight checks .................... PASSED 1.9s
[4/16] Acquiring deployment lock ................... PASSED 214ms
[5/16] Building application ........................ PASSED 38.4s
[6/16] Preparing release ........................... PASSED 163ms
[7/16] Uploading files ............................. PASSED 6.2s
[8/16] Linking shared files ........................ PASSED 188ms
[9/16] Installing dependencies ..................... SKIPPED 0ms
       Dependencies were built before upload
[10/16] Enabling maintenance mode .................. SKIPPED 0ms
       Maintenance mode is disabled
[11/16] Running migrations ......................... PASSED 2.4s
[12/16] Optimizing Laravel ......................... PASSED 3.1s
[13/16] Linking public storage ..................... PASSED 95ms
[14/16] Activating release ......................... PASSED 1.3s
[15/16] Running health checks ...................... PASSED 1.6s
[16/16] Finalizing deployment ...................... PASSED 412ms

DEPLOYMENT SUCCESSFUL

Release:          20261121143005
Previous release: 20261119091512
Commit:           3f9c2a1b7d4e
Duration:         59.3s
```

What happens on the server, in order:

1. `releases/<id>` is created and recorded as `pending` in `.desk-deploy/releases.json`.
2. The build is zipped locally, uploaded to `.desk-deploy/uploads/`, its SHA-256 is verified on the
   server, and it is extracted into the release directory.
3. `.env` and `storage` in the release are replaced with links into `shared/`.
4. Migrations and the optimize commands run inside the new release, which is not live yet.
5. `public/storage` is linked, `current` is switched, `after_activate` hooks run.
6. Health checks run against the new release; on success it is recorded as `succeeded` and old
   releases are pruned.

Until step 5 the previous release keeps serving traffic. If anything before activation fails, the
incomplete release directory is deleted and the live application is unaffected. See
[Deployment strategies: failure handling](deployment-strategies.md#failure-handling).

## Health checks

After activation, three checks run in order; the first failure stops the rest:

| Check | What it verifies | Runs when |
| --- | --- | --- |
| `Files` | `artisan`, `bootstrap/app.php`, `vendor/autoload.php` and `public/index.php` exist in the release | Always |
| `Artisan` | `php artisan --version --no-interaction` succeeds in the release (60 s timeout) | `health_check.artisan` is `true` and the PHP CLI is available remotely |
| `HTTP` | A `GET` to `health_check.url` returns `expected_status` (and contains `expected_content`, if set) | `health_check.url` resolves to a URL |

The HTTP check is attempted `health_check.retries` times (default 3), `interval` seconds apart
(default 5), with a `timeout` per request (default 10). Redirects are not followed, so use the final
URL (for example `https://` rather than `http://`). It sends `User-Agent: DeskDeploy-HealthCheck/1.0`
and `Cache-Control: no-cache`.

Laravel 11 and later ship a `/up` route; `'health_check' => ['url' => '/up']` is resolved against
`url`. A relative `health_check.url` without `url` means no HTTP check runs.

When a check fails and `rollback.automatic` is `true` (the default), `current` is switched back to the
release that was live before the deployment and the outcome is `rolled_back`. See
[Rollback: automatic rollback](rollback.md#automatic-rollback).

`--skip-health-check` skips all checks and adds a warning that the deployment was not verified.

## Zero-downtime notes

The switch itself is atomic: `current` is replaced by renaming a new link over it (with the
`posix-rename@openssh.com` SFTP extension, or `mv -fT` over SSH). If neither is available, the old
link is deleted and the new one renamed into place, and the activation stage warns about the brief
gap. What remains is up to the application and the server.

### Migrations

Migrations run before the switch, while the previous release is still serving requests. They must be
compatible with the code that is currently live: add columns and tables first, remove them in a later
deployment. If a migration cannot be backward compatible, enable maintenance mode:

```php
'maintenance' => ['enabled' => true, 'arguments' => ['--retry=60']],
```

For atomic deployments, `php artisan down` runs on the live release only after the new release has
been uploaded, linked and prepared, so the downtime covers migrations, optimisation and the switch.
`php artisan up` runs during activation. Because `storage/` is shared, the maintenance flag applies to
both releases. If the deployment fails before activation, maintenance mode is lifted on the previous
release.

Migrations are never reverted by a rollback. Back up the database from a `before_migrate` hook if you
need a restore point; see [Rollback: the database](rollback.md#the-database).

### PHP-FPM, OPcache and the realpath cache

With symlinked releases, PHP can keep running the previous release after `current` has moved:

- **The realpath cache.** PHP-FPM caches resolved paths for `realpath_cache_ttl` seconds (120 by
  default). If nginx passes `/var/www/app/current/public/index.php`, PHP may keep resolving it to the
  previous release for up to that long. Passing `$realpath_root` (as in the example above) avoids
  this, because PHP receives the real release path.
- **OPcache with `opcache.validate_timestamps=0`.** OPcache then never checks files for changes.
  Scripts that are reached through the same path (for example anything included via `current/...`)
  keep the old compiled code until PHP-FPM restarts, and compiled scripts of old releases stay in
  shared memory.

If your production PHP uses `opcache.validate_timestamps=0`, reload PHP-FPM after each switch with an
`after_activate` hook. Reloading clears both OPcache and the realpath cache without dropping
in-flight requests:

```php
'hooks' => [
    'after_activate' => [
        'sudo -n systemctl reload php8.3-fpm',
        'php artisan queue:restart',
    ],
    // The automatic rollback after a failed health check runs no rollback hooks; on_failure does run.
    'on_failure' => [
        ['run' => 'sudo -n systemctl reload php8.3-fpm', 'on_failure' => 'continue'],
    ],
    'after_rollback' => ['sudo -n systemctl reload php8.3-fpm'],
],
```

The deploy user needs a matching sudoers rule, limited to that one command:

```text
# /etc/sudoers.d/deploy
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm
```

Notes on these hooks:

- Hook commands run without a shell; `sudo -n` makes a missing sudoers rule fail immediately
  instead of waiting for a password.
- `after_activate` runs before the health checks, so the HTTP check already exercises the reloaded
  workers. A failing `after_activate` hook (with the default `on_failure = abort`) fails the
  deployment but leaves the new release active; it does not trigger an automatic rollback.
- `on_failure` runs for any failed deployment, in the deployment root (`path`), so keep it idempotent.

### Queue workers and long-running processes

Queue workers, Horizon and Octane hold the code they started with. Restart them after activation:
`php artisan queue:restart`, `php artisan horizon:terminate` (with Supervisor restarting Horizon), or
`php artisan octane:reload`.

### Configuration cache

`php artisan optimize` (the default `optimize.commands`) runs inside the new release before the switch.
Cached paths therefore point at `releases/<id>`, which never changes after activation. Do not run
`optimize` from `current` by hand without clearing it again in the next deployment.

## Release retention and cleanup

After every successful deployment, release directories beyond `releases.keep` (default 5) are deleted,
newest kept first:

- The active release (`current`), the release just deployed and the release recorded as active in
  `releases.json` are never deleted.
- Releases recorded as `failed`, `pending` or `rolled_back` do not count towards `keep` and are
  removed by the next prune.
- Directories that are not valid release ids are ignored; release directories missing from
  `releases.json` count as successful.

Run the same rule on demand, and remove old local build files:

```bash
php artisan deploy:cleanup production              # local builds/artifacts older than 24 hours
php artisan deploy:cleanup production --hours=0    # all local builds/artifacts
```

`deploy:cleanup` also deletes leftover `.zip` uploads in `.desk-deploy/uploads/`. It takes the
deployment lock; `--force` breaks a stale one. `releases.keep` also bounds how far back
`deploy:rollback` can go.

## Day-to-day commands

| Command | Purpose |
| --- | --- |
| `php artisan deploy:status production` | Active and previous release, the last ten releases with status and commit, the lock and detected capabilities. Reads the server, so it works from any machine. |
| `php artisan deploy:history production` | Deployments run from this machine (stored locally). |
| `php artisan deploy:rollback production` | Switch `current` back to the previous successful release. See [Rollback](rollback.md). |
| `php artisan deploy:doctor production` | Re-run the diagnostics after server changes. |

See also: [GitHub Actions](github-actions.md), [Security](security.md),
[Troubleshooting](troubleshooting.md).
