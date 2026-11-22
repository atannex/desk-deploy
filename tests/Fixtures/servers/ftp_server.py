"""Throwaway FTP/FTPS server for Desk Deploy integration tests.

Usage: ftp_server.py PORT ROOT USER PASSWORD (plain|tls) [CERT]
"""
import sys

from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import FTPHandler, TLS_FTPHandler
from pyftpdlib.servers import FTPServer

PORT, ROOT, USER, PASSWORD, MODE = sys.argv[1:6]

authorizer = DummyAuthorizer()
authorizer.add_user(USER, PASSWORD, ROOT, perm='elradfmwMT')

if MODE == 'tls':
    handler = TLS_FTPHandler
    handler.certfile = sys.argv[6]
    handler.tls_control_required = True
    handler.tls_data_required = True
else:
    handler = FTPHandler

handler.authorizer = authorizer
handler.passive_ports = range(60000, 60100)
handler.banner = 'desk-deploy test server'

server = FTPServer(('127.0.0.1', int(PORT)), handler)
print('ready', flush=True)
server.serve_forever()
