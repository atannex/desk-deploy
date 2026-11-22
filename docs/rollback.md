# Rollback

A rollback makes an earlier release live again. How that works, and whether it is possible at all,
depends on the deployment strategy.

| Strategy | Manual rollback (`deploy:rollback`) | Automatic rollback when a deployment fails after activation | How |
| --- | --- | --- | --- |
| `atomic` | Yes | Yes (`rollback.automatic`, default `true`) | Switches `current` back to an earlier release directory. Instant; nothing is rebuilt. |
| `git` | Yes | No | Checks out the commit recorded for the earlier release, runs Composer and the optimize commands. |
| `in_place` | No | No | Redeploy a known good commit instead. |

In every case the **application** is rolled back, not the **database**. Migrations that ran are never
reverted automatically; see [The database](#the-database).

- [The deploy:rollback command](#the-deployrollback-command)
- [Choosing the release](#choosing-the-release)
- [Atomic deployments](#atomic-deployments)
- [Automatic rollback](#automatic-rollback)
- [Git deployments](#git-deployments)
- [In-place deployments](#in-place-deployments)
- [The database](#the-database)
- [Hooks, events and notifications](#hooks-events-and-notifications)
- [Limits](#limits)

## The deploy:rollback command

```text
php artisan deploy:rollback [environment]
    --release=ID          Release id to restore (defaults to the previous successful release)
    --database            Also run migrations.rollback_command (requires migrations.rollback_database)
    --skip-health-check   Do not run health checks after the rollback
    --force               Skip the confirmation prompt and break stale locks
```

`desk-deploy:rollback` is an alias. Without an environment, the default environment is used.

- A rollback always asks for confirmation (`Roll back production to the previous release?`),
  regardless of the environment's `confirm` setting. Non-interactive sessions fail unless `--force`
  is given.
- With `--database`, a warning that the rollback command may destroy data is shown before the
  confirmation.
- The rollback takes the same local and remote lock as a deployment, so it cannot run while a
  deployment is in progress. `--force` breaks a lock only when it is older than `lock.stale_after`.
- After a successful rollback without `--database`, the command reminds you that the database was not
  changed.
- The exit code is `0` on success and `1` on failure.

A rollback runs five stages:

```text
$ php artisan deploy:rollback production

DESK DEPLOY — ROLLBACK
────────────────────────────────────────────────────

Environment: production
Driver:      SSH
Strategy:    Atomic

 Roll back production to the previous release? (yes/no) [no]:
 > yes

[1/5] Validating configuration ..................... PASSED 7ms
[2/5] Connecting to server ......................... PASSED 1.0s
[3/5] Acquiring deployment lock .................... PASSED 201ms
[4/5] Activating release ........................... PASSED 318ms
[5/5] Running health checks ........................ PASSED 1.4s

DEPLOYMENT SUCCESSFUL

Release:          20261119091512
Previous release: 20261121143005
Duration:         3.1s

The database was not changed. Application and database rollbacks are separate operations.
```

In the summary, *Release* is the release that is now active and *Previous release* the one that was
active before the rollback. No preflight checks and no build run.

## Choosing the release

Release metadata is kept on the server in `<path>/.desk-deploy/releases.json`, so rollbacks work
from any machine or CI runner, not only from the one that deployed. List the releases with:

```bash
php artisan deploy:status production
```

```text
+----------------+-------------+--------------+---------------------+--------+
| Release        | Status      | Commit       | Created             | Active |
+----------------+-------------+--------------+---------------------+--------+
| 20261121143005 | succeeded   | 3f9c2a1b7d4e | 2026-11-21 14:30:05 | yes    |
| 20261120165210 | failed      | 81d0e5c2a9f3 | 2026-11-20 16:52:10 |        |
| 20261119091512 | succeeded   | c47e19b0d2aa | 2026-11-19 09:15:12 |        |
+----------------+-------------+--------------+---------------------+--------+
```

**Without `--release`**, the target is the newest release with status `succeeded` whose id is older
than the active release. In the example above that is `20261119091512`; the failed release is
skipped. If there is none, the rollback fails with
`There is no earlier successful release to roll back to.`

**With `--release=ID`**, the given release is used, after these checks:

| Check | Error |
| --- | --- |
| The id has the release id format | `[<id>] is not a valid release identifier.` |
| The release is known (in `releases.json`, or, for atomic, a directory under `releases/`) | `Release [<id>] does not exist on the server.` |
| It is not the active release | `Release [<id>] is already active.` |
| It did not fail when it was deployed | `Release [<id>] failed when it was deployed; refusing to activate it.` |

`--release` is also how you move forward again after a rollback: the release you rolled back from is
recorded as `rolled_back` (not `failed`), so it can be activated with
`deploy:rollback --release=<id>` as long as it still exists (see [Limits](#limits)).

## Atomic deployments

A manual rollback of an atomic deployment:

1. runs `before_rollback` hooks (in `current`, i.e. the release being left);
2. with `--database`, runs the database rollback command (see [The database](#the-database));
3. refuses the target if `releases/<id>/artisan` is missing (an incomplete release);
4. switches `current` to `releases/<id>` with the same atomic link replacement as a deployment;
5. records the target as active and the release it replaced as `rolled_back` in `releases.json`;
6. runs `after_rollback` hooks (in the restored release);
7. runs the health checks against the restored release, unless `--skip-health-check` is given.

Nothing is uploaded or rebuilt: the old release directory still contains its own `vendor/`, compiled
assets and cached configuration. `shared/.env` and `shared/storage` are shared, so the restored
release uses the **current** `.env`. If a configuration change caused the problem, fix `shared/.env`
as well.

If the health checks fail after a manual rollback, the rollback is reported as failed but the
restored release stays active: a rollback is never automatically reversed.

The restored code runs in PHP-FPM like any other release; if you reload PHP-FPM after activation
(see [VPS deployment: PHP-FPM, OPcache and the realpath cache](vps-deployment.md#php-fpm-opcache-and-the-realpath-cache)),
do the same in an `after_rollback` hook. Restart queue workers there too.

## Automatic rollback

During an atomic deployment, the health checks run right after `current` has been switched to the new
release. When the deployment fails **after activation**, i.e. a health check fails, or an
`after_activate`, `after_health_check` or `after_deploy` hook with `on_failure = abort` (the default)
fails, or any later step fails:

| Condition | Result |
| --- | --- |
| `rollback.automatic = true` (default) and a release was live before this deployment | `current` is switched back to that release, the new release is recorded as `failed`, the previous one as active again. Outcome: `rolled_back` (exit code 1). |
| `rollback.automatic = false` | The failing release stays active. A warning says so. Outcome: `failed`. |
| First deployment (no previous release) | Nothing to restore; a warning says so. Outcome: `failed`. |
| The switch back itself fails | A warning `Automatic rollback failed; the failing release may still be active: ...`. Outcome: `failed`. |

"The release that was live before" is whatever `current` pointed to when the deployment started.

Example (the HTTP check returns 500 on three attempts):

```text
[14/16] Activating release ......................... PASSED 1.2s
[15/16] Running health checks ...................... FAILED 17.9s
       HTTP: https://app.example.com/up failed after 3 attempt(s): HTTP 500 (expected 200)

DEPLOYMENT FAILED AND WAS ROLLED BACK

Release:          20261121143005
Previous release: 20261119091512
Rolled back to:   20261119091512
Commit:           3f9c2a1b7d4e
Duration:         1m 12s

HTTP: https://app.example.com/up failed after 3 attempt(s): HTTP 500 (expected 200)
```

Things to know about the automatic rollback:

- **Any failure after activation triggers it**: failing health checks, and aborting
  `after_activate`, `after_health_check` and `after_deploy` hooks. A failure before activation never
  needs one (the new release is discarded and the old one was never touched). Hooks with
  `on_failure = continue` only add a warning and never trigger a rollback. A cancelled deployment
  (Ctrl+C) is never rolled back; if it was cancelled after activation, a warning says the new
  release is live and unverified.
- **Old releases are pruned only after `after_deploy` hooks succeed**, so the previous release is
  still there to restore even with `releases.keep = 1`. A failure to prune is a warning, never a
  reason to roll back.
- **The failed release directory stays on the server** until the next prune removes it, so you can
  inspect it (`releases/<id>/storage` is a link to the shared storage, so look in
  `shared/storage/logs`).
- **Rollback hooks run.** `before_rollback` runs in `current` (still the failing release),
  `after_rollback` in `current` after the switch (the restored release). A failing rollback hook never
  prevents the restore: it is reported as a warning
  (`before_rollback hook failed during the automatic rollback (the rollback continued): ...`). The
  `on_failure` hooks run afterwards, because the deployment failed.
- **The restored release is not health-checked again.**
- **Migrations are not reverted.** If the new release ran a migration that the previous code cannot
  work with, the restored release may fail too. Keep migrations backward compatible.
- `--skip-health-check`, or `health_check.enabled = false`, disables health checks and with them the
  automatic rollback.
- Git and in-place deployments never roll back automatically. When they fail after the new code went
  live (a failing health check or an aborting `after_*` hook), the deployment is `failed`, the new
  code stays live and a warning says so: for `git`, run `deploy:rollback`; for `in_place`, the change
  cannot be undone, so fix the problem and redeploy (see [In-place deployments](#in-place-deployments)).

## Git deployments

`deploy:rollback` on a `git` environment:

1. resolves the target release as described in [Choosing the release](#choosing-the-release); the
   active release is the one recorded as active in `releases.json`;
2. runs `before_rollback` hooks;
3. when `maintenance.enabled` is `true` (and remote Artisan is available), runs
   `php artisan down` with `maintenance.arguments` in `path`, exactly as a deployment does;
4. with `--database`, runs the database rollback;
5. fails if the target has no recorded commit (`Release [<id>] has no recorded commit to return to.`);
6. checks out that commit (detached) in `path`. Tracked files modified on the server abort the
   rollback unless `git.discard_local_changes` is `true`;
7. runs `composer install` with `build.php.arguments`, then the `optimize.commands` (when
   `optimize.enabled`);
8. records the target as active and the previous release as `rolled_back`, runs `php artisan up`
   (when step 3 put the application down), then `after_rollback` hooks and the health checks.

If the rollback fails after step 3, the application is **left in maintenance mode** (files may be
partially checked out) and a warning says so; fix the problem and roll back again, redeploy, or run
`php artisan up`.

Limitations compared with a deployment:

- No `git fetch`: the commit must still be present in the server's checkout, which it is when it was
  deployed there.
- The frontend is **not** rebuilt. Compiled assets that are not
  tracked by Git (for example `public/build/`) stay as the newer deployment left them. If assets
  differ between the two commits, redeploy the older commit instead: `php artisan deploy <env> --commit=<sha>`.
- Files change in place while the checkout and `composer install` run, so a Git rollback is not
  zero-downtime; enable `maintenance.enabled` to show the maintenance page meanwhile.

## In-place deployments

In-place deployments overwrite the live files and keep no copy of the previous version, so they cannot
be rolled back. `deploy:rollback` connects, takes the lock and then stops with:

```text
The in_place strategy cannot roll back reliably because files are replaced in place. Redeploy a known
good version instead, e.g. "php artisan deploy shared --commit=<sha>" (the commit is exported with git
archive; with build.mode "ci", add --build=local or check the commit out in CI first).
```

To return to a known good version, redeploy its commit:

```bash
php artisan deploy:status shared          # find the commit of a good release
php artisan deploy shared --commit=c47e19b0d2aa
```

- `--commit` (and `--branch`) build from `git archive` of that ref in your **local** repository,
  in build mode `local` (or `remote`). Passing `--commit` is enough; setting `build.source = git` in
  the configuration additionally makes deployments without `--commit` build from `HEAD` instead of the
  working tree, so uncommitted changes can never be deployed by accident. Fetch first if the commit is
  not in your local clone.
- Build mode `ci` rejects `--commit`. Add `--build=local` to build that commit locally, or, from
  GitHub Actions, re-run the workflow run of the good commit instead.
- The redeployment is a normal in-place synchronisation against the manifest: files that changed
  since the good commit are uploaded again. Files that were **added** after the good commit stay on
  the server unless `transfer.delete_removed_files` is `true`.
- Migrations are not reverted. The older code runs against the newer schema.

If maintenance mode was enabled and a failed in-place deployment left the application down, run
`php artisan up` on the server (or redeploy successfully).

## The database

Desk Deploy has no database backup feature, and migrations are never rolled back automatically, not
even by the automatic rollback.

### Backing up before migrations

Take a backup from a `before_migrate` hook. It runs on the server, in the new release (atomic) or in
`path`, right before `migrations.command`, and only when migrations actually run:

```php
'hooks' => [
    // With spatie/laravel-backup installed in the application:
    'before_migrate' => [
        ['run' => 'php artisan backup:run --only-db --disable-notifications', 'timeout' => 900],
    ],
],
```

Or with a database client on the server (a shell hook, because of the redirection; the credentials
come from the server environment or an option file such as `~/.my.cnf`, never from the configuration):

```php
'hooks' => [
    'before_migrate' => [
        [
            'run' => 'mkdir -p ~/backups && mysqldump --single-transaction app_production | gzip > ~/backups/app-$DESK_DEPLOY_RELEASE.sql.gz',
            'shell' => true,
            'timeout' => 900,
        ],
    ],
],
```

Hooks receive `DESK_DEPLOY_ID`, `DESK_DEPLOY_ENVIRONMENT`, `DESK_DEPLOY_STRATEGY`, `DESK_DEPLOY_PATH`,
`DESK_DEPLOY_RELEASE`, `DESK_DEPLOY_PREVIOUS_RELEASE` and `DESK_DEPLOY_COMMIT` (empty values are not
set). During a rollback they also receive `DESK_DEPLOY_ROLLBACK_FROM`, `DESK_DEPLOY_ROLLBACK_TO` and
`DESK_DEPLOY_ROLLBACK_AUTOMATIC` (`1` or `0`), see [Hooks, events and notifications](#hooks-events-and-notifications). A failing hook aborts the deployment before any migration runs (with the default
`on_failure = abort`). On targets without remote command execution the hook is skipped and reported as
a manual action, just like the migrations themselves.

### Rolling back migrations explicitly

`deploy:rollback --database` runs a configured Artisan command, for example
`migrate:rollback --step=1`, as part of the rollback. It must be enabled on purpose:

```php
'migrations' => [
    'rollback_database' => true,
    'rollback_command' => 'migrate:rollback --force --step=1',
],
```

- Without both settings, `--database` fails the rollback before anything is switched.
- It requires remote execution.
- It runs **before** the application is switched, in the code that is live at that moment (the newer
  release), because that code contains the migrations being reverted.
- When `maintenance.enabled` is `true`, the application is put into maintenance mode before the
  database rollback and brought back up after the switch (for atomic as well as Git rollbacks).
- `migrate:rollback` drops what the migrations created. Columns and tables removed this way lose their
  data. Prefer a forward migration or a restore from backup where possible.

## Hooks, events and notifications

| Point | Manual rollback | Automatic rollback |
| --- | --- | --- |
| `before_deploy` hooks | Not run (a rollback is not a deployment) | Already ran at the start of the deployment |
| `before_rollback` hooks | Run, in the live release (atomic) or `path`; an aborting failure stops the rollback before anything changed | Run, in `current` (the failing release); a failure is a warning and the restore continues |
| `after_rollback` hooks | Run, in the restored release (atomic) or `path` | Run, in the restored release; a failure is a warning |
| `on_failure` hooks | Run, in `path`, when the rollback fails | Run (the deployment failed) |
| `RollbackStarted` / `DeploymentRolledBack` events | Dispatched, `automatic = false` | Dispatched, `automatic = true` |
| `DeploymentCompleted` / `DeploymentFailed` events | Dispatched with `$result->type === 'rollback'` | `DeploymentFailed`, `$result->type === 'deploy'`, status `rolled_back` |
| Webhook (`notifications.events`) | `rolled_back` when it succeeds, `failed` when it fails | `rolled_back` |

During rollback hooks, `DESK_DEPLOY_ROLLBACK_FROM` is the release being left,
`DESK_DEPLOY_ROLLBACK_TO` the release being restored and `DESK_DEPLOY_ROLLBACK_AUTOMATIC` is `1` for an
automatic rollback, `0` for `deploy:rollback`. (In an automatic rollback, `DESK_DEPLOY_RELEASE` is still
the failed release; in a manual rollback it is the restored one.)

The webhook payload contains `deployment.type` (`deploy` or `rollback`), and its text reads
`Rollback successful` / `Rollback failed` for manual rollbacks. Manual rollbacks are also recorded in
the local deployment history (`deploy:history`). If you listen to `DeploymentCompleted` or
`DeploymentFailed` and only care about deployments, check `$event->result->type === 'deploy'`.

## Limits

- **Retention.** Only releases still on the server can be restored. `releases.keep` (default 5)
  successful releases are kept; `failed`, `pending` and `rolled_back` releases are removed by the next
  successful deployment or `deploy:cleanup`. After a manual rollback, the release you left is
  therefore deleted by the next prune, and rolling forward to it is no longer possible.
- **Shared state is not versioned.** `shared/.env`, `shared/storage`, the database, caches, queues and
  external services stay as they are.
- **In-place cannot roll back**, and Git rollbacks do not rebuild frontend assets.
- **A late failure in an in-place or Git deployment is not undone automatically.** The new code stays
  live; roll back (Git) or redeploy (in-place).
- **Release metadata matters.** The default target is chosen from `releases.json`. If that file was
  lost, pass `--release=<id>` explicitly (atomic release directories that are not in the metadata are
  accepted).
- **Rollbacks are verified only by the health checks.** With `--skip-health-check` the restored
  release is not verified.

See also: [Deployment strategies](deployment-strategies.md), [VPS deployment](vps-deployment.md),
[Shared hosting](shared-hosting.md), [Troubleshooting](troubleshooting.md).
