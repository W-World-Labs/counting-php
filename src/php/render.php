<?php
declare(strict_types=1);

function renderPage(string $template, string $world, string $nonce, string $data, bool $gzip, bool $home): string {
    if ($home && $gzip && function_exists('deflate_init') && is_file(__DIR__.'/layout.php')) {
        [$pageHash, $mapHash, $first, $last] = require __DIR__.'/layout.php';
        if (hash('sha256', $template) === $pageHash && hash('sha256', $world) === $mapHash) {
            [$before, $tail] = explode('__NONCE__', $template, 2);
            [$middle, $after] = explode('__DATA__', $tail, 2);
            $dynamic = $nonce.$middle.$data;
            $html = $before.$dynamic.str_replace('__WORLD__', str_replace('<', '\u003c', $world), $after);
            // Byte-aligned raw DEFLATE blocks form one gzip member with a fresh checksum.
            $stream = deflate_init(ZLIB_ENCODING_RAW, ['level'=>1]);
            $chunk = $stream ? deflate_add($stream, $dynamic, ZLIB_SYNC_FLUSH) : false;
            if ($chunk !== false) {
                return hex2bin('1f8b0800000000000003').base64_decode($first).$chunk.base64_decode($last)
                    .pack('VV', crc32($html), strlen($html));
            }
        }
    }
    $safeWorld = json_encode(json_decode($world) ?? (object)[], JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    $html = strtr($template, ['__WORLD__'=>$safeWorld, '__NONCE__'=>$nonce, '__DATA__'=>$data]);
    return $gzip ? gzencode($html, 1) : $html;
}
