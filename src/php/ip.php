<?php
declare(strict_types=1);

function readBlock($file, int $offset, int $length): string {
    if (!$file || $length < 1 || fseek($file, $offset) !== 0) throw new RuntimeException('city index unavailable');
    $data = fread($file, $length);
    if ($data === false || strlen($data) !== $length) throw new RuntimeException('city index unavailable');
    return $data;
}

// build_city.py validates complete, ordered coverage. Each row ends with a dictionary offset.
function cityRange(string $dir, string $ip): array {
    $manifest = json_decode((string)@file_get_contents($dir.'/city-index.json'), true, 8, JSON_THROW_ON_ERROR);
    $prefix = $manifest['prefix'] ?? '';
    if (!preg_match('/^city-[a-f0-9]{12}$/D', $prefix)) throw new RuntimeException('city index unavailable');
    $raw = inet_pton($ip);
    $size = strlen($raw);
    $version = $size === 4 ? 4 : 6;
    $width = $size + 4;
    $base = $dir.'/'.$prefix;
    foreach ($manifest[$version] as $part => [$max, $bytes]) {
        if (strcmp($raw, hex2bin($max)) > 0) continue;
        if (!is_int($part) || $bytes % $width !== 0) throw new RuntimeException('city index unavailable');
        $file = @fopen("$base-$version-$part.bin", 'rb');
        if (!$file || fstat($file)['size'] !== $bytes) throw new RuntimeException('city index unavailable');
        $lo = 0;
        $hi = intdiv($bytes, $width) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if (strcmp(readBlock($file, $mid*$width, $size), $raw) < 0) $lo = $mid + 1;
            else $hi = $mid;
        }
        $offset = unpack('N', readBlock($file, $lo*$width + $size, 4))[1];
        $dict = @fopen($base.'-labels.bin', 'rb');
        $len = unpack('n', readBlock($dict, $offset, 2))[1];
        return json_decode(readBlock($dict, $offset+2, $len), true, 4, JSON_THROW_ON_ERROR);
    }
    throw new RuntimeException('city index unavailable');
}

function ipQuery(string $dir): never {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Link: <https://db-ip.com/>; rel="describedby"');
    $peer = field('REMOTE_ADDR', 45);
    $minute = intdiv(time(), 60);
    $bucket = hash_hmac('sha256', $peer, COUNTING_PRESENCE_KEY);
    if (store('limit', "ip:$minute") > 1200 || store('limit', "ip:$minute:$bucket") > 60) {
        header('Retry-After: '.(60-time()%60));
        stop(429);
    }
    $query = $_SERVER['QUERY_STRING'] ?? '';
    $ip = $query === '' ? $peer : ($_GET['ip'] ?? null);
    if (!is_string($ip) || strlen($ip) > 45 ||
        !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) ||
        ($query !== '' && !preg_match('/^ip=[^&;]+$/D', $query))) {
        http_response_code(400);
        finish('{"error":"expected_one_public_ip"}');
    }
    $ip = inet_ntop(inet_pton($ip));
    tick('init');
    [$continent, $country, $region, $city] = cityRange($dir, $ip);
    tick('city');
    $asn = asnLabel($ip);
    $network = connection($asn, $ip, 'unknown');
    tick('link');
    $result = ['ip'=>$ip, 'continent'=>$continent, 'country'=>$country, 'region'=>$region,
        'city'=>$city, 'asn'=>$asn, 'network'=>$network, 'approximate'=>true,
        'source'=>'DB-IP Lite', 'attribution'=>'https://db-ip.com/'];
    finish(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
