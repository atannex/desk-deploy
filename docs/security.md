# Security

Desk Deploy connects to production servers with real credentials, uploads code and runs commands.
This page describes what the package does to keep that safe, what you are responsible for, and what
is deliberately not provided.

- [Credentials](#credentials)
- [SSH host keys](#ssh-host-keys)
- [TLS: FTPS and health checks](#tls-ftps-and-health-checks)
- [Secret masking](#secret-masking)
- [Command execution](#command-execution)
- [Path safety](#path-safety)
- [Deployment locks](#deployment-locks)
- [Files that are never deployed or overwritten](#files-that-are-never-deployed-or-overwritten)
- [Artifact integrity](#artifact-integrity)
- [Local files created by Desk Deploy](#local-files-created-by-desk-deploy)
- [Git deployments](#git-deployments)
- [What is not provided](#what-is-not-provided)
- [Checklist](#checklist)

## Credentials

Credentials belong in environment variables or CI secrets, never in `config/desk-deploy.php`. The
published configuration reads every credential with `env()`:

| Variable (production) | Used by |
| --- | --- |
| `DESK_DEPLOY_PASSWORD` | SSH/SFTP password authentication, FTP/FTPS |
| `DESK_DEPLOY_PRIVATE_KEY` | SSH/SFTP: a path to the key (`~/` is expanded) or the key contents |
| `DESK_DEPLOY_PASSPHRASE` | Passphrase of an encrypted private key |

Other environments use the `DESK_DEPLOY_<NAME>_` prefix (see
[Installation](installation.md#variable-prefixes)).

What the package guarantees:

- **`deploy:init` never writes secrets.** It writes only non-secret answers (`*_DRIVER`, `*_HOST`,
  `*_PRIVATE_KEY` path, `*_PATH`, ...) to `.env`, and lists the password or passphrase variables you
  must set yourself. The writer refuses outright to write a variable ending in `_PASSWORD` or
  `_PASSPHRASE` to a file (`Refusing to write the secret [...] to a file.`).
- **Generated GitHub workflows only reference secrets.** Every deploy variable in the generated YAML
  must have the form `${{ secrets.NAME }}`; generation fails otherwise. See
  [GitHub Actions](github-actions.md).
- **Private key contents work without a key file.** `connection.private_key` accepts PEM or PuTTY key
  contents directly, so a CI runner never has to write the key to disk.
- **Credentials are registered for masking** as soon as an environment is loaded (see
  [Secret masking](#secret-masking)).

Recommendations:

- Prefer key authentication. Use a dedicated deploy user and a dedicated key pair for deployments,
  not your personal key.
- Restrict what the deploy user can do on the server: write access to the deployment path, nothing
  more. The package never needs root.
- If both `password` and `private_key` are set, the key is used and validation warns. Remove the
  unused credential.
- Rotate the key or password when someone with access to the CI secrets leaves.

## SSH host keys

The `ssh` and `sftp` drivers verify the server's host key **right after the key exchange and before
any credential is sent**. A failed verification is never retried by the connection stage.

### How a key is verified

1. **Pinned fingerprints.** When `connection.host_key` is set, the key's SHA-256 fingerprint must match
   one of the pinned values. Several fingerprints may be given, comma separated (or as an array),
   which is useful during a key rotation. The `SHA256:` prefix and trailing `=` padding are optional.
   `known_hosts` is not consulted when pins are configured.
2. **known_hosts.** Otherwise the key is looked up in `connection.known_hosts` (default
   `storage/desk-deploy/known_hosts`). The OpenSSH format is supported, including hashed host entries
   (`|1|...`), comma-separated host lists and `[host]:port` entries for non-standard ports. Lines
   marked `@revoked` reject the key; `@cert-authority` lines are ignored (host certificates are not
   supported).
3. **Known host, different key.** The connection is refused:

   ```text
   HOST KEY MISMATCH for deploy.example.com:22: the server presented ssh-ed25519 key SHA256:...,
   which differs from the key recorded in .../known_hosts. This may indicate a man-in-the-middle
   attack. If the key legitimately changed, remove the old entry and run "php artisan deploy:trust".
   ```

4. **Unknown host.** With `strict_host_key_checking` set to `true` (the default) the connection is
   refused with instructions to run `deploy:trust` or set `connection.host_key`. With it set to
   `false`, an unknown key is accepted without being recorded. A key that *differs* from a known or
   pinned one is rejected even when strict checking is off.

### Trusting a server

```bash
php artisan deploy:trust production
```

`deploy:trust` connects only far enough to read the host key (no authentication) and prints the key
type, the fingerprint and the `known_hosts` file it would write to. Compare the fingerprint with the
one from your provider's control panel, or run this on the server:

```bash
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
```

`deploy:trust` suggests the file that matches the key type the server presented
(`ssh_host_ed25519_key.pub`, `ssh_host_rsa_key.pub`, `ssh_host_ecdsa_key.pub` or
`ssh_host_dsa_key.pub`).

When `connection.host_key` is pinned, `deploy:trust` compares the presented key with the pins
instead of `known_hosts` (deployments do the same): it reports a match and exits successfully, or
reports a mismatch and fails without writing anything.

In interactive sessions you confirm the match (the default answer is *no*). In non-interactive
sessions `--fingerprint` is required and the key is only recorded if it matches:

```bash
php artisan deploy:trust production --fingerprint=SHA256:nThbg6kXUpJWGl7E1IGOCspRomTxdCARLviKw6E5SY8
```

The key is appended to the `known_hosts` file, which is created with mode `0600` in a `0700`
directory. If a *different* key is already recorded for the host, `deploy:trust` refuses and tells you
to remove the old entry first.

### Pinning in CI

On ephemeral CI runners, `storage/desk-deploy/known_hosts` does not survive between runs. Pin the
fingerprint instead:

```dotenv
DESK_DEPLOY_HOST_KEY=SHA256:nThbg6kXUpJWGl7E1IGOCspRomTxdCARLviKw6E5SY8
```

A fingerprint is not secret, but storing it as a CI secret or variable keeps it next to the other
connection settings. Alternatively commit a `known_hosts` file outside `storage/desk-deploy/` and
point `connection.known_hosts` (`DESK_DEPLOY_KNOWN_HOSTS`) at it.

### Never disable strict checking in production

`'strict_host_key_checking' => false` turns off detection of man-in-the-middle attacks for first
connections. Validation and the `Connection` preflight check warn whenever it is disabled. If you are
tempted to disable it because CI cannot answer the prompt, pin `connection.host_key` instead.

## TLS: FTPS and health checks

### FTPS

The `ftps` driver requires TLS for both the control and the data connection (libcurl
`CURLUSESSL_ALL`); a server that does not support `AUTH TLS` fails the connection rather than falling
back to plain FTP.

- Peer certificates **and** host names are verified by default (`connection.verify_peer = true`).
  Connect with the host name on the certificate, not an IP address.
- For a private certificate authority, set `connection.ca_file` to the CA bundle instead of disabling
  verification.
- `verify_peer = false` is possible but produces a validation warning. It leaves the connection
  encrypted but unauthenticated, so credentials can be intercepted by anyone able to impersonate the
  server.
- Explicit TLS on port 21 is the default; implicit TLS (port 990) is enabled with
  `connection.implicit_tls = true`.

### Plain FTP

The `ftp` driver sends the username, password and every file in clear text. It exists for hosts that
offer nothing else. Validation and the `Connection` preflight check always warn. Use SFTP or FTPS
whenever the host supports them; see [Drivers](drivers.md#ftps-and-ftp).

### HTTP health checks

The HTTP health check verifies TLS certificates unless `health_check.verify_ssl` is `false`, and does
not follow redirects (a redirect is reported as an unexpected status code). See
[Configuration](configuration.md#health_check-and-rollback).

## Secret masking

Every message that can reach a human or a file passes through a single, process-wide secret redactor.
It applies two layers.

**Exact values.** When an environment is loaded, every string value whose configuration key looks
sensitive is registered, at any nesting level. Keys match when they contain `pass`, `password`,
`passwd`, `passphrase`, `pwd`, `secret`, `token`, `private_key`, `api_key`, `access_key`,
`credential` or `auth` (case-insensitive). `private_key` is the exception: its value is registered
only when it is key material (PEM/PuTTY block or multi-line), not when it is a file path. When a
private key is loaded from a file, the file contents are registered, including each individual line
of the key. The user info of `git.repository` URLs and the secret values of `shared.env_file` are
registered as well. Each value is also registered in its shell-quoted and URL-encoded forms.
Registered values are replaced with `********`.

**Patterns.** Values the redactor was never told about are also caught:

| Pattern | Example input | Output |
| --- | --- | --- |
| PEM private key blocks | `-----BEGIN OPENSSH PRIVATE KEY----- ...` | `[REDACTED PRIVATE KEY]` |
| Credentials in URLs | `https://user:s3cr3t@git.example.com/app.git` | `https://user:********@git.example.com/app.git` |
| Credentials in URLs (passwords may contain `@`) | `https://user:p@ss@host/` | `https://user:********@host/` |
| Tokens used as URL user names (16+ characters) | `https://ghp_xxxxxxxxxxxxxxxx@github.com/` | `https://********@github.com/` |
| Sensitive `key=value` / `key: value` pairs | `--token=abc123`, `"password": "x"` | `--token=********`, `"password": ********` |
| Space-separated secret flags | `--password s3cret`, `--auth-token abc` | `--password ********` |
| Authorization headers | `Authorization: Bearer eyJ...` | `Authorization: Bearer ********` |
| Dotenv `*_KEY` assignments | `APP_KEY=base64:...` | `APP_KEY=********` |
| phpdotenv parse errors | `Encountered unexpected whitespace at [p w]` | `... at [********]` |

Redaction is applied to:

- the deployment log (the Laravel log channel from `logging.channel`) and the live console output;
- stage results, warnings and the final error message of a deployment;
- the output and error output of local and remote commands, and command lines shown in messages;
- connection, transfer and authentication error messages from the drivers;
- the deployment history file (`deploy:history`), which is additionally redacted key by key;
- errors and warnings printed by `deploy:validate`, and error messages printed by `deploy:doctor`,
  `deploy:trust`, `deploy:build` and `deploy:init`.

Limits you should know about:

- Values shorter than 4 characters are not registered, because masking them would corrupt ordinary
  output. `deploy:validate` warns about such a password or passphrase.
- Only values under sensitive key names (plus the URL credentials and env values above) are
  registered. A credential placed under another key, for example a short token embedded in a URL
  path or query string, is only caught if one of the patterns matches.
- A `connection.private_key` *path* is not a secret and is shown, for example in
  `Private key file [~/.ssh/id_ed25519] does not exist.`
- `shared.env_file` is parsed locally before upload. An invalid file fails with a message that does
  not quote the offending value. Its values under secret-looking names (`*_PASSWORD`, `*_SECRET`,
  `*_TOKEN`, `*_KEY`, `*_DSN`, ...) and URL passwords are registered; other values (for example
  `APP_NAME`) are not. Output of your own hooks is redacted with the registered values and patterns
  only.
- A failing webhook notification is logged with the HTTP client's message after the webhook URL has
  been registered with the redactor, so the token in a Slack/Discord URL is masked. Still treat
  `notifications.webhook_url` as a secret and keep it in the environment.

## Command execution

Desk Deploy does not build shell commands by concatenating strings.

- Every command is an **argument vector**. On SSH targets each argument, the working directory and each
  exported variable are quoted for a POSIX shell; the `local` driver and local hooks pass the vector
  directly to the process, without a shell.
- Configured command strings (hooks, `migrations.command`, `optimize.commands`, Node commands) are
  split into arguments. Single and double quotes are honoured; unquoted shell operators (`;`, `&`, `|`,
  `` ` ``, `$`, `>`, `<`, `(`, `)`, newlines) are rejected with:

  ```text
  Command [php artisan cache:clear && php artisan view:clear] contains the shell operator [&].
  Commands are executed without a shell; quote the argument or split the command into separate entries.
  ```

- Executable names (`php`, `composer`, `build.php.command`, the first word of a command) must match a
  conservative pattern (letters, digits, `_ . / + @ ~ -`, no `..` segment).
- Artisan commands (`migrations.command`, `migrations.rollback_command`, `optimize.commands`) must
  start with a valid command name; a leading `php artisan` or `artisan` is accepted and stripped.
- Environment variable names exported to hooks must be valid identifiers.
- Every remote command has a timeout (`command_timeout`, default 600 s; hooks: `timeout`, default
  300 s) and its exit code is checked.

**Shell hooks are an explicit opt-in.** A hook with `'shell' => true` is run with `/bin/sh -c`
locally or as a raw command string by the remote login shell, and a warning is logged each time a
local shell hook runs. Only use it for commands you wrote yourself; never interpolate untrusted values
into it.

## Path safety

All target paths are POSIX paths validated before any remote operation:

- `..` segments, backslashes and NUL bytes are rejected, not resolved. FTP paths containing line
  breaks are rejected as well.
- `path` and `public_path` may not be `/`.
- Shared files and directories must be relative and may not traverse.
- Destructive operations (deleting a release, deleting removed files during an in-place
  synchronisation, replacing a shared path with a link) require the target to be **strictly inside**
  the directory it belongs to. Otherwise the operation stops with
  `Refusing to delete [...]: it is not strictly inside [...]`.
- The active release is never deleted, by retention or by failure cleanup
  (`Refusing to delete the active release.`).
- The `local` driver requires an absolute `path` that does not overlap the running Laravel project in
  either direction; symbolic links are resolved before the comparison.

## Deployment locks

Two locks prevent concurrent deployments of the same environment:

| Lock | Location | Purpose |
| --- | --- | --- |
| Local | `storage/desk-deploy/locks/<environment>.lock` | Created with exclusive-create semantics; stops two processes on one machine. |
| Remote | `<path>/.desk-deploy/deploy.lock` | Stops deployments started from different machines or CI runners. |

Remote protocols have no exclusive create, so the remote lock is written and then read back; if
another process wrote its own lock in between, the deployment stops with
`Another deployment of [...] acquired the server lock at the same time. Try again.`

Each lock records the deployment id, the `user@hostname` that holds it, the PID, the time it was
acquired and, on GitHub Actions, the run id. A lock is only removed by the deployment that owns it.
Rollbacks and `deploy:cleanup` take the same locks.

A lock older than `lock.stale_after` (default 3600 s) is reported as stale, and is only broken when
the command is run with `--force`. A lock that has not reached that age is never broken
automatically. See [Troubleshooting](troubleshooting.md#a-deployment-lock-is-stuck).

For GitHub Actions, also use a workflow `concurrency` group so that two runs are queued instead of
failing on the lock; see [GitHub Actions](github-actions.md).

## Files that are never deployed or overwritten

**Excluded by default** (global `transfer.exclude`): `.env`, `.env.*` (except `.env.example`) at any
depth, `.git/`, `node_modules/`, `tests/`, the contents of `storage/`, cached configuration and
routes, `public/hot`, `public/storage`, and credential files: `auth.json`, `.npmrc`, `.yarnrc.yml`,
`.git-credentials`, `.netrc`, `.htpasswd`, `*.pem`, `*.key` (CA bundles under `vendor/` are
re-included), `id_rsa*`, `id_ed25519*`, `id_ecdsa*`. If you override `transfer.exclude` in an
environment, the list *replaces* the global one. See [Configuration](configuration.md#transfer).

**Always excluded, whatever `exclude` and `include` say:**

- `.env` and `.env.*` at any depth (except `.env.example`), `.git/`, `auth.json`, `.npmrc`,
  `.git-credentials` and `.netrc`. `auth.json`, `.npmrc` and `.yarnrc.yml` are still copied into the
  private build workspace so Composer and npm can authenticate; they are never packaged or uploaded.
- The files named by `shared.env_file`, `build.env_file`, `connection.private_key` and
  `connection.known_hosts` when they live inside the project.
- **Artifacts may not contain environment files.** Every artifact is inspected, both when
  `deploy:build` or an archive transfer creates it and before build mode `artifact` extracts it. An
  entry named `.env` or `.env.<anything>` other than `.env.example`, at any depth, is rejected:
  `Environment files must never be packaged; use shared.env_file instead.`
- **Symbolic links are never deployed.** Links in the project are skipped (with a warning) because
  they may point outside the project; links inside artifacts are rejected.
- **`build.env_file`** is copied into the build workspace as `.env` with mode `0600` for the build and
  removed before packaging, even when the build fails.
- **Desk Deploy's own storage** (`storage_path`) is always excluded from builds when it lives inside
  the project.

**Protected on the server (in-place).** `transfer.protected` (default `.env`, `storage/`,
`.desk-deploy/`) lists remote paths that in-place deployments never write or delete (nor record in
the manifest). With
`transfer.delete_removed_files`, only files that a previous Desk Deploy deployment uploaded (recorded
in `manifest.json`) can be deleted; files that Desk Deploy never uploaded are never touched.

**The environment file on the server.** `shared.env_file` uploads a local file to `shared/.env`
(atomic) or `<path>/.env` (in-place). It is uploaded to a temporary name and renamed into place.
With `shared.env_permissions` (for example `0640`) and a driver that supports permissions, the
temporary file is created empty and restricted *before* the contents are written into it (SFTP,
SSH and local uploads keep the mode of an existing file), and the mode is enforced again before the
rename, so there is no window in which the secrets are readable with the server's default
permissions. FTP only applies permissions with `connection.permissions = true`; on FTP the file is
created with the server's default mode. `shared.env_permissions` defaults to `null`: set it (for
example `0640` or `0600`) on shared hosting.

Archives uploaded for atomic releases (`.desk-deploy/uploads/*.zip`) are restricted to `0600` the
same way while they are on the server.

**Metadata directory.** Deployments keep `.desk-deploy/` in `path` and never below `public_path`;
validation rejects a `path` inside `public_path`. In-place deployments also write a deny-all
`.htaccess` into it, which only helps on Apache (and servers honouring `.htaccess`). The real
protection is the document root: `path/public` or a separate `public_path`, never `path` itself.
The directory contains release ids, commits and file hashes, not credentials.

Your server layout matters as much as these rules: the web server's document root must be the
application's `public/` directory (atomic: `current/public`; in-place: `path/public` or a separate
`public_path`). If the document root is the application root itself, `.env`, `storage/` and the
source code are web-accessible regardless of what Desk Deploy does. See
[Shared hosting](shared-hosting.md).

## Artifact integrity

- `deploy:build` writes a `<artifact>.sha256` file next to every zip.
- Build mode `artifact` refuses to deploy without an expected checksum (`build.artifact.checksum` or
  the `.sha256` file) and compares it in constant time before anything is extracted.
- Every zip entry is inspected before extraction: absolute paths, `..` segments, symbolic links and
  environment files are rejected, and the total uncompressed size is bounded (4 GiB).
- When a release is uploaded as a single archive, its checksum is verified on the server with
  `sha256sum` (or the PHP CLI) before `unzip` runs. When neither is available, a warning is recorded
  and the protocol's own integrity checks are relied upon.

A checksum detects corruption and accidental substitution. It is not a signature: anyone who can
replace the artifact *and* its `.sha256` file (or the checksum variable) can deploy different code.
Protect the storage that holds your artifacts accordingly, or pass the checksum through a separate
channel with `DESK_DEPLOY_ARTIFACT_CHECKSUM`.

## Local files created by Desk Deploy

Under `storage_path` (default `storage/desk-deploy`, created with mode `0700`):

| Path | Contents | Protection |
| --- | --- | --- |
| `.gitignore` | `*` and `!.gitignore` | Keeps everything in the directory out of Git. |
| `known_hosts` | Trusted host keys | Mode `0600`, directory `0700`. |
| `history/` | Redacted deployment records | Directory `0700`. |
| `builds/` | Build workspaces | Directory `0700`; each workspace directory is created with mode `0700` and removed after the deployment. Git source archives are created `0600`. |
| `artifacts/` | Zips from `deploy:build` and temporary transfer archives | Directory `0700`, zips `0600` (also for `deploy:build --output` elsewhere). Temporary archives are removed after the deployment; `deploy:cleanup` removes old files. |
| `locks/` | Local locks | Removed when the deployment ends. |

Build workspaces contain your full application source, including anything the transfer excludes do
not filter. Keep the deploying machine's `storage/` directory private.

## Git deployments

The Git strategy runs `git` on the server over SSH:

- `GIT_TERMINAL_PROMPT=0` is set, so Git never waits for a password. The server must already be able
  to read the repository, typically with a read-only deploy key installed for the deploy user.
- Repository URLs are restricted to `https://`, `ssh://`, `git@host:path`, `file://` and absolute
  paths, and refs and commit hashes are validated before use.
- An existing checkout that tracks a different URL than `git.repository` is refused:
  `The server checkout tracks [...] but git.repository is [...]. Refusing to deploy a different repository.`
- Uncommitted changes on the server abort the deployment unless `git.discard_local_changes` is `true`.

Do not put access tokens in `git.repository`. Git stores the URL in the server's `.git/config`, where
anyone who can read the deployment directory can see it. `deploy:validate` warns when the URL
contains credentials; use a read-only deploy key instead.

## What is not provided

These are deliberate omissions. Plan for them rather than assume them.

- **No remote deployment agent.** Nothing is installed on or listens on the server. An HTTP agent for
  hosts without SSH was considered and deferred because it would add an authenticated,
  internet-facing endpoint that can write code to production.
- **No secret storage.** Desk Deploy reads credentials from configuration and the environment; it
  does not encrypt, store or rotate them. Use your CI provider's secrets or your own secret manager.
- **No artifact signing.** Checksums only; see [Artifact integrity](#artifact-integrity).
- **No SSH agent, agent forwarding, jump hosts, proxies or keyboard-interactive (2FA) logins.**
  Authentication is a private key or a password, directly against the target.
- **No SSH host certificates.** `@cert-authority` entries in `known_hosts` are ignored.
- **No database backups.** Migrations are never reverted automatically; a database rollback only runs
  when `migrations.rollback_database` is enabled, a `rollback_command` is set and `--database` is
  passed to `deploy:rollback`. Back up before migrating, for example with a `before_migrate` hook.
- **No access control.** Anyone who can run `php artisan deploy` with the credentials available can
  deploy. Restrict who holds the credentials, use `confirm => true` for production, and use protected
  environments with required reviewers in GitHub Actions.
- **No central audit log.** History is stored on the machine that ran the command. Listen to the
  [events](architecture.md#events) if you need an audit trail elsewhere.

## Checklist

- [ ] Credentials come from environment variables or CI secrets; `config/desk-deploy.php` contains
      none.
- [ ] SSH/SFTP: a dedicated deploy user with key authentication; the host key is trusted with
      `deploy:trust` or pinned with `connection.host_key`.
- [ ] `strict_host_key_checking` and `verify_peer` are left enabled.
- [ ] SFTP or FTPS instead of plain FTP.
- [ ] The web server's document root is the `public/` directory, never the application root.
- [ ] `.env`, `.env.*` and `/storage/**` are still excluded if you override `transfer.exclude`.
- [ ] `production` keeps `confirm => true`; CI uses `--force` only in a protected job.
- [ ] `notifications.webhook_url` is set from the environment.
- [ ] `php artisan deploy:validate --all` passes with no warnings you have not consciously accepted.
