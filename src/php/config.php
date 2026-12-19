<?php
declare(strict_types=1);

function countingConfig(): array {
    $root = dirname(__DIR__, 2);
    $file = $root.'/config.php';
    $cfg = is_file($file) ? require $file : [
        'origin' => getenv('COUNTING_ORIGIN'),
        'data_dir' => getenv('COUNTING_DATA'),
        'redis_socket' => getenv('COUNTING_REDIS_SOCKET') ?: '',
    ];
    $origin = $cfg['origin'] ?? '';
    if (!is_string($origin) ||
        !preg_match('~^https://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?$~D', $origin, $m) ||
        !filter_var($m[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
        str_ends_with($m[1], '.') || (isset($m[2]) && ((int)$m[2] > 65535 || $m[2] === '443'))) {
        throw new RuntimeException('请设置 origin 为小写 HTTPS 源，不带路径或默认端口。');
    }
    $path = $cfg['data_dir'] ?? '';
    $dir = is_string($path) && str_starts_with($path, '/') ? realpath($path) : false;
    if (!$dir || $dir === '/' || !is_dir($dir) || !is_readable($dir) ||
        str_starts_with($dir.'/', $root.'/') || (fileperms($dir) & 0077)) {
        throw new RuntimeException('请设置 data_dir 为项目目录外的私有目录，权限 0700。');
    }
    $socket = $cfg['redis_socket'] ?? '';
    if ($socket === '') $socket = $dir.'/redis.sock';
    if (!is_string($socket) || !str_starts_with($socket, '/') || @filetype($socket) !== 'socket') {
        throw new RuntimeException('请核对 redis_socket 和专用 Redis 运行状态。');
    }
    return [$origin, $dir, $socket];
}

function presenceKey(string $dir): string {
    $file = $dir.'/presence.key';
    $key = trim((string)@file_get_contents($file));
    if (!preg_match('/^[a-f0-9]{64}$/iD', $key) || is_link($file) || (fileperms($file) & 0077)) {
        throw new RuntimeException('请核对 presence.key 内容和权限 0600。');
    }
    return $key;
}
