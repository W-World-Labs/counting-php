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
    shutil.copy(root / 'scripts/prepare.py', app / 'scripts')
    subprocess.run(['python3', app / 'scripts/prepare.py'], check=True)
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
    (app / 'router.php').write_text("<?php $_SERVER['HTTPS']='on'; $_SERVER['REMOTE_ADDR']='8.8.8.8'; require __DIR__.'/public/index.php';")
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
    import gzip, hashlib, json
    def get(path, status, presence=False):
        conn = HTTPConnection('127.0.0.1', port, timeout=5)
        conn.request('GET', path, headers={'Host': 'stats.example.org', 'Accept-Encoding': 'gzip', 'X-Counting-Presence': '1' if presence else '0'})
        r = conn.getresponse()
        body = r.read()
        conn.close()
        assert r.status == status and len(r.headers['X-Counting-Id']) == 32, (path, r.status)
        return gzip.decompress(body) if r.headers.get('Content-Encoding') == 'gzip' else body
    get('/api/ip?ip=8.8.8.8', 503)
    csv = (b'0.0.0.0,7.255.255.255,NA,US,West,A,0,0\n'
           b'8.0.0.0,255.255.255.255,NA,US,East,B,0,0\n'
           b'::,ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff,EU,DE,Test,C,0,0\n')
    archive = base / 'cities.gz'
    archive.write_bytes(gzip.compress(csv))
    index = base / 'index'
    subprocess.run(['python3', root / 'scripts/build_city.py', archive,
                    hashlib.sha1(csv).hexdigest(), index], check=True)
    for item in index.iterdir():
        item.rename(data / item.name)
    (data / 'country4.bin').write_bytes(bytes.fromhex('ffffffff') + b'US')
    for number in range(1,4):
        get('/a/region-test.jpg', 200)
        stats = json.loads(get('/r/region-test', 200, True))['insights']
        if number < 3:
            assert not stats['area'] and not stats['place']
        else:
            assert stats['area'] == {'US|East':3} and stats['place'] == {'US|East|B':3}
    get('/regions/US.json', 200)
    get('/regions/not-a-country.json', 404)
    for ip, city in [('7.255.255.255','A'), ('8.0.0.0','B'), ('2606:4700:4700::1111','C')]:
        assert json.loads(get('/api/ip?ip=' + ip, 200))['city'] == city
    for bad in ['a=1','ip=127.0.0.1','ip=::1','ip=::ffff:8.8.8.8','ip[]=8.8.8.8','ip=1&ip=8.8.8.8']:
        get('/api/ip?' + bad, 400)
    # Permit a single minute rollover during the burst.
    for _ in range(121):
        conn = HTTPConnection('127.0.0.1', port, timeout=5)
        conn.request('GET', '/api/ip?ip=8.8.8.8', headers={'Host': 'stats.example.org'})
        r = conn.getresponse()
        r.read()
        conn.close()
        assert len(r.headers['X-Counting-Id']) == 32
        if r.status == 429:
            assert 1 <= int(r.headers['Retry-After']) <= 60
            break
        assert r.status == 200
    else:
        raise AssertionError('missing IP rate limit')
    first, second = get('/', 200), get('/', 200)
    assert b'__NONCE__' not in first and b'/assets/' in first and b'profiles,bench}=' not in first and first != second
    import re
    for asset in re.findall(rb'(/assets/[a-z0-9.-]+)', first):
        assert len(get(asset.decode(), 200))>1000
    before = json.loads(get('/api/data/overview', 200))['count']
    get('/', 200)
    assert json.loads(get('/api/data/overview', 200))['count'] == before+1
    assert json.loads(get('/api/data/overview', 200))['count'] == before+1
    assert json.loads(get('/api/data/performance', 200))['technical']
    get('/api/data/r/test', 401)
    assert json.loads(get('/api/data/r/region-test', 200))['count']==3
    def session():
        conn = HTTPConnection('127.0.0.1', port, timeout=5)
        conn.request('GET','/',headers={'Host':'stats.example.org'})
        r = conn.getresponse()
        r.read()
        conn.close()
        cookie = r.headers['Set-Cookie']
        assert 'HttpOnly' in cookie and 'SameSite=Strict' in cookie and 'secure' in cookie.lower()
        return cookie.split(';')[0]
    def pulse(cookie, tab, action='pulse', expected=200, source=origin):
        conn = HTTPConnection('127.0.0.1', port, timeout=5)
        conn.request('POST','/api/presence',headers={'Host':'stats.example.org',
            'Cookie':cookie, 'Origin':source, 'X-Counting-Tab':tab*32, 'X-Counting-Presence':action})
        r = conn.getresponse()
        raw = r.read()
        conn.close()
        assert r.status == expected and len(r.headers['X-Counting-Id'])==32, (r.status,expected)
        if expected==200:
            return json.loads(raw)['online']
    a,b = session(),session()
    pulse(a,'a',expected=403,source='https://example.com')
    pulse(a,'x',expected=400)
    assert pulse(a,'a')==pulse(a,'b')==1
    assert pulse(b,'c')==2
    pulse(a,'a','leave',204)
    assert pulse(b,'c')==2
    pulse(a,'b','leave',204)
    assert pulse(a,'b')==pulse(b,'c')==1
    pulse(b,'c','leave',204)
    assert json.loads(get('/',200,True))['online']==0
    print('PHP checks passed')
