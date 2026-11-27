# 社区房间列表服务（PHP 单部署目录 + data 子目录版）

一个**单文件入口、单一部署目录，内部使用 `data/` 子目录存运行时文件**的社区房间列表接口：无数据库、无 Composer / 第三方库、无出站网络请求。PHP 7.4+（8.x 亦可）加 `openssl` 扩展即可运行。

> `join_url` 对本服务而言是**不转发、不记录的字符串**：服务不会连接它、不会解析 DNS、不会写日志，也只会在 `claim` 接口中原样返回一次。列表接口永远不返回 `join_url` 或 `secret`。支持 IPv4、IPv6 字面量（如 `[2001:db8::1]:17891/#token=...`）和域名；服务端只做字符合法性校验，不会改写地址。

## data/ 数据说明

所有运行时文件都在 `index.php` 同级的 `data/` 子目录内创建，**不写其他外部路径**；`config.php` 仍放在 `index.php` 同级。

| 文件（均位于 `data/`） | 用途 |
| --- | --- |
| `.ugc_<id>.json` | 一个房间一条记录；外层只有 IV/密文/标签，房间内容用 `AES-256-GCM` + `app_key` 加密，含 `hidden` / `hidden_at` 字段 |
| `.ugc_report_<id>.json` | 每个房间一份举报记录；同样 `AES-256-GCM` 加密，内部只有 `sha256(app_key || IP || "report")` 哈希 => 时间戳，**不存明文 IP、不存举报理由** |
| `.ugc_rl_<hash>.json` | **每个 IP 一个**限流文件，内部按动作分别保存窗口起点和计数；只存以 `app_key` 为盐的 SHA-256 哈希 IP，**不存明文 IP** |
| `.ugc_lock_global.lock` | **唯一**空锁文件，仅用于 `flock` 串行化写入；不会按房间或 IP 增长 |
| `.tmp_<random>` | 原子写入临时文件，写完 `chmod 0600` 后 `rename` 覆盖目标 |

写入流程：`flock(LOCK_EX)` → 写 `data/.tmp_*` → `chmod 0600` → `rename`。所有数据文件权限为 `0600`。每个请求（含 `/health`）都会按文件 `mtime` 与 `ttl`（默认 90 秒）惰性清理过期房间、清理超过限流窗口的 `.ugc_rl_*` 计数文件、清理 `.ugc_report_*` 中超过 24 小时的举报，并删除 10 分钟前残留的 `data/.tmp_*` 以及旧版本遗留的 `.ugc_lock_<hash>.lock`。没有访客时可另用 `cleanup.php` + cron 保证定期清理。

文件数量不会随房间数线性增长：每个在线房间一个 `.ugc_<id>.json`；限流文件是**一个 IP 一个**，过期后自动删除；锁文件始终只有一个。旧版按「IP + 动作」拆开的限流文件会在最多约 180 秒内自动清理，不需要手动迁移。

**`data/` 目录必须预先存在且对 PHP-FPM 运行用户可写。服务不会自动创建目录，也不会自动迁移旧版文件。** 若目录缺失或不可写，接口返回 HTTP 500 与中文提示，要求运维创建目录并授予 PHP-FPM 写权限。

从旧版（运行时文件直接放在 `index.php` 同级）升级时，**在启用新版前**手动把旧的 `.ugc_*`、`.tmp_*` 文件移动到 `data/`（例如 `mv .ugc_* .tmp_* data/`；若存在同名冲突请先确认），否则旧房间与限流状态不会生效。新版不会尝试读取或搬运根目录里的旧文件。

`cleanup.php` 是 CLI 清理入口，Web 访问直接 403。`config.php`、`cleanup.php` 都不应被 Web 读取；`.gitignore` 已忽略 `config.php` 与整个 `/data/`；`.htaccess` 与 `nginx.conf.example` 提供拒绝 Web 直接访问 `data/`、点文件和配置文件的规则。

## 部署

1. 把本目录整体上传到 Web 服务器（例如 `/srv/community-php-server`），**不要**放到可被外部访问的父目录之外的地方；目录本身不要做符号链接到数据盘。
2. 创建数据目录并设置属主（把 `www-data` 换成实际的 PHP-FPM / Apache 运行用户）：

   ```sh
   mkdir -p data
   chmod 0700 data
   chown www-data:www-data data
   ```

   运行 PHP-FPM/Apache 的用户必须对 `data/` 有写权限；数据文件本身由服务写入时设为 `0600`。

3. 生成密钥并写配置：

   ```sh
   cp config.php.example config.php
   php -r 'echo bin2hex(random_bytes(32));'
   ```

   将输出填入 `config.php` 的 `app_key`（64 位十六进制，占位符不会被接受）。`config.php` 不会被提交，也不要提交它。

4. 确认 PHP 7.4+ 且启用 `openssl`，`display_errors` 在代码中已被关闭；确认 `config.php` 和 `data/` 不能被 Web 访问（见下节及 `.htaccess` / `nginx.conf.example`）。

   ```sh
   chmod 0600 config.php
   ```

5. 配置 HTTPS。生产环境 `allow_http=false`；若位于可信反向代理后且代理正确设置 `X-Forwarded-Proto`，再设 `trusted_proxy=true`（注意：**只**信任 X-Forwarded-Proto，不信任 X-Forwarded-For）。
6. 配置定时清理（可选但推荐）。HTTP 请求已会触发惰性清理；cron 保证无访客时也清理过期数据：

   ```cron
   */5 * * * * php -d display_errors=0 /www/wwwroot/uglife.cn/community/cleanup.php >/dev/null 2>&1
   ```

若 `config.php` 缺失或 `app_key` 是占位符，接口返回 HTTP 500 与中文提示，并在错误信息中指向本 README；若 `data/` 缺失或不可写，同样返回明确的中文 500 错误。

### Web 服务器拒绝规则

- Apache：`.htaccess` 中已有 `RewriteRule ^data(/|$) - [F,L,NC]`，拒绝 `data/` 及其中全部内容；同时 `<FilesMatch "^\.(ugc_|tmp_|ht)">` 拒绝所有点文件，`<FilesMatch "^(config\.php|config\.php\.example|cleanup\.php)$">` 拒绝配置与清理入口。
- Nginx：只需把 `nginx.conf.example` 的 4 条 `location` 放进已有的 443 server 块：拒绝 `data/`、`config.php`、`cleanup.php`，其余交给 `try_files`；PHP 执行由站点已有规则负责。若 PHP 目录直接作为站点根，去掉 `/community` 前缀即可。

### 配置项

| 键 | 默认值（示例） | 说明 |
| --- | --- | --- |
| `app_key` | 占位符 | 必填，64 位十六进制；用于 AES-256-GCM、nonce/claim 哈希和 IP 哈希盐 |
| `ttl` | `90` | 房间过期秒数；心跳会刷新 `mtime`，`claim` 与举报隐藏操作不会延长房间寿命 |
| `max_rooms` | `2000` | 房间总数上限（隐藏房间仍占用名额，直到过期/删除） |
| `max_body_bytes` | `8192` | 请求体上限（字节） |
| `allow_http` | `false` | 仅本地测试设 `true` |
| `trusted_proxy` | `false` | 是否信任 `X-Forwarded-Proto` |
| `limits` | 见示例 | `publish`/`heartbeat`/`delete`/`list`/`claim`/`report` 各自的 `limit`、`window`（秒） |

### 本地测试

```sh
# 仅本机调试时把 config.php 的 allow_http 改为 true
mkdir -p data && chmod 0700 data
php -S 127.0.0.1:8080 index.php
```

内置服务器下路径通常为 `/rooms`、`/health`；若使用 `php -S 127.0.0.1:8080 -t .`，则 `/index.php/rooms` 形式也可工作。

## 在 ugN2T 客户端中使用

服务部署好之后，不需要在客户端里填服务器目录的绝对路径，只需要填**对外 API 地址**。

### 1. 配置 `community_api`

编辑客户端可执行文件同级的 `client.json`（Windows 为 `windows-x64/client.json`，Linux 为 `linux-x64/client.json`），只改 `community_api` 一项：

```json
{
  "ui_port": 80,
  "community_api": "https://uglife.cn/community"
}
```

规则：

- 默认是 `""`，表示完全关闭共建功能，不请求任何外部服务。
- 必须是 `https://`；不能带用户名/密码、查询参数或 `#`。
- 客户端加载配置时会校验；填错不会启用共建。
- 自己部署时把地址换成自己的，例如 `https://你的域名/社区目录路径`。
- 如果房间需要给别人加入，通常还要在 `client.json` 里填 `advertise_host`（公网 IP / 域名；IPv6 字面量也可以）。共建服务对地址只是原样保存和返回。

### 2. 房主发布房间

1. 打开客户端 GUI，点“创建房间”。
2. 填写房间名、昵称等参数，勾选 **“我愿意参与共建联机服务”**。
3. 客户端会先把本地房间/隧道真正启动成功，然后再调用本服务的 `POST /rooms` 发布。
4. 发布成功后提示“已加入共建房间列表”；如果 API 不可达，只提示“共建服务器连接失败，请检查接口是否有效”，房间仍然是普通免登录自建房，不受影响。

> **重要：** 勾选后，客户端会把**完整邀请地址（含 `#token=...`）**提交给你填写的共建服务；其他玩家可看到并加入该房间。服务器运营者同样能接触该地址，Web 页面隐藏地址不构成对运营者的保密承诺。只使用你信任的共建服务。

发布后客户端每 30 秒上报一次人数并刷新房间有效期；超过 90 秒无心跳的房间会自动从列表移除；正常退出客户端会主动调用 `DELETE` 删除列表项。

### 3. 加入者查找并加入房间

1. 加入者打开客户端 GUI，在大厅点 **“搜索共建房间”**。
2. 弹窗以紧凑卡片显示服务器上的房间名和人数，支持按房名本地模糊搜索。
3. 点击房间卡片会弹出 **“加入房间 / 举报该房间”**。
4. 选择“加入房间”后：
   - 如果缺少昵称，会先弹出输入框；
   - 等待期间显示“正在加入共建房间，请稍候…”进度反馈；
   - 客户端后端用列表里的一次性 `claim_token` 调用 `POST /rooms/{id}/claim` 换取邀请地址，然后复用普通免登录加入流程。
   - 网页始终不会显示控制地址或房间号，也不会接触 `#token=...`。

列表接口只返回房间名称、人数、内部 `id` 和短时效一次性 `claim_token`，不返回控制地址、房间号或 `secret`。

### 4. 举报房间

在共建房间弹窗里点卡片，选择 **“举报该房间”** 即可。举报理由当前留空，服务端按哈希 IP 去重；同一 IP 对同一房间只计一次。最近 24 小时内达到 5 个不同 IP 举报后，房间只在列表中隐藏， heartbeat / claim / 邀请本身继续可用。

### 5. 客户端 ↔ 服务端调用对应表

| 客户端动作 | 调用本服务 |
| --- | --- |
| 创建房间并勾选共建 | `POST /rooms` |
| 每 30 秒心跳 | `POST /rooms/{id}/heartbeat` |
| 正常退出房间/客户端 | `DELETE /rooms/{id}` |
| 点“搜索共建房间” | `GET /rooms` |
| 点卡片后选“加入房间” | `POST /rooms/{id}/claim` |
| 点卡片后选“举报该房间” | `POST /rooms/{id}/report` |

## API

所有响应均为 `application/json`。错误响应统一为 HTTP 4xx/5xx 与：

```json
{"error":"简短中文或英文说明"}
```

错误信息不会回显 `secret`、`join_url`、举报理由、请求体或文件路径。请求体必须是 UTF-8 JSON 对象，`Content-Type: application/json`，且不超过 `max_body_bytes`。

### `GET /health`

```json
{"ok":true,"time":1760000000}
```

不参与限流，但会触发过期清理（房间、限流计数、举报记录）。

### `POST /rooms` — 发布房间

请求：

```json
{"name":"房间名","players":4,"join_url":"https://join.example.invalid/abcdef","version":"1.0"}
```

校验：`name` 1..40 字节、无控制字符；`players` 为整数 1..64；`join_url` 8..512 字节、无控制字符/任何空白；`version` 0..64 字节。字符串长度按字节计（UTF-8 中文按 3 字节算）。

响应：

```json
{"id":"room_AbCdEf0123456789","secret":"...43位base64url...","expires_in":90}
```

`secret` **只在此响应中出现一次**，之后任何接口都不会再返回它。新房间以 `hidden=false`、`hidden_at=0` 创建。

### `POST /rooms/{id}/heartbeat` — 心跳续期

请求：

```json
{"players":4,"ts":1760000000,"nonce":"8到64字符","sig":"base64url无填充HMAC"}
```

响应：

```json
{"ok":true,"expires_in":90}
```

成功会刷新房间 `mtime`（续期 90 秒）并更新 `players`。**被举报隐藏的房间仍可心跳**，不会触发 404/重新发布。

### `DELETE /rooms/{id}` — 删除房间

请求：

```json
{"ts":1760000000,"nonce":"另一个8到64字符","sig":"base64url无填充HMAC"}
```

响应：

```json
{"ok":true}
```

删除会移除房间文件（相应的举报记录会在下次请求清理时一并移除）。

### `GET /rooms` — 房间列表

响应：

```json
{
  "rooms": [
    {"id":"room_AbCdEf0123456789","name":"房间名","players":4,"claim_token":"...43位base64url...","age":3}
  ]
}
```

只包含公开字段。`claim_token` 每次列表调用都会重新生成并覆盖旧令牌，有效期 30 秒、一次性；`age` 为距上次心跳的秒数（非负整数）。`hidden=true` 的房间会被跳过：不出现在响应中，也不会为其生成/覆盖 claim 令牌；写回房间文件时仍保留原 `mtime`，因此列表调用不会改变 TTL。

### `POST /rooms/{id}/claim` — 用一次性令牌换取 join_url

请求：

```json
{"claim_token":"...43位base64url..."}
```

响应：

```json
{"join_url":"https://join.example.invalid/abcdef"}
```

令牌错误/过期/已被领取过均返回 400。成功即清除令牌；下一次 `GET /rooms` 会签发新令牌。该接口有独立限流。被举报隐藏的房间仍可用此前签发的有效令牌领取。

### `POST /rooms/{id}/report` — 举报房间

请求（`reason` 可省略；提供时必须为 0..80 字节且不含控制字符的字符串，字符串长度按字节计）：

```json
{"reason":"可选举报理由"}
```

响应：

```json
{"ok":true}
```

同一 IP 已经举报过该房间（且该举报仍在 24 小时窗口内）时返回：

```json
{"ok":true,"duplicate":true}
```

规则：

- 举报者按 `REMOTE_ADDR` 以 `app_key` 加盐哈希后存储；**不信任 `X-Forwarded-For`**，不保存明文 IP 或理由内容。同一 IP 对同一房间只计一次，窗口内重复举报返回 `duplicate`。
- 24 小时（86400 秒）内累计 **5 个不同 IP** 的举报时，房间被标记为 `hidden=true`、`hidden_at=当前时间`；`GET /rooms` 从此跳过它。
- **隐藏仅影响列表可见性**：不删除房间文件、不封禁 `secret`；`heartbeat`、`DELETE`、`claim` 继续可用，房主不会被迫重新发布。写回隐藏标记时保留房间文件原 `mtime`，不会缩短或延长 TTL。
- 超过 24 小时的举报会在任意请求时被惰性清理；清理后若有效举报数降到 5 以下，自动清除 `hidden`（置 `false`、`hidden_at=0`），只要心跳仍在继续，房间就会重新出现在列表中。被清理过的 IP 再次举报视为新举报。
- 房间不存在或已过期时返回 404。该接口使用 `limits.report` 独立限流（默认 60 秒内 20 次）。

### 签名算法

心跳与删除的 `sig`：

```
message = id + "|" + ts + "|" + nonce
sig     = base64url_no_padding( HMAC_SHA256(key = secret, message) )
```

- `secret` 使用发布房间时返回的字符串原文作为 HMAC 密钥（Go 中即 `[]byte(secret)`）。
- `ts` 是 Unix **秒**；服务端要求 `abs(time() - ts) <= 60`。
- `nonce` 长度 8..64；**同一房间内不可重复使用**（服务端在**签名校验通过之后**才记录，记录保留约 120 秒，最多 128 条）。
- `sig` 必须是 43 个 `[A-Za-z0-9_-]` 字符（32 字节摘要的无填充 base64url）。
- 比较使用 `hash_equals` 常量时间比较。

Go 侧示例：

```go
mac := hmac.New(sha256.New, []byte(secret))
mac.Write([]byte(id + "|" + strconv.FormatInt(ts, 10) + "|" + nonce))
sig := base64.RawURLEncoding.EncodeToString(mac.Sum(nil))
```

## 安全说明

- **加密存储**：房间与举报记录全部用 `AES-256-GCM`（随机 12 字节 IV、16 字节 tag）加密后落盘；磁盘上没有明文 `join_url`、`secret`、举报理由或 IP。
- **不访问 URL**：没有任何 `curl` / `file_get_contents(url)` / DNS 解析逻辑；永远不会访问 `join_url`，也不会记录请求体。IPv6、IPv4 和域名邀请地址都按原样存储与返回，服务端不会解析或修改。
- **哈希 IP**：限流与举报文件只含以 `app_key` 为盐的哈希 IP 与计数/时间戳；即使数据文件泄露也无法还原客户端 IP。
- **原子写 + 锁**：`flock` + `data/.tmp_*` + `rename`，文件权限 `0600`；房间数上限与清理在全局锁内完成。
- **严格输入**：仅接受 `application/json`；请求体 ≤ 8 KiB；`id` 必须匹配 `[A-Za-z0-9_-]{16,64}`（实际发布时带 `room_` 前缀）；`name`/`join_url`/`reason` 拒绝控制字符，`join_url` 拒绝全部空白字符。
- **HTTPS 强制**：默认拒绝明文 HTTP；仅当 `trusted_proxy=true` 时才读取 `X-Forwarded-Proto`。HTTPS 响应带 HSTS。
- **安全响应头**：`Cache-Control: no-store`、`X-Content-Type-Options: nosniff`、`Referrer-Policy: no-referrer`、`X-Robots-Tag: noindex`、`Content-Security-Policy: default-src 'none'`。**不发送 CORS 头**，本服务只供 Go 后端调用。
- **错误脱敏**：关闭 `display_errors` 与 `log_errors`，不 `error_log` 请求体；异常统一返回泛化消息。
- **数据目录隔离**：`data/` 必须手工创建并授权；Apache/Nginx 均须拒绝 Web 直接访问该目录。

## 假设

- 客户端（Go 后端）是唯一调用方；浏览器跨域访问不在设计范围内。
- 部署环境为类 Unix（Apache/Nginx + PHP-FPM）或 Windows 上的 PHP 开发服务器；文件锁和 `chmod` 在 Windows 上由系统尽力处理。
- 运维会在启用服务前创建 `data/` 并授予写权限；旧版根目录数据文件如需保留，由运维手工移动。
- 举报去重以服务端看到的 `REMOTE_ADDR` 为准，不解析代理头；同一 NAT 出口的多个用户会被视为同一举报者。
- `join_url` 的有效性与可达性由发布方负责，本服务从不校验其真实性。
- 时间以服务端 `time()` 为准；客户端与服务端时钟偏差需小于 60 秒。
