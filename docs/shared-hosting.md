# Shared hosting

This guide covers deploying to shared hosting (cPanel, DirectAdmin, Plesk and similar) where you
usually get SFTP or FTP(S) access, a fixed web root such as `public_html`, and limited or no shell
access. Desk Deploy handles these targets with the `in_place` strategy: the build is synchronised
into the live directory, and everything the host cannot do is reported as a manual action instead of
being assumed to have worked.

- [When to use this setup](#when-to-use-this-setup)
- [Choosing a driver](#choosing-a-driver)
- [Directory layouts](#directory-layouts)
- [Configuration examples](#configuration-examples)
- [Separate web root (public_path)](#separate-web-root-public_path)
- [Manifest-based synchronisation](#manifest-based-synchronisation)
- [Protected paths](#protected-paths)
- [The production .env file](#the-production-env-file)
- [What runs and what becomes a manual action](#what-runs-and-what-becomes-a-manual-action)
- [Example output](#example-output)
- [First deployment checklist](#first-deployment-checklist)
- [Caveats](#caveats)

## When to use this setup

Use `in_place` with `sftp`, `ftps` or `ftp` when:

- the host does not let you point the domain's document root at an arbitrary directory such as
  `current/public`, or
- the account has no shell, or symbolic links are not available.

If the account allows SFTP *and* symbolic links *and* you can point the document root at
`<path>/current/public`, the `atomic` strategy also works over `sftp` and gives you instant rollback.
See [Deployment strategies](deployment-strategies.md#choosing-a-strategy).

## Choosing a driver

| Driver | Use when | Notes |
| --- | --- | --- |
| `sftp` | The host offers SFTP (most cPanel hosts do, often on a non-standard port). | Encrypted. Remote commands are detected at connection time, so migrations and cache optimisation run automatically when the account allows it. Host keys are verified; run `deploy:trust` first. |
| `ftps` | Only FTP is offered, but with TLS. | Encrypted. No commands and no symbolic links. Certificates are verified. |
| `ftp` | Nothing better is available. | Credentials and files travel unencrypted; validation and preflight always warn. |

See [Drivers](drivers.md) for connection options, including implicit TLS and passive mode.

The predefined `production` block in `config/desk-deploy.php` reads its port from `DESK_DEPLOY_PORT`
with a default of `22`, and hard-codes `public_path` to `null`. For FTP/FTPS set `DESK_DEPLOY_PORT=21`,
and edit the block if you need a separate web root. See
[Installation: the predefined production environment](installation.md#the-predefined-production-environment).

## Directory layouts

**Web root is `<path>/public`.** Some control panels let you set the document root of a domain or
subdomain. Point it at the `public/` directory inside `path` and leave `public_path` unset:

```text
/home/acme/laravel                   <- "path", document root = /home/acme/laravel/public
├── app/  bootstrap/  config/  public/  routes/  vendor/ ...
├── .env                             <- protected
├── storage/                         <- protected
└── .desk-deploy/                    <- protected, deny-all .htaccess
```

**Web root is fixed (`public_html`).** Keep the application outside the web root and let Desk Deploy
publish `public/` into the web root:

```text
/home/acme/
├── laravel/                         <- "path"
└── public_html/                     <- "public_path"
    ├── index.php                    <- rewritten to load ../laravel
    └── storage -> ../laravel/storage/app/public
```

Never deploy the whole application into `public_html` itself: `.env`, `storage/` and `vendor/` would
then be inside the web root. `deploy:validate` rejects a `path` inside (or equal to) `public_path`,
and a `public_path` inside `path`.

### Where the .desk-deploy metadata lives

The in-place metadata directory (`manifest.json`, `public-manifest.json`, `deploy.lock`, upload
leftovers) is always `<path>/.desk-deploy/`. It is never written below `public_path`, and because
`path` must lie outside `public_path`, it is outside the published web root.

The deny-all `.htaccess` Desk Deploy writes into `.desk-deploy/` only helps on Apache (and
LiteSpeed). It is a second line of defence, not the protection: with the first layout above the
document root is `<path>/public`, so `<path>/.desk-deploy/` is not reachable over HTTP on any web
server. Never point a document root at `path` itself. On nginx, which ignores `.htaccess`, also make
sure the document root is `<path>/public` (or use `public_path`).

## Configuration examples

### SFTP with a separate web root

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
    // cPanel's PHP CLI, if the account can run commands.
    'php' => '/opt/cpanel/ea-php83/root/usr/bin/php',
    'health_check' => ['url' => '/up'],
],
```

### FTPS

```php
'shared-ftps' => [
    'driver' => 'ftps',
    'strategy' => 'in_place',
    'connection' => [
        'host' => 'ftp.acme.example',     // the name on the certificate, not an IP address
        'port' => 21,
        'username' => env('DESK_DEPLOY_SHARED_FTPS_USERNAME'),
        'password' => env('DESK_DEPLOY_SHARED_FTPS_PASSWORD'),
    ],
    // Absolute FTP paths: "/" is the account's FTP root on chrooted accounts (see drivers.md).
    'path' => '/laravel',
    'public_path' => '/public_html',
    'url' => 'https://acme.example',
    'health_check' => ['url' => '/up'],
],
```

The build mode should be `local` (default) or `ci`, so that `vendor/` and compiled assets are part of
the upload. Build mode `remote` is rejected for FTP/FTPS, and over SFTP it needs remote commands and
Composer on the server.

With build mode `remote` and `public_path`, the frontend is compiled on the server after the
transfer, into `<path>/public`. Desk Deploy therefore does not publish `public_path` from the local
build; after Composer and the frontend build have run (dependency stage), it reads `<path>/public`
back from the server and publishes it to `public_path` with the same manifest, protection and
`index.php` rewrite. Every file of `<path>/public` is downloaded once per deployment for this, so
keep large user uploads out of `public/`. If the remote build fails, `public_path` keeps its previous
contents.

## Separate web root (public_path)

When `public_path` is set (only allowed with `in_place`), each deployment does two synchronisations:

1. The whole build, including `public/`, is synchronised into `path`. The application therefore also
   has its own `<path>/public`, which is what Laravel's `public_path()` resolves to (for example when
   Vite reads `public/build/manifest.json`).
2. The contents of `public/` are synchronised into `public_path`, with `public/index.php` rewritten
   so that it loads the application from `path`.

### The index.php rewrite

Desk Deploy computes the relative path from `public_path` to `path` and replaces every occurrence of
`__DIR__.'/../` in `public/index.php`. With `path = /home/acme/laravel` and
`public_path = /home/acme/public_html`, Laravel's standard front controller becomes:

```php
if (file_exists($maintenance = __DIR__.'/../laravel/storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__.'/../laravel/vendor/autoload.php';

$app = require_once __DIR__.'/../laravel/bootstrap/app.php';
```

Your project file is not modified; the rewritten copy is written to a private temporary directory and
uploaded in its place. Details:

- The deployment fails if `public/index.php` is missing from the build, or if it does not contain
  `__DIR__.'/../` (a customised front controller). Adjust it, or deploy without `public_path`.
- Because the link between the two directories is relative, it works the same over FTP and SFTP,
  with absolute paths or with paths relative to the login directory (see
  [Drivers: FTP paths](drivers.md#ftp-paths)). Both paths must be of the same kind (both absolute or both
  relative).
- `path` must lie outside `public_path` and `public_path` must not be inside `path`;
  `deploy:validate` and every deployment reject such configurations.

### What is published to public_path

- Every file under `public/` in the build, except paths excluded by `transfer.exclude`
  (`/public/hot` and `/public/storage` by default).
- Changes are detected with a separate manifest, `<path>/.desk-deploy/public-manifest.json`.
- Inside `public_path` only `storage` is protected. `transfer.protected` applies to `path`, not to
  the web root.
- With `transfer.delete_removed_files = true`, files that a previous deployment published to
  `public_path` and that are no longer in `public/` are deleted. Files you or the host put there are
  never deleted.
- `<public_path>/storage` is created as a relative link to `<path>/storage/app/public` when the
  target supports symbolic links.

> The first deployment uploads every file of `public/`, including `.htaccess`. Hosts often keep PHP
> handler lines (for example cPanel's `AddHandler application/x-httpd-ea-php83 ...`) in
> `public_html/.htaccess`. Copy those lines into your project's `public/.htaccess` before deploying,
> or they are replaced.

The preflight `Destination` check warns when `public_path` does not exist yet; it is created during
the transfer.

## Manifest-based synchronisation

In-place deployments do not compare against the files on the server. They compare the build with
the manifest written by the previous Desk Deploy deployment, `<path>/.desk-deploy/manifest.json`,
which records the path, hash and size of every deployed file.

| File in the build | In the previous manifest | Action |
| --- | --- | --- |
| Yes | No | Uploaded (new) |
| Yes | Yes, different hash or size | Uploaded (replaced) |
| Yes | Yes, same hash and size | Skipped (unchanged) |
| No | Yes | Deleted only with `transfer.delete_removed_files = true` |
| No | No | Never touched |
| Matches `transfer.protected` | any | Never written or deleted, and not recorded in the manifest |

- Without a manifest (first deployment, or a deleted `.desk-deploy/`), every file is uploaded.
- Each file is uploaded to a temporary name next to its destination (`<file>.desk-deploy-<random>`)
  and renamed over it, so a request never reads a half-written file. A failed upload removes its
  temporary file.
- Failed operations are retried `transfer.retries` times (default 3), `transfer.retry_delay` seconds
  apart (default 2).
- Symbolic links in the build are never followed or uploaded; they are counted as skipped in the plan.
- Only after the transfer succeeds is the new manifest written, followed by a deny-all `.htaccess` in
  `.desk-deploy/` (Apache 2.2 and 2.4 syntax) if none exists.
- Protected files are not recorded in the manifest, because they were never uploaded. When a path
  stops being protected, its file is uploaded by the next deployment instead of counting as
  unchanged.
- A file edited directly on the server is not detected. It is replaced only when its local version
  changes.

`transfer.delete_removed_files` is `false` by default, so files removed from your project stay on the
server. Old hashed assets in `public/build/assets/` accumulate until you enable it.

Preview a synchronisation with a dry run:

```bash
php artisan deploy shared --dry-run -v
```

The dry run reads the manifest from the server and shows how many files would be uploaded, replaced,
deleted, left unchanged, excluded and protected. With `-v` it also lists individual paths. The dry
run covers the main synchronisation only; it does not show a separate plan for `public_path`. It
applies `transfer.protected` and `transfer.delete_removed_files` exactly like the real run, for
`in_place` and for any custom strategy other than `atomic`.

## Protected paths

`transfer.protected` lists remote paths (in `.gitignore` syntax, anchored at `path`) that in-place
deployments never write or delete:

```php
'shared' => [
    // ...
    'transfer' => [
        'protected' => [
            '.env',
            'storage/',
            '.desk-deploy/',
            'public/uploads/',      // user uploads stored inside public/
        ],
    ],
],
```

A protected file that is also present in the build is listed as *Protected (never written)* in the
plan. `transfer.protected` is a list, so an environment that defines its own replaces the global list
entirely (see [How configuration is resolved](configuration.md#how-configuration-is-resolved)):
repeat the defaults.

## The production .env file

`.env` is excluded from builds and protected on the server. Two ways to provide it:

- **Create it once on the server** (`<path>/.env`) with the host's file manager. The preflight
  `Environment file` check warns (it does not fail for in-place) while it is missing.
- **Upload it on every deployment** with `shared.env_file`:

  ```php
  'shared' => [
      'env_file' => '.env.production',   // local file, relative to the project
      'env_permissions' => 0640,         // optional
  ],
  ```

  The file is uploaded to a temporary name and renamed to `<path>/.env`. With `env_permissions` and a
  driver that supports permissions (SFTP, SSH, local; FTP only with `connection.permissions`), the
  temporary file is created empty and restricted first, so the secrets are never readable with the
  server's default permissions. The file is checked with Laravel's dotenv parser before upload (an
  invalid file fails the deployment without quoting the bad value), and its secret values are
  registered for masking. It is never packaged into a build, even when it lives inside the project.
  Keep `.env.production` out of version control.

## What runs and what becomes a manual action

Desk Deploy detects capabilities when it connects (see [Drivers](drivers.md)). An operation that is
configured but not possible on the target is skipped, listed under *Not executed* with a *Required
manual action*, and the outcome becomes `completed_with_warnings`.

| Operation | Needs | When unavailable, the manual action reported is |
| --- | --- | --- |
| Maintenance mode (`maintenance.enabled`) | Remote PHP CLI | Enable maintenance mode manually if the deployment requires downtime. |
| Migrations (`migrations.enabled`) | Remote PHP CLI | Run "php artisan migrate --force" using your hosting terminal. |
| Cache optimisation (`optimize.enabled`) | Remote PHP CLI | Run "php artisan optimize:clear" and then "php artisan optimize" on the server so stale cached configuration is not used. |
| Storage link (`storage_link`) | Symbolic links | Create the public/storage link from your hosting control panel, or serve uploaded files through a route. |
| Remote hooks | Remote commands | Run it manually on the server. |
| Frontend build (build mode `remote` only) | Node.js on the server | Build assets locally or in CI and deploy them, or install Node.js on the server. |

The migration message uses your configured `migrations.command`. On a transfer-only target the
`Artisan` health check (`php artisan --version`) does not apply and is not run; the `Files` check and,
when `health_check.url` is set, the `HTTP` check still run.

Before the deployment starts, the preflight `Capabilities` check already warns:
`Configured but not possible on this target: migrations, optimization`. Disable what you do not need
(`'migrations' => ['enabled' => false]`, `'optimize' => ['enabled' => false]`) to keep the outcome
`succeeded`.

> Cached configuration is the most common cause of a broken deployment on shared hosting. If
> `bootstrap/cache/config.php` exists on the server from an earlier manual `php artisan optimize`, the
> application keeps using the old configuration until you clear it.

## Example output

An SFTP account without shell access, symbolic links allowed, `public_path` set:

```text
$ php artisan deploy shared

DESK DEPLOY
────────────────────────────────────────────────────

Environment: shared
Driver:      SFTP
Strategy:    In-place
Build:       Local

[1/16] Validating configuration .................... PASSED 9ms
[2/16] Connecting to server ........................ PASSED 1.6s
[3/16] Running preflight checks .................... WARNING 2.3s
       10 checks, 1 warning(s)
[4/16] Acquiring deployment lock ................... PASSED 540ms
[5/16] Building application ........................ PASSED 41.8s
[6/16] Preparing release ........................... PASSED 377ms
[7/16] Enabling maintenance mode ................... SKIPPED 0ms
       Maintenance mode is disabled
[8/16] Uploading files ............................. PASSED 1m 04s
[9/16] Linking shared files ........................ SKIPPED 0ms
       Nothing to link
[10/16] Installing dependencies .................... SKIPPED 0ms
       Dependencies were built before upload
[11/16] Running migrations ......................... SKIPPED 0ms
       Remote execution unavailable
[12/16] Optimizing Laravel ......................... SKIPPED 0ms
       Remote execution unavailable
[13/16] Linking public storage ..................... PASSED 402ms
[14/16] Activating release ......................... PASSED 0ms
[15/16] Running health checks ...................... PASSED 1.2s
[16/16] Finalizing deployment ...................... PASSED 296ms

DEPLOYMENT COMPLETED WITH WARNINGS

Release:          20261121143005
Previous release: 20261119091512
Commit:           3f9c2a1b7d4e
Duration:         1m 53s

Not executed:
  - Database migrations (remote execution is unavailable)
  - Laravel cache optimization (remote execution is unavailable)

Required manual actions:
  - Run "php artisan migrate --force" using your hosting terminal.
  - Run "php artisan optimize:clear" and then "php artisan optimize" on the server so stale cached configuration is not used.

Warnings:
  - Capabilities: Configured but not possible on this target: migrations, optimization — These operations will be reported as manual actions after deployment.
```

Run with `-v` to see the message of passed stages too, for example
`412 uploaded, 2520 unchanged, 0 deleted (6.1 MB); public directory: 3 uploaded` for the transfer.
The exit code is `0` for `completed_with_warnings`; the manual actions are also part of the webhook
payload (`manual_actions`) when [notifications](configuration.md#notifications) are enabled.

## First deployment checklist

1. Create the application directory (for example `/home/acme/laravel`) or make sure its parent exists
   and is writable. The preflight `Destination` check fails when neither exists.
2. SFTP: run `php artisan deploy:trust shared` and compare the fingerprint with the one your host
   publishes.
3. Provide `.env` (see [above](#the-production-env-file)).
4. Copy any host-specific lines from `public_html/.htaccess` into `public/.htaccess`.
5. Run `php artisan deploy:doctor shared` and `php artisan deploy shared --dry-run`.
6. Deploy, then perform the reported manual actions (typically migrations and `optimize`) from the
   host's terminal or a control panel cron/command feature.

If the directory already contains a manually uploaded copy of the application, the first deployment
uploads every file (there is no manifest yet) and overwrites files with the same names. Files that
are not part of the build are left alone.

## Caveats

- **No rollback.** In-place deployments overwrite files and `deploy:rollback` refuses them. Redeploy
  a known good commit instead; see [Rollback: in-place](rollback.md#in-place-deployments).
- **Not zero-downtime.** Files change one by one during the transfer. Each file is replaced
  atomically, but for a short time old and new files coexist. Enable `maintenance.enabled` if the
  account can run commands; otherwise consider putting the site into maintenance mode manually.
- **Failures leave a mix of files.** A failed deployment is recorded as `failed`. If maintenance mode
  was enabled by Desk Deploy, the application is deliberately left in maintenance mode; fix the
  problem and redeploy, or run `php artisan up`.
- **Server edits are invisible.** Changes made on the server to deployed files are neither detected
  nor reverted until the file changes locally.
- **Deletions are opt-in** and limited to files Desk Deploy uploaded itself.

See also: [Drivers](drivers.md), [Deployment strategies](deployment-strategies.md#in-place),
[Troubleshooting](troubleshooting.md), [Security](security.md).
