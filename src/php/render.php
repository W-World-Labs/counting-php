<?php
declare(strict_types=1);

function respond(string $body, string $mime, int $ttl=0): never {
    header('Content-Type: '.$mime.'; charset=utf-8');
    if ($ttl > 0) {
        header('Cache-Control: public, max-age='.$ttl.($ttl===31536000?', immutable':''));
        header('Cross-Origin-Resource-Policy: same-origin');
    }
    header('Vary: Accept-Encoding');
    if (strlen($body)>512 && function_exists('gzencode') && preg_match('/(?:^|,)\s*gzip\s*(?:,|$)/i',field('HTTP_ACCEPT_ENCODING'))) {
        $body=gzencode($body,1);
        header('Content-Encoding: gzip');
    }
    finish($body);
}

function shellPage(bool $technical, bool $secured=false): never {
    global $nonce,$tag,$point;
    $html=@file_get_contents(__DIR__.'/ui/'.($technical?'performance':'console').'.html');
    if (!$html) stop(503);
    $isReport=$tag!==null;
    $title=$isReport?$tag.($point!==''?' / '.$point:''):($technical?'性能监控':'访问概览');
    $caption=$technical?'请求耗时、服务吞吐与运行状态':($isReport?'图片访问与来源统计 · '.($secured?'私密报告':'公开报告'):'首页访问统计 · 每 12 秒更新在线趋势与地区分布');
    respond(strtr($html,[
        '__NONCE__'=>$nonce,
        '__RUNTIME__'=>$technical?'A / PHP × Redis':($isReport?($secured?'密码保护 · 已解锁':'公开报告'):'实时统计'),
        '__TITLE__'=>htmlspecialchars($title,ENT_QUOTES,'UTF-8'),
        '__CAPTION__'=>$caption,
        '__MODE__'=>$isReport?($secured?'report secured':'report'):'overview',
        '__NAV__'=>$isReport?'图片报告':($technical?'请求分类':''),
        '__CHANNELS__'=>$isReport?'':'hidden',
    ]),'text/html');
}
