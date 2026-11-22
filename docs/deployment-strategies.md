# Deployment strategies

A strategy decides how a build becomes the live application. Desk Deploy ships three:

| Strategy | How it works | Zero downtime | Rollback | Needs |
| --- | --- | --- | --- | --- |
| `atomic` | Every deployment is a new directory under `releases/`; a `current` symlink is switched once the release is ready. | Yes | Yes (instant) | File transfer + symbolic links |
| `in_place` | The build is synchronised into the live directory, changed files only. | No (files change one by one) | No | File transfer only |
| `git` | The server checkout is fetched and moved to a commit; dependencies are installed on the server. | No | Yes (checks out the previous commit) | Remote commands, `git`, Composer |

- [Choosing a strategy](#choosing-a-strategy)
- [Pipeline stages](#pipeline-stages)
- [Atomic](#atomic)
- [In-place](#in-place)
- [Git](#git)
- [Build modes](#build-modes)
- [Dry runs](#dry-runs)
- [Server metadata](#server-metadata)
- [Deployment outcomes](#deployment-outcomes)

## Choosing a strategy

- **You have SSH on a VPS or dedicated server:** `atomic` with the `ssh` driver. See
  [VPS deployment](vps-deployment.md).
- **Shared hosting (cPanel, DirectAdmin, Plesk) with SFTP or FTPS only:** `in_place`. See
  [Shared hosting](shared-hosting.md).
- **Shared hosting with SFTP that allows symbolic links:** `atomic` over `sftp` also works, but your
  web root must be able to point at `current/public`, which most control panels do not allow.
- **You want the server to pull from your Git host and install dependencies itself:** `git`.

The strategy can be overridden per run with `php artisan deploy <env> --strategy=in_place`.

## Pipeline stages

Each deployment runs a fixed list of stages. A stage either passes, passes with warnings, is skipped,
or fails; the first failure stops the pipeline.

| Stage | Label in the output | What it does |
| --- | --- | --- |
| Configuration validation | Validating configuration | Validates the merged configuration (see [Validation](configuration.md#validation)). |
| Connection | Connecting to server | Connects (with retries) and detects capabilities. |
| Preflight | Running preflight checks | Runs the diagnostic checks (PHP, extensions, tools, destination, permissions, disk space, `.env`, Git). Any failure aborts. |
| Lock | Acquiring deployment lock | Takes the local and remote lock, then runs `before_deploy` hooks. |
| Build | Building application | Produces the deployable directory for the build mode (`before_build` / `after_build` hooks). |
| Release preparation | Preparing release | Allocates a release id, records it as `pending` and (atomic) creates `releases/<id>`. |
| Maintenance mode | Enabling maintenance mode | Optional `php artisan down` on the live application. |
| Transfer | Uploading files | Uploads the build (`before_upload` / `after_upload` hooks). |
| Git checkout | Checking out source | Git only: fetch, resolve and check out (`before_upload` / `after_upload` hooks). |
| Shared configuration | Linking shared files | Uploads `shared.env_file` if set; atomic: links shared files and directories. |
| Dependency installation | Installing dependencies | Remote builds and Git: `composer install` (and the frontend build when Node is available). |
| Migration | Running migrations | `php artisan migrate --force` in the new code (`before_migrate` / `after_migrate` hooks). |
| Optimization | Optimizing Laravel | `php artisan optimize` (or the configured commands) in the new code. |
| Storage link | Linking public storage | Creates `public/storage` (and `<public_path>/storage`). |
| Activation | Activating release | Atomic: switches `current`. Lifts maintenance mode (`before_activate` / `after_activate` hooks). |
| Health check | Running health checks | Files, `artisan --version`, HTTP. Atomic: automatic rollback on failure, as for any failure after activation (`after_health_check` hook on success). |
| Finalization | Finalizing deployment | Marks the release `succeeded` and active, runs `after_deploy` hooks, then prunes old releases (atomic; a pruning failure is only a warning). |

### Stage order per strategy

| # | atomic | in_place | git |
| --- | --- | --- | --- |
| 1 | Configuration validation | Configuration validation | Configuration validation |
| 2 | Connection | Connection | Connection |
| 3 | Preflight | Preflight | Preflight |
| 4 | Lock | Lock | Lock |
| 5 | Build | Build | Release preparation |
| 6 | Release preparation | Release preparation | **Maintenance mode** |
| 7 | Transfer | **Maintenance mode** | Git checkout |
| 8 | Shared configuration | Transfer | Shared configuration |
| 9 | Dependency installation | Shared configuration | Dependency installation |
| 10 | **Maintenance mode** | Dependency installation | Migration |
| 11 | Migration | Migration | Optimization |
| 12 | Optimization | Optimization | Storage link |
| 13 | Storage link | Storage link | Activation |
| 14 | Activation | Activation | Health check |
| 15 | Health check | Health check | Finalization |
| 16 | Finalization | Finalization | |

The position of maintenance mode is deliberate:

- **atomic:** the new release is fully uploaded, linked and has its dependencies before the live
  application is taken down, so downtime (if maintenance mode is enabled at all) only covers
  migrations, optimisation and the switch.
- **in_place** and **git:** files of the live application are about to change, so maintenance mode
  (when enabled) is entered before the transfer or checkout.

The Git strategy has no build stage: dependencies are always installed on the server.

## Atomic

### Directory layout

```text
/var/www/app                         <- "path"
├── current -> releases/20261121143005
├── releases/
│   ├── 20261119091512/              <- previous release (kept for rollback)
│   └── 20261121143005/              <- active release
│       ├── app/  bootstrap/  config/  public/  routes/  vendor/ ...
│       ├── .env -> ../../shared/.env
│       ├── storage -> ../../shared/storage
│       └── public/storage -> ../storage/app/public
├── shared/
│   ├── .env
│   └── storage/
│       ├── app/public/
│       ├── framework/{cache/data,sessions,views}/
│       └── logs/
└── .desk-deploy/
    └── releases.json
```

The web server's document root must be `<path>/current/public`.

- **Release ids** are UTC timestamps (`YmdHis`), suffixed with `-2`, `-3`, ... if a directory with
  the same id already exists.
- **Links are relative** (`current -> releases/<id>`, `.env -> ../../shared/.env`), so they survive
  chroots and moving the deployment root.
- **Shared paths** (`shared.files`, `shared.directories`) are removed from the uploaded release and
  replaced with links into `shared/`. Missing shared directories are created; a missing shared file
  fails the deployment unless `shared.env_file` uploads it.

### Transfer

When the server has `unzip` (and `transfer.archive` is not `false`), the build is packaged into one
zip, uploaded to `.desk-deploy/uploads/`, verified with `sha256sum` (or the PHP CLI) against the
local checksum, extracted into the new release directory and removed. Otherwise every file is
uploaded individually into the new, empty release directory. Set `transfer.archive = true` to require
archive extraction and fail when `unzip` is missing.

### Failure handling

| Failure point | Result |
| --- | --- |
| Before activation (upload, dependencies, migrations, optimisation, ...) | The incomplete release directory is deleted and recorded as `failed`. The previous release was never touched and stays live. Maintenance mode, if it was enabled, is lifted on the previous release. |
| After activation: failing health checks, or an `after_activate`, `after_health_check` or `after_deploy` hook failing with `on_failure = abort` | With `rollback.automatic = true` (default) and a previous release, `current` is switched back (running `before_rollback` / `after_rollback` hooks), the new release is recorded as `failed` and the outcome is `rolled_back`. Otherwise the failing release stays active, a warning says so, and the outcome is `failed`. Old releases are pruned only after `after_deploy` hooks succeeded, so the previous release is still there to restore. |
| A hook failing with `on_failure = continue` | Only a warning; the deployment continues and nothing is rolled back. |

Migrations that already ran are **not** reverted in either case. See [Rollback](rollback.md).

### Retention

After a successful deployment, releases beyond `releases.keep` (default 5) are deleted, newest
kept first. The active release, the release just deployed, and the release recorded as active in
`releases.json` are never deleted. Releases recorded as `failed`, `pending` or `rolled_back` do not
count towards `keep` and are removed by the next prune; release directories missing from
`releases.json` count as successful. `deploy:cleanup` applies the same rule on demand.

## In-place

### Directory layout

Without `public_path` (the web root is `<path>/public`):

```text
/home/acme/laravel                   <- "path"
├── app/  bootstrap/  config/  public/  routes/  vendor/ ...
├── .env                             <- protected, never overwritten
├── storage/                         <- protected, never overwritten
└── .desk-deploy/                    <- protected
    ├── .htaccess                    <- "deny from all"
    ├── manifest.json
    └── releases.json
```

With `public_path` (the host's web root is fixed, e.g. `public_html`):

```text
/home/acme/
├── laravel/                         <- "path" (application, outside the web root)
│   ├── app/  bootstrap/  public/  vendor/ ...
│   └── .desk-deploy/{manifest.json,public-manifest.json,releases.json,.htaccess}
└── public_html/                     <- "public_path"
    ├── index.php                    <- rewritten to load ../laravel
    ├── build/  favicon.ico  robots.txt ...
    └── storage -> ../laravel/storage/app/public
```

### How synchronisation works

1. The build is scanned and every file is hashed.
2. The manifest written by the previous Desk Deploy deployment (`.desk-deploy/manifest.json`) is
   read. Files are classified as new, changed (hash or size differ) or unchanged. Without a
   manifest, every file is uploaded.
3. Paths matching `transfer.protected` (`.env`, `storage/`, `.desk-deploy/` by default) are never
   written or deleted.
4. New and changed files are uploaded to a temporary name next to the destination and renamed over
   it, so visitors never load a half-written file.
5. With `transfer.delete_removed_files = true`, files listed in the previous manifest that no longer
   exist in the build are deleted. Files Desk Deploy never uploaded are never deleted.
6. The new manifest is written.

The comparison is against the manifest, not against the files currently on the server. A file
edited directly on the server is only replaced when its local version changes. See
[Shared hosting](shared-hosting.md) for details, including `public_path`.

### Failure handling and rollback

In-place deployments update the live files one by one, so a failure can leave a mix of old and new
files. Desk Deploy records the release as `failed`; if maintenance mode was enabled, the application
is deliberately **left in maintenance mode** and a warning says so. Fix the problem and redeploy, or
run `php artisan up`.

A failure **after** the files are live (a failing health check, or an `after_activate`,
`after_health_check` or `after_deploy` hook with `on_failure = abort`) cannot be undone either: the
deployment is `failed`, the new files stay live and a warning says so.

In-place deployments cannot be rolled back. Redeploy a known good version instead; see
[Rollback: in-place](rollback.md#in-place-deployments).

## Git

### How it works

1. **First deployment:** if `path` is not a Git checkout, it is initialised (`git init`, then
   `git remote add <remote> <repository>`). Unlike `git clone`, this works in a directory that already
   contains `.desk-deploy/` or an untracked `.env`.
2. **Existing checkout:** if `git.repository` is set and the remote URL differs, the deployment is
   refused.
3. `git fetch --prune --tags <remote>`.
4. The target commit is resolved: `--commit`, otherwise `<remote>/<--branch or git.branch>`.
5. Tracked files modified on the server abort the deployment unless `git.discard_local_changes` is
   `true` (then the checkout is forced). Untracked files are left alone.
6. `git checkout --detach <commit>`.
7. `composer install` with `build.php.arguments`, and the frontend build when `package.json` has a
   `build` script (or `build.node.enabled` is `true`) and Node.js is available on the server.
   Without Node.js the frontend build is reported as a manual action.
8. Migrations, optimisation, storage link, activation (no switch: the files are already live), health
   checks, finalisation.

All Git commands run with `GIT_TERMINAL_PROMPT=0`, so a missing credential fails instead of waiting
for input. The server account needs read access to the repository (for example a read-only deploy
key, or an HTTPS URL with a token provided outside the configuration).

### Layout

```text
/var/www/app                         <- "path" (a Git checkout, detached HEAD)
├── .git/
├── app/  bootstrap/  public/  vendor/ ...
├── .env                             <- untracked, uploaded with shared.env_file or created by hand
├── storage/
└── .desk-deploy/releases.json       <- untracked
```

Make sure `.desk-deploy/`, `.env`, `vendor/` and `storage/` are not tracked (Laravel's default
`.gitignore` already covers `.env`, `vendor/` and storage contents; add `/.desk-deploy/`).

### Failure handling and rollback

A failed Git deployment leaves the checkout at whatever commit it reached; maintenance mode, if
enabled, is left on with a warning. Failures after activation (health checks, aborting
`after_activate` / `after_health_check` / `after_deploy` hooks) do **not** trigger an automatic
rollback for Git deployments: the new commit stays live and a warning tells you to run
`deploy:rollback`. A manual `deploy:rollback` checks out the commit recorded for the previous
successful release, runs Composer and the optimize commands, inside maintenance mode when
`maintenance.enabled` is `true` (like a deployment). See [Rollback](rollback.md#git-deployments).

## Build modes

The build mode decides where dependencies and assets are produced. Set it with `build.mode`
(globally or per environment) or per run with `--build`.

| Mode | What is deployed | Composer / Node run | Use when |
| --- | --- | --- | --- |
| `local` (default) | A copy of the project built in an isolated workspace (`storage/desk-deploy/builds/`) | On the deploying machine | Deploying from a workstation |
| `ci` | The current checkout, as-is | Already done by CI before `deploy` | GitHub Actions and other CI systems |
| `remote` | Sources only | On the server (`composer` and, if present, `node`) | The server has Composer and you do not want to build locally |
| `artifact` | A prebuilt, checksummed zip | Already done when the artifact was built | Build once, deploy the same bytes to several environments |

### local

1. Sources are copied into a fresh workspace: from the working tree (`build.source = working_tree`),
   or from `git archive` of a ref (`build.source = git`, `--branch`, `--commit`). `vendor/`,
   `node_modules/`, `.git/`, `bootstrap/cache/*.php` and `public/hot` are never copied; the
   `transfer.exclude` patterns apply too.
2. If `build.env_file` is set, it is copied into the workspace as `.env` (mode `0600`) for the
   duration of the build.
3. `composer install` with `build.php.arguments` (when `composer.json` exists and `build.php.enabled`).
4. The frontend install and build commands (when enabled; see [build](configuration.md#build)).
5. The temporary `.env` is removed. The workspace is deleted after the deployment.

Your project directory is never modified. Uncommitted changes in the working tree are included and
logged as a warning. `--branch` and `--commit` refer to refs in your **local** repository; fetch first
if needed.

`--skip-build` copies the sources without running Composer or the frontend build.

### ci

The project directory itself is deployed. `vendor/autoload.php` must exist (run
`composer install --no-dev` first), and `--branch`/`--commit` are rejected: check out the ref in CI
instead.

### remote

Sources are collected as in `local` mode, but nothing is built locally. After the transfer, the
dependency stage runs `composer install` on the server and, when `package.json` has a build script
and Node.js is installed there, the frontend install and build. Requires remote command execution and
Composer on the server; not available with FTP/FTPS.

### artifact

```bash
php artisan deploy:build production --output=build/app.zip
php artisan deploy production --build=artifact --artifact=build/app.zip
```

Before anything is uploaded, the artifact's SHA-256 is compared with `build.artifact.checksum` or the
`<artifact>.sha256` sidecar written by `deploy:build` (one of them is required), and every entry is
inspected: absolute paths, `..`, symbolic links and environment files (`.env`, `.env.*` except
`.env.example`) are rejected, and the uncompressed size is capped at 4 GiB. The artifact is then
extracted into a workspace and deployed like any other build.

`deploy:build` supports the `local` and `ci` modes. The zip's archive comment records the commit and
build mode.

## Dry runs

```bash
php artisan deploy production --dry-run
php artisan deploy production --dry-run -v     # also list individual files
```

A dry run runs only these stages: configuration validation, connection, preflight, and a planning
stage. It does not take the lock, build, upload, run hooks, or change anything on the server. It
does connect and run read-only probes (for example `php -r 'echo PHP_VERSION;'`, `composer --version`
and `php -m` when commands are available). Probes that write to the server (the symbolic link and
write permission tests) are skipped, so symlink support may show as unknown. In `artifact` mode the artifact is verified and extracted locally to compute the plan.
Dry runs are not recorded in the history and no completion event or webhook is sent.

The plan shows the files that would be uploaded, replaced and deleted, the exclusions, the protected
paths and the estimated transfer size, followed by the operations that would run or that are not
possible on the target:

```text
Transfer plan
+--------------------------------------+---------+
|                                      | Files   |
+--------------------------------------+---------+
| Upload (new)                         | 4       |
| Replace (changed)                    | 37      |
| Delete (removed, explicitly enabled) | 0       |
| Unchanged                            | 2891    |
| Excluded                             | 312     |
| Protected (never written)            | 1       |
| Symbolic links skipped               | 0       |
| Total deployable files               | 2932    |
| Estimated transfer size              | 1.8 MB  |
+--------------------------------------+---------+

Operations
  - Maintenance mode: disabled
  - Migrations (migrate --force): NOT POSSIBLE (remote execution unavailable)
  - Optimization: NOT POSSIBLE (remote execution unavailable)
  - Storage link: would run
  - Health checks: would run
  Note: vendor/ and compiled assets are produced during the build and are not part of this estimate
```

For `local` and `remote` builds the estimate is computed from the project directory with `vendor/`
and `node_modules/` excluded, because those are produced during the build. For atomic deployments
every file counts as new, since each release starts empty.

## Server metadata

Desk Deploy keeps its state on the server, in `<path>/.desk-deploy/`, so `deploy:status` and
`deploy:rollback` work from any machine or CI runner:

| File | Purpose |
| --- | --- |
| `releases.json` | Every release with its status (`pending`, `succeeded`, `failed`, `rolled_back`), timestamps, deployment id and commit, plus the active release id. Written atomically (temporary file + rename). |
| `deploy.lock` | The remote deployment lock, present only while a deployment, rollback or cleanup runs. |
| `manifest.json` | In-place: path, hash and size of every deployed file. |
| `public-manifest.json` | In-place with `public_path`: the same for the public directory. |
| `.htaccess` | In-place: denies web access to the metadata directory on Apache. |
| `uploads/` | Atomic: temporary artifact uploads, removed after extraction (and by `deploy:cleanup`). |

The deployment *history* (`deploy:history`) is different: it is stored on the machine that ran the
deployment, in `storage/desk-deploy/history/<environment>.json`.

## Deployment outcomes

| Status | Meaning | Exit code |
| --- | --- | --- |
| `succeeded` | Every stage passed. | 0 |
| `completed_with_warnings` | Mandatory work succeeded, but there were warnings or operations that could not run on the target (listed under *Not executed* and *Required manual actions*). | 0 |
| `failed` | A stage failed. | 1 |
| `rolled_back` | Atomic: the release failed its health checks after activation and the previous release was restored. | 1 |
| `cancelled` | Stopped with Ctrl+C / SIGTERM between stages. | 1 |
| `dry_run` | Dry run completed. | 0 |
