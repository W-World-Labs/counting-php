"""Run with Python 3, PHP CLI and Redis in PATH. Uses isolated temporary state."""
from contextlib import ExitStack
from http.client import HTTPConnection
from pathlib import Path
import os
import shutil
import socket
import subprocess
import tempfile
import time

root = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(dir='/tmp') as tmp, ExitStack() as stack:
    base = Path(tmp)
    app = base / 'app'
    for folder in ['public', 'src/php', 'src/shared', 'src/web']:
        shutil.copytree(root / folder, app / folder)
    (app / 'scripts').mkdir()
    shutil.copy(root / 'scripts/setup.php', app / 'scripts')
    data = base / 'private'
    data.mkdir(mode=0o700)
    sock = base / 'custom.sock'
    env = {k: v for k, v in os.environ.items() if not k.startswith('COUNTING_')}
    def start(*cmd):
        p = subprocess.Popen(cmd, cwd=app, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        stack.callback(p.wait, timeout=5)
        stack.callback(p.terminate)
    def setup(action, ok):
        result = subprocess.run(['php', 'scripts/setup.php', action], cwd=app, env=env,
                                capture_output=True, text=True)
        assert (result.returncode == 0) == ok, result.stderr
    start('redis-server', '--port', '0', '--unixsocket', str(sock), '--dir', tmp, '--save', '')
    for _ in range(100):
        if sock.exists():
            break
        time.sleep(.05)
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]
    origin = 'https://stats.example.org'
    # Simulate the HTTPS flag supplied by the web server in the isolated CLI fixture.
    (app / 'router.php').write_text("<?php $_SERVER['HTTPS']='on'; require __DIR__.'/public/index.php';")
    start('php', '-S', f'127.0.0.1:{port}', '-t', 'public', 'router.php')
    setup('check', False)
    for _ in range(100):
        try:
            conn = HTTPConnection('127.0.0.1', port, timeout=5)
            conn.request('GET', '/')
            response = conn.getresponse()
            status, body = response.status, response.read()
            conn.close()
            break
        except ConnectionRefusedError:
            time.sleep(.05)
    assert status == 503 and tmp.encode() not in body
    config = app / 'config.php'
    template = (root / 'config.example.php').read_text()
    for k, v in [('origin', origin), ('data_dir', data), ('redis_socket', sock)]:
        template = template.replace(f"'{k}' => ''", f"'{k}' => '{v}'")
    config.write_text(template.replace('https://', 'http://'))
    setup('init', False)
    config.write_text(template)
    setup('init', True)
    setup('init', False)
    setup('check', True)
    from probe import verify
    verify(port, origin)
    print('PHP checks passed')
