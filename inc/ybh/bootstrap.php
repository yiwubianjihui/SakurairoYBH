<?php
/**
 * SakurairoYBH · YBH 增量层（fork 魔改入口）
 *
 * - 摘除上游"主题目录必须叫 Sakurairo"的强制检查（保住 fork 目录名）
 * - 默认字体注入更纱黑体（仅当选项仍为旧默认/空值时，用户显式自定义优先）
 * - 加载 YBH 样式层 css/ybh.css（字体系统/标题签名/展台/默认样式烘焙）
 * - 字体 CDN 预连接 + 首屏关键字重预加载
 * - 裁剪前端 Emoji 脚本（后台保留，dashboard-emoji-fix 不受影响）
 * - 注册友链批量导入工具
 * - 1.1：展台紧凑模式 / 文章列表摘要与列数 / 导航随机文章按钮（均可在「YBH 魔改」设置区切换）
 * - 1.2：Cookie 同意横幅（替代 WPConsent）/ 自建头像 API / 标签行与卡片精简
 * - 1.2.6：低端设备动效降级（html.ybh-lite）
 * - 1.2.7：中文斜体改用霞鹜文楷 / 后台美化与投稿快捷入口 / fork 署名
 * - 1.2.8：Cookie 横幅视觉重设计 —— 对齐站点卡片语言（毛玻璃/令牌化圆角投影），
 *          控制台展开时自动让路
 * - 1.3.0：头像全线自建 —— 自有端点 ybh-avatar.php + 三级回退（用户上传 →
 *          已抓取落盘 → 回源 Cravatar），默认图换成站点自有阿卡林剪影；
 *          接管 WPAvatar 的 URL 输出（get_avatar_url prio 1000）并摘除其
 *          pre_get_avatar_data 短路钩子；登录用户可在个人资料页/前台短代码
 *          自行上传头像
 * - 1.3.1：编辑器脚注 `[fn]注释文字[/fn]`（新 footnotes.php + 工具栏按钮 +
 *          编辑器内可视化）与编辑区不限宽；页脚补法务入口
 *          （隐私政策 · 用户协议 · Cookie 政策 · Cookie 设置）
 * - 1.3.2：首屏签名栏支持「标点后可选换行」——在 `、。，` 等 CJK 标点后插 `<wbr>`
 *          （新 typography.php），窄屏不再被省略号整句截断。后台文本框保持纯文本。
 * - 1.3.3：文章卡片浏览量只留数字，去掉「热度」二字（胶囊更短、封面遮挡更少）。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

define('YBH_FONT_CDN', 'https://www.yibianhui.cn/wp-content/uploads/ybh-fonts');

/**
 * 图标字体（FontAwesome 6.7.2）的 CDN 地址（T75-B）。
 *
 * ---------------------------------------------------------------
 * 为什么敢换（这是本次最关键的一条实测证据）
 *
 *   换图标字体最大的风险不是"能不能访问"，而是**图标外观会不会变**。
 *   本次把线上自托管那份 all.min.css 与五家 CDN 的同一路径文件逐一
 *   取回比对：**六份文件的 SHA-256 完全相同**（74005D7C17D4A02F…），
 *   字体文件 fa-solid-900.woff2 同样是**六份同一 SHA-256**
 *   （AA75998623A391E6…，158220 字节）。
 *
 *   也就是说这不是"版本号相同"，而是**同一个文件**。因此字形、字重、
 *   FA5/FA4 兼容层与 fa-v4compatibility 全部不变 —— 视觉零差异。
 *
 * ---------------------------------------------------------------
 * 为什么选 BootCDN
 *
 *   同一时刻实测（国内线路）：
 *     CSS   BootCDN 1039ms ＜ zstatic-s4 1222ms ＜ Staticfile 1233ms
 *                       ＜ unpkg 1353ms ＜ jsDelivr 4026ms
 *     woff2 BootCDN  355ms ＜ zstatic-s4  288ms*＜ Staticfile 956ms
 *                       ＜ unpkg 2204ms ＜ jsDelivr 2296ms
 *   （* zstatic 字体那一项略快，但它的 s1/s3 子域实测已返回 400，
 *     多线路容错正在退化 —— 见下方 §2.5 的说明。）
 *
 * ---------------------------------------------------------------
 * ⚠️ 字体文件是**相对路径**，换 CDN 后 woff2 也去 CDN 取
 *
 *   all.min.css 里写的是 `url(../webfonts/fa-solid-900.woff2)`，所以换成
 *   CDN 之后浏览器会去该 CDN 取字体。这一点**实测过**（按浏览器取字体的
 *   方式带 `Sec-Fetch-Dest: font` 与 `Origin` 头）：五家 CDN 的 woff2
 *   全部 HTTP 200、`Access-Control-Allow-Origin: *`、文件头魔数 `wOF2`。
 *   注意相对路径本身即构成同源请求，本不需要 CORS —— ACAO 齐全属双保险。
 *
 * ---------------------------------------------------------------
 * ⚠️ 版本号锁死在 URL 里（@6.7.2），不要改成 `@6` 或 `latest`
 *
 *   一旦 CDN 跟着升到 6.8/7.x，少数字形会重命名或移除，图标会悄悄变成
 *   空白方块 —— 这正是本文件 §2.5 注释里记载的那个历史故障的形态。
 */
define('YBH_FA_CDN', 'https://cdn.bootcdn.net/ajax/libs/font-awesome/6.7.2/css/all.min.css');

define('YBH_VERSION', '1.4.5');

/**
 * 主题自有资源的缓存标识：**用文件修改时间**，不再用 YBH_VERSION。
 *
 * ---------------------------------------------------------------
 * 为什么改（这是一个真踩过的坑）
 *
 * `css/ybh.css`、`js/ybh-editor.js` 这些带 `?ver=`，而宝塔给 css/js 配了
 * **12 小时**过期。原来 `?ver=` 用的是 `YBH_VERSION` —— 靠人手动升版本号。
 * 于是「改了文件、忘了升版本」时，访客（**包括站长自己**）半天内拿到的还是旧文件，
 * 现象是"我明明改了却没生效"，**极容易被误判成代码写错了**。
 * （本站踩过一次：contain 那套样式明明部署了，前台却像没生效。）
 *
 * 改成 `filemtime()` 之后：**文件一存盘，`?ver=` 就变**，缓存自然失效，
 * 不再依赖任何人记得升版本号。这也是 WordPress 官方文档给的做法。
 *
 * 取不到文件时（异常情况）退回 `YBH_VERSION`，不至于发出空版本号。
 *
 * @param string $rel 相对**主题目录**的路径，如 'css/ybh.css'
 * @return string
 */
function ybh_asset_ver($rel)
{
    static $cache = array();
    $rel = ltrim((string) $rel, '/');
    if (isset($cache[$rel])) {
        return $cache[$rel];
    }
    $file = get_template_directory() . '/' . $rel;
    $ver = is_readable($file)
        ? (string) filemtime($file)
        : (defined('YBH_VERSION') ? YBH_VERSION : '1');
    return $cache[$rel] = $ver;
}

/**
 * 主题主样式表 / 主脚本的缓存标识同样**跟着文件修改时间走**。
 *
 * 背景：上面那套 `filemtime()` 只用在 YBH 自有资源上；主题核心那几份
 * （`style.css`、10 个合入的组合 CSS、`js/app.js`…）一直用的是
 * `style.css` 里的 `Version:` —— 那是个**没有人会去改的静态串**。
 * 于是「改了卡片尺寸却分毫不动」这类反馈反复出现：文件是新的，URL 没变，
 * 浏览器按 12 小时（组合 CSS 是 24 小时）缓存继续用旧的。
 *
 * 这里把两类 URL 都处理掉：
 *   1. 主题目录下的**真实文件** → `?ver=filemtime()`
 *   2. 组合 CSS 的虚拟路径 `css/?<flags>&<IRO_VERSION>` → 把那个版本串换成
 *      **`css/` 目录里所有样式表的最大 mtime**（按目录整体版本化）。这样
 *      「改了任意一份 css 却没升主题版本号」也不会再让访客停在旧样式上。
 */
add_filter('style_loader_src', 'ybh_asset_version_filter', 20, 2);
add_filter('script_loader_src', 'ybh_asset_version_filter', 20, 2);
function ybh_asset_version_filter($src, $handle)
{
    if (!is_string($src) || $src === '' || strpos($src, 'ver=') === false) {
        return $src;
    }
    $theme_uri = get_template_directory_uri();
    $theme_dir = get_template_directory();
    if (strpos($src, $theme_uri . '/') !== 0) {
        return $src;
    }
    $parts = wp_parse_url($src);
    if (empty($parts['path'])) {
        return $src;
    }
    $rel = ltrim(substr($parts['path'], strlen(wp_parse_url($theme_uri, PHP_URL_PATH))), '/');

    // 组合 CSS：路径是 css/（目录），不是文件；用目录里样式表的最大 mtime 当版本
    if ($rel === '' || substr($rel, -1) === '/' || is_dir($theme_dir . '/' . $rel)) {
        $dir = rtrim($theme_dir . '/' . $rel, '/');
        $newest = 0;
        foreach ((array) glob($dir . '/*.css') as $css_file) {
            // 跳过手工备份（*.bak-*），它们不是线上样式的一部分
            if (strpos(basename($css_file), '.bak') !== false) {
                continue;
            }
            $newest = max($newest, (int) filemtime($css_file));
        }
        if ($newest > 0) {
            return add_query_arg('ver', (string) $newest, $src);
        }
        return $src;
    }

    if (!is_readable($theme_dir . '/' . $rel)) {
        return $src;
    }
    return add_query_arg('ver', (string) filemtime($theme_dir . '/' . $rel), $src);
}

/**
 * 组合 CSS 的版本号 = `css/` 目录里所有样式表的**最大 mtime**（目录整体版本化）。
 *
 * 为什么要单独一个函数：主题主样式表不是 `wp_enqueue_style` 入队的，而是
 * `functions.php` 在 `wp_head`（优先级 9）里**直接 echo** 的：
 *
 *     $iro_css = $core_lib_basepath . '/css/' . $index . '?' . $sakura_header . '&'
 *              . $content_style . '&' . $wave . '&minify&' . IRO_VERSION;
 *
 * 所以它**不经过 `style_loader_src`**，上面那个过滤器管不到它 —— 这也是为什么
 * 「只改 CSS、没升主题版本号」时访客会长时间停在旧样式：那个 URL 一个月都不变，
 * 而宝塔给它配了 24 小时缓存。
 *
 * @return int 0 表示取不到（异常情况）
 */
function ybh_dir_css_ver()
{
    static $ver = null;
    if ($ver !== null) {
        return $ver;
    }
    $ver = 0;
    foreach ((array) glob(get_template_directory() . '/css/*.css') as $css_file) {
        if (strpos(basename($css_file), '.bak') !== false) {
            continue;
        }
        $ver = max($ver, (int) filemtime($css_file));
    }
    return $ver;
}

/**
 * 把 `functions.php` 里那份组合 CSS 的**静态版本号**换成动态版本，并消除重复 link。
 *
 * 背景：组合 CSS 有两处输出 ——
 *   · `functions.php`（上游核心）在 `wp_head` 优先级 10 直接 echo，版本号是**静态** `IRO_VERSION`；
 *   · 本函数在优先级 8 先打印一份**动态**版本（版本号 = `css/` 目录最大 mtime）。
 *
 * ⚠️ 2026-09-22 实测修正：原注释假设「浏览器看到同名样式表以后一份为准 ⇒ 静态版本被覆盖」，
 * **这个假设不成立**。两个 URL 的 `ver` 不同（`3.0.12-ybh1` vs `1789921500`），浏览器视为
 * **两份不同的样式表，两份都会下载**。首页实测出现 4 个 link 标签（2 preload + 2 stylesheet）、
 * 2 个不同 URL —— 同一份组合 CSS 白下载一次（约 0.5–1 MB 级别的重复流量与解析）。
 *
 * 现做法：
 *   1. 仍在本函数打印动态版本（作为**兜底**：万一缓冲没生效，样式不会丢）；
 *   2. 用输出缓冲包住整个 `wp_head`（优先级 7 → 11），把 `minify&<静态版本>` 统一换成
 *      `minify&<动态版本>`，再按「实体解码后完全相同」去掉重复的 `<link>` 行
 *      （两处输出一个走了 `esc_url` ⇒ `&#038;`，一个没走 ⇒ `&`，文本不同但 URL 相同）。
 *
 * 结果：一份 URL、一个 preload + 一个 stylesheet。不改 `functions.php`，也不依赖它的输出顺序。
 */
add_action('wp_head', 'ybh_dynamic_combined_css', 8);
function ybh_dynamic_combined_css()
{
    $url = ybh_combined_css_url(ybh_dir_css_ver());
    if ('' === $url) {
        return;
    }
    printf('<link rel="preload" as="style" href="%s" data-ybh-css="1" onload="this.onload=null;this.rel=\'stylesheet\';this.setAttribute(\'data-ybh-loaded\',\'1\')">' . "\n", esc_url($url));
    printf('<noscript><link rel="stylesheet" href="%s"></noscript>' . "\n", esc_url($url));
}

/**
 * 组合 CSS 的 URL：其余 flag 与 functions.php 完全一致，只换版本号。
 *
 * @param int $ver 版本号；<= 0 时返回空串（调用方跳过输出）
 * @return string
 */
function ybh_combined_css_url($ver)
{
    $ver = (int) $ver;
    if ($ver <= 0) {
        return '';
    }
    $base = get_template_directory_uri() . '/css/';
    $index = (strpos((string) get_option('permalink_structure'), 'index.php') !== false) ? 'index.php' : '';
    $sakura_header = (iro_opt('choice_of_nav_style') == 'sakura' ? 'sakura_header' : 'iro_header');
    $wave = (iro_opt('wave_effects', 'false') == true ? 'wave' : 'no_wave');
    $content_style = (iro_opt('entry_content_style') == 'sakurairo' ? 'sakura' : 'github');
    return $base . $index . '?' . $sakura_header . '&' . $content_style . '&' . $wave . '&minify&' . $ver;
}

add_action('wp_head', 'ybh_combined_css_buffer_start', 7);
add_action('wp_head', 'ybh_combined_css_buffer_end', 11);

function ybh_combined_css_buffer_start()
{
    ob_start();
}

/**
 * 统一组合 CSS 的版本号并去掉重复 link。
 *
 * 只做两件事，不做别的改写：`minify&<静态版本>` → `minify&<动态版本>`；
 * 以及把实体解码后完全相同的 `<link>` 行去重。两者都不命中时原样输出。
 */
function ybh_combined_css_buffer_end()
{
    $html = ob_get_clean();
    if (!is_string($html) || '' === $html) {
        return;
    }

    $ver = ybh_dir_css_ver();
    if ($ver > 0) {
        // 同时兼容 esc_url 过的（&#038;）与未转义的（&）两种写法
        $html = str_replace(
            array('minify&' . IRO_VERSION, 'minify&#038;' . IRO_VERSION),
            array('minify&' . $ver, 'minify&#038;' . $ver),
            $html
        );
    }

    /*
     * 去重：实体解码后完全相同的 `<link>` **标签**只保留第一份。
     *
     * ⚠️ 必须按「标签」而不是按「行」去重 —— 实测第一版按行去重无效：
     * `functions.php` 那两行 echo **没有换行**，preload 与 stylesheet 挤在同一行里，
     * 而本文件打印的那一对每行一个。于是 4 个标签只落在 3 行上，按行去重抓不到。
     * 按标签去重后：一份 URL、一个 preload + 一个 stylesheet。
     */
    $ybh_seen = array();
    $ybh_deduped = preg_replace_callback('/<link\b[^>]*>/i', function ($m) use (&$ybh_seen) {
        $key = html_entity_decode($m[0], ENT_QUOTES, 'UTF-8');
        if (isset($ybh_seen[$key])) {
            return '';
        }
        $ybh_seen[$key] = true;
        return $m[0];
    }, $html);
    // preg 失败时（null）保持原样输出，绝不把 wp_head 变成空串
    if (is_string($ybh_deduped)) {
        $html = $ybh_deduped;
    }

    echo $html;
}

/**
 * uploads 下的字体文件补上缓存头（**仅对经过 PHP 的请求生效**）。
 *
 * 现象：wp-content/uploads/ybh-fonts/ 下的 woff2 响应里没有任何
 * Cache-Control / Expires（宝塔的静态规则只匹配 css/js 扩展名）。
 * 后果是这几个字重加起来约 1.9 MB 的字体，**每次访问都要重新下载**；
 * 实测单个 457 KB 的文件要 3～16 秒，弱网下直接变成「第一次加载进不去」。
 *
 * ⚠️ 实测：这些字体是 **nginx 直接读盘**返回的（响应只有 ETag / Last-Modified），
 * 根本不会走到 PHP，所以下面这个过滤器**在当前部署下不生效** —— 保留它只是
 * 万一哪天字体转由 PHP 代理时能兜住，别把它当成已修好。
 *
 * 真正的修法在服务器侧（nginx），二选一：
 *   ① 宝塔「网站 → 设置 → 配置文件」里加一段：
 *        location ~* /wp-content/uploads/ybh-fonts/.*\.(woff2?|ttf|otf)$ {
 *            expires 365d;
 *            add_header Cache-Control "public, max-age=31536000, immutable";
 *            access_log off;
 *        }
 *   ② 或服务器执行（宝塔静态规则只认扩展名，补 woff2 即可）：
 *        sed -i 's/woff|ttf|otf/woff2|woff|ttf|otf/' /www/server/nginx/conf/nginx.conf
 *        nginx -t && nginx -s reload
 * 字体是内容寻址、永不原地改名的静态资源（.subset/.extra/分片名），
 * 给一年 immutable 是安全的。
 */
add_filter('wp_headers', 'ybh_font_cache_headers');
function ybh_font_cache_headers($headers)
{
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    if (preg_match('#/wp-content/uploads/ybh-fonts/.+\.(woff2?|ttf|otf)(\?|$)#i', $uri)) {
        $headers['Cache-Control'] = 'public, max-age=31536000, immutable';
        unset($headers['Expires']);
    }
    return $headers;
}

/**
 * FontAwesome 的最终 URL（T75-B / T86）—— **两条路径共用的唯一判定处**。
 *
 * ⚠️ 存在的意义就是"不让两条路径各写一份判定"：本项目历史上踩过
 *    「前台换了、编辑器/404 页没换」的坑（见 §2.5 注释），根因都是
 *    同一件事在多个地方各判断一次、后来只改了其中一处。所以这里收敛成
 *    一个函数，双保险路径与 option filter 都调它。
 *
 * ---------------------------------------------------------------
 * 开关：**本地 / 远程二选一**，只有一个判定（T86）
 *
 *   `ybh_local_fontawesome`（默认 true）是**唯一**图标开关：
 *     为真 → 自托管（同源 wp-content/uploads/ybh-fonts，无需跨域授权）；
 *     为假 → 远程 CDN（YBH_FA_CDN，BootCDN 的 FontAwesome 6.7.2）。
 *
 * T86 起删除了历史上叠加在此的第二个图标 CDN 开关（与本地开关
 * 语义重叠，设置页里两个开关还会互相打架）。现在图标来源只看
 * `ybh_local_fontawesome`，不再读取任何其它选项键。
 *
 * ⚠️ 读开关一律走 `$GLOBALS['iro_options']` 而不是 `iro_opt()`：
 *   本函数会在 `option_iro_options` filter 内部被调用，那个时刻全局数组
 *    可能尚未填充，`iro_opt()` 会取到 default —— 表现就是"开关关不掉"
 *    （§2.5 注释里已记录过同一个坑）。
 *
 * @param array|null $value 调用方手里的选项数组；为 null 时读全局数组。
 * @return string
 */
function ybh_fontawesome_url($value = null)
{
    $opts = is_array($value) ? $value : (isset($GLOBALS['iro_options']) && is_array($GLOBALS['iro_options'])
        ? $GLOBALS['iro_options']
        : array());

    // 本地（默认）→ 远程 CDN 二选一；显式为真才走自托管
    if (($opts['ybh_local_fontawesome'] ?? true)) {
        return YBH_FONT_CDN . '/fontawesome/css/all.min.css';
    }

    return YBH_FA_CDN;
}

/**
 * FontAwesome 本地化 / CDN 化（双保险）：
 * - 主路径：下方 option_iro_options filter（functions.php 已改为先加载本文件再填充
 *   $GLOBALS['iro_options']，filter 会对 iro_opt 的数据源生效）；
 * - 保险路径：若本文件被移回全局数组填充之后加载（旧顺序），此处直接改写全局数组。
 * 两种加载顺序下，header / 404 / 编辑器样式里的 fontawesome_source 都走同一个判定。
 *
 * T75-B / T86：本段原先无条件改写成本地地址，现改为调用 ybh_fontawesome_url() 统一判定；
 *        图标来源只由 `ybh_local_fontawesome` 一个开关决定（旧的第二个 CDN 开关已删除）。
 */
if (isset($GLOBALS['iro_options']) && is_array($GLOBALS['iro_options'])) {
    $GLOBALS['iro_options']['fontawesome_source'] = ybh_fontawesome_url();
}

/**
 * 0) YBH 调整项开关 → body class（CSS 按类生效，全部可在「YBH 魔改」设置区切换）。
 */
add_filter('body_class', 'ybh_body_classes');
function ybh_body_classes($classes)
{
    if (iro_opt('ybh_exhibit_compact', true)) {
        $classes[] = 'ybh-exhibit-compact';
        $cols = (string) iro_opt('ybh_exhibit_cols', '6');
        $classes[] = 'ybh-exhibit-cols-' . (in_array($cols, array('3', '4', '6'), true) ? $cols : '6');
    }
    if (iro_opt('ybh_postlist_no_excerpt', true)) {
        $classes[] = 'ybh-postlist-noexcerpt';
    }
    if ((string) iro_opt('ybh_postlist_columns', '2') === '2') {
        $classes[] = 'ybh-postlist-2col';
    }
    if (iro_opt('ybh_exhibit_contain', false)) {
        $classes[] = 'ybh-exhibit-contain';
    }
    return $classes;
}

/**
 * 0.5) 随机文章：/?random_post=1 → 302 到一篇随机已发布文章。
 */
add_action('template_redirect', 'ybh_random_post_redirect');
function ybh_random_post_redirect()
{
    if (!isset($_GET['random_post'])) {
        return;
    }
    $posts = get_posts(array(
        'numberposts' => 1,
        'orderby' => 'rand',
        'post_type' => 'post',
        'post_status' => 'publish',
        'ignore_sticky_posts' => true,
    ));
    if (!empty($posts)) {
        wp_safe_redirect(get_permalink($posts[0]), 302);
        exit;
    }
    wp_safe_redirect(home_url('/'), 302);
    exit;
}

/**
 * 1) 上游在 admin_init 会把非 Sakurairo 目录强制改名回 Sakurairo，
 *    对 fork 而言这是破坏性行为，必须解除。
 *    （functions.php 中的钩子注册先于本文件加载，此处摘除即可生效）
 */
remove_action('admin_init', 'theme_folder_check_on_admin_init');

/**
 * 2) 默认字体：更纱黑体（T75-A 起升级为 CDN 四组语义栈）。
 *    站点数据库中多处字体选项仍存有旧默认 Noto Serif SC / Noto Sans SC
 *    （Google 字体，国内访客实际回退到系统字体），统一替换为更纱黑体全栈；
 *    用户显式设置的其他字体一律尊重（保留原格式选项）。
 *    覆盖键：全局默认/正文/导航菜单/页脚/换肤菜单/栏目标题/站名。
 *
 *    T75-A：新值改用 inc/ybh/fonts-cdn.php 的 ybh_fonts_stacks()['sans'] —— 即
 *    'YBH Sans','Plangothic','Inter','Noto Sans CJK', …更纱…, 'TH-Tshyn'。
 *    ⚠️ 同步把**更纱全栈字符串本身**也加进 legacy 列表：T75 之前本站所有站点的
 *    这几个键里存的已经是那个更纱栈（由本函数上一版写入），若不把它当作 legacy，
 *    "从更纱栈迁移到 YBH Sans 栈"这一步就永远不会发生 —— 这正是本次要修的点。
 *    仍然只替换 legacy 值，用户手填的任意字体串一律不碰。
 */
add_filter('option_iro_options', 'ybh_font_option_defaults');
function ybh_font_option_defaults($value)
{
    if (!is_array($value)) {
        return $value;
    }
    // T75-A：字体栈定义收敛到 fonts-cdn.php 一处（该文件的 ybh_fonts_stacks()），
    // 避免 again 出现"同一串字体在三个文件里各写一遍、改一处漏两处"。
    // T82-FCP（2026-10-20）：`Sarasa UI SC` 已从全部字体栈移除 —— 它指向访客本机
    // 安装的更纱黑体（站长机器上是 792.8 MB 的 Sarasa-SuperTTC.ttc），一旦字形匹配
    // 落到这一族，单次 Layout 就要 5–9 秒（A/B：7.353s → 0.212s，见
    // reports/FCP-ROOT-CAUSE.md）。字形本身不受影响：`YBH Sans` 的 @font-face 源
    // 文件就是 SarasaUiSC-*.subset.woff2。
    $stacks = function_exists('ybh_fonts_stacks')
        ? ybh_fonts_stacks()
        : array('sans' => "'YBH Sans','Inter','PingFang SC','Microsoft YaHei','TH-Tshyn',sans-serif");
    $new_stack = $stacks['sans'];
    // legacy = 旧默认值 + 历代写入过的更纱栈（含空格/引号/前缀变体，数据库里的串不保证格式一致）
    $legacy = array(
        '',
        'Noto Serif SC',
        'Noto Sans SC',
        'Sarasa UI SC',
        "'Sarasa UI SC','PingFang SC','Microsoft YaHei','TH-Tshyn',sans-serif",
        "'Sarasa UI SC', 'PingFang SC', 'Microsoft YaHei', 'TH-Tshyn', sans-serif",
        // T75-A 写入的整串（当前数据库里 7 个键就是它）——不列在这里就永远不会被迁移
        "'YBH Sans','Inter','Sarasa UI SC','PingFang SC','Microsoft YaHei','TH-Tshyn',sans-serif",
    );
    $keys = array(
        'global_default_font',
        'global_font_2',
        'nav_menu_font',
        'footer_text_font',
        'style_menu_font',
        'area_title_font',
    );
    foreach ($keys as $key) {
        $current = isset($value[$key]) ? trim((string) $value[$key]) : '';
        if (in_array($current, $legacy, true)) {
            $value[$key] = $new_stack;
        }
    }
    if (isset($value['nav_text_logo']) && is_array($value['nav_text_logo'])) {
        $current = isset($value['nav_text_logo']['font_name']) ? trim((string) $value['nav_text_logo']['font_name']) : '';
        if (in_array($current, $legacy, true)) {
            $value['nav_text_logo']['font_name'] = $new_stack;
        }
    }

    /**
     * 2.5) FontAwesome：**本地 / CDN 二选一**（T75-B 起支持 CDN）。
     *
     * 历史：zstatic CDN 在部分网络下不可达导致全站图标显示为豆腐/空白，
     *       于是把图标 CSS+webfonts 同源化至 ybh-fonts，此处整体切换
     *       （header 预加载/样式表、404 页、编辑器样式均走 fontawesome_source）。
     *
     * T75-B / T86 起改为走 ybh_fontawesome_url() 统一判定：
     *       `ybh_local_fontawesome` 为真（默认）→ 自托管；为假 → BootCDN。
     *       该 CDN 的 CSS 与 woff2 与自托管**字节级同构**（SHA-256 相同），
     *       视觉零变化；且 woff2 实测 200 + ACAO `*`。T86 起不再读取
     *       任何第二个图标开关（旧的 CDN 开关已删除），图标只保留这一个开关。
     *
     * ⚠️ 必须传 $value 进去：本 filter 执行时全局 $GLOBALS['iro_options'] 可能
     *    尚未填充，用 iro_opt 会走 default 导致开关读不到（§原注释记录的坑）。
     */
    $value['fontawesome_source'] = ybh_fontawesome_url($value);
    return $value;
}

/**
 * 3) YBH 样式层：直接在 wp_head 打印，优先级 10 —— 保证排在主题组合 CSS（优先级 9）
 *    或 iro-* 系列（wp_print_styles=8）之后；不使用 wp_enqueue_style，
 *    避免因依赖 handle（iro-dark/iro-responsive 仅在非组合分支注册）缺失而被整体跳过。
 */
add_action('wp_head', 'ybh_enqueue_layer', 10);
function ybh_enqueue_layer()
{
    // T85：ybh.css 改为非阻塞（preload → onload），但标记为 critical，
    // 遮罩会等它回来再撤（见 preload-tune.php 的 data-ybh-css 门控）。
    $ybh_layer_css = get_template_directory_uri() . '/css/ybh.css?ver=' . ybh_asset_ver('css/ybh.css');
    printf(
        '<link rel="preload" as="style" id="ybh-layer-css" href="%s" data-ybh-css="1" onload="this.onload=null;this.rel=\'stylesheet\';this.setAttribute(\'data-ybh-loaded\',\'1\')">' . "\n",
        esc_url($ybh_layer_css)
    );
    printf(
        '<noscript><link rel="stylesheet" id="ybh-layer-css-noscript" href="%s"></noscript>' . "\n",
        esc_url($ybh_layer_css)
    );

    /**
     * T76：自托管 @font-face 分流（355 条，源里由 make_deploy_css.py 拆出）。
     *
     * HAR 实测（2026-10-03）：CDN 的 faces.css 是 preload+onload 非阻塞加载，
     * 在它生效前页面文字会按旧栈匹配并触发自托管分片下载 —— Sarasa 3 片
     * 1.21MB + title-700 双 URL 304KB 全砸在本站带宽上，而 CDN 侧本可用 0.5s
     * 拉完同样的字形。所以 CDN 开启时**不输出**这份自托管字体面：
     *   - 语义族（'YBH Sans'/'YBH WK'/'YBH Serif'，faces.css 提供）接管全部正文/斜体/衬线；
     *   - 生效前短暂窗口用系统字体渲染（font-display:swap 语义，不阻塞、不白屏）；
     *   - TH-Tshyn（天珩兜底）与 Boxed 仍留在主 CSS，兜底链不断。
     * CDN 关闭（ybh_fonts_cdn=false）时才加载本文件，完整回到自托管路径。
     */
    if (!function_exists('ybh_fonts_cdn_enabled') || !ybh_fonts_cdn_enabled()) {
        printf(
            '<link rel="stylesheet" id="ybh-fonts-selfhosted" href="%s/css/ybh-fonts-selfhosted.css?ver=%s">' . "\n",
            esc_url(get_template_directory_uri()),
            esc_attr(ybh_asset_ver('css/ybh-fonts-selfhosted.css'))
        );
    }
}

/**
 * 4) 字体预加载 —— **v1.3.2 起停用**（函数与钩子保留，便于日后重新启用）。
 *
 * 历史：v1.2.2 把字体子集化到 ~0.44 MB/面之后，这里预加载正文 400 与标题 600。
 *
 * 为什么去掉：
 *   1. `<link rel="preload" as="font">` 由**预加载扫描器**发起，浏览器看到即下载，
 *      页面 JS 无法取消 —— 即便客户端（如 App 内嵌 WebView）自带同名字体，
 *      也照样白下这两个文件。**这是客户端字体本地化唯一的、无法在客户端修补的漏点。**
 *   2. 站点 CSS 本来就在 `<head>` 且渲染阻塞，字体发现时机只比 preload 晚几毫秒，
 *      而两个字重合计仅 0.88 MB；
 *   3. 每个面都写了 `font-display: swap`，不会因为等字体而白屏。
 *   收益已抵不过「无条件下载」的代价，故默认不再预加载。
 *
 * ⚠️ 若日后字体重新变大（例如换回全量字体），把要预加载的文件名填回 `$preloads` 即可；
 *    填了就必须与 `css/ybh.css` 里的 `@font-face` 路径一字不差，
 *    否则浏览器会报 "preloaded but not used within a few seconds" 并白下文件。
 */
add_action('wp_head', 'ybh_resource_hints', 2);
function ybh_resource_hints()
{
    // 字体已同源化（wp-content/uploads/ybh-fonts），无需跨域 preconnect。
    $preloads = array();   // v1.3.2：见上方说明，默认不预加载任何字体

    foreach ($preloads as $file) {
        printf(
            '<link rel="preload" href="%s/%s" as="font" type="font/woff2" crossorigin>' . "\n",
            YBH_FONT_CDN,
            $file
        );
    }
}

/**
 * 5) 前端 Emoji 脚本裁剪（后台不动，dashboard-emoji-fix.css 依旧有效）。
 */
add_action('init', 'ybh_trim_front_emoji');
function ybh_trim_front_emoji()
{
    remove_action('wp_head', 'print_emoji_detection_script', 7);
    remove_action('wp_print_styles', 'print_emoji_styles');
    remove_action('embed_head', 'print_emoji_detection_script');
    remove_filter('the_content_feed', 'wp_staticize_emoji');
    remove_filter('comment_text_rss', 'wp_staticize_emoji');
}

/**
 * 6) 友链批量导入工具（外观 → 友链批量导入）。
 */
require_once get_template_directory() . '/inc/ybh/friend-importer.php';

/**
 * 7) 网页App（PWA）：可"添加到主屏幕" + 离线字体缓存。
 *    入口为 `/manifest.webmanifest` 与 `/sw.js`（根作用域），见 T48 P1+P2。
 *    用户已明确不做：Web Push 推送、Windows 打包、摇人器上网页。
 */
require_once get_template_directory() . '/inc/ybh/pwa.php';

/**
 * 7) 经典编辑器体验（工具栏精简 / 回车与粘贴成段 / 空行保留 / 编辑区同前台样式）。
 *    依赖 classic-editor 插件；未激活时本文件的过滤器不生效也不报错。
 */
require_once get_template_directory() . '/inc/ybh/editor.php';

/**
 * 8) 主页标签行（文章数最多的前 30 个标签 + 「显示更多」折叠）。
 *    渲染函数由 index.php 的 primary 组件调用。
 */
require_once get_template_directory() . '/inc/ybh/home-tags.php';

/**
 * 8.5) 轻量 Cookie 同意横幅（替代 WPConsent）。
 *      自建：只有一个 PHP 文件 + 内联 CSS/JS，不连任何外部服务、不额外发请求。
 *      去 WPConsent 插件后由本文件接管。
 */
require_once get_template_directory() . '/inc/ybh/cookie-banner.php';

/**
 * 8.6) 后台层：后台美化（css/ybh-admin.css）+ 更易用的投稿入口
 *      （管理条「投稿」按钮 / 仪表盘快捷面板 / 文章菜单置顶）。
 *      两项均可在「YBH 魔改」设置区开关：ybh_admin_skin / ybh_quick_post。
 */
require_once get_template_directory() . '/inc/ybh/admin.php';

/**
 * 8.6b) 后台精简层（N5）：对没有 `edit_others_posts` 能力的账号（本站即投稿者/作者）
 *        **整块隐藏** WordPress 侧边栏，改用顶部一条极简导航；仪表盘只留投稿面板。
 *        编辑与管理员完全不受影响。开关：ybh_simple_admin。
 */
require_once get_template_directory() . '/inc/ybh/admin-simplify.php';

/**
 * 8.6c) 更新日志页（N2）：新建页面写 `[ybh_changelog]` 即成「更新日志」页。
 *        版本时间线来自模块内的结构化数据；另自动聚合「工作日志」分类的最新文章。
 */
require_once get_template_directory() . '/inc/ybh/changelog.php';

/**
 * 8.7) 脚注（T31）：`[fn]注释文字[/fn]` → 正文上标 + 文末注释列表。
 *      编辑器侧的可视化与按钮在 js/ybh-editor.js（由 editor.php 注册）。
 */
require_once get_template_directory() . '/inc/ybh/footnotes.php';

/**
 * 8.7b) 投稿者改稿 + 二次审核（本轮）：
 *       给 contributor 补上 `edit_published_posts`（**只补这一条**，因此只能改
 *       自己已发布的文章，改不了别人的），并在他改完之后把文章退回「待审核」。
 *       开关与全部守卫见该文件头部说明。
 */
require_once get_template_directory() . '/inc/ybh/contributor-edit.php';

/**
 * 8.8) 中文排版小工具：CJK 标点后的「可选换行点」(`<wbr>`)。
 *      用途：首屏签名栏是 nowrap + ellipsis，窄屏只会被截断；在「、」等标点后给一个
 *      可选断点，空间够时不显示、空间不够时折行。后台文本框保持纯文本。
 */
require_once get_template_directory() . '/inc/ybh/typography.php';

/**
 * 8.9) 经典编辑器「就地保存」AJAX 端点（T33）：Ctrl+S 就地保存、不离开编辑器。
 *      前端在 js/ybh-post-editor.js，工具栏与入队逻辑在 inc/ybh/editor.php。
 */
require_once get_template_directory() . '/inc/ybh/proofs.php';
require_once get_template_directory() . '/inc/ybh/studio.php';
require_once get_template_directory() . '/inc/ybh/inbox.php';
require_once get_template_directory() . '/inc/ybh/mail-template.php';
require_once get_template_directory() . '/inc/ybh/listening.php';
add_action('login_enqueue_scripts',function(){
    wp_enqueue_style('ybh-access',get_template_directory_uri().'/css/ybh-access.css',array(),ybh_asset_ver('css/ybh-access.css'));
},99);
add_filter('login_headerurl',function(){return home_url('/');});
add_filter('login_headertext',function(){return get_bloginfo('name');});
require_once get_template_directory() . '/inc/ybh/quick-save.php';

/**
 * 8.10) 主页行动按钮（T33）：投稿 / 加入 / 全部文章 / 赞助 四个入口，
 *       手机端放大点击区（样式见 css/ybh.css 第 14 节，调用点在 index.php）。
 */
require_once get_template_directory() . '/inc/ybh/home-cta.php';

/**
 * 8.10b) 首页接入共享美化组件（design kit）：
 *        只在首页 enqueue `css/ybh-fx.css` + `js/ybh-fx.js`、给 body 加 fx-on、
 *        输出背景层。进度条与回到顶部**不输出**（主题已有 `.scrollbar#bar`
 *        与 `#moblieGoTop`）。背景层留了 YBH_HOME_FX_BG 开关。
 */
require_once get_template_directory() . '/inc/ybh/home-fx.php';

/**
 * 8.11) 右下角控制台的首次访问引导气泡（T34）：
 *       控制台只有图标且默认 scale(0) 隐藏，访客（连站长）都容易忽略它。
 *       首次访问弹一次气泡并给按钮加呼吸光环，点一下即开控制台。
 */
require_once get_template_directory() . '/inc/ybh/console-hint.php';

/**
 * 8.12) 文章封面取图 · 批量按序分配（T38）
 *
 *       原状：每张卡片各写一个 `rand-cover.php?img=w&<随机数>`，首页 10~14 张卡
 *       就是 10~14 次请求（还各带一次 302）。现在渲染前**一次从本机索引抽好一批**，
 *       卡片按顺序取用 ⇒ 图片地址直接进 HTML，连 302 都省了，且同页不重复。
 *       站长若配了别人的外链封面则不接管。见 inc/ybh/covers.php。
 */
require_once get_template_directory() . '/inc/ybh/covers.php';

/**
 * 8.13) 首屏加载层「秒现」+ 资源非阻塞（T85）
 *
 *       ① 遮罩样式内联到 <head> 最前，不再等 6 个 render-blocking CSS；
 *       ② 前台所有 media=all 样式表改为 preload → onload（noscript 回退）；
 *       ③ jQuery / jQuery Migrate / page.js 加 defer，解析器不再卡在 head。
 *       与下面的 preload-tune 配合：样式回齐（或到硬上限）后再撤遮罩。
 *       见 inc/ybh/preload-boot.php。
 */
require_once get_template_directory() . '/inc/ybh/preload-boot.php';

/**
 * 8.13b) 预加载遮罩的退场时机（T39 → T85）
 *
 *       旧版在 wp_footer 才执行，只等首屏图；现在由 header.php 在 #preload 之后
 *       直接调用，增加「样式表已就绪」门控 + 600ms 最短展示 + 3.6s 硬上限。
 *       见 inc/ybh/preload-tune.php。
 */
require_once get_template_directory() . '/inc/ybh/preload-tune.php';

/**
 * 8.14) 首页展示区 · 三段式数据层（T84）
 *
 *       原首页「展台」把 8 个分类与 4 个文集混在同一个 Bento 网格里（尺寸/字号/悬停
 *       完全相同），分类与文集零层级；卡片只有图 + 标题 + 一句话，**没有篇数与更新时间**，
 *       于是「小说 51 篇」和「其他 1 篇」占地一样大。
 *       现改为三段式（分类书目卡 / 文集期刊卡 / 精选简报条），数据在这里**一次备好并缓存**：
 *       Transient + 单点版本戳失效（发文、改分类、删文后所有语言的缓存一并过期），
 *       缓存命中时首页 0 次新增查询。**保留旧展台作回退** —— index.php 按总开关分流，
 *       出问题关掉 `ybh_showcase_enable` 即可整个切回去，不需要回滚代码。
 *       见 inc/ybh/home-showcase.php。
 */
require_once get_template_directory() . '/inc/ybh/home-showcase.php';
require_once get_template_directory() . '/inc/ybh/journal.php';

/**
 * 9.7b) 首屏封面兜底 + `imgError` 提前定义
 *       冷访问时 app.js 的封面链路（IndexedDB 缓存那条）实测跑不通，首屏会是一整屏空白；
 *       另外 `imgError` 只在 app.js 末尾才挂上，首屏「去懒加载」的图先触发 onerror 就会报未定义。
 *       两件事都在这个模块里兜住，详见 inc/ybh/hero-cover.php 文件头说明。
 */
require_once get_template_directory() . '/inc/ybh/hero-cover.php';

/**
 * 9.7c) Quiz 插件资源按需加载
 *       插件把全部前端资源挂在 wp_enqueue_scripts 上，全站无差别加载；实测首页白白
 *       加载了 6 个 CSS + 6 个 JS。这里在最后一步判断本页有没有测验，没有就摘掉。
 *       见 inc/ybh/quiz-assets.php。
 */
require_once get_template_directory() . '/inc/ybh/quiz-assets.php';

/**
 * 9.7c-2) 前端减重（通用项）
 *       目前是「匿名访客不加载 dashicons」：后台图标字体约 35 KB，前端实测零使用。
 *       见 inc/ybh/frontend-weight.php。
 */
require_once get_template_directory() . '/inc/ybh/frontend-weight.php';

/**
 * 9.7d) 上游 CDN 资源本地化（Sakurairo vision）
 *       懒加载占位图 / 波浪 / 播放暂停 / 社交图标默认从 s.nmxc.ltd 取，
 *       实测该 CDN TLS 0.75s、首字节 0.79s，首页引了 11 个而合计只有 35 KB。
 *       已镜像到 uploads/ybh-vision/，这里把 vision_resource_basepath 指过去。
 *       见 inc/ybh/local-vision.php。
 */
require_once get_template_directory() . '/inc/ybh/local-vision.php';

/**
 * 9.7e) 分页「跳至某页」输入框
 *       站点文章 8 页，而页码条只列首尾与当前页附近，想跳中间某页只能一页页点。
 *       标记在 index.php 输出，交互（回车跳转、越界夹取、锚点规则）在本模块。
 */
require_once get_template_directory() . '/inc/ybh/pagejump.php';

/**
 * 9.7f) WangEditor 5（附加入口，保留原 TinyMCE）
 *       国产开源富文本编辑器，对中文排版更贴心。它与经典编辑器的 TinyMCE
 *       无法共用同一个 #content，所以做成「并存」：编辑页多一个入口，
 *       点开是全屏面板，关闭时把 HTML 写回 #content，原编辑器完全不受影响。
 *       见 inc/ybh/wangeditor.php。
 */
require_once get_template_directory() . '/inc/ybh/wangeditor.php';

/**
 * 9.7h) 内容规范化（两个编辑器共用）
 *       把 js/ybh-content.js 挂到编辑页，统一「进出编辑器」的内容归约 ——
 *       修「切换编辑器多出回车空行」与「编辑后段间距变小」
 *       （后者真凶是内联 margin:0 压过了主题的 p { margin: 0 0 10px }）。
 *       两个编辑器共用同一份，见 inc/ybh/content-normalize.php。
 *
 *       注：曾经还有 editor-default.php（默认编辑器偏好）与 editor-publish.php
 *       （面板内发布），按用户要求**已回退** —— WangEditor 只作文字输入工具。
 */
require_once get_template_directory() . '/inc/ybh/content-normalize.php';

/**
 * 9) 随机封面默认改走主题自带的轻量端点 rand-cover.php
 *
 *    原先走主题内建 REST（/wp-json/sakura/v1/gallery?img=w）：每次请求都要**完整启动
 *    WordPress**（内核+插件+主题）再 302，而首页有 **10 张封面** ⇒ 一次访问 = 10 次重量级
 *    PHP 启动，是首页最大的性能黑洞。
 *    rand-cover.php **不加载 WordPress**，直读 imglist.json 后 302，耗时从数百毫秒降到几毫秒；
 *    该端点自带 `Cache-Control: max-age=60`，一分钟内复用同一次随机结果 ——
 *    既大幅减少请求，又保留「每次刷新基本都换图」的随机感。
 *
 *    只在设置**确实是「使用主题内建图库」**时才改写 —— 该开关（random_graphs_options）
 *    的取值实测为 `gallery`（另有 `internal_api` 与空值也算内建）；若你显式切成 `external_api`
 *    并填了自己的外链，则完全尊重你的设置。
 *    注意：`random_graphs_link` 里可能残留上游默认的外链（如 api.kuroko.cn / api.fuukei.org），
 *    那在 `gallery` 模式下并不会被使用，因此判断只看开关，不看那个链接。
 */
add_filter('option_iro_options', 'ybh_cover_api_endpoint');
function ybh_cover_api_endpoint($value)
{
    if (!is_array($value)) {
        return $value;
    }

    $opt = isset($value['random_graphs_options']) ? (string) $value['random_graphs_options'] : '';

    // '' / 'gallery' / 'internal_api' 都表示「用主题自带图库」；只有 external_api 表示自定义外链
    if (!in_array($opt, array('', 'gallery', 'internal_api'), true)) {
        // external_api：若仍指向主题自带的旧端点，读时迁移到 api 站 —— 去掉一次 PHP 转发。
        // 2026-12-06：库里的值会被后台保存写回旧地址，所以必须在读取侧兜住。
        $own = '/wp-content/themes/SakurairoYBH/rand-cover.php';
        $api = 'https://api.yibianhui.cn/legacy/rand-cover.php';
        foreach (array('random_graphs_link', 'random_graphs_link_mobile') as $k) {
            $v = isset($value[$k]) ? (string) $value[$k] : '';
            if ($v !== '' && strpos($v, $own) !== false) {
                $q = strpos($v, '?');
                $value[$k] = $api . ($q === false ? '' : substr($v, $q));
            }
        }
        return $value;   // 其余自定义外链不动
    }

    $base = get_template_directory_uri() . '/rand-cover.php';
    $value['random_graphs_options']     = 'external_api';
    $value['random_graphs_link']        = $base . '?img=w';   // 桌面：横图
    $value['random_graphs_mts']         = true;
    $value['random_graphs_link_mobile'] = $base . '?img=l';   // 移动：竖图（与原内建分支一致）

    return $value;
}

/**
 * 9.7) 图标（favicon）换成本地小图
 *
 *     主题默认的 `favicon_link` 指向 `s.nmxc.ltd/sakurairo_vision/@3.0/basic/favicon.ico`
 *     —— **实测 160 KB**，是整页第 2 大的资源（仅次于某个 565 KB 的友链头像），
 *     而且是一次**跨站请求**（国内访问那个 CDN 未必快）。
 *     一个 favicon 占整页 10% 的流量，很不划算。
 *
 *     处理：只在 `favicon_link` **还是默认外链或为空**时才改成本地图标
 *     （`uploads/ybh-brand/` 下，64×64 PNG，**1.2 KB**，省 99%）。
 *     站长若自己填过图标地址，一律不动 —— 与 §9 改封面端点同一个分寸。
 */
add_filter('option_iro_options', 'ybh_local_favicon');
function ybh_local_favicon($value)
{
    if (!is_array($value)) {
        return $value;
    }

    $cur = isset($value['favicon_link']) ? (string) $value['favicon_link'] : '';
    // 空 或 仍指向那个外部 CDN ⇒ 视为"没自己设过"
    if ($cur !== '' && strpos($cur, 'nmxc.ltd') === false) {
        return $value;
    }

    $value['favicon_link'] = content_url('/uploads/ybh-brand/favicon64.png');
    return $value;
}

/**
 * 9.5) 取消「更早的文章」自动加载（滚动到页面底部不再自动翻页）
 *
 *     现象：滚到页脚就会自动 AJAX 追加下一批文章，页脚被不断顶走 ⇒ 无法与页脚交互。
 *     根因：`js/app.js` 里有个 IntersectionObserver 观察 `.footer-content`，一旦进入视口，
 *     就读 `#add_post_time` 的 title 当作延时 —— `title="0"` 等于「立刻加载」。
 *     title 的值来自后台选项 `page_auto_load`；主题**默认值本就是 `233`**
 *     （后台下拉里的「do not autoload」，见 opt/options/theme-options.php），
 *     但本站数据库里存的是 `0`，于是每次滚到底都秒加载。
 *
 *     处理：在 `option_iro_options` 过滤器里把 `page_auto_load` 强制回 `233`。
 *     app.js 的回调读到 title="233" 即不再挂 setTimeout ⇒ 自动加载被关闭；
 *     而**手动**点击（绑在 `#pagination` 上的 h 处理，调用 m()）是在 f() 里**无条件**注册的，
 *     所以「更早的文章」按钮照常可用，只是不再自动触发。
 *
 *     需要恢复自动加载：删掉本段 add_filter 即可（后台「下一页自动加载」选项保持原样）。
 *     顺带一提：本文件第 10 节已把 app.js 的延时解析由 parseInt 改成 parseFloat，
 *     使后台可填小数（如 0.5 秒）—— 与本次改动互不影响。
 */
add_filter('option_iro_options', 'ybh_disable_auto_load');
function ybh_disable_auto_load($value)
{
    if (!is_array($value)) {
        return $value;
    }
    $value['page_auto_load'] = '233';   // 主题内建哨兵值：do not autoload

    return $value;
}

/**
 * 9.6) 主页文章列表：把「显示更多文章」改成**真分页**，每页 12 篇
 *
 *     `index.php` 本来就两套都写好了，切换只是改一个选项：
 *       · `pagenav_style == 'ajax'` → `#pagination` 的「更早的文章」+ AJAX 追加下一页
 *       · 否则                      → `<nav class="traditional-pagination">` + `paginate_links()`
 *
 *     用过滤器强制、而不是去改数据库里的选项，理由与 9.5 一致：
 *       · 跟着代码走，换服务器 / 恢复备份 / 别人在后台误点都不会丢；
 *       · 和 9.5 的 `page_auto_load` 覆写成对出现，后人一眼能看全"分页这块被改过什么"。
 *
 *     每页篇数：**过滤 `posts_per_page` 选项本身**，而不是改主查询。
 *     为什么不是 `pre_get_posts`：`tpl/content-thumb.php` 里的文章列表用的是
 *     **自定义 `WP_Query`**，它直接读 `get_option('posts_per_page')`
 *     （第 54 行，注释写着"每页显示文章数量由 WordPress 设置决定"）。
 *     只改主查询会出现「分页按 12 篇算出 8 页、列表却每页渲染 10 篇」的脱节
 *     —— 第一版就是这么写的，上线后才发现（页数对了、篇数没变）。
 *     过滤选项则一个机制同时覆盖：主查询、那个自定义查询，以及分页数学。
 *
 *     想要回 AJAX：把 YBH_TRADITIONAL_PAGINATION 定义为 false（或注释掉本段）。
 */
if (!defined('YBH_TRADITIONAL_PAGINATION')) {
    define('YBH_TRADITIONAL_PAGINATION', true);
}
if (!defined('YBH_POSTS_PER_PAGE')) {
    define('YBH_POSTS_PER_PAGE', 12);
}

add_filter('option_iro_options', 'ybh_force_traditional_pagination');
function ybh_force_traditional_pagination($value)
{
    if (!YBH_TRADITIONAL_PAGINATION || !is_array($value)) {
        return $value;
    }
    // 'np' = 非 ajax 分支，走 index.php 里的 traditional-pagination
    $value['pagenav_style'] = 'np';

    return $value;
}

/**
 * 每页 12 篇：拦在 `get_option('posts_per_page')` 上。
 *
 * ⚠️ 这是**强制**语义：在后台「设置 → 阅读」里改成别的数，也会被这里覆盖成 12。
 *    想让后台说了算，把 YBH_TRADITIONAL_PAGINATION 定义为 false 即可。
 *    用 pre_option_ 而不是去写数据库，是为了跟着代码走：
 *    换服务器、恢复旧备份、别人在后台误点，都不会把这个值弄回去。
 */
add_filter('pre_option_posts_per_page', 'ybh_posts_per_page');
function ybh_posts_per_page($value)
{
    if (!YBH_TRADITIONAL_PAGINATION) {
        return $value;
    }

    return YBH_POSTS_PER_PAGE;
}

/**
 * 10) 前端 JS 的缓存键
 *
 *     主题用 IRO_VERSION 作 app.js 的版本参数，而那个值不随 YBH 的改动变化；
 *     偏偏宝塔给 `.js` 配了 12 小时缓存 ⇒ 改完 app.js，访客（含自己）会在半天内
 *     继续拿到旧文件，很难察觉。这里给 app / app-page 的 URL 追加 YBH 版本号，
 *     版本一动 URL 就变，缓存自然失效。
 *
 *     配套：`js/app.js` 中自动加载下一页的延时由 `1e3*parseInt(e,10)` 改为
 *     `1e3*parseFloat(e)`，这样后台「自动加载延时」可以填小数（如 0.5 秒）；
 *     原来用 parseInt 会把 0.5 截断成 0（等于立刻触发）。
 */
add_filter('script_loader_src', function ($src, $handle) {
    static $map = array(
        'app'      => 'js/app.js',
        'app-page' => 'js/page.js',
    );
    if (isset($map[$handle])) {
        // 用**文件修改时间**当版本号（见 ybh_asset_ver 的注释）：
        // 改完 JS 一存盘就失效缓存，不必再依赖有人记得升 YBH_VERSION。
        $src = add_query_arg('ybh', ybh_asset_ver($map[$handle]), $src);
    }
    return $src;
}, 10, 2);

/**
 * 7) 上传图片自动转 WebP（GitHub issue #2）。
 *    - 拦截 wp_handle_upload：jpg/png 落盘即用 GD 转为 WebP 并替换文件，
 *      url/类型同步改写；原图不保留（避免双份占用）。
 *    - 动画图（GIF/APNG）、SVG 等非 GD 可处理类型自动跳过。
 *    - 可在「YBH 魔改 → 性能」关闭或调整质量（默认开，质量 82）。
 *    - GD 无 WebP 支持时静默降级为原格式，不影响上传。
 */
add_filter('wp_handle_upload', 'ybh_upload_to_webp');
function ybh_upload_to_webp($upload)
{
    if (!iro_opt('ybh_webp_convert', true)) {
        return $upload;
    }
    if (empty($upload['file']) || empty($upload['type'])) {
        return $upload;
    }
    // 仅处理 jpeg/png；gif（可能含动画）/webp(已是)/svg 等跳过
    if (!in_array($upload['type'], array('image/jpeg', 'image/png'), true)) {
        return $upload;
    }
    if (!function_exists('imagecreatefromjpeg') && !function_exists('imagecreatefrompng')) {
        return $upload;
    }
    // GD WebP 支持检测（imagewebp 存在且 gd info 声明 WebP）
    if (!function_exists('imagewebp')
        || !function_exists('gd_info')
        || stripos(implode('', gd_info()), 'webp') === false) {
        return $upload;
    }

    $path = $upload['file'];
    $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($ext, array('jpg', 'jpeg', 'png'), true)) {
        return $upload;
    }

    // PNG 走无歧义加载（透明通道），JPEG 走 imagecreatefromjpeg
    if ($ext === 'png' && function_exists('imagecreatefrompng')) {
        $img = @imagecreatefrompng($path);
    } elseif (function_exists('imagecreatefromjpeg')) {
        $img = @imagecreatefromjpeg($path);
    } else {
        return $upload;
    }
    if (!$img) {
        return $upload; // 解码失败保留原文件
    }

    if (function_exists('imagepalettetotruecolor')) {
        imagepalettetotruecolor($img);
    }
    if (function_exists('imagealphablending')) {
        imagealphablending($img, true);
        imagesavealpha($img, true);
    }

    $quality = (int) iro_opt('ybh_webp_quality', 82);
    if ($quality < 50 || $quality > 95) {
        $quality = 82;
    }

    $webp_path = $path . '.webp_tmp';
    if (!@imagewebp($img, $webp_path, $quality)) {
        imagedestroy($img);
        if (is_file($webp_path)) {
            @unlink($webp_path);
        }
        return $upload; // 编码失败保留原文件
    }
    imagedestroy($img);

    // webp 反而更大（如低色彩 png）→ 放弃转换，保留原图
    if (filesize($webp_path) >= filesize($path)) {
        @unlink($webp_path);
        return $upload;
    }

    // 目标文件名：替换扩展名为 .webp，同步改写 url 与 MIME
    $new_path = preg_replace('/\.(jpe?g|png)$/i', '.webp', $path);
    if ($new_path === $path) {
        @unlink($webp_path);
        return $upload;
    }
    @unlink($path);                 // 原图不保留，避免双份占用
    rename($webp_path, $new_path);
    $upload['file'] = $new_path;
    $upload['type'] = 'image/webp';
    $upload['url']  = preg_replace('/\.(jpe?g|png)$/i', '.webp', $upload['url']);
    return $upload;
}

/* ---------------------------------------------------------------------------
 * 登录 / 重置密码
 * ------------------------------------------------------------------------- */

/**
 * 重置密码链接的有效期。
 *
 * WordPress 默认 `password_reset_expiration` = DAY_IN_SECONDS，也就是**只有 24 小时**。
 * 超时后 wp-login.php 会把用户 302 到
 * `wp-login.php?action=lostpassword&error=expiredkey`，显示「密码重置链接已过期」。
 * 投稿者往往隔天才翻邮件，因此这条「链接失效」会反复出现。
 *
 * 这里放宽到 7 天。要收紧（或配合安全插件调整）就改 YBH_PASSWORD_RESET_DAYS。
 * 注：重置成功后 WordPress 会立刻清空 user_activation_key，链接随即失效；
 * 重复申请也会覆盖旧密钥，使更早那封邮件里的链接失效 —— 这两种属于设计行为。
 */
if (!defined('YBH_PASSWORD_RESET_DAYS')) {
    define('YBH_PASSWORD_RESET_DAYS', 7);
}

add_filter('password_reset_expiration', function ($expiration) {
    $days = (int) YBH_PASSWORD_RESET_DAYS;
    if ($days < 1) {
        $days = 1;
    }
    // 用 max()：若安全插件已经把有效期放宽得更长，就不要反而缩短它。
    return max((int) $expiration, $days * DAY_IN_SECONDS);
}, 20);

/* ---------------------------------------------------------------------------
 * 10) 低端设备探测：在 <html> 上打 ybh-lite，交给 CSS 削弱/移除动效
 * ------------------------------------------------------------------------- */

/**
 * 为什么必须是内联脚本：
 * 若等外部 JS 加载后再加类，页面会先按「完整动效」渲染一帧再切换，
 * 低端设备上这一帧恰好最贵（毛玻璃 + 滤镜 + 位移动画同时上演），
 * 观感是明显的闪烁与卡顿。所以放在 wp_head 最靠前的位置同步执行。
 *
 * 判定依据（任一命中即降级）：
 *   · navigator.deviceMemory ≤ 4       —— 设备内存小（仅 Chromium 系支持）
 *   · navigator.hardwareConcurrency ≤ 2 —— 极低端兜底（非 Chromium 时唯一可用信号）
 *   · connection.saveData              —— 用户主动开启省流
 *   · effectiveType 为 2g             —— 网络极慢
 * 不把「4 核」单独当作低端依据：桌面四核（i3 / 老 U）配 8G 内存并不算低端，
 * 只看核心数会误伤一大批正常设备。
 *
 * 逃生舱：localStorage['ybh_force_full'] = '1' 强制完整动效，
 * '0' 强制降级 —— 便于按设备实测对比。
 */
add_action('wp_head', 'ybh_client_prefs', 1);
function ybh_client_prefs()
{
    if (is_admin() || is_feed() || is_robots()) {
        return;
    }
    ?>
    <script>
    (function () {
      var h = document.documentElement;
      /* --- 11) 紧凑模式：必须同步应用，否则会先按大卡片渲染一帧再跳变 ---
         T26 起默认开启；T34 起「默认值」做成了后台设置项
         （「YBH 魔改 → 文章列表 → 默认启用紧凑模式」，选项名 ybh_compact_default）。
         优先级：访客在控制台里显式点过（存了 '1'/'0'）＞ 站点设置里的默认值。
         这样站长可以决定新访客的第一印象，而老访客的自选不会被覆盖。 */
      try {
        var savedC = localStorage.getItem('ybh_compact');
        var defC = <?php echo iro_opt('ybh_compact_default', true) ? "'1'" : "'0'"; ?>;
        if (savedC === '1' || ((savedC === null || savedC === '') && defC === '1')) h.classList.add('ybh-compact');
      } catch (e) {}

      /* --- 10) 低端设备探测 --- */
      try {
        var force = null;
        try { force = localStorage.getItem('ybh_force_full'); } catch (e) {}
        if (force === '1') { h.classList.add('ybh-full'); h.classList.remove('ybh-lite'); return; }
        if (force === '0') { h.classList.add('ybh-lite'); return; }

        var nav = navigator;
        var mem = nav.deviceMemory || 0;                 // 仅 Chromium 系
        var cores = nav.hardwareConcurrency || 0;
        var conn = nav.connection || nav.mozConnection || nav.webkitConnection || {};
        var et = conn.effectiveType || '';

        var lite = (mem && mem <= 4) ||
                   (cores && cores <= 2) ||
                   conn.saveData === true ||
                   /(^|-)2g$/.test(et);
        if (lite) h.classList.add('ybh-lite');
      } catch (e) { /* 探测失败则维持完整动效，不干扰页面 */ }
    })();
    </script>
    <?php
}

/**
 * 紧凑模式开关：右下角控制台（#changskin → .skin-menu）里的按钮。
 *
 * 为什么不改 js/app.js：那是 webpack 打包的压缩产物，手改会在下次
 * 构建/升级时被覆盖，也无法在源码层维护。这里用一小段独立脚本绑定，
 * 与字体/日夜模式共用同一套 localStorage 记忆习惯（ybh_compact）。
 *
 * ⚠️ 必须用「事件委托 + DOMContentLoaded」，不能「取元素后 addEventListener」：
 *   本脚本挂在 wp_footer，但 footer.php 是**先**调 wp_footer()（第 92 行）
 *   再输出 .skin-menu（第 93 行起，按钮在第 145 行）。也就是说脚本执行时
 *   按钮在 DOM 里根本不存在 ⇒ querySelector 返回 null，监听器被静默丢弃。
 *   v1.2.5~1.2.7 的「紧凑」按钮点了没反应，就是这个原因
 *   （主题自身用 (0,s.Gc)() 包裹也是同一套纪律：readyState 非 loading 才立即跑）。
 */
add_action('wp_footer', 'ybh_compact_toggle_script', 99);
function ybh_compact_toggle_script()
{
    if (is_admin() || is_feed() || is_robots()) {
        return;
    }
    ?>
    <script>
    (function () {
      var h = document.documentElement;
      var SEL = '.skin-menu .ybh-compact-toggle';

      function sync() {
        var btn = document.querySelector(SEL);
        if (btn) btn.classList.toggle('selected', h.classList.contains('ybh-compact'));
      }

      /* 事件委托：document 始终存在，按钮何时被插入 DOM 都不会漏绑 */
      document.addEventListener('click', function (e) {
        var el = e.target;
        var t = (el && el.closest) ? el.closest(SEL) : null;
        if (!t) return;
        var on = h.classList.toggle('ybh-compact');
        try { localStorage.setItem('ybh_compact', on ? '1' : '0'); } catch (err) {}
        sync();
      });

      /* 首次进入时把已保存的状态反映到按钮选中态 */
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sync);
      } else {
        sync();
      }
    })();
    </script>
    <?php
}

/* ---------------------------------------------------------------------------
 * 11) 自建头像 API（T24）
 * ------------------------------------------------------------------------- */

/**
 * 接管全站头像：`get_avatar_url` 优先级 1000 压过 WPAvatar 的 999，
 * 无头像的邮箱一律走站点自建默认图（img/ybh-default-avatar.webp），
 * 不再出现 WP 的 mystery 灰色小人或 Cravatar 的 `d=mm` 占位图；
 * 注册用户可在后台资料页 / 前台短代码里自行上传。
 *
 * 配套端点 `ybh-avatar.php`（主题根目录，**不加载 WordPress**，照 rand-cover.php 的做法）。
 * 细节与「为什么优先级是 1000」见 inc/ybh/avatar.php 的文件头注释。
 */
require_once get_template_directory() . '/inc/ybh/avatar.php';

/* ---------------------------------------------------------------------------
 * 12) 前台个人资料页（T34）
 * ------------------------------------------------------------------------- */

/**
 * 新建一个页面写 `[ybh_profile]` 即成资料页（默认 slug `profile`）：
 * 头像 / 昵称 / 显示名 / 个人网站 / 个人简介 / 修改密码 / 我的投稿。
 *
 * 顶部用户菜单原先指向 wp-admin/profile.php，现已改指本页；
 * 页面本身**强制不缓存**（登录用户专属内容，缓存会把别人的资料露出去）。
 */
require_once get_template_directory() . '/inc/ybh/profile.php';

/* ---------------------------------------------------------------------------
 * 13) 分页统一 + 搜索「搜人」（T62 / T63）
 * ------------------------------------------------------------------------- */

/**
 * 全站唯一分页器 `ybh_render_pagination()`（实现见 `tpl/pagination.php`）。
 *
 * 背景：本站原本有**四套**分页器 —— 主页 `nav.traditional-pagination`、
 * 作者页 `nav.navigator`、归档页只有上下页箭头、搜索页 `the_posts_pagination()`，
 * 同一件事四种观感（用户反馈「作者页用了另一种分页器」）。现在
 * `index.php` / `author.php` / `archive.php` / `search.php` 共用这一份，
 * 也就是主场那套「页码条 + 跳页框」。
 *
 * ⚠️ 跳页框的交互（事件委托、URL 由 `data-pattern` 生成）仍写在
 * `inc/ybh/pagejump.php`（第 8 节更早加载），两者是同一件事的两半。
 */
require_once get_template_directory() . '/tpl/pagination.php';

/**
 * 作者信息的**唯一数据源**：`ybh_author_profile($uid)` 返回
 * 显示名 / 昵称 / 简介 / 个人网站 / 头像 / 作品数 / 角色 / 社交链接（过滤器）。
 *
 * 作者页卡片（`tpl/author-card.php`）与搜索「搜人」（`inc/ybh/user-search.php`）
 * 都读它 —— 一处查询、多处展示，避免字段漂移。**只读**：写仍然只发生在
 * `inc/ybh/profile.php` 的表单处理器里。
 */
require_once get_template_directory() . '/inc/ybh/author-profile.php';

/**
 * 作者个人信息卡渲染（`ybh_render_author_card()`）：作者归档页头部。
 * 把原来 `author.php` 里的内联 `<style>` 一并收进了 `css/ybh.css` 的 T62 段
 * —— 内联样式在 pjax 下会被反复注入。
 */
require_once get_template_directory() . '/tpl/author-card.php';

/**
 * 个人资料字段注册表（T61）：社交账号清单 + 值清洗 + `ybh_author_social_links`
 * 过滤器的提供方（作者页信息卡与搜人卡片都在消费这条过滤器）；
 * 同时负责在 wp-admin 的「个人资料 / 添加用户 / 编辑用户」表单里隐藏
 * 姓 / 名两行（本站只用昵称与显示名）。
 */
require_once get_template_directory() . '/inc/ybh/profile-fields.php';

/* ---------------------------------------------------------------------------
 * 15) 前台编辑器（T64）
 * ------------------------------------------------------------------------- */

/**
 * 把写作界面搬到前台：`/write/`（不建页面、不改 rewrite，见文件头说明）。
 *
 *   · 投稿同学（`edit_posts` 但无 `publish_posts`）→ 按钮是「保存草稿 / 提交审核」，
 *     服务端也强制只允许 `draft|pending`；
 *   · 编辑 / 管理员 → 「保存草稿 / 发布」，且首页与资料页的写作入口仍指向 wp-admin
 *     （他们需要分类、标签、封面这些字段）；
 *   · 保存端点 `ybh_front_save` 在 `inc/ybh/quick-save.php` 里；
 *   · 编辑器产物 1.3 MB **只在真的要显示编辑器时入队**。
 */
require_once get_template_directory() . '/inc/ybh/frontend-editor.php';
require_once get_template_directory() . '/inc/ybh/frontend-editor-mce.php';
require_once get_template_directory() . '/inc/ybh/submission-formats.php';

/* ---------------------------------------------------------------------------
 * 16) 文章语言 / 地区字形（T65）
 * ------------------------------------------------------------------------- */

/**
 * 文章级语言：`post_meta._ybh_lang`（白名单 zh-Hans / zh-Hant / zh-HK / ja / ko）。
 *
 *   · 输出：文章页的 `.entry-content` 带 `lang="…"`（`css/ybh.css` 里那组 `:lang()`
 *     规则据此选地区字形；**不动 `<html lang>`**，导航与页脚仍是站点语言）；
 *   · 编辑：前台写作页有语言下拉；后台「发布」框也有一份（经典与区块编辑器共用）；
 *   · ⚠️ 字体成本：非简体语言**不加载**未切片的更纱 TC/HC/J/K（7.7–8.5 MB），
 *     改用系统地区字体 —— 详见 `inc/ybh/post-language.php` 文件头。
 */
require_once get_template_directory() . '/inc/ybh/post-language.php';

/* ---------------------------------------------------------------------------
 * 17) 多余空行守卫（发布时检查 + 一键清理）
 * ------------------------------------------------------------------------- */

/**
 * 保存时检查正文里「被两个真实段落包夹的空段」——这类空段是**保存链路带进来的**，
 * 不是作者敲的（历史文章最严重的一篇 165 段里 82 段是空的）。
 *
 *   · **只提醒，不自动改**（站长明确要求）：前台写作页给一条提示 + 「一键清理」按钮；
 *     后台编辑页给一条带按钮的提示；
 *   · 判据与 T58 数据清理脚本**完全一致**：只删被真实段包夹的空段；
 *     连续空档、`[fn]…[/fn]` 内、`<pre>/<code>/<table>/<ul>` 等容器内一律不动。
 *
 * 模块说明见 `inc/ybh/blank-line-guard.php`。
 */
require_once get_template_directory() . '/inc/ybh/blank-line-guard.php';

/* ---------------------------------------------------------------------------
 * 18) 评论区：注册用户指向作者页 + 显示当前昵称（C 批）
 * ------------------------------------------------------------------------- */

/**
 * 实测的两个现象：点评论里的用户进不去他的页面（注册用户的 `comment_author_url`
 * 基本是空的）、以及用户改了显示名之后评论里还是旧名字。
 *
 * 做法是挂 `get_comment_author_url` / `get_comment_author` 两个**自带过滤器**：
 * 注册用户的评论一律指向 `get_author_posts_url()` 与当前 `display_name`；
 * **访客评论一律原样保留**（他自己填的网址与昵称仍然算数）。
 * 另在 `profile_update` 时清一次页面缓存，否则"改了名字但页面是缓存"的老名字还在。
 *
 * 见 `inc/ybh/comment-author.php`；想临时关掉：`add_filter('ybh_comment_author_link', '__return_false');`
 */
require_once get_template_directory() . '/inc/ybh/comment-author.php';

/* ---------------------------------------------------------------------------
 * 19) Web 应用教程页 `/pwa-guide/`（C 批 · 站长要求）
 * ------------------------------------------------------------------------- */

/**
 * 吸底那条「把本站装到主屏幕」的提示，原来只有「以后再说」——想弄清楚的人没有出口。
 * 这里提供：
 *   · 短代码 `[ybh_pwa_guide]`（排版与文案随主题版本走，和更新日志页同一套路）；
 *   · `/pwa-guide/` 页面由 `admin_init` **幂等自动创建**（slug 已存在就不动）；
 *   · 提示条里的「查看详情」与客户端下载页都指向它。
 *
 * 见 `inc/ybh/pwa-guide.php`。
 */
require_once get_template_directory() . '/inc/ybh/pwa-guide.php';

/* ---------------------------------------------------------------------------
 * 20) 多语言（T66）
 * ------------------------------------------------------------------------- */

/**
 * 英文 + 日文两套界面语言（**文章正文不在范围内**，站长已定 L3 暂缓）。
 *
 *   · 语言放 URL（`?lang=en`）+ cookie 记住选择；`<html lang>` 与 `hreflang` 跟着变；
 *   · 默认语言（简体中文）**保持被页面缓存**；非默认语言**不走缓存**（`DONOTCACHEPAGE`
 *     + `Vary: Cookie`），否则缓存会把英文页面喂给中文访客；
 *   · 界面文案走 `ybh_t()`（key 就是中文原文，缺译回退中文）；
 *     主题与核心文案走 WordPress 自己的 `locale`（只在前台切，后台保持站长设置）。
 *
 * 见 `inc/ybh/i18n.php` 与 `inc/ybh/i18n-strings.php`。
 */
require_once get_template_directory() . '/inc/ybh/i18n.php';
/**
 * 简体 → 繁体转换：`zh-Hant` 下没有人工译文时把中文原文转成繁体（含地区用词），
 * 主题自身 gettext 文案也走同一套转换。人工校订的译文（工作台批准）优先级更高。
 */
require_once get_template_directory() . '/inc/ybh/i18n-zh-hant.php';
require_once get_template_directory() . '/inc/ybh/i18n-strings.php';
/**
 * 固定页面的译文（L2）：正文存在库里的页面（隐私政策 / Cookie 政策 / 用户协议…）
 * 用 post meta 存英文/日文版本，前台按当前语言替换 —— 不必为每种语言建一个页面。
 * 编辑页面时下方会多一个「多语言译文」框；留空即回退中文。
 */
require_once get_template_directory() . '/inc/ybh/i18n-pages.php';
/**
 * 多语言提案系统（T66d）：类 Crowdin 的"多提案 + 管理员批准"。
 *   账号复用主站（JWT 换 token）→ 提案存自建表 → 批准后写 uploads 覆盖层
 *   + 重建 `languages/sakurairo-*.l10n.php`，并可撤销。后台在「工具 → 翻译提案」。
 *   REST 命名空间 `ybh-i18n/v1`（供 i18n.yibianhui.cn 工作台调用）。
 */
require_once get_template_directory() . '/inc/ybh/i18n-proposals.php';
/**
 * 翻译工作室（T66j）：**主站内的**翻译工作台页面 `/i18n/`。
 * 取代原来放在 i18n.yibianhui.cn 的静态站（同源、服务端渲染，不再有跨域/共用 cookie 的麻烦）。
 */
require_once get_template_directory() . '/inc/ybh/i18n-studio.php';

/* ---------------------------------------------------------------------------
 * 14) 底部浮层仲裁（T60）
 * ------------------------------------------------------------------------- */

/**
 * 首访时贴底元素可能同时出现四个（Cookie 横幅 / PWA 安装条 / 控制台引导气泡 /
 * 手机吸底操作条），z-index 高者压住低者 —— 实测最严重一处重叠 46,620 px²，
 * 低优先级的按钮根本点不到。
 *
 * 本模块是**判定层**：只写 `<html>` 上的 `ybh-ov-*` 状态类与 `--ybh-bottom-lift`
 * 变量，位置与显隐全部交给 `css/ybh.css` 的 T60 段（JS 没跑时还有 `:has()` 兜底）。
 * 优先级：Cookie 横幅 > PWA 条 > 控制台气泡 > 吸底操作条；吸底条**不隐藏**，
 * 而是抬到上面那条之上（它承载"我要投稿"，藏掉等于丢转化）。
 */
require_once get_template_directory() . '/inc/ybh/bottom-overlays.php';

/**
 * 搜索页「搜人」（T63）：结果区自建 `WP_User_Query`。
 *
 * 为什么不用主查询：`functions.php` 的 `customize_query_functions()` 挂在
 * `pre_get_posts` 上，**无条件覆写**搜索页的 `post_type` 并追加 `tax_query`
 * —— 任何"把用户塞进主查询"的写法都会被静默吃掉；而 `author` 也不是注册的
 * post type（它是保留查询变量）。所以用户结果自成一路。
 *
 * ⚠️ 隐私红线：`search_columns` 必须显式排除 `user_email`。
 * WordPress 在关键词命中 `@` 时会**默认只搜 `user_email`**，不改这一项
 * 等于开放邮箱枚举；详见 `inc/ybh/user-search.php` 文件头。
 */
require_once get_template_directory() . '/inc/ybh/user-search.php';

/**
 * 用户卡渲染（`ybh_render_user_card()`）。渲染函数放在 tpl 目录里是为了
 * 与 `tpl/content-*.php` 的既有惯例一致，故两个文件要一起加载。
 */
require_once get_template_directory() . '/tpl/user-card.php';

/**
 * MathJax 的 pjax 补课（T68）：主题上游只在**页面初始加载**时检测公式并排版，
 * pjax 换页后不重跑 —— 实测从别的页面点进数学文章，公式以原始 TeX 文本显示。
 * 本模块只在主题选项开着时挂一支很小的脚本：换页后重新排版；库不在场时懒加载。
 */
require_once get_template_directory() . '/inc/ybh/mathjax.php';

/**
 * 反馈功能（T68b）：`/feedback/` 前台反馈页 + 后台「反馈」文章类型 + 顶部导航入口。
 * 游客可提交（nonce + Honeypot + 10 分钟一条的频率限制），内容只进后台不上前台。
 */
require_once get_template_directory() . '/inc/ybh/feedback.php';
require_once get_template_directory() . '/inc/ybh/feedback-history.php';

/**
 * 中文斜体用霞鹜文楷（T71）：渲染层给含中文的斜体片段加 class="ybh-kai-italic"，
 * 由 css/ybh.css 里的独立字体族 'YBH Kai' 接管。详见该文件与 kai-italic.php 的说明。
 */
require_once get_template_directory() . '/inc/ybh/kai-italic.php';

/**
 * CDN 字体层（T75-A）：四组语义字体栈（YBH Sans / WK / Serif / Emoji），
 * 由 ZSFT + Google Fonts 国内镜像提供 @font-face，**全部非阻塞加载**
 * （preload+onload 换 rel + noscript 回退，见 inc/ybh/fonts-cdn.php 文件头）。
 * 字体栈定义、别名声明与 `ybh_fonts_cdn` 开关都在该文件里；图标开关
 * `ybh_local_fontawesome` 的消费点在本文件的 ybh_fontawesome_url()。
 *
 * 必须放在**本文件末尾**：它依赖上方 ybh_font_option_defaults() 已注册的
 * `option_iro_options` filter（字体栈迁移挂在那条链上），且其自身的
 * option filter 优先级(11) 要晚于字体栈迁移(10)。
 */
require_once get_template_directory() . '/inc/ybh/fonts-cdn.php';

/**
 * 片段级语言声明（T79b）：文章内嵌的日文/谚文/西里尔片段由渲染层自动
 * 声明 `lang`（块级补属性、行内包 <span>），让 :lang() 地区字形规则命中。
 * 源语言 `_ybh_lang` 保持单值不变（翻译方向语义不动）。
 * 必须在 i18n-pages.php（the_content 优先级 5 的译文替换）之后加载；
 * 本模块的注入 filter 挂优先级 99。
 */
require_once get_template_directory() . '/inc/ybh/inline-lang.php';

/**
 * 揭示守卫（T82-3 · E-13）：首页/pjax 卡片揭示链的可见性兜底。
 * 上游揭示链（opacity:0 + content-visibility:hidden + JS 加类）一断，
 * 首页卡片就是整片空白——本模块 1px 即揭 + 三重接管 + 8s CSS 兜底，
 * 保证内容绝不停在 opacity:0。纯前台 wp_footer 输出，见该文件头注释。
 */
require_once get_template_directory() . '/inc/ybh/reveal-guard.php';

/**
 * UStat 访问统计接入（T83）：主站访问量 + 关键入口点击。
 *
 * 落点是 `wp_footer`（优先级 90），**不在** pjax 的替换范围（`#page` /
 * `.footer-content` / `#app-js-before` / `title`）里 ⇒ 只在首屏加载一次、
 * 长期驻留；pjax 换页的 PV 由 UStat 自身对 `history.pushState` 的包装计数
 * （主题 pjax 走的正是 pushState），**不需要也不应该**在主题侧手动补计。
 *
 * 脚本受 Cookie 同意的「统计」类门控（`data-ybh-consent="analytics"`），
 * 优先级 90 必须早于 cookie-banner.php 的 99，占位标签才一定先入 DOM。
 * 详见该文件头注释。
 */
require_once get_template_directory() . '/inc/ybh/ustat.php';

/**
 * Preloader 提示语 + 近似进度（T82 · U17-2）：首屏遮罩期间的"功能提示 + 大概进度"。
 * 纯注入式：把提示/进度塞进主题既有的 #preload 内部，主题 app.js 撤遮罩时一并移除。
 * preload_animation 关闭时 #preload 不存在，本模块自动 no-op。详见该文件头注释。
 */
require_once get_template_directory() . '/inc/ybh/preload-hint.php';

