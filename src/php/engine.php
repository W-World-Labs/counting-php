<?php
declare(strict_types=1);
function command(string ...$args):mixed {
    global $socket;
    static $fp=null;
    if(!is_resource($fp)||feof($fp)){
        $fp=stream_socket_client('unix://'.$socket,$errno,$errstr,2);
        if(!$fp)throw new RuntimeException('store');
        stream_set_timeout($fp,3);
    }
    $wire='*'.count($args)."\r\n";
    foreach($args as $v)$wire.='$'.strlen($v)."\r\n".$v."\r\n";
    for($i=0;$i<strlen($wire);$i+=$n){
        $n=fwrite($fp,substr($wire,$i));
        if(!$n)throw new RuntimeException('write');
    }
    $line=fgets($fp,256);
    if(!$line||$line[0]!== '$')throw new RuntimeException(str_starts_with((string)$line,'-NOSCRIPT')?'miss':'command');
    $left=(int)substr($line,1)+2;
    $reply='';
    while($left>0){
        $piece=fread($fp,$left);
        if($piece===false||$piece==='')throw new RuntimeException('read');
        $reply.=$piece;$left-=strlen($piece);
    }
    return json_decode(substr($reply,0,-2),true,512,JSON_THROW_ON_ERROR);
}
function store(string ...$args):mixed{
    static $src=null;
    $src??=trim(file_get_contents(__DIR__.'/../shared/requests.lua'));
    static $sha=null;
    $sha??=sha1($src);
    try{return command('EVALSHA',$sha,'0',...$args);}
    catch(RuntimeException $e){
        if($e->getMessage()!=='miss')throw $e;
        return command('EVAL',$src,'0',...$args);
    }
}
