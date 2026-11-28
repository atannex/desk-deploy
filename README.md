# Desk Deploy

Deploy Laravel applications to VPS, dedicated servers, and shared hosting using a single Artisan command.

Desk Deploy (`atannex/desk-deploy`) handles building, uploading, deployment, migrations, Laravel optimization, health checks, and rollback where the server supports it. It supports SSH, SFTP, FTPS, FTP, and local deployments, with different strategies depending on your hosting environment.

## Features

- **Multiple connections:** SSH, SFTP, FTPS, FTP, and local deployments.
- **Deployment strategies:** Atomic releases, in-place deployments, and Git-based deployments.
- **Build support:** Local, CI, remote, and prebuilt artifact deployments.
- **Server checks:** Detect available tools, permissions, PHP versions, and server capabilities.
- **Laravel integration:** Migrations, optimization, storage links, maintenance mode, and health checks.
- **Rollback:** Restore previous releases when using supported deployment strategies.
- **GitHub Actions:** Generate deployment workflows from your configuration.
- **Deployment history:** Track deployments, releases, and failures.
- **Security:** Host key verification, credential protection, deployment locks, and safe file handling.

## Supported environments

| Environment               | Driver            | Strategy             |
| ------------------------- | ----------------- | -------------------- |
| VPS and dedicated servers | SSH               | Atomic or Git        |
| CloudPanel                | SSH               | Atomic               |
| cPanel with SSH           | SSH/SFTP          | Atomic or in-place   |
| Shared hosting            | SFTP, FTPS, FTP   | In-place             |
| Local deployments         | Local             | Supported strategies |
| CI/CD pipelines           | Supported drivers | Supported strategies |

Some hosting providers restrict SSH commands, symlinks, migrations, or other operations. Desk Deploy checks what is available and reports anything that must be done manually.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- Composer 2
- PHP extensions: `zip`, `curl`, `json`, and `openssl`

Additional tools such as Node.js, Git, Composer, and `unzip` are only required when your selected build or deployment process needs them.

## Installation

```bash
composer require atannex/desk-deploy

php artisan deploy:install
```

## Quick start

Configure your deployment environment, then run:

```bash
php artisan deploy:init production
```

Check your configuration and server:

```bash
php artisan deploy:doctor production
```

Preview the deployment before making changes:

```bash
php artisan deploy production --dry-run
```

Deploy:

```bash
php artisan deploy production
```

For SSH and SFTP deployments, verify the server's host key before connecting:

```bash
php artisan deploy:trust production
```

## Configuration

Desk Deploy uses `config/desk-deploy.php` to define your environments, deployment settings, build options, shared files, and server connections.

Example:

```php
'environments' => [
    'production' => [
        'driver' => 'ssh',
        'strategy' => 'atomic',
        'confirm' => true,

        'connection' => [
            'host' => env('DESK_DEPLOY_HOST'),
            'port' => 22,
            'username' => env('DESK_DEPLOY_USERNAME'),
            'private_key' => env('DESK_DEPLOY_PRIVATE_KEY'),
        ],

        'path' => '/var/www/example.com',
        'url' => 'https://example.com',

        'releases' => [
            'keep' => 5,
        ],

        'shared' => [
            'files' => ['.env'],
            'directories' => ['storage'],
        ],

        'migrations' => [
            'enabled' => true,
        ],

        'optimize' => [
            'enabled' => true,
        ],

        'health_check' => [
            'url' => '/up',
        ],
    ],
],
```

Keep deployment credentials in environment variables or CI secrets. Do not commit private keys, passwords, or production credentials.

See [Configuration](docs/configuration.md) for all available options.

## Deployment strategies

### Atomic deployments

Recommended for VPS and servers that support symlinks.

Each deployment creates a new release and switches the `current` symlink after the release is ready. If activation or health checks fail, Desk Deploy can restore the previous release.

Your web server should point to:

```text
/var/www/example.com/current/public
```

See [VPS deployment](docs/vps-deployment.md).

### In-place deployments

Designed for shared hosting where symlinks or remote commands may not be available.

Desk Deploy uploads changed files and protects files such as `.env` and `storage`. Operations that cannot run on the host are reported as manual actions.

In-place deployments cannot be automatically rolled back.

See [Shared hosting](docs/shared-hosting.md).

### Git deployments

The server fetches and checks out the requested commit, then installs dependencies and builds assets when the required tools are available.

This requires SSH access and the necessary tools installed on the server.

## Build options

Desk Deploy supports four build modes:

| Mode       | Description                                           |
| ---------- | ----------------------------------------------------- |
| `local`    | Builds in an isolated workspace on your machine.      |
| `ci`       | Deploys an already-built CI checkout.                 |
| `remote`   | Builds on the server.                                 |
| `artifact` | Deploys a prebuilt ZIP archive verified with SHA-256. |

Create an artifact:

```bash
php artisan deploy:build production --output=build/app.zip
```

Deploy it:

```bash
php artisan deploy production --build=artifact --artifact=build/app.zip
```

## GitHub Actions

Generate a deployment workflow:

```bash
php artisan deploy:init production --github
```

Desk Deploy creates a workflow under `.github/workflows/` and lists the secrets required by your configuration.

See [GitHub Actions](docs/github-actions.md).

## Commands

| Command           | Description                             |
| ----------------- | --------------------------------------- |
| `deploy:init`     | Configure a deployment environment      |
| `deploy`          | Deploy your application                 |
| `deploy:build`    | Build a deployment artifact             |
| `deploy:doctor`   | Diagnose your machine and server        |
| `deploy:validate` | Validate configuration                  |
| `deploy:status`   | View deployment status                  |
| `deploy:history`  | View deployment history                 |
| `deploy:rollback` | Restore a previous release              |
| `deploy:cleanup`  | Remove old releases and temporary files |
| `deploy:trust`    | Verify and trust an SSH host key        |
| `deploy:servers`  | List configured environments            |

All commands are available with the `desk-deploy:` prefix as well.

## Security

Desk Deploy is designed to avoid exposing credentials or damaging files outside its deployment scope.

- SSH host keys are verified before credentials are sent.
- Credentials are masked in logs, exceptions, and deployment history.
- Environment files and credential files are excluded from builds.
- Deployment locks help prevent concurrent deployments.
- Paths are validated to prevent traversal outside the deployment directory.
- Deletion is restricted to files managed by Desk Deploy.
- Deployment artifacts are verified before extraction.

See [Security](docs/security.md).

## Documentation

- [Configuration](docs/configuration.md)
- [VPS deployment](docs/vps-deployment.md)
- [Shared hosting](docs/shared-hosting.md)
- [GitHub Actions](docs/github-actions.md)
- [Rollback](docs/rollback.md)
- [Troubleshooting](docs/troubleshooting.md)
- [Security](docs/security.md)

## Testing

```bash
composer test
composer analyse
composer format
```

See [Contributing](CONTRIBUTING.md).

## License

Desk Deploy is open-source software licensed under the [MIT License](LICENSE).
