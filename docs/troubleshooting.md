# Troubleshooting

This page is organised by symptom. Messages are quoted as Desk Deploy prints them; `...` stands for
values specific to your setup.

- [First steps](#first-steps)
- [Configuration and confirmation](#configuration-and-confirmation)
- [Connecting over SSH or SFTP](#connecting-over-ssh-or-sftp)
- [Host key errors](#host-key-errors)
- [FTP and FTPS](#ftp-and-ftps)
- [Preflight check failures](#preflight-check-failures)
- [A deployment lock is stuck](#a-deployment-lock-is-stuck)
- [Build and artifact errors](#build-and-artifact-errors)
- [Transfer errors](#transfer-errors)
- [Remote commands, migrations and Composer](#remote-commands-migrations-and-composer)
- [Health checks and automatic rollback](#health-checks-and-automatic-rollback)
- [Git strategy errors](#git-strategy-errors)
- [Rollback errors](#rollback-errors)
- [Warnings and manual actions](#warnings-and-manual-actions)
- [Getting more detail](#getting-more-detail)

## First steps

Work from the cheapest check to the most expensive one:

```bash
php artisan deploy:validate production     # configuration only, no network
php artisan deploy:doctor production       # local machine, configuration, connection and server
php artisan deploy production --dry-run    # full plan without changing anything
php artisan deploy:status production       # active release, recent releases, lock, capabilities
php artisan deploy:history production      # what happened last time
```

**`deploy:validate`** reports errors (which block a deployment) and warnings. Use `--all` to check
every environment, for example in CI before merging configuration changes.

**`deploy:doctor`** validates the configuration and stops there if it is invalid. Otherwise it
connects once (without the connection retries a deployment uses) and runs every preflight check,
printing each as `PASS`, `WARN` or `FAIL` with a hint, followed by the detected capabilities. When the
deployment path already exists, it writes and removes a probe file and a probe symbolic link in
`<path>/.desk-deploy/`. It exits with status `1` if any check failed.

```text
DESK DEPLOY DOCTOR — production
────────────────────────────────────────────────────

  PASS  Configuration Valid
  PASS  PHP version Local PHP 8.3.14, remote PHP 8.3.6
  PASS  Connection ssh://deploy@deploy.example.com:22
  FAIL  Environment file [/var/www/app/shared/.env] does not exist on the server.
        → Upload your production .env there, or set shared.env_file to a local file (e.g. .env.production).
  ...
```

A failed deployment names the stage that failed and the reason. The stages and their order are
listed in [Deployment strategies](deployment-strategies.md#pipeline-stages).

> Secret values are masked as `********` in every message. Because `connection.private_key` is
> treated as sensitive, the *path* of a key file is masked too. Run `deploy:validate`, which prints
> the path unmasked, if you need to see it. See [Security](security.md#secret-masking).

## Configuration and confirmation

**`Deployment environment [staging] is not defined. Available: production.`**
The name passed to the command, or `default` (`DESK_DEPLOY_ENVIRONMENT`), is not a key of
`environments`. Check spelling; `php artisan deploy:servers` lists every environment. If you just
added it, clear a cached configuration with `php artisan config:clear`.

**`Invalid configuration for [production]:` followed by a list**
The first stage re-runs the same validation as `deploy:validate`. Common entries:

| Message | Fix |
| --- | --- |
| `connection.host is required.` / `connection.username is required.` | The environment variable is not set in this shell or CI job. |
| `Configure connection.private_key (recommended) or connection.password.` | Neither credential is set. |
| `connection.private_key file [...] does not exist.` | The key path is wrong for this machine. In CI, pass the key contents instead of a path. |
| `The atomic strategy needs symbolic links or remote commands, which FTP cannot provide. Use strategy "in_place" with FTP.` | Use `in_place` with `ftp`/`ftps`. |
| `Build mode "remote" needs remote command execution, which FTP cannot provide.` | Use build mode `local` or `ci`. |
| `"public_path" is only supported by the in_place strategy. ...` | Atomic deployments serve `current/public`; remove `public_path`. |
| `"path" [...] must be outside "public_path" [...]: ...` / `"public_path" [...] must not be inside "path" [...]: ...` / `"path" and "public_path" must be different directories: ...` | Use sibling directories such as `/home/acme/laravel` and `/home/acme/public_html`. |
| `Unknown hook [after_activation]. Valid hooks: ...` | Use one of the listed names. |
| `Command [...] contains the shell operator [&]. ...` | Split the command into several hooks, or use an explicit shell hook (see [Configuration](configuration.md#hooks)). |
| `migrations.rollback_database is enabled but migrations.rollback_command is not set.` | Set the command or disable the option. |

**`Deploying to [production] requires confirmation. Re-run with --force in non-interactive sessions.`**
The environment has `confirm => true` and the command runs without a TTY (CI, cron). Pass `--force`.

**`Migrations require confirmation (migrations.require_confirmation). Confirm interactively or re-run with --force.`**
`migrations.require_confirmation` is enabled and nobody confirmed. Same remedy.

## Connecting over SSH or SFTP

Connection errors are retried `connection.retries` times (default 2) with a growing pause; you will
see `Connection attempt 1/3 failed: ...` warnings before the final error.

**`Unable to connect to deploy.example.com:22: ...`**
The TCP connection or key exchange failed. Check the host and port, DNS, firewalls (including the
outbound firewall of your CI provider) and whether the SSH daemon listens on that port. Raise
`connection.timeout` for slow links.

**`Authentication with ssh://deploy@deploy.example.com:22 failed. Check the username and that the public key is in ~/.ssh/authorized_keys.`**
The server rejected the key. Check that:

- the public key matching `private_key` is in `~deploy/.ssh/authorized_keys`;
- `~/.ssh` is `0700` and `authorized_keys` is `0600`, owned by the deploy user (OpenSSH ignores the
  file otherwise);
- the server accepts the key type (very old servers may not accept `ssh-ed25519`).

With password authentication the message ends in `Check the username and password.` Some hosts only
allow keyboard-interactive logins, which Desk Deploy does not support.

**`The private key could not be loaded. Check the key format and passphrase.`**
The key is encrypted and `passphrase` is missing or wrong, or the value is not a key. When passing key
contents through an environment variable, make sure the line breaks survived: in `.env`, wrap the
key in double quotes; in GitHub Actions, store the whole key, including the `BEGIN` and `END` lines,
as one secret.

**`The configured key is not a private key.`**
`private_key` points at the `.pub` file. Use the private half.

**`Private key file [...] does not exist.`**
The path does not exist on the machine running the command. `~/` is expanded with `$HOME`. The path
is printed as configured; it is not masked, because a key path is not a secret.

**`No SSH credentials configured: set connection.private_key or connection.password.`**
Both values are empty at connection time, usually because the environment variables are not
available to the process.

## Host key errors

Host key failures are never retried. See [Security](security.md#ssh-host-keys) for the full model.

**`The host key of deploy.example.com:22 is not trusted yet (ssh-ed25519 SHA256:...). Verify the fingerprint with your provider, then run "php artisan deploy:trust <environment>" or set connection.host_key.`**
This is the first connection from this machine. Run `php artisan deploy:trust production`, compare
the fingerprint with the server's, and confirm. On CI runners, whose storage is discarded after every
run, pin the fingerprint with `DESK_DEPLOY_HOST_KEY` instead.

**`Pass --fingerprint to trust a host key in non-interactive sessions.`**
`deploy:trust` will not trust a key blindly without a terminal. Pass the expected value:
`php artisan deploy:trust production --fingerprint=SHA256:...`.

**`HOST KEY MISMATCH for deploy.example.com:22: the server presented ... which differs from the key recorded in .../known_hosts. ...`**
The server presents a different key than the one recorded. Stop and find out why before doing
anything else. Legitimate causes are a reinstalled server, a new server behind the same name or IP,
or a deliberate key rotation. If you can confirm the new fingerprint through a trusted channel
(provider console, server console), remove the old entry and trust the new key:

```bash
ssh-keygen -R deploy.example.com -f storage/desk-deploy/known_hosts
# non-standard port:
ssh-keygen -R '[deploy.example.com]:2222' -f storage/desk-deploy/known_hosts
php artisan deploy:trust production
```

`deploy:trust` refuses to run while the old entry exists
(`A DIFFERENT key for ... is already recorded in .... If the server key legitimately changed, remove the old entry first. ...`).

**`HOST KEY MISMATCH for ...: ... which does not match the configured host_key. ...`**
`connection.host_key` is set and none of the pinned fingerprints match. During a planned rotation,
pin both the old and the new fingerprint, comma separated, then remove the old one.

**`The host key of ... is marked as @revoked in ....`**
The key was explicitly revoked in your `known_hosts` file. Do not connect until the server has a new
key.

**`Host keys only apply to the ssh and sftp drivers.`**
`deploy:trust` was run against an FTP or local environment. FTPS authenticates the server with its
TLS certificate instead.

## FTP and FTPS

FTP errors have the form
`FTP operation on [<path>] failed on ftps://acme@ftp.example-host.com:21: <reason>`.

| Reason | Cause and fix |
| --- | --- |
| `authentication failed; check the username and password` | Wrong credentials, or the account is limited to another protocol. Many hosts use the full `user@domain` as the FTP username. |
| `the server TLS certificate could not be verified (set connection.ca_file for private CAs; disabling verify_peer is not recommended)` | The certificate does not match the host name you connect to (common when connecting by IP or to a shared server name), is self-signed or has expired. Use the host name on the certificate, or set `ca_file`. |
| `the server does not support FTPS (AUTH TLS)` | The server has no explicit TLS. Try `implicit_tls = true` with port 990 if the host documents it; otherwise use SFTP. |
| `the server could not be reached` | Wrong host or port, a firewall, or a timeout. |

**Port 22 with FTP.** The predefined `production` block reads `DESK_DEPLOY_PORT` with a default of
22. Set `DESK_DEPLOY_PORT=21` (or 990 for implicit TLS). Validation warns:
`connection.port is 22 (the SSH port) for an FTP driver; FTP normally uses 21.`

**Login works but transfers hang or time out.** The data connection is blocked. Passive mode is the
default and works through most firewalls; if the server requires active mode, set
`connection.passive = false` (the machine running the command must then accept incoming
connections). Stalled transfers are aborted after `connection.timeout` seconds without progress.

**Files land in the wrong directory.** Absolute FTP paths (leading `/`) are sent as truly absolute
paths, not relative to the login directory. On chrooted accounts (most shared hosts) `/` is the root
the server presents to your account, often your home directory, so `path` is usually something like
`/laravel` and `public_path` `/public_html`. On servers without a chroot, `/` is the real filesystem
root: use `/home/acme/laravel`, or relative paths (`laravel`, `public_html`), which are resolved
against the login directory. Log in with an FTP client to see the structure the server shows you.

**A file cannot be replaced.** Each file is uploaded to a temporary name and renamed over the
original. Servers that refuse to rename over an existing file make the transfer fail rather than
leave a partial file. Check that the account owns the files (files created by the web server or
another account cannot be overwritten).

**Permissions are not applied.** FTP has no standard `chmod`. Set `connection.permissions = true` to
use `SITE CHMOD`, if the server supports it.

**Migrations, cache optimisation or `storage:link` did not run.** FTP cannot run commands or create
symbolic links. These operations are reported as manual actions at the end of the deployment; see
[Warnings and manual actions](#warnings-and-manual-actions) and [Shared hosting](shared-hosting.md).

**Directory listings look wrong.** Listings use `MLSD` and fall back to Unix-style `LIST` output.
Servers with unusual `LIST` formats (for example Windows/IIS style) are not supported over plain
`LIST`.

## Preflight check failures

Preflight failures stop the deployment with `Preflight checks failed:` followed by one line per
failed check. `deploy:doctor` runs the same checks.

| Check | Message | Fix |
| --- | --- | --- |
| PHP version | `Local PHP ... is older than the required 8.3.` | Run the command with PHP 8.3 or newer. |
| PHP version | `Remote PHP CLI ... is too old for Laravel 12+.` | Set `php` to a newer binary, e.g. `/usr/bin/php8.3`. Shared hosts often default the CLI to an old version. |
| PHP extensions | `Missing local PHP extensions: ...` | Install the extensions on the deploying machine. |
| PHP extensions | `The server PHP is missing extensions Laravel requires: ...` | Enable them for the PHP CLI on the server. |
| Build tools | `Not found locally: composer, npm` | Install the tools, or build in CI (`ci`) or from an artifact. |
| Capabilities | `The atomic strategy cannot run on this target. Missing: Symbolic links (...)` | Use `in_place`, or a driver that supports links. |
| Destination | `Neither [...] nor its parent directory exist.` | Create the parent directory or fix `path`. |
| Destination | `[.../current] is a real directory or file, not a symbolic link.` | An application already lives at `current`. Move it away or deploy to an empty `path`. |
| Write permissions | `Cannot write to [...]: ...` | The deploy user does not own `path`. |
| Disk space | `Only 42.0 MB free on the server.` | Fails below 50 MB, warns below 500 MB. Free space or lower `releases.keep`. |
| Environment file | `[.../shared/.env] does not exist on the server.` | Atomic (fails): upload the `.env` there or set `shared.env_file`. In-place: warning only. |
| Git repository | `... is not a Git checkout and git.repository is not configured for the first clone.` | Set `git.repository`. |

`Disk space` reports a warning instead of a value when the target cannot report free space (FTP, or
SFTP servers without `statvfs` and without shell access); that is harmless.

## A deployment lock is stuck

**`Environment [production] is already being deployed (lock held on the server by deploy@ci-runner since 2026-11-21 14:30:05). Wait for that deployment to finish.`**

Another deployment of the same environment is running, from this machine (`locally`) or from
anywhere (`on the server`). The message names the holder. Wait for it. `deploy:status` also shows
`Lock held by ...`.

**`... The lock looks stale; re-run with --force to break it.`**

The lock is older than `lock.stale_after` (default 3600 seconds), which usually means a process was
killed (CI job cancelled, machine shut down) before it could release the lock. If you are sure that
no deployment is running:

```bash
php artisan deploy production --force
# or for the other locked operations:
php artisan deploy:rollback production --force
php artisan deploy:cleanup production --force
```

`--force` only breaks a lock that is stale. To remove a lock younger than `stale_after`, delete it by
hand, after making sure nothing is running:

- local: `storage/desk-deploy/locks/<environment>.lock` on the machine that ran the deployment;
- remote: `<path>/.desk-deploy/deploy.lock` on the server.

A lock file that cannot be parsed counts as stale.

**`The remote deployment lock could not be released: ... Remove <path>/.desk-deploy/deploy.lock manually once no deployment is running.`**
The connection dropped at the end of a deployment. The deployment result itself is unaffected (this
is reported as a warning). Remove the file, or let it become stale and use `--force` next time.

**`Another deployment of [production] acquired the server lock at the same time. Try again.`**
Two deployments raced for the remote lock. Re-run. In GitHub Actions, add a `concurrency` group to the
workflow so runs queue instead (see [GitHub Actions](github-actions.md)).

## Build and artifact errors

| Message | Cause and fix |
| --- | --- |
| `Composer install failed with exit code 1: ...` | Local build. The output tail is included. Typical causes: a missing PHP extension for a dependency, `composer.lock` out of sync, private packages without credentials. |
| `Composer executable [composer] was not found. Install Composer or set build.php.command.` | Install Composer locally, or build in CI or on the server. |
| `Build environment file [...] could not be read.` | `build.env_file` points at a missing file. |
| `Building from a Git ref requires git to be installed locally.` | Install `git`, or drop `--branch`/`--commit`. |
| `Git ref [...] does not exist in ....` | Fetch the branch locally first. |
| `Build mode "ci" deploys the current checkout; check out the desired ref in CI instead of passing --branch/--commit.` | Check out the ref in the workflow. |
| `Nothing to package: every file was excluded.` | `transfer.exclude` is too broad. |
| `Build mode "artifact" requires an artifact: pass --artifact=path/to/build.zip or set build.artifact.path.` | Provide the artifact. |
| `No checksum is available for artifact [...]. Provide build.artifact.checksum or a "....sha256" file (deploy:build creates one).` | Copy the `.sha256` file along with the zip. |
| `Checksum mismatch for artifact [...]. The file is corrupted or has been tampered with.` | Rebuild or re-download the artifact; do not bypass the check. |
| `Artifact contains [.env]. Environment files must never be packaged; use shared.env_file instead.` | Rebuild without the file. Applies to `.env`/`.env.*` at any depth (for example `config/.env`), also when `deploy:build` or an archive transfer packages the build. |
| `Artifact entry [...] is a symbolic link; links are not allowed in artifacts.` | Remove the link from the build. |

## Transfer errors

**`Failed to upload app/Models/User.php after 4 attempt(s): ...`**
Each file operation is retried `transfer.retries` times (default 3) with `transfer.retry_delay`
seconds between attempts. The underlying reason follows the colon; over SFTP it typically reads
`Unable to upload [...]: Permission denied`. Check ownership of the target directory.

**`transfer.archive is true but the server cannot extract archives (unzip is unavailable). Set it to "auto" or false.`**
Install `unzip` on the server or let Desk Deploy fall back to file-by-file transfer with `"auto"`.

**`Extracting the artifact on the server failed: ...`**
`unzip` ran but failed, usually because the disk is full or the deploy user cannot write to the
release directory.

**`The uploaded artifact checksum does not match the local artifact. The upload was corrupted; nothing was extracted.`**
The upload was damaged in transit. Re-run the deployment. If it repeats, check disk quotas on the
server.

**`shared.env_file [...] is not a valid dotenv file. ...`**
The local file cannot be parsed. Quote values containing spaces (`MAIL_FROM_NAME="Acme Shop"`) and
close every quote. The message never repeats the offending value.

**`public_path` is missing the compiled assets (build mode `remote`).** The assets are published to
`public_path` only after the dependency stage has built them on the server. Check that stage's
result: when Node.js is unavailable on the server, the frontend build is skipped and only the files
already in `<path>/public` are published.

**`public/index.php does not use the standard Laravel paths (__DIR__.'/../...'), so it cannot be adapted for public_path. ...`**
With `public_path`, `index.php` is rewritten to load the application from `path`. Restore the
standard Laravel `index.php`, or deploy without `public_path`.

## Remote commands, migrations and Composer

Failed commands produce `<command> failed with exit code <n>: <command line>` followed by the last 15
lines of output, or `<command> timed out: ...`.

**`php artisan migrate failed with exit code 1: ...`**
Read the included output. Typical causes: database credentials in the server `.env`, a missing PHP
extension for the CLI, or a migration error. On atomic deployments the new release has not been
activated yet, so the previous release stays live; the database may be partially migrated.

**A command times out.** Raise `command_timeout` (default 600 seconds) or the hook's `timeout`.

**`Composer is not available on the server (...), so dependencies cannot be installed remotely. Use build mode "local" or "ci" instead.`**
Build mode `remote` and the Git strategy need Composer on the server. Set `composer`
(`DESK_DEPLOY_COMPOSER`) to the path of an executable, for example `/usr/local/bin/composer`, or
build locally or in CI. The value must be a single executable path; `php composer.phar` is rejected
by validation. Remote failures read `composer install failed with exit code ...`.

**Wrong PHP version on the server.** `php` defaults to the first `php` on the deploy user's `PATH`.
Set it explicitly, for example `DESK_DEPLOY_PHP=/usr/bin/php8.3` or
`/opt/cpanel/ea-php83/root/usr/bin/php` on cPanel servers.

**`Remote command execution is not available on this connection.`**
The connection cannot run commands (an SFTP account without shell access, `connection.execute =
false`, or FTP) but a command was required. Optional operations (migrations, optimisation, remote
hooks) are skipped as manual actions instead, and requirements such as remote builds or the Git
strategy are normally caught earlier by the `Capabilities` preflight check.

## Health checks and automatic rollback

**`HTTP: https://example.com/up failed after 3 attempt(s): HTTP 500 (expected 200)`**
The application answered but is broken. Read `storage/logs/laravel.log` on the server.

| Symptom | Likely cause |
| --- | --- |
| `HTTP 301 (expected 200)` or `302` | Redirects are not followed. Use the final URL (for example `https://` instead of `http://`, or the `www` host). |
| `HTTP 503 (expected 200)` | The application is still in maintenance mode. |
| `response does not contain "..."` | `health_check.expected_content` does not match. |
| A cURL SSL error | The certificate is invalid or not yet issued. Fix the certificate; `verify_ssl = false` is a last resort for staging. |
| `Artisan: The application failed to boot: ...` | `php artisan --version` fails in the new code: a missing `.env`, a missing extension or a fatal error. |
| `Files: Missing on the target: ...` | Files expected after the transfer are missing. |

When an **atomic** deployment fails its health checks after activation, the previous release is
restored automatically (unless `rollback.automatic` is `false`) and the deployment ends with status
`rolled_back`. In-place and Git deployments are not rolled back; fix the problem and redeploy. See
[Rollback](rollback.md).

If the health check URL is unreachable from the deploying machine (for example a staging server on a
private network), the HTTP check fails even though the site works. Use a URL reachable from where the
command runs.

## Git strategy errors

| Message | Fix |
| --- | --- |
| `The deployment path is not a Git checkout and git.repository is not configured.` | Set `git.repository` for the first clone. |
| `The server checkout tracks [...] but git.repository is [...]. Refusing to deploy a different repository.` | Fix `git.repository`, or change the remote URL on the server if the repository moved. |
| `The server checkout has 2 uncommitted change(s) (...). Commit or remove them, or set git.discard_local_changes to true to overwrite them.` | Someone edited files on the server. Inspect them first. |
| `Git ref [...] does not exist on the server after fetching.` | The branch or commit has not been pushed. |
| `git fetch failed: ... Permission denied (publickey)` or `... could not read Username ...` | The server cannot access the repository. Install a deploy key for the deploy user; Git never prompts for credentials. |

## Rollback errors

| Message | Meaning |
| --- | --- |
| `There is no earlier successful release to roll back to.` | Only one successful release exists, or older ones were pruned (`releases.keep`). |
| `Release [...] does not exist on the server.` | Check ids with `deploy:status`. |
| `Release [...] is already active.` | Nothing to do. |
| `Release [...] failed when it was deployed; refusing to activate it.` | Failed releases are never activated. |
| `The in_place strategy cannot roll back reliably because files are replaced in place. ...` | Redeploy a known good commit instead. |

See [Rollback](rollback.md).

## Warnings and manual actions

A deployment that finishes with status `completed_with_warnings` succeeded, but something was
skipped or deserves attention. The summary lists warnings, operations that were *not executed* and
*required manual actions*, for example:

```text
Not executed:
  - Database migrations (remote execution is unavailable)

Required manual actions:
  - Run "php artisan migrate --force" using your hosting terminal.
```

Common warnings:

- **`Migrations were skipped (--skip-migrations). ...`** and **`Health checks were skipped (--skip-health-check); the deployment was not verified.`** follow from the options you passed.
- **`The application was left in maintenance mode because files may be partially updated. Fix the problem and redeploy, or run "php artisan up".`** An in-place or Git deployment failed after maintenance mode was enabled. Atomic deployments lift maintenance mode automatically after a failure, because the old release is untouched.
- **`The uploaded artifact checksum could not be verified on the server ...`** neither `sha256sum` nor the PHP CLI is usable on the server.
- **`Removed the incomplete release ...; the previous release remains live.`** (info) an atomic deployment failed before activation and cleaned up after itself.

**Status `cancelled`.** The deployment received Ctrl+C or SIGTERM (with the `pcntl` extension) and
stopped before the next stage. Check `deploy:status`; an atomic deployment cancelled before activation
leaves the previous release live.

## Getting more detail

- The full deployment log, including `debug` entries such as command output, is written to the
  Laravel log channel. Use `DESK_DEPLOY_LOG_CHANNEL` to send it to a dedicated channel.
- `php artisan deploy:history production --id=<deployment id>` shows every stage, warning and log
  entry of one deployment; add `--json` for machine-readable output.
- `php artisan deploy:status production` shows the server's view: active release, recent releases
  with their status, the lock holder and detected capabilities.
