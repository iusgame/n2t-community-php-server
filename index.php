<?php
declare(strict_types=1);

/**
 * 社区房间列表服务（单文件入口 / 单一部署目录 + data 子目录）
 *
 * - 无数据库、无第三方依赖，仅需 PHP 7.4+ 与 openssl 扩展。
 * - 所有运行时文件均位于 __DIR__.'/data'，文件名前缀为 .ugc_ / .tmp_。
 * - data/ 必须由运维预先创建并授权 PHP-FPM 写；服务不会自动创建目录或迁移旧文件。
 * - join_url 被视为完全不透明的字符串：绝不断开、绝不写日志、绝不出现在列表响应中。
 * - 请求体永远不会被 error_log 记录。
 */

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

final class ApiError extends Exception
{
    /** @var int */
    public $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

/** @var array<string,mixed> $CONFIG */
$CONFIG = [];
/** @var string $APP_KEY 32 字节原始密钥 */
$APP_KEY = '';

/* ------------------------------------------------------------------ 基础工具 */

function sendSecurityHeaders(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
    // 故意不发送任何 Access-Control-Allow-* 头：本服务只给后端调用，不给浏览器跨域调用。
}

function sendJson(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        $json = '{"error":"服务器内部错误"}';
        http_response_code(500);
    }
    echo $json;
    exit;
}

function b64uEncode(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function b64uDecode(string $text): string
{
    $rem = strlen($text) % 4;
    $pad = $rem === 0 ? '' : str_repeat('=', 4 - $rem);
    $decoded = base64_decode(strtr($text, '-_', '+/') . $pad, true);
    if ($decoded === false) {
        throw new ApiError(400, '编码格式无效');
    }
    return $decoded;
}

/* ------------------------------------------------------------------ 数据目录 */

/**
 * 所有运行时文件的唯一根目录。必须预先存在且可写，绝不自动创建或迁移旧文件。
 */
function dataDir(): string
{
    static $verified = false;
    $dir = __DIR__ . '/data';
    if (!$verified) {
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new ApiError(500, '缺少可写的 data/ 目录：请在 index.php 所在目录创建 data/ 目录（mkdir data），并授予 PHP-FPM 运行用户写权限（例如 chown www-data:www-data data && chmod 0700 data）');
        }
        $verified = true;
    }
    return $dir;
}

/* ------------------------------------------------------------------ 配置 / 环境 */

function loadConfig(): array
{
    $path = __DIR__ . '/config.php';
    if (!is_file($path)) {
        throw new ApiError(500, '缺少 config.php：请复制 config.php.example 为 config.php，并按 README.md 生成 app_key');
    }

    /** @var mixed $cfg */
    $cfg = require $path;
    if (!is_array($cfg)) {
        throw new ApiError(500, 'config.php 格式无效，请参考 README.md');
    }

    $keyHex = $cfg['app_key'] ?? null;
    if (!is_string($keyHex) || !preg_match('/^[0-9a-fA-F]{64}$/D', $keyHex)
        || strtolower($keyHex) === str_repeat('0', 64)) {
        throw new ApiError(500, 'app_key 无效：请按 README.md 执行 php -r \'echo bin2hex(random_bytes(32));\' 生成 64 位十六进制密钥并写入 config.php');
    }

    $int = static function (string $name, $value, int $min, int $max): int {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ApiError(500, 'config.php 中的 ' . $name . ' 无效，请参考 README.md');
        }
        return $value;
    };
    $bool = static function (string $name, $value): bool {
        if (!is_bool($value)) {
            throw new ApiError(500, 'config.php 中的 ' . $name . ' 必须是 true 或 false');
        }
        return $value;
    };

    $ttl = $int('ttl', $cfg['ttl'] ?? null, 1, 86400);
    $maxRooms = $int('max_rooms', $cfg['max_rooms'] ?? null, 1, 100000);
    $maxBody = $int('max_body_bytes', $cfg['max_body_bytes'] ?? null, 256, 1048576);
    $allowHttp = $bool('allow_http', $cfg['allow_http'] ?? null);
    $trustedProxy = $bool('trusted_proxy', $cfg['trusted_proxy'] ?? null);

    $defaultLimits = [
        'publish'   => ['limit' => 10,  'window' => 60],
        'heartbeat' => ['limit' => 120, 'window' => 60],
        'delete'    => ['limit' => 30,  'window' => 60],
        'list'      => ['limit' => 60,  'window' => 60],
        'claim'     => ['limit' => 20,  'window' => 60],
        'report'    => ['limit' => 20,  'window' => 60],
    ];
    $limits = $defaultLimits;
    if (array_key_exists('limits', $cfg)) {
        if (!is_array($cfg['limits'])) {
            throw new ApiError(500, 'config.php 中的 limits 格式无效，请参考 README.md');
        }
        foreach ($defaultLimits as $action => $defaults) {
            if (!array_key_exists($action, $cfg['limits'])) {
                continue;
            }
            $entry = $cfg['limits'][$action];
            if (!is_array($entry)
                || !is_int($entry['limit'] ?? null) || $entry['limit'] < 1 || $entry['limit'] > 1000000
                || !is_int($entry['window'] ?? null) || $entry['window'] < 1 || $entry['window'] > 86400) {
                throw new ApiError(500, 'config.php 中的 limits.' . $action . ' 无效，请参考 README.md');
            }
            $limits[$action] = ['limit' => $entry['limit'], 'window' => $entry['window']];
        }
    }

    return [
        '_key'            => hex2bin($keyHex),
        'ttl'             => $ttl,
        'max_rooms'       => $maxRooms,
        'max_body_bytes'  => $maxBody,
        'allow_http'      => $allowHttp,
        'trusted_proxy'   => $trustedProxy,
        'limits'          => $limits,
    ];
}

function detectHttps(array $cfg): bool
{
    if (!empty($cfg['trusted_proxy'])) {
        $raw = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
        if (is_string($raw) && $raw !== '') {
            $first = strtolower(trim(explode(',', $raw)[0]));
            if ($first === 'https' || $first === 'http') {
                return $first === 'https';
            }
        }
    }
    $https = isset($_SERVER['HTTPS']) ? strtolower((string)$_SERVER['HTTPS']) : '';
    if ($https !== '' && $https !== 'off') {
        return true;
    }
    $scheme = isset($_SERVER['REQUEST_SCHEME']) ? strtolower((string)$_SERVER['REQUEST_SCHEME']) : '';
    return $scheme === 'https';
}

/* ------------------------------------------------------------------ 文件锁 / 原子写 */

function withLock(string $key, callable $fn)
{
    // 全局单锁：避免每个 IP/动作、每个房间都留下一个锁文件。
    // $key 保留是为了让调用点语义清晰，不再参与文件名。
    $lockPath = dataDir() . '/.ugc_lock_global.lock';
    $fh = @fopen($lockPath, 'c+b');
    if ($fh === false) {
        throw new ApiError(500, '无法创建状态锁文件');
    }
    @chmod($lockPath, 0600);
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        throw new ApiError(503, '服务繁忙，请稍后再试');
    }
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function atomicWrite(string $target, string $contents, ?int $preserveMtime = null): void
{
    $tmp = '';
    $fh = null;
    for ($i = 0; $i < 5; $i++) {
        $candidate = dataDir() . '/.tmp_' . bin2hex(random_bytes(16));
        $handle = @fopen($candidate, 'xb');
        if ($handle !== false) {
            $tmp = $candidate;
            $fh = $handle;
            break;
        }
    }
    if ($fh === null || $tmp === '') {
        throw new ApiError(500, '无法创建临时文件');
    }
    try {
        if (fwrite($fh, $contents) !== strlen($contents)) {
            throw new ApiError(500, '写入临时文件失败');
        }
        fflush($fh);
        fclose($fh);
        $fh = null;
        @chmod($tmp, 0600);
        if ($preserveMtime !== null) {
            @touch($tmp, $preserveMtime);
        }
        if (!@rename($tmp, $target)) {
            throw new ApiError(500, '替换数据文件失败');
        }
        $tmp = '';
        @chmod($target, 0600);
    } finally {
        if (is_resource($fh)) {
            fclose($fh);
        }
        if ($tmp !== '' && file_exists($tmp)) {
            @unlink($tmp);
        }
    }
}

function readJsonFile(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || strlen($raw) > 131072) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/* ------------------------------------------------------------------ 房间数据（加密） */

function validRoomId(string $id): bool
{
    return preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $id) === 1;
}

function roomPath(string $id): string
{
    return dataDir() . '/.ugc_' . $id . '.json';
}

/** @return array<string,string> id => path */
function listRoomFiles(): array
{
    $entries = @scandir(dataDir());
    $out = [];
    if ($entries === false) {
        return $out;
    }
    foreach ($entries as $entry) {
        if (preg_match('/^\.ugc_([A-Za-z0-9_-]{16,64})\.json$/D', $entry, $m) !== 1) {
            continue;
        }
        $id = $m[1];
        // 举报文件也匹配上面的模式，必须显式排除，否则会被误当作房间。
        if (strpos($entry, '.ugc_report_') === 0 || strpos($id, 'rl_') === 0 || strpos($id, 'lock_') === 0) {
            continue;
        }
        $path = dataDir() . '/' . $entry;
        if (is_file($path)) {
            $out[$id] = $path;
        }
    }
    return $out;
}

/** 房间与举报文件共用同一种 AES-256-GCM 封装格式。 */
function encryptData(array $data): string
{
    global $APP_KEY;
    $plain = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($plain === false) {
        throw new ApiError(500, '数据编码失败');
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $APP_KEY, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false || strlen($tag) !== 16) {
        throw new ApiError(500, '数据加密失败');
    }
    $outer = [
        'v'   => 1,
        'iv'  => b64uEncode($iv),
        'ct'  => b64uEncode($cipher),
        'tag' => b64uEncode($tag),
    ];
    $json = json_encode($outer, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new ApiError(500, '数据编码失败');
    }
    return $json;
}

function decryptData(string $path): ?array
{
    global $APP_KEY;
    $outer = readJsonFile($path);
    if (!is_array($outer) || ($outer['v'] ?? null) !== 1
        || !is_string($outer['iv'] ?? null) || !is_string($outer['ct'] ?? null) || !is_string($outer['tag'] ?? null)) {
        return null;
    }
    try {
        $iv = b64uDecode($outer['iv']);
        $ct = b64uDecode($outer['ct']);
        $tag = b64uDecode($outer['tag']);
    } catch (Throwable $e) {
        return null;
    }
    if (strlen($iv) !== 12 || strlen($tag) !== 16 || $ct === '') {
        return null;
    }
    $plain = openssl_decrypt($ct, 'aes-256-gcm', $APP_KEY, OPENSSL_RAW_DATA, $iv, $tag);
    if ($plain === false) {
        return null;
    }
    $data = json_decode($plain, true);
    return is_array($data) ? $data : null;
}

function encryptRoom(array $room): string
{
    return encryptData($room);
}

function decryptRoom(string $path): ?array
{
    $room = decryptData($path);
    if ($room === null) {
        return null;
    }
    foreach (['id', 'secret', 'name', 'join_url'] as $field) {
        if (!is_string($room[$field] ?? null)) {
            return null;
        }
    }
    foreach (['players', 'last_seen'] as $field) {
        if (!is_int($room[$field] ?? null)) {
            return null;
        }
    }
    if (!is_array($room['nonces'] ?? null)) {
        $room['nonces'] = [];
    }
    // 兼容旧记录：缺失字段按未隐藏处理。
    $room['hidden'] = ($room['hidden'] ?? false) === true;
    $room['hidden_at'] = is_int($room['hidden_at'] ?? null) ? $room['hidden_at'] : 0;
    return $room;
}

/* ------------------------------------------------------------------ 举报数据（加密） */

function reportPath(string $id): string
{
    return dataDir() . '/.ugc_report_' . $id . '.json';
}

/** @return array<string,string> id => path */
function listReportFiles(): array
{
    $entries = @scandir(dataDir());
    $out = [];
    if ($entries === false) {
        return $out;
    }
    foreach ($entries as $entry) {
        if (preg_match('/^\.ugc_report_([A-Za-z0-9_-]{16,64})\.json$/D', $entry, $m) !== 1) {
            continue;
        }
        $path = dataDir() . '/' . $entry;
        if (is_file($path)) {
            $out[$m[1]] = $path;
        }
    }
    return $out;
}

/** 与限流一致：只落盘 app_key 加盐的 IP 哈希，绝不写明文 IP 或举报理由。 */
function reporterHash(): string
{
    global $APP_KEY;
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        $ip = 'invalid';
    }
    return hash('sha256', $APP_KEY . "\x00" . $ip . "\x00" . 'report');
}

/** @return array<string,int> 举报者哈希 => 时间戳 */
function readReportMap(string $path): array
{
    $data = decryptData($path);
    if ($data === null || ($data['v'] ?? null) !== 1 || !is_array($data['reports'] ?? null)) {
        return [];
    }
    $out = [];
    foreach ($data['reports'] as $hash => $ts) {
        if (!is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1 || !is_int($ts)) {
            continue;
        }
        $out[$hash] = $ts;
    }
    return $out;
}

/** @param array<string,int> $reports */
function writeReportMap(string $path, array $reports): void
{
    atomicWrite($path, encryptData(['v' => 1, 'reports' => $reports]));
}

function pruneExpiredRooms(): void
{
    global $CONFIG;
    withLock('rooms', static function () use ($CONFIG): void {
        $now = time();
        $ttl = $CONFIG['ttl'];
        foreach (listRoomFiles() as $path) {
            clearstatcache(true, $path);
            $mtime = @filemtime($path);
            if ($mtime === false || $now - $mtime > $ttl) {
                @unlink($path);
            }
        }
        // 限流文件同样惰性清理，避免长期运行后无限堆积。
        $maxWindow = 1;
        foreach ($CONFIG['limits'] as $rule) {
            $maxWindow = max($maxWindow, (int)$rule['window']);
        }
        $entries = @scandir(dataDir());
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if (preg_match('/^\.ugc_rl_[A-Za-z0-9]+\.json$/D', $entry) !== 1) {
                    continue;
                }
                $path = dataDir() . '/' . $entry;
                clearstatcache(true, $path);
                $mtime = @filemtime($path);
                if ($mtime === false || $now - $mtime > $maxWindow + 60) {
                    @unlink($path);
                }
            }
        }

        // 清理上次异常退出残留的临时文件，以及旧版本留下的按 IP/动作命名的锁文件。
        // 当前版本只使用唯一的 .ugc_lock_global.lock，不会删除它。
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if (preg_match('/^\.tmp_[A-Za-z0-9]+$/D', $entry) !== 1
                    && preg_match('/^\.ugc_lock_[0-9a-f]{64}\.lock$/D', $entry) !== 1) {
                    continue;
                }
                $path = dataDir() . '/' . $entry;
                clearstatcache(true, $path);
                $mtime = @filemtime($path);
                if ($mtime === false || $now - $mtime > 600) {
                    @unlink($path);
                }
            }
        }

        // 举报记录惰性清理：只保留 24 小时内的举报；不足 5 条时解除房间隐藏。
        foreach (listReportFiles() as $id => $path) {
            $roomFile = roomPath($id);
            if (!is_file($roomFile)) {
                // 房间已过期/删除，举报记录不再有意义。
                @unlink($path);
                continue;
            }
            $reports = readReportMap($path);
            $kept = [];
            foreach ($reports as $hash => $ts) {
                if ($ts > $now - 86400) {
                    $kept[$hash] = $ts;
                }
            }
            $pruned = count($kept) !== count($reports);
            if ($pruned) {
                if ($kept === []) {
                    @unlink($path);
                } else {
                    writeReportMap($path, $kept);
                }
            }
            $room = decryptRoom($roomFile);
            if ($room === null || ($room['id'] ?? '') !== $id) {
                continue;
            }
            if (count($kept) >= 5) {
                // 兜底：确保达到阈值的房间始终处于隐藏状态。
                if ($room['hidden'] !== true) {
                    $room['hidden'] = true;
                    $room['hidden_at'] = $now;
                    $mtime = @filemtime($roomFile);
                    atomicWrite($roomFile, encryptRoom($room), $mtime === false ? null : $mtime);
                }
                continue;
            }
            // 只有确实清理掉过期举报、且剩余不足 5 条时才解除隐藏。
            if (!$pruned || $room['hidden'] !== true) {
                continue;
            }
            $room['hidden'] = false;
            $room['hidden_at'] = 0;
            $mtime = @filemtime($roomFile);
            atomicWrite($roomFile, encryptRoom($room), $mtime === false ? null : $mtime);
        }
    });
}

/* ------------------------------------------------------------------ 限流（仅存哈希 IP） */

function enforceRateLimit(string $action): void
{
    global $CONFIG, $APP_KEY;
    $rule = $CONFIG['limits'][$action] ?? null;
    if (!is_array($rule)) {
        return;
    }
    $limit = (int)$rule['limit'];
    $window = (int)$rule['window'];

    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        $ip = 'invalid';
    }
    // 只写哈希，绝不写入明文 IP。app_key 作为盐。
    // 一个 IP 只对应一个文件，文件内按动作分别计数，避免每个动作都产生一个文件。
    $hash = hash('sha256', $APP_KEY . "\x00" . $ip);
    $path = dataDir() . '/.ugc_rl_' . $hash . '.json';
    $now = time();

    $allowed = withLock('rl_' . $hash, static function () use ($path, $action, $limit, $window, $now): bool {
        $state = readJsonFile($path);
        if (!is_array($state) || ($state['v'] ?? null) !== 1 || !is_array($state['actions'] ?? null)) {
            $state = ['v' => 1, 'actions' => []];
        }
        $current = $state['actions'][$action] ?? null;
        if (!is_array($current) || !is_int($current['start'] ?? null) || !is_int($current['count'] ?? null)) {
            $current = ['start' => $now, 'count' => 0];
        }
        if ($now < $current['start'] || $now - $current['start'] >= $window) {
            $current = ['start' => $now, 'count' => 0];
        }
        if ($current['count'] >= $limit) {
            return false;
        }
        $current['count']++;
        $state['actions'][$action] = $current;
        atomicWrite($path, (string)json_encode($state));
        return true;
    });

    if (!$allowed) {
        throw new ApiError(429, '请求过于频繁，请稍后再试');
    }
}

/* ------------------------------------------------------------------ 请求校验 */

function requirePlainString(array $data, string $key, int $min, int $max): string
{
    if (!array_key_exists($key, $data) || !is_string($data[$key])) {
        throw new ApiError(400, $key . ' 格式无效');
    }
    $value = $data[$key];
    $len = strlen($value);
    if ($len < $min || $len > $max) {
        throw new ApiError(400, $key . ' 长度无效');
    }
    return $value;
}

function requireTextString(array $data, string $key, int $min, int $max, bool $noWhitespace): string
{
    $value = requirePlainString($data, $key, $min, $max);
    if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
        throw new ApiError(400, $key . ' 含有非法控制字符');
    }
    if ($noWhitespace && preg_match('/\s/', $value) === 1) {
        throw new ApiError(400, $key . ' 不能包含空白字符');
    }
    return $value;
}

function requireIntField(array $data, string $key, int $min, int $max): int
{
    if (!array_key_exists($key, $data) || !is_int($data[$key])
        || $data[$key] < $min || $data[$key] > $max) {
        throw new ApiError(400, $key . ' 格式无效');
    }
    return $data[$key];
}

function readJsonBody(): array
{
    global $CONFIG;
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'POST' && $method !== 'DELETE') {
        return [];
    }

    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    $parts = explode(';', $contentType);
    if (strtolower(trim($parts[0])) !== 'application/json') {
        throw new ApiError(415, '仅支持 application/json 请求');
    }
    foreach (array_slice($parts, 1) as $param) {
        $kv = explode('=', trim($param), 2);
        if (strtolower(trim($kv[0])) === 'charset'
            && isset($kv[1])
            && strtolower(trim($kv[1], " \t\r\n\"")) !== 'utf-8') {
            throw new ApiError(415, '仅支持 UTF-8 编码');
        }
    }

    $max = $CONFIG['max_body_bytes'];
    $declared = $_SERVER['CONTENT_LENGTH'] ?? null;
    if (is_string($declared) && ctype_digit($declared) && (int)$declared > $max) {
        throw new ApiError(413, '请求体过大');
    }
    $raw = @file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false) {
        throw new ApiError(400, '无法读取请求体');
    }
    if (strlen($raw) > $max) {
        throw new ApiError(413, '请求体过大');
    }
    if (trim($raw) === '') {
        throw new ApiError(400, '请求体不能为空');
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new ApiError(400, 'JSON 格式无效');
    }
    if (!is_array($data)) {
        throw new ApiError(400, 'JSON 根节点必须是对象');
    }
    if ($data !== [] && array_keys($data) === range(0, count($data) - 1)) {
        throw new ApiError(400, 'JSON 根节点必须是对象');
    }
    return $data;
}

/** @return array{0:int,1:string,2:string} */
function parseSignedFields(array $body): array
{
    $ts = requireIntField($body, 'ts', 0, PHP_INT_MAX);
    $nonce = requirePlainString($body, 'nonce', 8, 64);
    $sig = requirePlainString($body, 'sig', 43, 43);
    if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $sig) !== 1) {
        throw new ApiError(400, 'sig 格式无效');
    }
    return [$ts, $nonce, $sig];
}

function verifyAndConsumeNonce(array &$room, string $id, int $ts, string $nonce, string $sig): void
{
    $now = time();
    $diff = $now - $ts;
    if ($diff > 60 || $diff < -60) {
        throw new ApiError(400, '时间戳超出允许范围');
    }
    $expected = b64uEncode(hash_hmac('sha256', $id . '|' . $ts . '|' . $nonce, $room['secret'], true));
    if (!hash_equals($expected, $sig)) {
        throw new ApiError(401, '签名无效');
    }
    if (isset($room['nonces'][$nonce])) {
        throw new ApiError(400, 'nonce 已使用');
    }

    $clean = [];
    foreach ($room['nonces'] as $key => $savedTs) {
        if (is_int($savedTs) && abs($now - $savedTs) <= 120) {
            $clean[$key] = $savedTs;
        }
    }
    if (count($clean) >= 128) {
        uasort($clean, static function ($a, $b) {
            return $a <=> $b;
        });
        $clean = array_slice($clean, -127, null, true);
    }
    $clean[$nonce] = $ts;
    $room['nonces'] = $clean;
}

/* ------------------------------------------------------------------ 接口实现 */

function handleHealth(): array
{
    return ['ok' => true, 'time' => time()];
}

function handlePublish(array $body): array
{
    global $CONFIG;
    enforceRateLimit('publish');

    $name = requireTextString($body, 'name', 1, 40, false);
    $players = requireIntField($body, 'players', 1, 64);
    $joinUrl = requireTextString($body, 'join_url', 8, 512, true);
    $version = requirePlainString($body, 'version', 0, 64);

    return withLock('rooms', static function () use ($CONFIG, $name, $players, $joinUrl, $version): array {
        if (count(listRoomFiles()) >= $CONFIG['max_rooms']) {
            throw new ApiError(503, '房间数量已达上限');
        }
        // Prefix avoids colliding with the reserved rl_/lock_ file namespaces.
        $id = 'room_' . b64uEncode(random_bytes(18));
        $secret = b64uEncode(random_bytes(32));
        $room = [
            'v'             => 1,
            'id'            => $id,
            'secret'        => $secret,
            'name'          => $name,
            'players'       => $players,
            'join_url'      => $joinUrl,
            'version'       => $version,
            'last_seen'     => time(),
            'claim_hash'    => null,
            'claim_expires' => 0,
            'nonces'        => [],
            'hidden'        => false,
            'hidden_at'     => 0,
        ];
        atomicWrite(roomPath($id), encryptRoom($room));
        return ['id' => $id, 'secret' => $secret, 'expires_in' => $CONFIG['ttl']];
    });
}

function handleHeartbeat(string $id, array $body): array
{
    global $CONFIG;
    enforceRateLimit('heartbeat');

    $players = requireIntField($body, 'players', 1, 64);
    list($ts, $nonce, $sig) = parseSignedFields($body);

    return withLock('rooms', static function () use ($CONFIG, $id, $players, $ts, $nonce, $sig): array {
        $path = roomPath($id);
        if (!is_file($path)) {
            throw new ApiError(404, '房间不存在或已过期');
        }
        $room = decryptRoom($path);
        if ($room === null || ($room['id'] ?? '') !== $id) {
            throw new ApiError(500, '房间数据无法读取');
        }
        verifyAndConsumeNonce($room, $id, $ts, $nonce, $sig);
        $room['players'] = $players;
        $room['last_seen'] = time();
        atomicWrite($path, encryptRoom($room));
        return ['ok' => true, 'expires_in' => $CONFIG['ttl']];
    });
}

function handleDelete(string $id, array $body): array
{
    enforceRateLimit('delete');
    list($ts, $nonce, $sig) = parseSignedFields($body);

    return withLock('rooms', static function () use ($id, $ts, $nonce, $sig): array {
        $path = roomPath($id);
        if (!is_file($path)) {
            throw new ApiError(404, '房间不存在或已过期');
        }
        $room = decryptRoom($path);
        if ($room === null || ($room['id'] ?? '') !== $id) {
            throw new ApiError(500, '房间数据无法读取');
        }
        verifyAndConsumeNonce($room, $id, $ts, $nonce, $sig);
        @unlink($path);
        return ['ok' => true];
    });
}

function handleList(): array
{
    global $APP_KEY;
    enforceRateLimit('list');

    return withLock('rooms', static function () use ($APP_KEY): array {
        $now = time();
        $result = [];
        foreach (listRoomFiles() as $id => $path) {
            $room = decryptRoom($path);
            if ($room === null || ($room['id'] ?? '') !== $id) {
                @unlink($path);
                continue;
            }
            // 隐藏只影响列表：跳过生成令牌与写文件，房间文件仍保留供心跳/删除/领取使用。
            if ($room['hidden'] === true) {
                continue;
            }
            $token = b64uEncode(random_bytes(32));
            $room['claim_hash'] = hash('sha256', $APP_KEY . "\x00" . $token);
            $room['claim_expires'] = $now + 30;
            $mtime = @filemtime($path);
            atomicWrite($path, encryptRoom($room), $mtime === false ? null : $mtime);
            $result[] = [
                'id'          => $id,
                'name'        => (string)$room['name'],
                'players'     => (int)$room['players'],
                'claim_token' => $token,
                'age'         => max(0, $now - (int)$room['last_seen']),
            ];
        }
        return ['rooms' => $result];
    });
}

function handleClaim(string $id, array $body): array
{
    global $APP_KEY;
    enforceRateLimit('claim');

    $token = requirePlainString($body, 'claim_token', 8, 128);
    if (preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $token) !== 1) {
        throw new ApiError(400, 'claim_token 格式无效');
    }

    return withLock('rooms', static function () use ($APP_KEY, $id, $token): array {
        $path = roomPath($id);
        if (!is_file($path)) {
            throw new ApiError(404, '房间不存在或已过期');
        }
        $room = decryptRoom($path);
        if ($room === null || ($room['id'] ?? '') !== $id) {
            throw new ApiError(500, '房间数据无法读取');
        }
        $expected = hash('sha256', $APP_KEY . "\x00" . $token);
        $stored = $room['claim_hash'] ?? null;
        $expires = (int)($room['claim_expires'] ?? 0);
        if (!is_string($stored) || $stored === '' || $expires < time()
            || !hash_equals($stored, $expected)) {
            throw new ApiError(400, '领取令牌无效或已过期');
        }
        $joinUrl = (string)$room['join_url'];
        $room['claim_hash'] = null;
        $room['claim_expires'] = 0;
        $mtime = @filemtime($path);
        atomicWrite($path, encryptRoom($room), $mtime === false ? null : $mtime);
        return ['join_url' => $joinUrl];
    });
}

function handleReport(string $id, array $body): array
{
    enforceRateLimit('report');
    // reason 仅作输入校验：举报文件只保存哈希 IP 与时间戳，不保存理由内容。
    if (array_key_exists('reason', $body)) {
        requireTextString($body, 'reason', 0, 80, false);
    }

    return withLock('rooms', static function () use ($id): array {
        $path = roomPath($id);
        if (!is_file($path)) {
            throw new ApiError(404, '房间不存在或已过期');
        }
        $room = decryptRoom($path);
        if ($room === null || ($room['id'] ?? '') !== $id) {
            throw new ApiError(500, '房间数据无法读取');
        }

        $now = time();
        $reportPath = reportPath($id);
        $reports = [];
        foreach (readReportMap($reportPath) as $hash => $ts) {
            if ($ts > $now - 86400) {
                $reports[$hash] = $ts;
            }
        }
        $hash = reporterHash();
        if (isset($reports[$hash])) {
            return ['ok' => true, 'duplicate' => true];
        }
        $reports[$hash] = $now;
        writeReportMap($reportPath, $reports);

        // 5 个不同 IP / 24 小时：仅隐藏列表展示，房间文件、心跳、删除、领取保持可用。
        if (count($reports) >= 5 && $room['hidden'] !== true) {
            $room['hidden'] = true;
            $room['hidden_at'] = $now;
            $mtime = @filemtime($path);
            atomicWrite($path, encryptRoom($room), $mtime === false ? null : $mtime);
        }
        return ['ok' => true];
    });
}

/* ------------------------------------------------------------------ 路由 */

function requestSegments(): array
{
    $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path)) {
        $path = '/';
    }
    $script = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '';
    if ($script !== '' && strpos($path, $script) === 0) {
        // 形式一：/index.php/rooms（未使用重写时）
        $path = substr($path, strlen($script));
    } elseif ($script !== '') {
        // 形式二：子目录部署 /community-php-server/rooms，SCRIPT_NAME 为 /community-php-server/index.php
        $base = str_replace('\\', '/', dirname($script));
        if ($base !== '.' && $base !== '/' && $base !== '') {
            $base = rtrim($base, '/');
            if ($path === $base) {
                $path = '';
            } elseif (strpos($path, $base . '/') === 0) {
                $path = substr($path, strlen($base) + 1);
            }
        }
    }
    $path = trim($path, '/');
    if ($path === '') {
        return [];
    }
    $segments = explode('/', $path);
    foreach ($segments as &$segment) {
        $segment = rawurldecode($segment);
    }
    unset($segment);
    return $segments;
}

function methodNotAllowed(array $allow): void
{
    header('Allow: ' . implode(', ', $allow), true, 405);
    throw new ApiError(405, '请求方法不被允许');
}

function runHTTP(): void
{
    global $CONFIG, $APP_KEY;
    try {
        sendSecurityHeaders();
        $CONFIG = loadConfig();
        $APP_KEY = (string)$CONFIG['_key'];
        $isHttps = detectHttps($CONFIG);
        if ($isHttps) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
        if (!$isHttps && !$CONFIG['allow_http']) {
            throw new ApiError(403, '请通过 HTTPS 访问本服务');
        }

        // 每个请求都惰性清理过期房间（mtime + TTL）、限流计数与 24 小时前的举报。
        pruneExpiredRooms();

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $segments = requestSegments();
        $body = readJsonBody();

        if ($segments === ['health']) {
            if ($method !== 'GET') {
                methodNotAllowed(['GET']);
            }
            sendJson(200, handleHealth());
        }

        if ($segments === ['rooms']) {
            if ($method === 'GET') {
                sendJson(200, handleList());
            }
            if ($method === 'POST') {
                sendJson(200, handlePublish($body));
            }
            methodNotAllowed(['GET', 'POST']);
        }

        if (count($segments) === 2 && $segments[0] === 'rooms' && validRoomId($segments[1])) {
            if ($method === 'DELETE') {
                sendJson(200, handleDelete($segments[1], $body));
            }
            methodNotAllowed(['DELETE']);
        }

        if (count($segments) === 3 && $segments[0] === 'rooms' && validRoomId($segments[1])) {
            $id = $segments[1];
            if ($segments[2] === 'heartbeat') {
                if ($method !== 'POST') {
                    methodNotAllowed(['POST']);
                }
                sendJson(200, handleHeartbeat($id, $body));
            }
            if ($segments[2] === 'claim') {
                if ($method !== 'POST') {
                    methodNotAllowed(['POST']);
                }
                sendJson(200, handleClaim($id, $body));
            }
            if ($segments[2] === 'report') {
                if ($method !== 'POST') {
                    methodNotAllowed(['POST']);
                }
                sendJson(200, handleReport($id, $body));
            }
        }

        throw new ApiError(404, '接口不存在');
    } catch (ApiError $e) {
        sendJson($e->status, ['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        // 不记录请求体，也不暴露内部路径或异常详情。
        sendJson(500, ['error' => '服务器内部错误']);
    }
}

if (!defined('UGC_NO_HTTP')) {
    runHTTP();
}
