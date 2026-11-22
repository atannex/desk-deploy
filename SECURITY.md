# Security Policy

## Reporting a vulnerability

Please report vulnerabilities privately to **atannex.enterprise2023@gmail.com**
with a description, affected versions and reproduction steps. Do not open a
public issue. You will receive an acknowledgement within a few working days.

## Supported versions

Security fixes are released for the latest minor version.

## Security model (summary)

- SSH host keys are verified before any credential is sent. Unknown hosts are
  rejected unless explicitly trusted (`deploy:trust`, `connection.host_key` or a
  known_hosts file). Strict checking can be disabled, but it is never the default.
- FTPS verifies TLS certificates. Plain FTP is supported only as a last resort
  and always produces a warning.
- Credentials are read from environment variables, registered with a redactor and
  masked in logs, exceptions, console output and deployment history.
- Commands run as argument vectors; configured commands containing shell operators
  are rejected unless a hook explicitly opts into `shell`.
- Paths are normalised and validated; destructive operations are restricted to
  release directories and never touch the active release.
- Artifacts are checksum-verified and inspected (no traversal, no symlinks, no
  environment files) before extraction.

See [docs/security.md](docs/security.md) for details.
