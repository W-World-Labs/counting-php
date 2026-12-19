<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
umask(0077);
require __DIR__.'/../src/php/config.php';
require __DIR__.'/../src/php/engine.php';

try {
    if (!in_array($argv[1] ?? '', ['init', 'check'], true)) {
        throw new RuntimeException('用法 php scripts/setup.php init 或 check');
    }
    [$origin, $private, $socket] = countingConfig();
    if ($argv[1] === 'init') {
        $file = $private.'/presence.key';
        if (!file_exists($file)) {
            $fp = fopen($file, 'xb');
            if (!$fp || fwrite($fp, bin2hex(random_bytes(32))) !== 64) {
                throw new RuntimeException('不能创建 presence.key。');
            }
            fclose($fp);
        }
        presenceKey($private);
        $created = command('EVAL', <<<'LUA'
if redis.call('DBSIZE') ~= 0 then return 'false' end
redis.call('MSET','count:r1:ready','1','count:r1:active','1')
return 'true'
LUA, '0');
        if (!$created) throw new RuntimeException('数据库非空，未写入 Redis。已有实例请共享原密钥并运行 check。');
    }
    presenceKey($private);
    if (!command('EVAL', "return cjson.encode(redis.call('EXISTS','count:r1:ready','count:r1:active') == 2)", '0')) {
        throw new RuntimeException('实例未就绪。仅对全新空库执行 init。');
    }
    store('read');
    echo "配置、密钥和 Redis 读取检查通过。\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
