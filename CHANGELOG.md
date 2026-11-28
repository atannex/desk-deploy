# Changelog

All notable changes to `atannex/desk-deploy` are documented here.
This project follows [Semantic Versioning](https://semver.org).

## [1.0.2] - 2026-11-28

### Fixed

- The PHP version preflight check now reads `config.platform.php` from the project's `composer.json`. When
  the platform is pinned, it compares the server's PHP with the pin instead of the local PHP binary. It no
  longer warns when the pin already matches the server, and it warns if the pin is newer than the server.

## [1.0.1] - 2026-11-21

### Fixed

- Allow `guzzlehttp/guzzle` 8 (`^7.8.2|^8.0`, as Laravel itself requires), so the package installs into
  new Laravel 13 applications.

## [1.0.0] - 2026-11-21

### Added

- Deployment engine with a staged pipeline, structured results, Laravel events and JSON history.
- Drivers: `local`, `ssh` and `sftp` (phpseclib, host key verification), `ftp` and `ftps` (libcurl, certificate verification).
- Strategies: `atomic` (releases, shared files, atomic `current` switch, retention, automatic rollback),
  `in_place` (manifest-based synchronisation for shared hosting, protected paths, separate public directory)
  and `git` (fetch and checkout on the server).
- Build modes: `local` (isolated workspace), `ci`, `remote` and `artifact` (checksummed zip).
- Capability detection with clear reporting of operations that cannot run on a target.
- Deployment locking (local and remote), hooks, health checks (files, Artisan, HTTP) and rollback.
- Commands: `deploy`, `deploy:install`, `deploy:init`, `deploy:build`, `deploy:rollback`, `deploy:status`,
  `deploy:history`, `deploy:doctor`, `deploy:validate`, `deploy:servers`, `deploy:cleanup`, `deploy:trust`.
- GitHub Actions workflow generation (SSH, SFTP, Git and artifact templates).
- Service provider built on `spatie/laravel-package-tools` (config and workflow publish tags `desk-deploy-config`, `desk-deploy-workflows`).
- Webhook notifications.
- Automatic rollback of atomic releases on any failure after activation (health checks, aborting hooks),
  with rollback hooks and notifications for manual and automatic rollbacks.

### Security

- Secret redaction in logs, exceptions, console output, history, warnings and webhooks, including URL
  credentials, tokens, `Authorization` headers, dotenv parse errors and shell/URL-encoded forms.
- Credential files (`.env*`, `.git/`, `auth.json`, `.npmrc`, `.git-credentials`, `.netrc`, configured key and
  env files) are always excluded from builds and artifacts.
- Child processes do not inherit Desk Deploy credentials or the deploying application's `.env`.
- Uploaded `.env` files never exist on the server with looser permissions than `shared.env_permissions`;
  local builds and artifacts are created private.

[1.0.1]: https://github.com/atannex/desk-deploy/releases/tag/v1.0.1
[1.0.0]: https://github.com/atannex/desk-deploy/releases/tag/v1.0.0
