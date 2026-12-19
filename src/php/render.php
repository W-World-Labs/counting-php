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

function shellPage(bool $technical): never {
    global $nonce;
    $html=@file_get_contents(__DIR__.'/ui/'.($technical?'performance':'console').'.html');
    if (!$html) stop(503);
    respond(str_replace('__NONCE__',$nonce,$html),'text/html');
}
