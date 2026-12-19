<?php
// 复制为 config.php 后填写。不要将 config.php 提交或放到 public 里。
return [
    'origin' => '',       // 必填，例如 https://stats.example.org，不带路径或尾斜线
    'data_dir' => '',     // 必填，站点外的私有绝对路径，权限 0700
    'redis_socket' => '', // 选填，专用 Redis 的 Unix socket 绝对路径，默认 data_dir/redis.sock
];
