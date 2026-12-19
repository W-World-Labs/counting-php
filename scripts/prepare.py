"""Build standalone browser assets. Run in a trusted checkout before deployment."""
from pathlib import Path
from hashlib import sha256
import json

root = Path(__file__).resolve().parents[1] / 'src'
php = root / 'php'
net = root / 'shared/networks.json'
classes = json.loads(net.read_bytes())
if not all(k.isdigit() and v.isascii() and v.isalpha() for k, v in classes.items()):
    raise ValueError('Unexpected ASN category')
rows = ',\n'.join(f"{int(k)} => '{v}'" for k, v in classes.items())
(php / 'classes.php').write_text('<?php\nreturn [\n' + rows + '\n];\n')
ui = php / 'ui'
ui.mkdir(exist_ok=True)
bootstrap = """
(async function(){
 const page=location.pathname.replace(/\\/$/,'')
 const route=page.startsWith('/r/')?page:page==='/performance'?page:'/overview'
 const params=new URLSearchParams(location.search)
 const filters=new URLSearchParams()
 for(const k of ['source','point','performance'])if(params.has(k))filters.set(k,params.get(k))
 const response=await fetch('/api/data'+route+'?'+filters,{cache:'no-store',credentials:'same-origin'})
 if(response.status===401){location.reload();return}
 if(!response.ok)throw Error()
 const payload=await response.json()
"""
end = """
})().catch(()=>{
 const box=document.createElement('p')
 box.setAttribute('role','alert')
 box.textContent='统计暂时不可用，请刷新重试。'
 document.body.prepend(box)
})
"""
for screen in ('console','performance'):
    raw = (root / 'web' / (screen+'.html')).read_text()
    head, rest = raw.split('<style>',1)
    css, rest = rest.split('</style>',1)
    body, rest = rest.split('<script nonce="__NONCE__">',1)
    js, tail = rest.split('</script>',1)
    js = js.replace('__DATA__','payload').replace('__WORLD__','worldData')
    world = """
 const worldTask=fetch('/world.json').then(r=>r.ok?r.json():{}).catch(()=>({}))
""" if screen=='console' else ''
    source = bootstrap.replace(' const page=',world+' const page=')
    if world:
        source += ' const worldData=await worldTask\n'
    def asset(ext,text):
        content = text.encode()
        name = screen+'-'+sha256(content).hexdigest()[:16]+'.'+ext
        (ui/name).write_bytes(content)
        return '/assets/'+name
    style = asset('css',css)
    script = asset('js',source+js+end)
    html = head+f'<link rel="stylesheet" href="{style}">'+body
    html += f'<script nonce="__NONCE__" src="{script}"></script>'+tail
    (ui/(screen+'.html')).write_text(html)
