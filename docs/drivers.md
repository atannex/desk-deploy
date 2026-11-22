# Drivers

A driver is the transport used to reach a deployment target. It opens a connection that provides
filesystem operations and, where the target allows it, command execution. The deployment
*strategy* (atomic, in-place, Git) is chosen separately; see
[Deployment strategies](deployment-strategies.md).

| Driver | Transport | Remote commands | Symbolic links | Typical target |
| --- | --- | --- | --- | --- |
| `local` | Local filesystem | Yes (unless `connection.execute = false`) | Yes | Rehearsals, tests, deploying on the server itself |
| `ssh` | SSH + SFTP (phpseclib) | Yes, required | Yes | VPS, dedicated servers, CloudPanel, Forge-style servers |
| `sftp` | SFTP (phpseclib) | Detected at runtime | Detected at runtime | Shared hosting with SFTP, chrooted accounts |
| `ftps` | FTP over TLS (libcurl) | No | No | Shared hosting without SSH |
| `ftp` | Plain FTP (libcurl) | No | No | Hosts that offer nothing better (warned) |

Which strategies work with which driver:

| Strategy | local | ssh | sftp | ftps / ftp |
| --- | --- | --- | --- | --- |
| `atomic` | yes | yes | yes, when symbolic links work | no (validation error) |
| `in_place` | yes | yes | yes | yes |
| `git` | yes, when `git` and Composer are installed | yes | only if the account runs commands and has `git` and Composer | no (validation error) |

> Git is not a transport. Git deployments use the `git` *strategy*, which runs `git fetch` and
> `git checkout` on the server through an `ssh` (or `local`) connection.

- [Common behaviour](#common-behaviour)
- [local](#local)
- [ssh](#ssh)
- [sftp](#sftp)
- [ftps and ftp](#ftps-and-ftp)
- [Remote command execution](#remote-command-execution)
- [Custom drivers](#custom-drivers)

## Common behaviour

- **Connection retries.** A connection error is retried `connection.retries` times (default 2), with a
  growing pause of 2, 4, ... seconds (at most 10). Host key verification failures are never retried.
- **Credentials are redacted.** Passwords, passphrases and private key material are registered with
  the secret redactor when the environment is loaded and are masked in every message.
- **No silent failures.** Every filesystem operation throws on failure; nothing is assumed to have
  worked.
- **Paths** are POSIX paths. They are normalised and `..`, backslashes and NUL bytes are rejected
  before any remote operation.

## local

Deploys into a directory on the machine running the command.

```php
'rehearsal' => [
    'driver' => 'local',
    'strategy' => 'atomic',
    'path' => '/srv/rehearsal/app',
],
```

- `path` must be absolute.
- The destination may not overlap the running Laravel project in either direction (it can be neither
  the project, inside it, nor a parent of it). Symbolic links are resolved for this check.
- Commands run as local processes with the argument vector passed directly (no shell). Set
  `connection.execute` to `false` to simulate a target without command execution.
- `current` is switched with `rename(2)`, which is atomic.

Uses: rehearsing a release layout before going to a server, integration tests, and servers where
the deploy command runs on the production machine itself (for example a cron-driven pull).

## ssh

The `ssh` driver uses phpseclib for both SSH command execution and SFTP file transfer. No `ssh`,
`scp` or `rsync` binaries are needed locally.

```php
'connection' => [
    'host' => env('DESK_DEPLOY_HOST'),
    'port' => 22,
    'username' => 'deploy',
    'private_key' => env('DESK_DEPLOY_PRIVATE_KEY'),   // path or key contents
    'passphrase' => env('DESK_DEPLOY_PASSPHRASE'),
    'host_key' => env('DESK_DEPLOY_HOST_KEY'),         // optional pin
    'timeout' => 30,
],
```

### Authentication

- **Private key (recommended).** `private_key` may be a path (`~/` is expanded) or the key contents
  (PEM or PuTTY format), which is convenient for CI secrets. Encrypted keys need `passphrase`.
- **Password.** Used when no private key is configured.
- When both are set, the key is used and validation emits a warning.

### Host key verification

The server's host key is verified right after the key exchange and **before any credential is sent**:

1. If `connection.host_key` is set, the key's SHA-256 fingerprint must match one of the pinned values.
   `known_hosts` is not consulted.
2. Otherwise the key is looked up in the `known_hosts` file (`connection.known_hosts`, default
   `storage/desk-deploy/known_hosts`). Plain and hashed (`|1|...`) host entries are supported, as are
   `[host]:port` entries for non-standard ports. Keys marked `@revoked` are rejected.
3. If the host is known with a different key, the connection is refused (`HOST KEY MISMATCH`).
4. If the host is unknown and `strict_host_key_checking` is `true` (the default), the connection is
   refused with instructions to run `deploy:trust`.

See [VPS deployment](vps-deployment.md#first-connection-deploytrust) for the first-connection
workflow and [Security](security.md#ssh-host-keys) for details.

### Atomic symlink switching

`current` is replaced by creating a temporary link and renaming it over the old one:

1. with the `posix-rename@openssh.com` SFTP extension (OpenSSH servers), which is atomic;
2. otherwise with `mv -fT` over SSH, which is atomic;
3. otherwise by deleting the old link and renaming the new one, which leaves a brief gap. The
   activation stage then reports a warning.

### Free space

Free disk space is read with the `statvfs@openssh.com` extension, or with `df` when commands can run.
When neither works, the disk space check reports a warning.

## sftp

The `sftp` driver extends `ssh` with one difference: remote command execution is **not assumed**. On
connection, Desk Deploy runs `echo desk-deploy-ok`; if that fails, the account is treated as
transfer-only. Commands are never attempted when `connection.execute` is `false`.

```php
'driver' => 'sftp',
'connection' => [
    'host' => 'sftp.example-host.com',
    'username' => 'acme',
    'password' => env('DESK_DEPLOY_PASSWORD'),
    'host_key' => env('DESK_DEPLOY_HOST_KEY'),
    'execute' => true,      // false: never run remote commands
],
```

Host key verification, authentication and symlink handling are identical to `ssh`. Many shared hosts
allow symbolic links over SFTP even without shell access; Desk Deploy probes this by creating and
removing a link in `<path>/.desk-deploy/` (not during dry runs).

On transfer-only accounts, operations that need commands (migrations, cache optimisation,
maintenance mode, remote hooks) are skipped and reported as manual actions. See
[Shared hosting](shared-hosting.md).

## ftps and ftp

Both drivers are built on libcurl (`ext-curl`). The same handle is reused for the whole deployment, so
the control connection is opened once.

```php
'driver' => 'ftps',
'connection' => [
    'host' => 'ftp.example-host.com',
    'port' => 21,
    'username' => 'acme',
    'password' => env('DESK_DEPLOY_PASSWORD'),
    'passive' => true,
    'verify_peer' => true,
    'ca_file' => null,
    'implicit_tls' => false,
    'permissions' => false,
    'timeout' => 30,
],
```

### FTPS

- **Explicit TLS** (`AUTH TLS` on port 21) is the default. TLS is required for both control and data
  connections.
- **Implicit TLS** is enabled with `connection.implicit_tls = true`; the default port then becomes 990
  (remember that the predefined `production` block sets the port from `DESK_DEPLOY_PORT`, default 22).
- **Certificates are verified** (peer and host name). Use the host name on the certificate rather than
  an IP address, or point `ca_file` at your CA bundle for private CAs. Disabling `verify_peer` is
  possible but produces a validation warning and should not be used in production.

### Plain FTP

Plain FTP sends credentials and files unencrypted. It is supported for hosts that offer nothing else;
validation and the `Connection` preflight check always warn. Prefer SFTP or FTPS whenever possible.

### Limitations of FTP

| Limitation | Consequence |
| --- | --- |
| No command execution | Migrations, optimisation, maintenance mode and remote hooks are reported as manual actions. Build mode `remote` is rejected. |
| No symbolic links | `atomic` and `git` are rejected; only `in_place` works. `storage:link` is a manual action. |
| No reliable permissions | `chmod` is only applied when `connection.permissions = true`, using the non-standard `SITE CHMOD`. |
| No free space query | The disk space check warns. |
| Rename semantics are server-defined | Each file is uploaded to a temporary name and renamed over the original; servers that refuse to rename over an existing file make the transfer fail rather than leave a partial file. |

Directory listings use `MLSD` when the server supports it and fall back to Unix-style `LIST` output.
`passive = false` switches to active mode.

### FTP paths

How FTP paths are resolved:

- **Absolute paths** (starting with `/`) are absolute on the FTP server: Desk Deploy sends them as
  `/%2F...` URLs, so libcurl does not resolve them against the login directory. What `/` means is
  decided by the server: on chrooted accounts (common on shared hosting) `/` is the account's FTP
  root, which is often the home directory, so `/laravel` and `/public_html` are correct; on
  non-chrooted servers `/` is the real filesystem root, so use the full path such as
  `/home/acme/laravel`.
- **Relative paths** (no leading `/`) are resolved against the directory the server puts you in
  after login (reported by `PWD`), for example `laravel` and `public_html`.
- `path` and `public_path` must be of the same kind (both absolute or both relative). Run
  `php artisan deploy:doctor <environment>` to see whether the paths exist before deploying.

## Remote command execution

Commands are never built by concatenating strings:

- Every command is an argument vector. SSH connections quote each argument for the remote POSIX
  shell; the local driver passes the vector directly to the process.
- Working directories and environment variables are quoted the same way.
- Only hooks that explicitly set `'shell' => true` send a raw command string.
- Each command has a timeout (`command_timeout`, hook `timeout`) and its exit code is checked.

Windows servers are not supported as SSH targets: remote commands assume a POSIX shell.

## Custom drivers

Register a driver with `DriverManager::extend()`. See
[Architecture: adding a custom driver](architecture.md#adding-a-custom-driver).
