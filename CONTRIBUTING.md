# Contributing

Thank you for considering a contribution to Desk Deploy.

## Development setup

```bash
git clone https://github.com/atannex/desk-deploy.git
cd desk-deploy
composer install
```

## Running the checks

```bash
composer test       # PHPUnit
composer format     # Laravel Pint
composer analyse    # PHPStan (Larastan, level 6)
```

The SSH/SFTP and FTP/FTPS integration tests start real servers locally and are
skipped unless you point `DESK_DEPLOY_TEST_PYTHON` at a Python interpreter with
the required packages:

```bash
python3 -m venv .venv
.venv/bin/pip install asyncssh pyftpdlib pyopenssl
DESK_DEPLOY_TEST_PYTHON=.venv/bin/python composer test
```

They also need `ssh-keygen`, `openssl`, `git` and `unzip` on the PATH.

## Guidelines

- Keep classes small and focused; follow the existing contracts (`DeploymentDriver`,
  `ConnectionInterface`, `DeploymentStrategy`, `PipelineStage`, `PreflightCheck`).
- Never execute commands through string concatenation: use argument arrays
  (`ProcessRunner`, `RemoteCommand::make()`).
- Every failure must surface as a `DeploymentException` subclass with a clear,
  credential-free message. Never swallow errors silently.
- Add tests for success **and** failure paths. Behaviour that touches a target
  should be covered with the local driver or the test servers.
- Update the documentation in `docs/` and `README.md` when behaviour changes, and
  add an entry to `CHANGELOG.md`.

## Security issues

Please do not open public issues for vulnerabilities. See [SECURITY.md](SECURITY.md).
