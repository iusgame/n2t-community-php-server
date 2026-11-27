<?php
declare(strict_types=1);

/**
 * 过期数据清理入口（供 cron 调用，不处理 HTTP 请求）。
 *
 * 用法：php -d display_errors=0 /path/to/community/cleanup.php
 * 建议 cron：*/5 * * * * php -d display_errors=0 /path/to/community/cleanup.php >/dev/null 2>&1
 *
 * HTTP 请求本身也会惰性清理；此脚本保证没有访客时仍会定期清理。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('UGC_NO_HTTP', true);
require __DIR__ . '/index.php';

global $CONFIG, $APP_KEY;
$CONFIG = loadConfig();
$APP_KEY = (string)$CONFIG['_key'];
pruneExpiredRooms();

echo "ok\n";
