"""Throwaway SSH/SFTP server for Desk Deploy integration tests.

Usage: ssh_server.py PORT HOST_KEY AUTHORIZED_KEYS PASSWORD (exec|sftp-only)

Never use this outside of tests: commands run as the current user.
"""
import asyncio
import sys

import asyncssh

PORT, HOST_KEY, AUTHORIZED_KEYS, PASSWORD, MODE = sys.argv[1:6]


class Server(asyncssh.SSHServer):
    def begin_auth(self, username):
        return True

    def password_auth_supported(self):
        return True

    def validate_password(self, username, password):
        return password == PASSWORD


async def handle_process(process):
    if MODE != 'exec' or not process.command:
        process.stderr.write('This service allows sftp connections only.\n')
        process.exit(1)
        return

    proc = await asyncio.create_subprocess_shell(
        process.command,
        stdout=asyncio.subprocess.PIPE,
        stderr=asyncio.subprocess.PIPE,
    )
    out, err = await proc.communicate()
    process.stdout.write(out.decode(errors='replace'))
    process.stderr.write(err.decode(errors='replace'))
    process.exit(proc.returncode)


async def main():
    await asyncssh.create_server(
        Server,
        '127.0.0.1',
        int(PORT),
        server_host_keys=[HOST_KEY],
        authorized_client_keys=AUTHORIZED_KEYS,
        sftp_factory=True,
        process_factory=handle_process,
    )
    print('ready', flush=True)
    await asyncio.Future()


asyncio.run(main())
