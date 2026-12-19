"""Optional build step. Run in a trusted checkout before deployment."""
from pathlib import Path
from hashlib import sha256
import base64
import json
import sys
import zlib

root = Path(__file__).resolve().parents[1] / 'src'
php = root / 'php'
net = root / 'shared/networks.json'
classes = json.loads(net.read_bytes())
if not all(k.isdigit() and v.isascii() and v.isalpha() for k, v in classes.items()):
    raise ValueError('Unexpected ASN category')
rows = ',\n'.join(f"{int(k)} => '{v}'" for k, v in classes.items())
(php / 'classes.php').write_text('<?php\nreturn [\n' + rows + '\n];\n')
template = (root / 'web/console.html').read_bytes()
world = (Path(sys.argv[1]) / 'world.json').read_bytes() if len(sys.argv) > 1 else b'{}'
if not isinstance(json.loads(world), dict):
    raise ValueError('Invalid world layer')
before, rest = template.split(b'__NONCE__')
middle, after = rest.split(b'__DATA__')
after = after.replace(b'__WORLD__', world.replace(b'<', b'\\u003c'))
def block(data, flush):
    compressor = zlib.compressobj(6, zlib.DEFLATED, -15)
    return base64.b64encode(compressor.compress(data) + compressor.flush(flush)).decode()
# Only static template parts are cached. The CSP nonce and data are fresh on each request.
parts = [sha256(template).hexdigest(), sha256(world).hexdigest(),
         block(before, zlib.Z_SYNC_FLUSH), block(after, zlib.Z_FINISH)]
(php / 'layout.php').write_text("<?php\nreturn ['" + "',\n'".join(parts) + "'];\n")
