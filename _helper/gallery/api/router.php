<?php
/**
 * YBH 图集 API v1 · 单文件路由（api.yibianhui.cn）
 *
 * ⚠️ 2026-10-30 图库整体搬迁：图片与索引**都已落在本站**，本文件不再指向主站。
 *
 * 设计要点
 *  - **自持图片与索引**：图片在 `<站点根>/iro_gallery/img/...`，索引在
 *    `<站点根>/iro_gallery/imglist.json`（由 /www/ybh-bin/gallery-index.php 扫描真实文件生成）。
 *    图片 URL 一律是 `https://api.yibianhui.cn` + 索引里的相对路径 —— 与静态资源的公开
 *    路径**完全一致**，所以既能给调用方直接加载，也能让 CDN 正常缓存。
 *  - **卡片变体不靠猜**：索引里多一个 `cards` 集合，登记真正存在 `-card.webp` 的条目。
 *    旧版是按后缀推导后**直接发**，遇到历史遗留没有 card 的图就 404；现在只发登记过的，
 *    其余自动退回大图。
 *  - 失败安全：索引缺失/损坏时返回 503 + 明确的 `error`，**不猜、不返回空数组**。
 *  - 限流在 nginx（per-IP + per-server 双层），本文件不重复实现。
 *
 * 端点：/v1/health /v1/random /v1/image /v1/image/{key} /v1/items /v1/items/{key}
 *       /v1/categories /v1/index.json /v1/thumb /legacy/rand-cover.php /rand-cover.php
 *
 * @package YBH-API
 */

declare(strict_types=1);

const YBH_API_VERSION  = '1.3.0';
const YBH_API_ROOT     = '/www/wwwroot/api.yibianhui.cn';
const YBH_GALLERY_ROOT = YBH_API_ROOT . '/iro_gallery';
const YBH_INDEX_FILE   = YBH_GALLERY_ROOT . '/imglist.json';
/** 图片公开基址：图片已在本站，与索引里的 `/iro_gallery/...` 直接拼接 */
const YBH_IMAGE_BASE   = 'https://yibianhui-images.oss-cn-beijing.aliyuncs.com';
const YBH_MAX_N        = 60;
const YBH_MAX_PER_PAGE = 500;

/* ------------------------------------------------------------------ 工具 */

function ybh_json(int $status, array $payload, array $headers = array()): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-YBH-API-Version: ' . YBH_API_VERSION);
    foreach ($headers as $k => $v) {
        // 两种写法都支持：['Cache-Control: no-store'] 与 ['Cache-Control' => 'no-store']。
        // ⚠️ 曾写成 `header($k . ': ' . $v)`：传入列表时 $k 是 0/1/2，于是发出一个**名为 "0" 的头**，
        //    而真正的 Cache-Control 从未生效（/v1/random 的 no-store 直接失效）——
        //    响应头看起来"有几行"所以肉眼很容易放过。
        header(is_int($k) ? (string) $v : $k . ': ' . $v);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ybh_fail(int $status, string $code, string $msg): void
{
    ybh_json($status, array('ok' => false, 'error' => $code, 'message' => $msg));
}

/** 供 /v1 与 /legacy 复用：加 CORS 与缓存头 */
function ybh_cors(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, If-None-Match');
    header('Access-Control-Max-Age: 86400');
    header('Vary: Origin, Accept-Encoding');
}

/**
 * 逐段 rawurlencode（幂等）：图库分类名是中文（杂图 / 风景现实…），
 * Location 头必须是纯 ASCII（RFC 7230），否则 Flutter/Dart 的 HttpClient 会直接失败。
 */
function ybh_encode_path(string $path): string
{
    $out = array();
    foreach (explode('/', $path) as $seg) {
        $out[] = rawurlencode(rawurldecode($seg));
    }
    return implode('/', $out);
}

/** 索引里的相对路径 → 绝对图片 URL */
function ybh_abs(string $rel, bool $card): string
{
    $p = $card ? ybh_card_of($rel) : $rel;
    return YBH_IMAGE_BASE . ybh_encode_path($p);
}

/** 大图路径 → 卡片变体路径（只改后缀，是否真有文件由 cards 集合决定） */
function ybh_card_of(string $rel): string
{
    return (string) preg_replace('/(\.[a-z0-9]{2,5})$/i', '-card$1', $rel, 1);
}

/**
 * 载入并展开索引。
 *
 * @return array{items:array<int,array<string,mixed>>,cards:array<string,bool>,mtime:int,raw:array<string,mixed>}
 */
function ybh_index(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!is_readable(YBH_INDEX_FILE)) {
        ybh_fail(503, 'index_missing', '索引不存在（/www/ybh-bin/gallery-index.php 未运行？）');
    }
    $raw = json_decode((string) file_get_contents(YBH_INDEX_FILE), true);
    if (!is_array($raw) || (!isset($raw['long']) && !isset($raw['wide']))) {
        ybh_fail(503, 'index_invalid', '索引结构不合法');
    }
    $cards = array();
    foreach ((array) ($raw['cards'] ?? array()) as $c) {
        if (is_string($c)) {
            $cards[$c] = true;
        }
    }
    $items = array();
    foreach (array('wide' => 'wide', 'long' => 'long') as $bucket => $_) {
        foreach ((array) ($raw[$bucket] ?? array()) as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            // /iro_gallery/img/<分类>/<id>.webp
            if (!preg_match('#^/iro_gallery/img/([^/]+)/(.+?)\.webp$#u', $path, $m)) {
                continue;
            }
            $items[] = array(
                'key'         => $m[2],
                'category'    => $m[1],
                'orientation' => $bucket,
                'path'        => $path,
                'has_card'    => isset($cards[$path]),
                'url'         => ybh_abs($path, false),
                'card_url'    => ybh_abs($path, true),
            );
        }
    }
    $cache = array(
        'items' => $items,
        'cards' => $cards,
        'mtime' => (int) filemtime(YBH_INDEX_FILE),
        'raw'   => $raw,
    );
    return $cache;
}

/** 按查询参数过滤 */
function ybh_filter(array $items, ?string $category, ?string $orientation): array
{
    if ($category === null && $orientation === null) {
        return $items;
    }
    $out = array();
    foreach ($items as $it) {
        if ($category !== null && $it['category'] !== $category) {
            continue;
        }
        if ($orientation !== null && $it['orientation'] !== $orientation) {
            continue;
        }
        $out[] = $it;
    }
    return $out;
}

/**
 * 取某个变体的 URL：要 card 但该条没有 card 文件时**退回大图**（宁大不小，绝不开天窗）。
 * 与主站 covers.php 的 ybh_cover_card_exists() 行为一致。
 */
function ybh_url_of(array $it, bool $wantCard): string
{
    if ($wantCard && $it['has_card']) {
        return $it['card_url'];
    }
    return $it['url'];
}

function ybh_view(array $it, bool $card, bool $urlOnly): array
{
    if ($urlOnly) {
        return array('url' => ybh_url_of($it, $card));
    }
    return array(
        'key'         => $it['key'],
        'category'    => $it['category'],
        'orientation' => $it['orientation'],
        'url'         => $card ? $it['card_url'] : $it['url'],
        'card_url'    => $it['card_url'],
        'has_card'    => $it['has_card'],
    );
}

function ybh_int(string $name, int $default, int $min, int $max): int
{
    if (!isset($_GET[$name]) || $_GET[$name] === '') {
        return $default;
    }
    $v = (int) $_GET[$name];
    return max($min, min($max, $v));
}

/* ------------------------------------------------------------------ 路由 */

$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

ybh_cors();
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET' && $method !== 'HEAD') {
    ybh_fail(405, 'method_not_allowed', '仅支持 GET/HEAD');
}

$size    = in_array($_GET['size'] ?? '', array('big', 'card'), true) ? $_GET['size'] : 'big';
$card    = ($size === 'card');
$urlOnly = isset($_GET['url_only']) && $_GET['url_only'] !== '0';
$cat     = isset($_GET['category']) && $_GET['category'] !== '' ? (string) $_GET['category'] : null;
$ori     = in_array($_GET['orientation'] ?? '', array('wide', 'long'), true) ? (string) $_GET['orientation'] : null;

/* ---- /v1/health ---- */
if ($uri === '/v1/health' || $uri === '/v1/health/') {
    $idx = ybh_index();
    $cats = array();
    foreach ($idx['items'] as $it) {
        $cats[$it['category']] = ($cats[$it['category']] ?? 0) + 1;
    }
    ybh_json(200, array(
        'ok'            => true,
        'api_version'   => YBH_API_VERSION,
        'index_age_s'   => time() - $idx['mtime'],
        'index_mtime'   => gmdate('c', $idx['mtime']),
        'items'         => count($idx['items']),
        'cards'         => count($idx['cards']),
        'buckets'       => array(
            'wide' => count($idx['raw']['wide'] ?? array()),
            'long' => count($idx['raw']['long'] ?? array()),
        ),
        'categories'    => $cats,
        'image_base'    => YBH_IMAGE_BASE,
        'storage'       => 'local',
    ), array('Cache-Control: no-store'));
}

/* ---- /v1/categories ---- */
if ($uri === '/v1/categories' || $uri === '/v1/categories/') {
    $idx = ybh_index();
    $cats = array();
    foreach ($idx['items'] as $it) {
        if (!isset($cats[$it['category']])) {
            $cats[$it['category']] = array('category' => $it['category'], 'count' => 0, 'wide' => 0, 'long' => 0);
        }
        $cats[$it['category']]['count']++;
        $cats[$it['category']][$it['orientation']]++;
    }
    ybh_json(200, array(
        'ok'    => true,
        'total' => count($idx['items']),
        'data'  => array_values($cats),
    ), array('Cache-Control: public, max-age=60, s-maxage=300'));
}

/* ---- /v1/index.json ---- */
if ($uri === '/v1/index.json') {
    if (!is_readable(YBH_INDEX_FILE)) {
        ybh_fail(503, 'index_missing', '索引不存在');
    }
    $mtime = (int) filemtime(YBH_INDEX_FILE);
    $etag  = '"' . md5($mtime . '|' . filesize(YBH_INDEX_FILE)) . '"';
    header('X-YBH-Index-Age: ' . (time() - $mtime));
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=300, s-maxage=3600, stale-while-revalidate=600');
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=300, s-maxage=3600, stale-while-revalidate=600');
    readfile(YBH_INDEX_FILE);
    exit;
}

/* ---- /v1/random ---- */
if ($uri === '/v1/random' || $uri === '/v1/random/') {
    $idx   = ybh_index();
    $items = ybh_filter($idx['items'], $cat, $ori);
    if (!$items) {
        ybh_fail(404, 'no_match', '该筛选条件下没有图片');
    }
    $n = ybh_int('n', 1, 1, YBH_MAX_N);
    $n = min($n, count($items));
    $picked = (array) array_rand($items, $n);
    shuffle($picked);
    $urls = array();
    foreach ($picked as $i) {
        $urls[] = ybh_url_of($items[$i], $card);
    }
    // n=1 且 url_only 时给一个扁平字段，方便 <img src=> 直接用
    $payload = array('ok' => true, 'n' => count($urls), 'urls' => $urls);
    if ($n === 1) {
        $payload['url'] = $urls[0];
    }
    $payload['items'] = array_map(
        static function ($i) use ($items, $card, $urlOnly) {
            return ybh_view($items[$i], $card, $urlOnly);
        },
        $picked
    );
    ybh_json(200, $payload, array('Cache-Control: no-store'));
}

/* ---- /v1/image 与 /v1/image/{key}：直接取图（302 到静态图片） ----
 *
 * 给需要直接放进 <img src> / CSS / 下载链接的调用方：
 *   · /v1/image                     随机一张，支持 category / orientation / size
 *   · /v1/image?key=1042            指定 key，支持同样的筛选参数
 *   · /v1/image/1042                指定 key 的短路径
 * 返回 302，Location 是本站静态图片；卡片变体不存在时自动退回大图。
 */
if ($uri === '/v1/image' || $uri === '/v1/image/' || strpos($uri, '/v1/image/') === 0) {
    $idx   = ybh_index();
    $items = ybh_filter($idx['items'], $cat, $ori);
    if (!$items) {
        ybh_fail(404, 'no_match', '该筛选条件下没有图片');
    }

    $key = '';
    if (strpos($uri, '/v1/image/') === 0) {
        $path = rtrim(rawurldecode(substr($uri, strlen('/v1/image/'))), '/');
        if ($path !== '' && strtolower($path) !== 'random') {
            $key = (string) preg_replace('/\.webp$/i', '', $path);
        }
    } elseif (isset($_GET['key']) && is_string($_GET['key']) && $_GET['key'] !== '') {
        $key = (string) preg_replace('/\.webp$/i', '', $_GET['key']);
    }

    if ($key !== '') {
        $one = null;
        foreach ($items as $it) {
            if ($it['key'] === $key) {
                $one = $it;
                break;
            }
        }
        if ($one === null) {
            ybh_fail(404, 'not_found', '没有这个 key');
        }
        $ttl = 86400;
    } else {
        $one = $items[random_int(0, count($items) - 1)];
        $ttl = 60;
    }

    header('X-YBH-API-Version: ' . YBH_API_VERSION);
    header('X-YBH-Image-Key: ' . rawurlencode($one['key']));
    header('Location: ' . ybh_url_of($one, $card), true, 302);
    header('Cache-Control: public, max-age=' . $ttl . ', s-maxage=' . $ttl);
    exit;
}

/* ---- /v1/thumb?path=/iro_gallery/... ---- */
if ($uri === '/v1/thumb') {
    $p = (string) ($_GET['path'] ?? '');
    if ($p === '' || strpos($p, '/iro_gallery/') !== 0 || strpos($p, '..') !== false) {
        ybh_fail(400, 'bad_path', 'path 必须是 /iro_gallery/… 且不含 ..');
    }
    $idx = ybh_index();
    $to  = isset($idx['cards'][$p]) ? ybh_abs($p, true) : ybh_abs($p, false);
    header('Location: ' . $to, true, 302);
    header('Cache-Control: public, max-age=86400');
    exit;
}

/* ---- /v1/items 与 /v1/items/{key} ---- */
if ($uri === '/v1/items' || $uri === '/v1/items/' || strpos($uri, '/v1/items/') === 0) {
    $idx   = ybh_index();
    $items = ybh_filter($idx['items'], $cat, $ori);

    if (strpos($uri, '/v1/items/') === 0) {
        $key = rawurldecode(substr($uri, strlen('/v1/items/')));
        $key = rtrim($key, '/');
        foreach ($items as $it) {
            if ($it['key'] === $key) {
                ybh_json(200, array('ok' => true, 'data' => ybh_view($it, $card, $urlOnly)),
                    array('Cache-Control: public, max-age=300, s-maxage=900'));
            }
        }
        ybh_fail(404, 'not_found', '没有这个 key');
    }

    $total    = count($items);
    $perPage  = ybh_int('per_page', 50, 1, YBH_MAX_PER_PAGE);
    $page     = ybh_int('page', 1, 1, 100000);
    $offset   = ($page - 1) * $perPage;
    $slice    = array_slice($items, $offset, $perPage);
    ybh_json(200, array(
        'ok'       => true,
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => (int) ceil($total / max(1, $perPage)),
        'data'     => array_map(static function ($it) use ($card, $urlOnly) {
            return ybh_view($it, $card, $urlOnly);
        }, $slice),
    ), array('Cache-Control: public, max-age=60, s-maxage=300'));
}

/* ---- /legacy/rand-cover.php 与 /rand-cover.php：主题旧参数语义的兼容层 ---- */
if ($uri === '/legacy/rand-cover.php' || $uri === '/rand-cover.php' || $uri === '/legacy/rand-cover') {
    $idx   = ybh_index();
    $img   = strtolower((string) ($_GET['img'] ?? 'any'));            // w | l | any
    $oriL  = ($img === 'w') ? 'wide' : (($img === 'l') ? 'long' : null);
    $sz    = in_array($_GET['size'] ?? '', array('big', 'card'), true) ? (string) $_GET['size'] : 'big';
    $items = ybh_filter($idx['items'], null, $oriL);
    if (!$items) {
        ybh_fail(404, 'no_match', '池中无图');
    }
    $n = isset($_GET['n']) ? (int) $_GET['n'] : 0;
    if ($n > 1) {
        $n = min($n, YBH_MAX_N);
        $total = count($items);
        if ($n >= $total) {
            shuffle($items);
            $urls = array();
            for ($i = 0; $i < $n; $i++) {
                $urls[] = ybh_url_of($items[$i % $total], $sz === 'card');
            }
        } else {
            $picked = (array) array_rand($items, $n);
            $urls = array();
            foreach ($picked as $i) {
                $urls[] = ybh_url_of($items[$i], $sz === 'card');
            }
        }
        ybh_json(200, array('urls' => $urls), array('Cache-Control: no-store'));
    }
    // n<=1：旧行为是 302 到单张图（这里保持 302，但不会再"退化"成 404）
    $one = $items[random_int(0, count($items) - 1)];
    header('Location: ' . ybh_url_of($one, $sz === 'card'), true, 302);
    header('Cache-Control: public, max-age=60');
    exit;
}

ybh_fail(404, 'not_found', '未知端点。见 / 或 /docs/ 的文档。');
