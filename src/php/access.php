<?php
declare(strict_types=1);
if (!defined('COUNTING_APP')) {http_response_code(404);exit;}

function sessionNameFor(string $tag):string {
    return '__Host-Counting-'.substr(hash('sha256',$tag),0,24);
}
function grantId(string $tag):string {
    $cookie=$_COOKIE[sessionNameFor($tag)]??'';
    return hash('sha256',is_string($cookie)?$cookie:'');
}
function grantReport(string $tag):void {
    $value=bin2hex(random_bytes(32));
    store('grant',$tag,hash('sha256',$value));
    setcookie(sessionNameFor($tag),$value,['expires'=>time()+1800,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
}
function locked(string $tag,int $status=401,string $message='这是私密报告。输入报告密码后，可在本设备查看 30 分钟。'):never {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    $form=in_array($status,[401,429],true)?
        '<form method="post"><input type="hidden" name="action" value="unlock"><input aria-label="报告密码" type="password" name="password" required autocomplete="current-password" autofocus placeholder="报告密码"><button>解锁报告 →</button></form>':'';
    $locale=str_replace('__NONCE__',$GLOBALS['nonce'],(string)@file_get_contents(__DIR__.'/ui/locale.html'));
    finish('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Counting · 访问权限</title><style>
*{box-sizing:border-box}body{margin:0;display:grid;place-items:center;min-height:100dvh;padding:22px;background:#090a0c;color:#f4f4f5;font:14px/1.65 system-ui,sans-serif;color-scheme:dark}
main{width:min(100%,410px);min-width:0;border:1px solid #2a2b2e;border-radius:12px;padding:clamp(20px,5vw,34px);background:#111214}
small{display:flex;align-items:center;gap:9px;font:650 20px system-ui;letter-spacing:-.04em;padding-bottom:24px;border-bottom:1px solid #2a2b2e}
h2{overflow-wrap:anywhere;font-weight:580;margin:23px 0 6px}p,a{color:#bcbcc4}p{margin:0 0 18px}a{font-size:13px;text-decoration:none}a:hover{color:white}
button,input{width:100%;border-radius:7px;padding:11px 13px;font:inherit;background:#090a0c;border:1px solid #3a3b3e;color:white}
button{font-weight:650;color:#160806;background:#ff5a50;border-color:#ff796e;margin:12px 0 24px;cursor:pointer}button:hover{background:#ff7970}
:focus-visible{outline:2px solid #ff796e;outline-offset:3px}
</style><main><small><svg width="30" height="28" viewBox="0 0 34 32" aria-hidden="true"><path d="M3 23 8 11M11 28 21 4M20 25 28 7M29 22l3-7" stroke="#ff594f" stroke-width="4.5"/></svg>Counting</small><h2>'.$tag.'</h2><p>'.$message.'</p>'.$form.'<a href="/">← 返回首页</a>'.$locale.'</main></html>');
}
function limitPosts(string $action,string $tag):void {
    $now=time();
    $window=intdiv($now,300);
    $peer=hash('sha256',($action==='create'?'create':$tag).'|'.($_SERVER['REMOTE_ADDR']??''));
    $n=store('limit',$peer.':'.$window);
    $global=$action==='unlock'?store('limit',hash('sha256','unlock-all|'.($_SERVER['REMOTE_ADDR']??'')).':'.$window):0;
    if($n>10||$global>60){
        header('Retry-After: '.(300-$now%300));
        locked($tag,429,'请求过于频繁，请稍后再试。');
    }
}
function accessPost(string $tag):never {
    if(($_SERVER['HTTP_ORIGIN']??'')!==COUNTING_ORIGIN
       || ($_SERVER['HTTP_HOST']??'')!==substr(COUNTING_ORIGIN,8))stop(403);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)stop(413);
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/x-www-form-urlencoded')stop(415);
    $action=$_POST['action']??'';
    $pwd=$_POST['password']??'';
    if(!is_string($pwd)||str_contains($pwd,chr(0))||strlen($pwd)>72)locked($tag,400,'密码需为 8 至 72 字节。');
    if($action==='sample'){
        $group=$_POST['group']??'';
        if(!is_string($group)||strlen($group)>180||!preg_match('~^[A-Za-z0-9_.|-]+$~D',$group))stop(400);
        $row=store('sample',$tag,grantId($tag),$group);
        if(isset($row['error']))stop($row['error']);
        header('Content-Type: application/json');
        header('X-Robots-Tag: noindex, nofollow');
        finish(json_encode($row,JSON_THROW_ON_ERROR|JSON_HEX_TAG));
    }
    if(in_array($action,['issue','revoke'],true)){
        $key=$action==='issue'?bin2hex(random_bytes(32)):'';
        $st=store($action,$tag,grantId($tag),hash('sha256',$key));
        if($st!==200)stop($st);
        header('Content-Type: application/json');finish(json_encode(['token'=>$key]));
    }
    if(in_array($action,['add','pause','resume'],true)){
        $point=$_POST['point']??'';
        if(!is_string($point)||!preg_match('/^[a-zA-Z0-9_-]{1,48}$/D',$point))stop(400);
        $status=store('manage',$tag,$point,grantId($tag),$action);
        if($status!==200)locked($tag,$status,match($status){409=>'统计点已存在，请返回项目查看。',429=>'每个项目最多 64 个命名统计点。',default=>'操作未完成，请返回项目并确认权限。'});
        header('Location: /r/'.$tag.'?point='.$point,true,303);savePerf(0);exit;
    }
    if($action==='create'){
        $mode=$_POST['visibility']??'';
        if(!in_array($mode,['public','private'],true))stop(400);
        if($mode==='private' && (!preg_match('/^.{8,}$/usD',$pwd) || trim($pwd)==='' || $pwd!==($_POST['confirm']??null)))
            locked($tag,400,'请返回首页，输入两次相同的密码，至少 8 个字符，最多 72 字节。');
        limitPosts('create',$tag);
        $digest=$mode==='private'?password_hash($pwd,PASSWORD_DEFAULT):'';
        // A single conditional write serializes creation with the first JPEG hit.
        if(!store('create',$tag,$digest))locked($tag,409,'该标识已经使用。');
        if($digest!=='')grantReport($tag);
    }elseif($action==='unlock'){
        $digest=store('digest',$tag);
        if($digest===null||$digest==='')stop(400);
        limitPosts('unlock',$tag);
        if(!password_verify($pwd,$digest))locked($tag,401,'密码不正确，请重试。');
        grantReport($tag);
    }elseif($action==='lock'){
        store('lock',$tag,grantId($tag));
        setcookie(sessionNameFor($tag),'',['expires'=>1,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    }else stop(400);
    header('Location: /r/'.$tag, true,303);
    savePerf(0);exit;
}
