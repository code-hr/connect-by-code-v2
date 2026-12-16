"""Isolated SFTP server of the P3 test: 127.0.0.1 only, its own host key and user, a jailed folder.
key <path>: writes a host key and prints its SHA256 fingerprint.
serve <port> <hostkey> <root> <log>: serves until killed; logs connect and auth (JSON lines)."""
import asyncio, json, sys
import asyncssh

USER, PASSWORD = 'cbc-p3', 'Sftp-P3-tajna'


def key(path):
    k = asyncssh.generate_private_key('ssh-ed25519')
    k.write_private_key(path)
    print(k.get_fingerprint('sha256'))


def serve(port, hostkey, root, log):
    def note(**e):
        with open(log, 'a') as f:
            f.write(json.dumps(e) + '\n')

    class Server(asyncssh.SSHServer):
        def connection_made(self, conn):
            note(event='connect')

        def begin_auth(self, username):
            return True

        def password_auth_supported(self):
            return True

        def validate_password(self, username, password):
            ok = username == USER and password == PASSWORD
            note(event='auth', ok=ok)
            return ok

    class Files(asyncssh.SFTPServer):
        def __init__(self, chan):
            super().__init__(chan, chroot=root)

    async def main():
        await asyncssh.listen('127.0.0.1', int(port), server_host_keys=[hostkey], server_factory=Server, sftp_factory=Files, allow_scp=False)
        open(log + '.ready', 'w').write('1')
        await asyncio.Future()

    asyncio.run(main())


if sys.argv[1] == 'key':
    key(sys.argv[2])
else:
    serve(*sys.argv[2:])
