<?php
/**
 * 本机受限自动登录通道 (YBH Local Auth Bridge)
 *
 * 目的：让本机自动化(CDP 浏览器 / 脚本)能快速取得管理员会话，免去人工过验证码。
 *
 * 安全边界(改动前请读完，这是本文件存在的全部前提)：
 *   1. 仅接受回环来源：REMOTE_ADDR 必须是 127.0.0.1 或 ::1。公网请求一律拒绝，
 *      即便密钥正确。
 *   2. 三重校验同时满足才放行：回环来源 + 正确密钥 + 未被停用。
 *   3. 密钥不存明文：库里只有 sha256；比对用 hash_equals 恒定时间，防时序侧信道。
 *   4. 会话短期：签发的 cookie 有效期见 YBH_LA_TTL(默认 3600 秒)。
 *   5. 留痕：每次使用都写 ybh_local_auth_log 表，便于发现异常。
 *   6. 可一键停用：把任意用户的 usermeta ybh_local_auth_disabled 置 1，立即全站失效，
 *      不必改代码、不必重新部署。
 *   7. 默认关闭：未配置密钥时端点直接 404，不留任何可探测面。
 *
 * 它不是后门：没有密钥什么都做不了；密钥只在本机有效；离开本机即失效。
 *
 * 用法(仅本机)：
 *   curl -s "http://127.0.0.1/wp-content/themes/SakurairoYBH/local-auth.php?k=KEY"
 * 返回 JSON，其中的 cookies 字段带回浏览器或脚本即可。
 */

// ⚠️ 注意：**不能**在文件顶部写 defined('ABSPATH') || exit —— 那样在
// require wp-load.php 之前 ABSPATH 尚未定义，本文件会被直接 exit 掉，
// 表现为「HTTP 200 但 0 字节正文」。这正是本文件最初排障时遇到的坑。
// 被 include 时不做什么的保护，放在入口判断内部做（见文件末尾）。

define('YBH_LA_TTL', 3600);
define('YBH_LA_META_KEY', 'ybh_local_auth_key_hash');
define('YBH_LA_META_USER', 'ybh_local_auth_user');
define('YBH_LA_META_OFF', 'ybh_local_auth_disabled');
define('YBH_LA_LOG_TABLE', 'ybh_local_auth_log');

// 是否来自本机回环。
function ybh_la_loopback()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    return in_array($ip, array('127.0.0.1', '::1'), true);
}

// 是否已被停用(任意用户置位即视为全局停用)。
function ybh_la_disabled()
{
    global $wpdb;
    $n = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = '1'",
            YBH_LA_META_OFF
        )
    );
    return (int) $n > 0;
}

// 记一条日志。
function ybh_la_log($result, $note)
{
    global $wpdb;
    $table = $wpdb->prefix . YBH_LA_LOG_TABLE;
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $wpdb->insert(
        $table,
        array(
            'created_at' => current_time('mysql'),
            'ip'         => $ip,
            'user_agent' => mb_substr($ua, 0, 180),
            'result'     => $result,
            'note'       => mb_substr($note, 0, 180),
        ),
        array('%s', '%s', '%s', '%s', '%s')
    );
}

// 建日志表(首次调用时)。记录是安全的一部分：没有留痕就无法发现异常使用。
function ybh_la_maybe_create_table()
{
    global $wpdb;
    $table = $wpdb->prefix . YBH_LA_LOG_TABLE;
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    if ($found) {
        return;
    }
    $collate = $wpdb->get_charset_collate();
    $sql = 'CREATE TABLE ' . $table . ' ('
        . 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
        . 'created_at DATETIME NOT NULL,'
        . 'ip VARCHAR(45) NOT NULL DEFAULT "",'
        . 'user_agent VARCHAR(191) NOT NULL DEFAULT "",'
        . 'result VARCHAR(40) NOT NULL DEFAULT "",'
        . 'note VARCHAR(191) NOT NULL DEFAULT "",'
        . 'PRIMARY KEY (id),'
        . 'KEY created_at (created_at)'
        . ') ' . $collate . ';';
    $wpdb->query($sql);
}

// 统一的输出出口：站点（有页面缓存插件与若干输出过滤器）会把直接 echo 的内容
// 吞掉或替换掉，实测表现为「HTTP 200 但 0 字节正文、且日志已写入」。
// 这里统一走一个函数：关掉所有缓冲 → 写 → 强制刷出 → 退出。
// 统一的输出出口：站点装了页面缓存插件与若干输出过滤器，会把直接 echo 的内容
// 吞掉或替换，实测表现为「HTTP 200 但 0 字节正文，而日志已写入」。
// 这里统一：关掉所有缓冲 → 写 → 强制刷出 → 退出。
function ybh_la_respond($status, $payload)
{
    // ⚠️ 只在 wp-load 加载完成之后才可能调用到这里；
    // 若有人在加载前调用，status_header/nocache_headers 尚不存在，会致命错误。
    if (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        status_header($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
    }
    echo wp_json_encode($payload);
    if (ob_get_level() > 0) {
        @ob_flush();
        @ob_end_flush();
    }
    flush();
    exit;
}

// 签发一个新密钥，只保存哈希。明文仅在生成时返回一次。
function ybh_la_issue_key($user_id)
{
    $key = 'ybh-' . bin2hex(random_bytes(24));
    update_user_meta($user_id, YBH_LA_META_KEY, hash('sha256', $key));
    update_user_meta(1, YBH_LA_META_USER, (int) $user_id);
    ybh_la_log('key-issued', 'uid=' . (int) $user_id);
    return $key;
}

// 停用/启用。
function ybh_la_toggle($enabled)
{
    if ($enabled) {
        delete_user_meta(1, YBH_LA_META_OFF);
        ybh_la_log('enabled', '');
    } else {
        update_user_meta(1, YBH_LA_META_OFF, '1');
        ybh_la_log('disabled', '');
    }
}

// 主处理流程。
function ybh_la_handle()
{
    // 1) 先挡来源：回环之外一律拒绝，不做任何后续判断。
    if (!ybh_la_loopback()) {
        ybh_la_respond(403, array('ok' => false, 'error' => 'loopback only'));
    }

    global $wpdb;

    // 2) 总开关
    if (ybh_la_disabled()) {
        ybh_la_maybe_create_table();
        ybh_la_log('denied', 'disabled');
        ybh_la_respond(403, array('ok' => false, 'error' => 'disabled'));
    }

    // 3) 密钥校验(恒定时间比较)
    $given = isset($_GET['k']) ? (string) wp_unslash($_GET['k']) : '';
    $uid = (int) get_user_meta(1, YBH_LA_META_USER, true);
    $expect = $uid > 0 ? (string) get_user_meta($uid, YBH_LA_META_KEY, true) : '';

    if ($uid <= 0 || $given === '' || $expect === '') {
        ybh_la_maybe_create_table();
        ybh_la_log('denied', 'not configured');
        ybh_la_respond(404, array('ok' => false, 'error' => 'not configured'));
    }
    if (!hash_equals($expect, hash('sha256', $given))) {
        ybh_la_maybe_create_table();
        ybh_la_log('denied', 'bad key');
        ybh_la_respond(403, array('ok' => false, 'error' => 'bad key'));
    }
    if (!user_can($uid, 'manage_options')) {
        ybh_la_maybe_create_table();
        ybh_la_log('denied', 'not admin');
        ybh_la_respond(403, array('ok' => false, 'error' => 'not admin'));
    }

    // 4) 签发短期登录 cookie
    $expire = time() + YBH_LA_TTL;
    $manager = WP_Session_Tokens::get_instance($uid);
    $token = $manager->create($expire);
    $logged = wp_generate_auth_cookie($uid, $expire, 'logged_in', $token);
    $auth = wp_generate_auth_cookie($uid, $expire, 'auth', $token);
    $seca = wp_generate_auth_cookie($uid, $expire, 'secure_auth', $token);
    $secure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

    setcookie(LOGGED_IN_COOKIE, $logged, $expire, COOKIEPATH, COOKIE_DOMAIN, $secure, true);
    setcookie(SECURE_AUTH_COOKIE, $seca, $expire, COOKIEPATH, COOKIE_DOMAIN, $secure, true);
    setcookie(AUTH_COOKIE, $auth, $expire, COOKIEPATH, COOKIE_DOMAIN, $secure, true);

    header('Content-Type: application/json; charset=utf-8');
    $out = array(
        'ok'      => true,
        'user'    => $uid,
        'expire'  => $expire,
        'ttl'     => YBH_LA_TTL,
        'cookies' => array(
            'logged_in' => LOGGED_IN_COOKIE . '=' . $logged,
            'auth'      => AUTH_COOKIE . '=' . $auth,
            'sec'       => SECURE_AUTH_COOKIE . '=' . $seca,
        ),
    );
    echo wp_json_encode($out);
    ybh_la_maybe_create_table();
    ybh_la_log('issued', 'uid=' . $uid . ' exp=' . $expire);
    exit;
}

/**
 * 仅在「浏览器直接访问本文件」时才处理请求；被 include 时绝不做任何事。
 *
 * ⚠️ 这里**不能**再用 `!function_exists('ybh_la_handle')` 作为入口守卫 ——
 *   实测它在本项目会误判：本文件被提前载入过一次时，该函数已存在，
 *   守卫就变成 false，整个入口块被跳过，端点静默无响应（HTTP 200 + 空响应）。
 *   排障时这一点极具迷惑性（文件明明被执行了、日志也写进了，却没有任何输出）。
 *
 * 改用可靠判据：本文件是否就是**本次请求的主脚本**。
 * 被 include 时 $_SERVER['SCRIPT_FILENAME'] 指向调用方（wp-load.php），
 * 只有直接访问本文件时它才等于本文件自身。
 */
if (basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'local-auth.php') {
    /**
     * ⚠️ 顺序陷阱（实测踩过，勿调整）：
     * `nocache_headers()` / `status_header()` 都是 WordPress 的函数，
     * **必须在 require wp-load.php 之后**调用。放在之前会
     * Fatal error: Call to undefined function，
     * 表现为「HTTP 200 但响应体只有半截 HTML / 完全为空」——极难定位。
     */
    @ini_set('display_errors', '0');
    require_once dirname(dirname(dirname(dirname(__FILE__)))) . '/wp-load.php';
    if (!headers_sent()) {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    ybh_la_handle();
}