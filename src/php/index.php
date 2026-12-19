<?php
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('serialize_precision','-1');
umask(0077);
$t0=hrtime(true);
header('Cache-Control: private, no-store');
$nonce=base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; img-src 'self' data:; script-src 'nonce-{$nonce}'; style-src 'self' 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('Referrer-Policy: same-origin');
header('Strict-Transport-Security: max-age=86400');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
function stop(int $code): never {
    http_response_code($code);
    header('Content-Type: application/json');
    if(isset($GLOBALS['perf']))savePerf(23);
    echo '{"error":"unavailable"}';
    exit;
}
set_exception_handler(static function(Throwable $e){stop(503);});
function tick(string $key):void {
    global $last,$times;
    $t=hrtime(true); $times[$key]=round(($t-$last)/1e6,4); $last=$t;
}
function finish(string $body):never {
    global $times,$worker,$t0;
    tick('render');
    $times['total']=round((hrtime(true)-$t0)/1e6,4);
    savePerf(strlen($body));
    header('X-Instance: '.$worker);
    header('Server-Timing: '.implode(', ',array_map(fn($k)=>$k.';dur='.$times[$k],array_keys($times))));
    header('Content-Length: '.strlen($body));
    echo $body;exit;
}
function memberId(string $scope):string{
    $key = COUNTING_PRESENCE_KEY;
    return substr(hash_hmac('sha256',$scope.chr(0).field('REMOTE_ADDR',45).chr(0).field('HTTP_USER_AGENT',4096),$key),0,32);
}
function savePerf(?int $bytes=null):void {
    global $perf,$kind,$worker,$times,$t0;
    static $done=false;
    if($done)return;
    $done=true;
    $beforeSave=hrtime(true);
    $times['total']??=round((hrtime(true)-$t0)/1e6,4);
    global $safePath,$host,$detail,$pendingPixel;
    try{
        $id=bin2hex(random_bytes(16));
        $method=field('REQUEST_METHOD',16);
        $at=(int)(microtime(true)*1000);
        $status=http_response_code()?:200;
        $entry=['request_id'=>$id,'at_ms'=>$at-(int)$times['total'],'stack'=>'A','method'=>$method,'path'=>$safePath??'/[other]','kind'=>$kind,'status'=>$status,'bytes'=>$method==='HEAD'?0:$bytes,'worker'=>$worker,'t'=>$times];
        if(isset($detail))$entry+=$detail;
        else $entry+=['ip'=>field('REMOTE_ADDR',45),'ua'=>field('HTTP_USER_AGENT',4096),'referrer_host'=>$host??referringHost(),'language'=>field('HTTP_ACCEPT_LANGUAGE',512),'protocol'=>field('SERVER_PROTOCOL',16)];
        $pixel=isset($pendingPixel)&&$status===200;
        $result=store($pixel?'pixel':'log','A',$kind,json_encode($entry,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),json_encode(['at'=>$at,'status'=>$status,'worker'=>$worker,'t'=>json_encode($times)]),$pixel?$pendingPixel:'',$pixel?memberId($GLOBALS['tag']):'',$GLOBALS['point']??'',$pixel?memberId('new-project'):'');
        header('X-Counting-Id: '.$id);
        if($pixel && $result!==200){http_response_code($result);header('Content-Length: 0');exit;}
    }catch(Throwable $e){
        header_remove('Location');http_response_code(503);header('X-Request-Lost: 1');exit;
    }
    $end=hrtime(true);
    $times['ledgercommit']=round(($end-$beforeSave)/1e6,4);
    $times['full']=round(($end-$t0)/1e6,4);
}
function homeProfile($perf,$private):string {
    $cached=store('cached');
    if($cached)return $cached;
    $out=[];
    foreach(['page','read','report','presence','performance','other','image','atlas','telemetry'] as $k)$out[$k]=summary($perf,$k);
    $value=json_encode($out,JSON_HEX_TAG|JSON_THROW_ON_ERROR);
    store('cache',$value);
    return $value;
}
function summary($db,$k,$allRefs=false){
    $rows=array_reverse(array_map(fn($x)=>json_decode($x,true),store('profile','A',$k)));
    $n=count($rows);
    if(!$n)return null;
    $hist=array_fill(0,16,0);$trend=[];$cols=[];$errors=0;
    foreach($rows as $i=>$r){
        $errors+=(int)($r['status']>=400);
        $v=json_decode($r['t'],true);
        foreach($v as $name=>$ms)$cols[$name][]=$ms;
        $hist[max(0,min(15,(int)floor(log(max(.03125,$v['total']),2))+5))]++;
        $g=intdiv($i,8);
        foreach($v as $name=>$ms)$trend[$g][$name]=($trend[$g][$name]??0)+$ms/8;
    }
    $trend=array_slice($trend,0,intdiv($n,8));
    foreach($trend as &$g)foreach($g as &$ms)$ms=round($ms,4);
    unset($g,$ms);
    $phases=[];
    if($n>=3)foreach($cols as $name=>$arr){
        sort($arr);$m=count($arr);if($m<3)continue;
        $phases[$name]=[round(array_sum($arr)/$m,4),$arr[ceil($m*.5)-1],$arr[ceil($m*.95)-1],$arr[ceil($m*.99)-1],max($arr),$m];
    }
    $workers=count(array_unique(array_column($rows,'worker')));
    $span=round(($rows[$n-1]['at']-$rows[0]['at'])/1000,2);
    return compact('n','errors','workers','span','phases','trend','hist');
}
$last=$t0;$times=[];
require __DIR__.'/config.php';
[$origin, $private, $socket] = countingConfig();
define('COUNTING_ORIGIN', $origin);
define('COUNTING_PRESENCE_KEY', presenceKey($private));
$worker=substr(hash('sha256',getmypid().'|'.(explode(' ',(string)@file_get_contents('/proc/self/stat'))[21]??'')),0,16);
$kind='other';
$perf=true;
require __DIR__.'/engine.php';
register_shutdown_function('savePerf');

$path = explode('?',$_SERVER['REQUEST_URI'],2)[0];
$picture=preg_match('~^/a/([A-Za-z0-9_-]{1,64})(?:/([A-Za-z0-9_-]{1,48}))?\.(?:gif|jpg)$~D',$path,$a)===1;
$report=preg_match('~^/r/([A-Za-z0-9_-]{1,64})/?$~D',$path,$r)===1;
$point=$picture?($a[2]??''):($report?($_GET['point']??''):'');
$technical=$path==='/performance'||($report&&($_GET['performance']??'')==='1');
$points=[];$rates=[];$projectCount=0;$overflow=0;
$safePath=($picture||$report||in_array($path,['/','/index.php','/performance'],true))?$path:'/[other]';
if ($path!=='/error' && $path!=='/api/presence' && !in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true) && !($report && $_SERVER['REQUEST_METHOD']==='POST'))stop(405);
if(($_SERVER['HTTP_HOST']??'')!==substr($origin,8))stop(400);
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off')stop(403);
// Error samples are filtered before Redis receives them. A failed substitution discards the message.
const SENSITIVE25='~(?:bearer|[a-z0-9_.-]{1,60}\\s*=|basic\\s|authorization|cookie|session(?:id)?|passwd|password|passphrase|pwd\\b|secret|token|api[ _-]?key|access[ _-]?key|private[ _-]?key|credential|signature|client[ _-]?id|密钥|密码|口令|令牌|验证码|身份证|手机号|用户[名姓]|邮箱|电话|住址|地址|姓名|-----BEGIN|\\bsk[-_]|gh[pousr]_|github_pat_|AKIA|ASIA[A-Z0-9]|xox[baprs]-|eyJ[A-Za-z0-9_-]{4}|[A-Za-z0-9_-]{24}|[0-9]{6})~isu';
const SENSITIVE_TAIL25='~(?:bearer|[a-z0-9_.-]{1,60}\\s*=|basic\\s|authorization|cookie|session(?:id)?|passwd|password|passphrase|pwd\\b|secret|token|api[ _-]?key|access[ _-]?key|private[ _-]?key|credential|signature|client[ _-]?id|密钥|密码|口令|令牌|验证码|身份证|手机号|用户[名姓]|邮箱|电话|住址|地址|姓名|-----BEGIN|\\bsk[-_]|gh[pousr]_|github_pat_|AKIA|ASIA[A-Z0-9]|xox[baprs]-|eyJ[A-Za-z0-9_-]{4}|[A-Za-z0-9_-]{24}|[0-9]{6}).*~isu';
function clean25($msg,$stack){
 $msg=preg_replace([
  '~[\\r\\n\\x{2028}\\x{2029}].*~isu',
  '~[\\x00-\\x1f\\x7f\\x{200b}-\\x{200f}\\x{202a}-\\x{202e}\\x{2066}-\\x{2069}]~isu',
  SENSITIVE_TAIL25,
  '~["\'`“‘<\\{\\[].*~isu',
  '~(?<!\\S)\\S*(?:@|://|[/\\\\]|[?#%=]|\\b(?:[0-9]{1,3}\\.){3}[0-9]{1,3}|[a-f0-9]*:[a-f0-9]*:|[A-Z0-9_-]+\\.[A-Z0-9_-]+\\.[A-Z0-9_-]+)\\S*~isu',
  '~(?:\\+?[0-9][() .-]*){6,}~isu',
  '~[^a-zA-Z0-9_.:() ,!\\[\\]\\-一-鿿。，：！、]+~isu',
  '~ +~isu'],['',' ','[redacted]','[redacted]','[redacted]','[redacted]',' ',' '],$msg);
 $msg=trim(substr($msg??'',0,512));
 while(!preg_match('//u',$msg))$msg=substr($msg,0,-1);
 // Reconstruct locations from file names and line numbers only.
 $frames=[];
 foreach(preg_split('~[\r\n]+~',$stack) as $line){
  $fn='';
  if(preg_match('~^\\s*File "(?:[^"]*[/\\\\])?([A-Za-z0-9_.-]{1,72}\\.py)", line ([0-9]{1,7})(?:, in ([A-Za-z_$][A-Za-z0-9_$.]{0,47}))?\\s*$~isu',$line,$m)){$file=$m[1];$pos=':'.$m[2];$fn=$m[3]??'';}
  else{
   if(!preg_match('~(?:^|[\\s/\\\\(@])([A-Za-z0-9_$.-]{1,72}\\.(?:[cm]?[jt]sx?|vue|svelte|php|py|rs|go|java|kt|rb|cs|cpp|c|html|wasm|dart|swift))(?:(?:[?#])[^\\s()]*?)?(:[0-9]{1,7}(?::[0-9]{1,7})?)\\)?\\s*$~isu',$line,$m))continue;
   $file=$m[1];$pos=$m[2];
   if(preg_match('~^\\s*(?:at (?:async |new )?)?([A-Za-z_$][A-Za-z0-9_$.]{0,47})(?:\\s+\\(|\\s*@)~isu',$line,$f))$fn=$f[1];
  }
  if(preg_match(SENSITIVE25,$fn.' '.$file))continue;
  $frames[]=($fn===''?'':$fn.' @ ').$file.$pos;
  if(count($frames)>=10)break;
 }
 return ['message'=>$msg,'stack'=>implode("\n",$frames)];
}

// The browser session is independent from report grants and the UV estimator.
function liveSession(bool $issue=false): string {
    $cookie='__Host-Counting-Live';
    $value=$_COOKIE[$cookie]??'';
    $key=COUNTING_PRESENCE_KEY;
    if (is_string($value) && preg_match('/^([a-f0-9]{32})[.]([a-f0-9]{64})$/D',$value,$m)
        && hash_equals(hash_hmac('sha256','live:'.$m[1],$key),$m[2])) {
        return substr(hash_hmac('sha256','member:'.$m[1],$key),0,32);
    }
    if ($issue) {
        $id=bin2hex(random_bytes(16));
        setcookie($cookie,$id.'.'.hash_hmac('sha256','live:'.$id,$key),
            ['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }
    return memberId('@');
}
if ($path==='/api/presence') {
    $kind='presence';
    $safePath=$path;
    if ($_SERVER['REQUEST_METHOD']!=='POST') stop(405);
    if (($_SERVER['HTTP_ORIGIN']??'')!==COUNTING_ORIGIN) stop(403);
    $tab=$_SERVER['HTTP_X_COUNTING_TAB']??'';
    $action=$_SERVER['HTTP_X_COUNTING_PRESENCE']??'';
    if (!preg_match('/^[0-9a-f]{32}$/D',$tab) || !in_array($action,['pulse','leave'],true)) stop(400);
    $reply=store('visible',liveSession(),$tab,$action);
    if ($action==='leave') {http_response_code(204);finish('');}
    header('Content-Type: application/json');
    finish(json_encode($reply,JSON_THROW_ON_ERROR));
}
if ($path === '/api/ip') {
    $safePath = '/api/ip';
    $kind = 'ip';
    require __DIR__.'/ip.php';
    ipQuery($private);
}
if($path==='/error'){
 $safePath='/error';$kind='telemetry';
 header('Content-Type: application/json');
 header('Access-Control-Allow-Origin: *');
 header('Access-Control-Allow-Methods: POST, OPTIONS');
 header('Access-Control-Allow-Headers: Content-Type');
 header('Access-Control-Max-Age: 600');
 if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);finish('');}
 if($_SERVER['REQUEST_METHOD']!=='POST')stop(405);
 if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')stop(415);
 if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)stop(413);
 $raw=file_get_contents('php://input',false,null,0,4097);
 if(strlen($raw)>4096)stop(413);
 $v=json_decode($raw,true,8);
 if(!is_array($v)||array_diff(array_keys($v),['project','token','type','code','component','release','line','message','stack']))stop(400);
 foreach(['project'=>64,'token'=>64,'type'=>40,'code'=>48,'component'=>48,'release'=>32] as $k=>$max){
  if(!array_key_exists($k,$v)&&in_array($k,['code','component','release'],true)){$v[$k]='-';continue;}
  if(!is_string($v[$k]??null)||strlen($v[$k])>$max||!preg_match('~^[a-zA-Z0-9_.-]+$~D',$v[$k]))stop(400);
 }
 if(str_contains($v['project'],'.')||!preg_match('~^[a-f0-9]{64}$~D',$v['token']))stop(400);
 if(array_key_exists('message',$v)&&!is_string($v['message']))stop(400);
 if(array_key_exists('stack',$v)&&!is_string($v['stack']))stop(400);
 $clean=clean25($v['message']??'',$v['stack']??'');
 $sample=($clean['message']!==''||$clean['stack']!=='')?json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):'';
 $line=array_key_exists('line',$v)?$v['line']:0;
 if(!is_numeric($line)||is_string($line)||floor($line)!=(float)$line||$line<0||$line>9999999)stop(400);
 $group=implode('|',[$v['type'],$v['code'],$v['component'],$v['release'],(int)$line]);
 if(preg_match('~(?:sk[-_](?:live|test|proj)[-_]|gh[pousr]_[a-z0-9]{10}|github_pat_|AKIA[A-Z0-9]{12}|xox[baprs]-|eyJ[A-Za-z0-9_-]{8}|[a-f0-9]{24}|[0-9]{11})~i',$group))stop(400);
 $st=store('event',$v['project'],hash('sha256',$v['token']),$group,hash('sha256',field('REMOTE_ADDR',45)),$sample);
 if($st!==202)stop($st);
 http_response_code(202);finish('{"accepted":true}');
}
require __DIR__.'/render.php';
if (preg_match('~^/assets/((?:console|performance|locale)-[a-f0-9]{16}\.(js|css))$~D', $path, $asset)) {
    $safePath=$path;
    $kind='asset';
    $body=@file_get_contents(__DIR__.'/ui/'.$asset[1]);
    if ($body===false) stop(404);
    respond($body,$asset[2]==='css'?'text/css':'text/javascript',31536000);
}
if ($path==='/world.json') {
    $safePath=$path;
    $kind='atlas';
    $body=@file_get_contents($private.'/world.json');
    respond($body?:'{}','application/json',$body?86400:0);
}
if (preg_match('~^/regions/([A-Z]{2})\.json$~D', $path, $match)) {
    $safePath = $path;
    $kind = 'atlas';
    header('Content-Type: application/json; charset=utf-8');
    $index = json_decode(@file_get_contents($private.'/regions-index.json') ?: '{}', true);
    if (!isset($index[$match[1]])) finish('[]');
    [$offset, $length] = $index[$match[1]];
    if ($offset < 0 || $length < 1 || $length > 1048576) stop(503);
    $body = @file_get_contents($private.'/regions.bin', false, null, $offset, $length);
    if ($body === false || strlen($body) !== $length) stop(503);
    respond($body,'application/json',86400);
}
if ($path==='/atlas24.json') {
    $safePath=$path;
    $kind='atlas';
    $body=@file_get_contents($private.'/atlas.json');
    respond($body?:'{}','application/json',$body?86400:0);
}
$dataRequest=str_starts_with($path,'/api/data/');
if ($dataRequest) {
    $safePath='/api/data/[other]';
    $kind='data';
    if ($path==='/api/data/overview' || $path==='/api/data/performance') {
        $technical=$path==='/api/data/performance';
    } elseif (preg_match('~^/api/data/r/([A-Za-z0-9_-]{1,64})$~D',$path,$r)) {
        $report=true;
        $point=$_GET['point']??'';
        $technical=($_GET['performance']??'')==='1';
    } else stop(404);
    $safePath=$path;
}
$live=!$dataRequest&&$_SERVER['REQUEST_METHOD']==='GET'&&($_SERVER['HTTP_X_COUNTING_PRESENCE']??'')==='1';
$protected=false;
$tag=$a[1]??$r[1]??null;
if (!$dataRequest && $tag===null && !in_array($path,['/','/index.php','/performance'],true)) stop(404);
const PIXEL="\x47\x49\x46\x38\x39\x61\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff\x21\xf9\x04\x01\x00\x00\x00\x00\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00\x3b";
function publicDomain(string $h):bool {
    return strlen($h)<=253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$h)
        && !preg_match('/\.(?:local|localhost|internal|lan|home|invalid)$/D',$h);
}
function referringHost():string {
    $raw=field('HTTP_REFERER',4097);
    if(strlen($raw)>4096 || preg_match('/[\x00-\x20\x7f]/',$raw) || str_contains($raw,chr(92)))return '';
    $parts=parse_url($raw);
    if(!in_array(strtolower($parts['scheme']??''),['http','https'],true)||isset($parts['user'])||isset($parts['pass']))return '';
    $h=strtolower(rtrim($parts['host']??'','.'));
    return publicDomain($h)?$h:'';
}
$ref=''; $refs=[]; $allCount=0; $untagged=0; $low=0;
if($tag!==null){
    if($report){define('COUNTING_APP',true);require __DIR__.'/access.php';}
    if($picture){
        $host=referringHost();
        $ref=$host===''?'none':$host;
    }else{
        $ref=$_GET['source']??'';
        if(!is_string($ref)||($ref!=='' && $ref!=='none' && !publicDomain($ref)))stop(400);
    }
    if(!is_string($point)||($point!==''&&!preg_match('/^[A-Za-z0-9_-]{1,48}$/D',$point)))stop(400);
    $scope=$tag.($point!==''?':!'.$point:'').($ref!==''?':~'.$ref:'');
    $kind=$report?'report':($_SERVER['REQUEST_METHOD']==='HEAD'?'image-head':'image:'.$tag.':~'.$ref);
    tick('init');
    if($report){
        if($_SERVER['REQUEST_METHOD']==='POST')accessPost($tag);
        if($live)$kind='presence';
        $out=store($live?'live':'report',$tag,$ref,grantId($tag),$point);
        if(($out['error']??0)===401&&!$dataRequest)locked($tag);
        if(isset($out['error']))stop($out['error']);
        if($live){header('Content-Type: application/json');finish(json_encode($out));}
        if (!$dataRequest) shellPage($technical,(bool)($out['protected']??false));
        $kind='data';
        extract($out,EXTR_OVERWRITE);
        if($protected)header('X-Robots-Tag: noindex, nofollow');
    }
    if($picture){
        header('Content-Type: image/gif');
        header('Cross-Origin-Resource-Policy: cross-origin');
        header('Cache-Control: private, no-store, no-cache, max-age=0, must-revalidate, no-transform');
        if($_SERVER['REQUEST_METHOD']==='HEAD'){
            finish(PIXEL);
        }
    }
}
if($tag===null){
if($dataRequest){
    if ($technical) { $count=store('read'); $rows=[]; }
    else { $snapshot=store('snapshot'); $count=$snapshot['count']; $rows=$snapshot['rows']; }
    tick('redis');
}elseif($technical){
    $kind='performance';shellPage(true);
}elseif($live){
    $kind='presence';
    header('Content-Type: application/json');
    finish(json_encode(store('pulse','')));
}
if(!$dataRequest){
$read = isset($_GET['read']) || $_SERVER['REQUEST_METHOD']==='HEAD';
$view=isset($_GET['view']);
$kind=$technical?'performance':($read?'read':'page');
tick('init');
if ($read&&!$technical) {
    $count=store('read');
    tick('redis');
    $count??=0;
    header('Content-Type: application/json');
    finish(json_encode(['runtime'=>'PHP','database'=>'Redis','count'=>$count]));
}
}
 }else{
    $view=false;
}
function field(string $key,int $len=2048): string {
    return substr((string)($_SERVER[$key]??''),0,$len);
}
function cityFile(){
 global $private;
 static $f=null,$m=null;
 if($f===null){
  $f=@fopen($private.'/cities24.bin','rb');
  if($f)$m=json_decode(fread($f,1024),true);
 }
 return [$f,$m];
}
function cityLookup($ip){
 [$f,$m]=cityFile();$bin=@inet_pton($ip);
 if(!$f||!$m||!$bin)return '';
 $len=strlen($bin);$w=$len*2+2;[$offset,$size]=$m[$len===4?4:6];
 $lo=0;$hi=$size;
 while($lo<$hi){
  $mid=($lo+$hi)>>1;
  fseek($f,$offset+$mid*$w+$len);
  if(strcmp(fread($f,$len),$bin)<0)$lo=$mid+1;else $hi=$mid;
 }
 if($lo===$size)return '';
 fseek($f,$offset+$lo*$w);
 $r=fread($f,$w);
 if(strlen($r)!==$w||strcmp(substr($r,0,$len),$bin)>0)return '';
 fseek($f,$m['dict']+96*unpack('n',substr($r,-2))[1]);
 return rtrim(fread($f,96),chr(0));
}
function feeds(){
 global $private;
 static $file=null,$meta=null;
 if($file===null){
  $file=@fopen($private.'/signals23.bin','rb');
  if($file)$meta=json_decode(fread($file,1024),true);
 }
 return [$file,$meta];
}
function signal23(string $ip):string{
 [$f,$m]=feeds();$bin=@inet_pton($ip);
 if(!$bin||!$f||!$m)return '';
 $len=strlen($bin);$w=2*$len+1;
 [$off,$size]=$m[$len===4?4:6];
 $lo=0;$hi=$size;
 while($lo<$hi){
  $mid=($lo+$hi)>>1;
  fseek($f,$off+$mid*$w+$len);
  if(strcmp(fread($f,$len),$bin)<0)$lo=$mid+1;else $hi=$mid;
 }
 if($lo===$size)return '';
 fseek($f,$off+$lo*$w);
 $record=fread($f,$w);
 if(strlen($record)!==$w||strcmp(substr($record,0,$len),$bin)>0)return '';
 $k=ord($record[$w-1]);$age=time()-$m[$k===3?'apple':'updated'];
 return $age<([0,604800,21600,604800][$k]??0)?['','vpnRange','proxyIP','relay'][$k]:'';
}
function connection(string $asn,string $ip,string $traffic):array{
 static $classes=null; $classes??=is_file(__DIR__.'/classes.php') ? require __DIR__.'/classes.php' : json_decode(file_get_contents(__DIR__.'/../shared/networks.json'),true,512,JSON_THROW_ON_ERROR);
 $kind=$classes[(int)substr($asn,2)]??'unknown';
 $privacy=$kind==='vpn'||$kind==='proxy';
 return ['access'=>$privacy?'unknown':$kind,'exit'=>signal23($ip)?:($privacy?$kind:($traffic==='proxy'?'fetch':'none'))];
}
function asnLabel(string $ip):string{
    global $private;
    $bin=@inet_pton($ip);
    if($bin===false)return '';
    $len=strlen($bin);$width=$len+4;
    $base=$private.'/';
    $f=@fopen($base.($len===4?'as4.bin':'as6.bin'),'rb');
    if(!$f)return '';
    $lo=0;$hi=intdiv(fstat($f)['size'],$width)-1;
    while($lo<$hi){
        $mid=($lo+$hi)>>1;
        fseek($f,$mid*$width);
        if(strcmp(fread($f,$len),$bin)<0)$lo=$mid+1;else $hi=$mid;
    }
    fseek($f,$lo*$width+$len);
    $bytes=fread($f,4);fclose($f);
    if(strlen($bytes)!==4)return '';
    $offset=unpack('N',$bytes)[1];
    if(!$offset)return '';
    $dict=@fopen($base.'as-org.bin','rb');
    if(!$dict||fseek($dict,$offset)!==0)return '';
    $length=ord((string)fread($dict,1));
    $label=$length?fread($dict,$length):'';
    return is_string($label)&&preg_match('/^AS[0-9]+ /D',$label)?$label:'';
}
function geo(string $ip): string {
    global $private;
    if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return 'ZZ';
    $bin=inet_pton($ip);
    $size=strlen($bin);
    $f=@fopen($private.($size===4?'/country4.bin':'/country6.bin'),'rb');
    if (!$f) return 'ZZ';
    $width=$size+2;
    $lo=0; $hi=intdiv(fstat($f)['size'],$width)-1;
    while ($lo<$hi) {
        $mid=($lo+$hi)>>1;
        fseek($f,$mid*$width);
        if (strcmp(fread($f,$size),$bin)<0) $lo=$mid+1; else $hi=$mid;
    }
    fseek($f,$lo*$width+$size);
    $code=fread($f,2);
    return preg_match('/^[A-Z]{2}$/D',$code)?$code:'ZZ';
}
function classify(string $text,array $rules,string $other='其他'):string {
    foreach ($rules as $label=>$pattern) if (preg_match('~'.$pattern.'~i',$text)) return $label;
    return $other;
}
function origin(string $host):string {
    if ($host==='') return '直接或未提供';
    foreach (['本站'=>parse_url(COUNTING_ORIGIN,PHP_URL_HOST),'邮件'=>'mail.google.com|outlook.live.com','Google'=>'google.com|google.co.uk|google.co.jp|google.com.hk|google.de','百度'=>'baidu.com','Bing'=>'bing.com','ChatGPT'=>'chatgpt.com|openai.com','搜索引擎'=>'duckduckgo.com|yahoo.com|yandex.com|so.com|sogou.com','微信'=>'weixin.qq.com|weixin.com','GitHub'=>'github.com','社交媒体'=>'t.co|x.com|reddit.com|linkedin.com|facebook.com|instagram.com|youtube.com|weibo.com|zhihu.com|bilibili.com|douyin.com|xiaohongshu.com'] as $label=>$domains) {
        foreach(explode('|',$domains) as $d) if ($host===$d || str_ends_with($host,'.'.$d)) return $label;
    }
    return '其他外链';
}
if(!$dataRequest&&!$report&&!$technical){
$now=microtime(true);
$ip=field('REMOTE_ADDR',45);
$country=geo($ip);
tick('geo');
$asn=asnLabel($ip);tick('asn');
$ua=field('HTTP_USER_AGENT',4096);
$purpose=field('HTTP_SEC_PURPOSE',100).' '.field('HTTP_PURPOSE',100);
$traffic=match(true){
 (bool)preg_match('~prefetch|prerender~i',$purpose)=>'prefetch',
 (bool)preg_match('~googleimageproxy|yahoo(mail)?proxy|imageproxy|mailproxy|outlook-iOS-Android|thunderbirdproxy|gmx.com/proxy~i',$ua)=>'proxy',
 (bool)preg_match('~bot|crawl|spider|slurp|headless|preview|lighthouse|uptime|monitor|curl|wget|python-|go-http-client|counting-validation|httpclient|facebookexternalhit|scrapy|postmanruntime|node-fetch|axios|playwright|puppeteer|feedfetcher~i',$ua)=>'bot',
 $ua==='' => 'unknown',default=>'ordinary'};
$bot=in_array($traffic,['proxy','prefetch','bot'],true);
$browser=classify($ua,['微信'=>'MicroMessenger','Edge'=>'Edg(e|A|iOS)?/','Opera'=>'OPR/|Opera','三星浏览器'=>'SamsungBrowser','QQ 浏览器'=>'QQBrowser','Firefox'=>'Firefox/|FxiOS/','Chrome'=>'Chrome/|CriOS/','Safari'=>'Safari/','命令行'=>'curl/|wget/|python-']);
$os=classify($ua,['iOS'=>'iPhone|iPad|iPod|Macintosh.*Mobile','Android'=>'Android','ChromeOS'=>'CrOS','Windows'=>'Windows','macOS'=>'Mac OS|Macintosh','Linux'=>'Linux']);
$device=$bot?'自动化':classify($ua,['平板'=>'iPad|Tablet|Android(?!.*Mobile)|Macintosh.*Mobile','手机'=>'Mobile|iPhone|Android|IEMobile','电脑'=>'Windows|Macintosh|X11|Linux|CrOS']);
$lang=field('HTTP_ACCEPT_LANGUAGE',512);
$l=strtolower(preg_split('/[-_,; ]/',$lang)[0]);
$language=['zh'=>'中文','en'=>'英语','fr'=>'法语','de'=>'德语','es'=>'西班牙语','ja'=>'日语','ko'=>'韩语','pt'=>'葡萄牙语','ru'=>'俄语','it'=>'意大利语','ar'=>'阿拉伯语','hi'=>'印地语','vi'=>'越南语','nl'=>'荷兰语','id'=>'印尼语',''=>'未提供'][$l]??'其他';
if(!$picture)$host=referringHost();
$source=origin($host);
$proto=field('SERVER_PROTOCOL',16);
$medium=is_string($_GET['utm_medium']??null)?strtolower($_GET['utm_medium']):'';
$channel=match($medium){'cpc','ppc','paid','display','paid_social'=>'付费推广','email','newsletter'=>'邮件','social','social_media'=>'社交','organic'=>'自然搜索','referral'=>'推荐链接',default=>'未标记'};
$site=field('HTTP_SEC_FETCH_SITE',32);
tick('classify');$link=connection($asn,$ip,$traffic);tick('link');
$link['locality']='';
if (in_array($country, ['CN','TW','HK','MO'], true)) {
    $link['locality']=cityLookup($ip);
} elseif (is_file($private.'/city-index.json') && $country !== 'ZZ') {
    require_once __DIR__.'/ip.php';
    try {
        [, $cc, $area, $city] = cityRange($private, $ip);
        if ($country === $cc && ($area !== '' || $city !== '') && !str_contains($area.$city, '|')) {
            $link['locality']=$cc.'|'.($area ?: '—').'|'.$city;
        }
    } catch (Throwable $e) {
        // Optional enrichment must never prevent a visit from reaching the ledger.
    }
}
tick('city');
$dim=$link+['asn'=>$asn,'traffic'=>$traffic,'country'=>$country,'browser'=>$browser,'device'=>$device,'os'=>$os,'language'=>$language,'source'=>$source,'channel'=>$channel,
'client'=>$bot?'疑似自动化':($ua===''?'未知':'普通客户端'),
'network'=>str_contains($ip,':')?'IPv6':'IPv4',
'protocol'=>in_array($proto,['HTTP/1.0','HTTP/1.1','HTTP/2','HTTP/2.0','HTTP/3','HTTP/3.0'],true)?$proto:'其他',
'context'=>['same-origin'=>'同源','same-site'=>'同站','cross-site'=>'跨站','none'=>'直接打开'][$site]??'未提供',
'transport'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')?'HTTPS':'HTTP'];
$detail=['method'=>'GET','time_us'=>(int)($now*1000000),'ip'=>$ip,'ua'=>$ua,'language'=>$lang,'referrer_host'=>$host,'path'=>$path,'host'=>field('SERVER_NAME',253),
'accept'=>field('HTTP_ACCEPT'),'encoding'=>field('HTTP_ACCEPT_ENCODING',256),'platform'=>field('HTTP_SEC_CH_UA_PLATFORM',128),'brands'=>field('HTTP_SEC_CH_UA',512),'mobile'=>field('HTTP_SEC_CH_UA_MOBILE',8),'fetch_mode'=>field('HTTP_SEC_FETCH_MODE',32),'fetch_site'=>$site,'dnt'=>field('HTTP_DNT',4),'gpc'=>field('HTTP_SEC_GPC',4),'tls'=>field('SSL_PROTOCOL',32),'dimensions'=>$dim];
$detail['view']=$view;

tick('detail');
$dim['day']=gmdate('Y-m-d',(int)$now);
$dim['hour']=gmdate('H',(int)$now);
$dim['weekday']=gmdate('N',(int)$now);
$dims=json_encode($dim,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
if($picture){$pendingPixel=$dims;finish(PIXEL);}
$out=store('hit','@',$ref,$dims,memberId('@'),'shell');
tick('redis');
liveSession(true);
shellPage(false);
}
$stats=[];$rare=[];$cut=gmdate('Y-m-d',time()-518400);
for($i=0;$i<count($rows);$i+=2){
    [$k,$v]=explode('|',$rows[$i],2);$n=(int)$rows[$i+1];
    if($k==='day'&&$v<$cut)continue;
    if ($n<3 && !in_array($k,['day','hour','weekday'],true)) {
        $rare[$k]=($rare[$k]??0)+$n;
    }else $stats[$k][$v]=(int)$n;
}
foreach($rare as $k=>$v) $stats[$k]['低频合计']=$v;
foreach($stats as &$group)arsort($group);
unset($group);
tick('report');
$profiles=[];
if($technical&&$report)$profiles['page']=!$allCount?null:summary($perf,'image:'.$scope,$ref==='');
elseif($technical){$homeProfile=homeProfile($perf,$private);$rates=store('rates');}
$bench=($report||!$technical)?null:json_decode((string)@file_get_contents($private.'/bench-shared.json'),true);
tick('profile');
$stack='A';
$cityMeta=cityFile()[1];$telemetry=$telemetry??null;$feed=feeds()[1];$data=json_encode(compact('cityMeta','telemetry','feed','technical','points','rates','point','projectCount','overflow','stack','count','stats','profiles','bench','tag','ref','refs','allCount','untagged','low','protected'),JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
if($technical&&!$report)$data=str_replace('"profiles":[]','"profiles":'.$homeProfile,$data);
respond($data,'application/json');
