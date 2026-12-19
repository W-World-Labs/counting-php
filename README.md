# Counting · PHP

[PHP](https://github.com/W-World-Labs/counting-php) · [Node.js](https://github.com/W-World-Labs/counting-nodejs) · [Rust](https://github.com/W-World-Labs/counting-rust)

在网页或 Markdown 中放一张 1×1 透明图片，就能统计访问量、来源和在线趋势。私密报告还可以接收应用错误，按错误类型查看脱敏堆栈。服务自托管，使用 Redis 保存数据。界面为中文，时间使用 UTC。

- **访问分析**　按项目、统计点和来源查看 PV、估算 UV、在线峰值、浏览器与设备。
- **性能监控**　查看请求速率、分阶段耗时和 P50、P95、P99。记录方式与保留范围见 [SECURITY.md](SECURITY.md)。
- **可选离线数据**　安装本地索引后可查看地区、ASN 与网络类型估计。基础计数无需下载地图和 IP 数据库。

![Counting 访问分析](docs/dashboard.png)

PHP 8.3、Redis 6.2 及以上，支持 Unix socket。无需 Composer、Node.js 或 PHP Redis 扩展。部署前请向主机商确认可运行独立 Redis，并允许 PHP 访问它的 Unix socket 和站点外的私有目录。仅提供远程 TCP Redis 的主机暂不适用。

## 1. 设置站点与私有目录

将整个项目放在公开站点目录以外，将域名的文档根目录指向项目的 **public/**。启用有效的 HTTPS 证书。Apache 需允许 .htaccess、mod_rewrite 和 Options。Nginx 只把所有路径交给 public/index.php，保留原始 REQUEST_URI、Host 和 HTTPS 标记。禁止把项目根目录设为网站根目录。

以运行 PHP 的账号执行下列命令。私有目录请使用自己的路径。

```sh
mkdir -m 700 "$HOME/counting-data"
cp config.example.php config.php
chmod 600 config.php
```

## 2. 自己填写 config.php

| 参数 | 填写说明 |
| --- | --- |
| origin | 必填。实际 HTTPS 源，例如 https://stats.example.org，小写，不带路径、尾斜线或默认端口 |
| data_dir | 必填。上一步创建的目录绝对路径，不能填写 ~ 或环境变量名 |
| redis_socket | 选填。留空使用 data_dir 下的 redis.sock。自定义时填专用 Redis 的 socket 绝对路径 |

配置文件优先。没有此文件时可用 PHP-FPM 环境变量 COUNTING_ORIGIN、COUNTING_DATA 和 COUNTING_REDIS_SOCKET。配置错误时网页仅返回 503，详细检查在命令行中进行。

## 3. 启动专用 Redis

已有专用 Redis 可跳过此步。以下为前台示例，正式运行请由服务管理器托管，使用同一系统账号。AOF 在意外断电时可能损失最近约一秒写入。

```sh
redis-server --port 0 --dir "$HOME/counting-data" \
  --unixsocket "$HOME/counting-data/redis.sock" --unixsocketperm 700 \
  --appendonly yes --appendfsync everysec --maxmemory-policy noeviction
```

## 4. 构建前端并验证

部署或更新前在可信构建目录运行 `python3 scripts/prepare.py`，将生成的 src/php/ui/、src/php/classes.php 和同版 PHP 一起部署。PHP 运行账号只需读取源码。运行时不需要 Python 构建进程。

仅全新空库执行一次 `php scripts/setup.php init`，自动创建随机 presence.key 和 Redis 就绪标记。已有实例请直接使用原数据目录、原密钥和原 Redis，**跳过 init**。不要把密钥复制到网站根目录。检查与站点使用相同的 PHP 版本和系统账号。

```sh
php scripts/setup.php check
```

通过后在实际域名打开首页，创建私密报告，在无痕窗口检查未输入密码时不能查看。请求一次图片并核对报告计数。遇到 400 请核对 Host，遇到 503 请检查目录权限、open_basedir、密钥和 Redis。可选数据见[离线数据说明](docs/SETUP.md)。

## 运行自动测试

确认 php、redis-server 和 Python 3 在 PATH 中，然后执行 `python3 test/php.py`。测试使用临时 Redis 和 PHP CLI 模拟 HTTPS 标记，正式站点仍需配置有效证书。

## 可选的 IP 查询 API

`GET /api/ip` 查询服务器看到的连接地址，`GET /api/ip?ip=8.8.8.8` 查询一个公网 IPv4 或 IPv6。只接受数字地址，不解析域名。响应包含 ip、continent、country、region、city、asn、network、approximate 和来源。地理位置为估计值，ASN 和网络类型需要相应离线数据。反向代理后请在服务器层仅信任已验证的代理地址，否则默认地址和限流桶可能由多个用户共享。

每个自然分钟每个来源最多 60 次，全站最多 1200 次。无效输入返回 400，超限返回 429 和 Retry-After，索引缺失或不可读返回 503。请求日志记录连接方信息与路径，应用不保存查询串。上游代理和 Web 服务器可能另存完整 URL，请按需关闭查询串日志。

从 [DB-IP City Lite](https://db-ip.com/db/download/ip-to-city-lite) 下载当月 CSV gzip 并核对发布方给出的解压后 SHA-1。设置 COUNTING_DATA 为 config.php 中的 data_dir，在私有目录内构建新索引。首次安装执行以下命令。

```sh
python3 scripts/build_city.py "$ARCHIVE" "$CSV_SHA1" "$COUNTING_DATA/stage"
mv "$COUNTING_DATA"/stage/*.bin "$COUNTING_DATA/"
mv "$COUNTING_DATA/stage/city-index.json" "$COUNTING_DATA/"
rmdir "$COUNTING_DATA/stage"
```

每月更新时同样最后替换清单，待旧请求结束后再移除旧分片。数据经区间编码与位置去重，依据 [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) 使用。显示查询结果的页面请保留 [IP Geolocation by DB-IP](https://db-ip.com/) 链接。

## 前后端与缓存

首页、图片报告和性能页面返回不含统计的 HTML。浏览器读取同源 JSON，分别使用 `GET /api/data/overview`、`GET /api/data/r/{标识}` 和 `GET /api/data/performance`。图片报告数据沿用 point、source、performance 参数与原有会话鉴权。统计接口只读，不会增加首页 PV。关闭 JavaScript 仍会记录首页请求。

仅带哈希的 JS 和 CSS 缓存一年，公开地图缓存一天。首页文档、计数图片、报告、鉴权和 API 均不缓存。请勿在 CDN 上覆盖这些规则。应用记录实际到达 PHP 的请求，浏览器本地缓存命中不会产生额外请求。

## 全球访问地图与我的 IP 质量

安装城市索引和国家库后，首页和图片报告按国家或地区、一级行政区、城市逐层汇总。中国沿用原有省市地图。每个统计范围最多保留 1024 个海外行政区和城市计数字段，已有字段继续累加。每项满 3 次才展示。地区名称无法匹配边界时以列表为准。历史记录不会回填。

在私有构建目录准备 [Natural Earth Admin 1](https://www.naturalearthdata.com/downloads/10m-cultural-vectors/10m-admin-1-states-provinces/) 的 10m GeoJSON，命名为 regions.json，另备与世界地图相同的 100000.json。安装 Shapely 2 后用 Python 运行项目内的 scripts/map_regions.py，将生成的 regions.bin 和 regions-index.json 一起安装到 data_dir。地图按需加载，每次只读取选中的国家或地区。请核对所用地图的展示许可与边界。

“我的 IP 质量”仅在点击后请求 /api/ip，默认遮挡连接地址，关闭时清空面板。判断基于现有 ASN、代理、VPN 与中继数据。缺失或过期的库会降低覆盖率。该工具不提供信誉评分、黑名单校验或测速。

## 语言与在线统计

页面可切换简体中文或英文。首次使用浏览器语言，手动偏好仅存于本机。更改语言不会重载页面。构建时生成静态框架和带内容哈希的语言资源。首屏等待数据时显示加载动画，遵循减少动态效果设置。

首页使用安全的 HttpOnly 会话 Cookie 区分浏览器，仅在页面可见时每 12 秒向 `POST /api/presence` 发送心跳。同浏览器标签页共享一个在线名额，最后一个标签隐藏或关闭时通知离开，断线 36 秒后在下次查询时清理。禁用 Cookie 时按连接地址与浏览器信息估算。仅接收匹配本站 Origin 的请求。该接口不增加 PV。历史峰值保留原统计口径。图片无法发送心跳，按最近 60 秒图片请求估算活跃量，可能包含缓存代理和自动请求。

## 第一个报告

1. 选择「创建报告」，输入标识并决定是否设置密码。可见性在创建后固定。
2. 复制报告中的 HTML 或 Markdown，放进页面。图片本身为 1×1 透明 GIF。
3. 在「打开报告」中输入标识。中国地图与离线网络数据需要另外安装，见[配置说明](docs/SETUP.md)。
4. 在私密报告中可选用「错误遥测」。写入令牌只显示一次。详见[错误接入](docs/ERRORS.md)。

**请先创建私密报告，再嵌入图片。** 未注册的标识首次被请求时会产生公开统计。公开报告允许任何知道链接的人查看。缓存、图片代取、预加载和自动请求都会影响结果。

| 路径 | 功能 |
| --- | --- |
| GET / | 首页分析，刷新计入首页 PV |
| GET /a/{project}.gif | 统计项目图片访问 |
| GET /a/{project}/{point}.gif | 统计命名页面 |
| GET /r/{project} | 查看报告，可用 point 和 source 筛选 |
| GET /performance | 查看当前实例的响应时间和吞吐 |
| POST /error | 提交结构化错误和可选脱敏样本 |

## 嵌入示例

先创建项目，将下方域名和 my-project 换成自己的值。浏览器允许时，服务从 Referer 提取来源域名。来源缺失时归入未提供，来源页面的路径和查询参数不会用于来源分组。

```html
<img src="https://stats.example.org/a/my-project.gif" width="1" height="1" alt="">
```

```markdown
![访问统计](https://stats.example.org/a/my-project/docs.jpg)
```

第二个例子将访问归入 docs 统计点，私密项目需先在报告中创建该点。两种后缀均返回透明 GIF。报告地址为 /r/my-project。访问统计受浏览器缓存、图片代理和自动化请求影响，不代表精确人数。

## 数据边界

服务会记录进入应用的请求元数据，包括 IP、浏览器信息、来源域名和响应耗时。部署前请向访问者说明收集目的与保留范围。报告密码限制读取，Redis 和备份仍需妥善保护。请求流滚动保留约 5 万条。代理或 Web 服务器在应用入口前拒绝的请求无法由此服务记录。Redis 不可用时应检查 503 和 X-Request-Lost，勿将日志视为永久审计档案。

参阅[安全说明](SECURITY.md)、[贡献指南](CONTRIBUTING.md)和[第三方来源](docs/NOTICES.md)。项目自有代码采用 [MIT](LICENSE)。
