<?php
/**
 * YBH · 首屏加载层「秒现」+ 关键资源非阻塞（T85 · 2026-10-21）
 *
 * 站长需求（2026-10-21）：
 *   1. 打开首页要**很快**看到站点的加载动画，而不是先白屏几秒；
 *   2. 动画出现后可以让用户等一小段时间，这段时间里把版式/字体等资源拉下来；
 *   3. 字体不要阻断整页显示，等字体请求完成后再换上去（fallback → swap）。
 *
 * 原实现为什么做不到「秒现」：
 *   · #preload 的样式写在 inc/decorate.php，属于 wp_head 里的一整块内联 <style>；
 *   · head 里 jQuery / jquery-migrate 是**同步脚本**，按规范必须等前面所有
 *     `rel=stylesheet` 的 CSSOM 就绪才能执行 ⇒ 解析器卡在 head，body 里的
 *     #preload 根本还没被解析；
 *   · 而 6 个样式表（FontAwesome / block-library / 组合 CSS / ybh.css …）都是
 *     render-blocking，首帧还要再等它们下载完。
 *   实测冷加载：#preload 到 3.24s 才进 DOM，首帧 3.47s，用户前 3 秒看到纯白。
 *
 * 本模块做三件事（全部可单独关闭）：
 *   ① `ybh_preload_boot_css()`：把遮罩 + 双点动画 + 提示区样式**内联到 <head> 最前**，
 *      不依赖任何外部 CSS；即使后面所有样式都没回来，动画也能立刻画出来。
 *   ② `style_loader_tag` 过滤器：把前台所有 `media=all` 的样式表改成
 *      `rel=preload as=style` + `onload` 提升，并补 `<noscript>` 回退 ——
 *      样式不再阻塞首帧，但仍会以高优先级并行下载，加载完后由 preload-tune 统一放行。
 *   ③ `script_loader_tag` 过滤器：给 jQuery / jQuery Migrate / page.js 加 `defer`，
 *      让解析器不再卡在 head（jQuery 只在 defer 队列里按文档顺序执行，晚于解析、
 *      早于 DOMContentLoaded，`$(document).ready` 语义不变）。
 *
 * 关闭方式：
 *   · 不想改资源加载：删掉本文件在 bootstrap.php 的 require（① 的调用也会失效，
 *     需要同时把 header.php 里的调用删掉）；
 *   · 只关 ② / ③：把 YBH_NONBLOCK_CSS / YBH_DEFER_JQUERY 定义为 false。
 *
 * 纪律：
 *   · 只处理前台、只处理 `media=all`；`media=print` 等原样保留；
 *   · 后台 / 定制器预览 / 已登录管理员一律不动（避免管理工具栏闪一下）；
 *   · 没有 JS 时由 `<noscript>` 回退成阻塞样式表，页面照常显示。
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('YBH_NONBLOCK_CSS')) {
    define('YBH_NONBLOCK_CSS', true);
}
if (!defined('YBH_DEFER_JQUERY')) {
    define('YBH_DEFER_JQUERY', true);
}

/**
 * ① 第一帧就要用的样式：直接内联，位置在 header.php 的 <meta charset> 之后。
 *
 * 只复刻「遮罩 + 双点 + 提示文字容器」这几条规则，完整主题样式仍由 decorate.php
 * 与 ybh.css 负责；两边选择器同名同值，后到的主题规则不会改变外观。
 * 颜色读主题选项，与 #preloader_3 的既有配置保持一致。
 */
function ybh_preload_boot_css()
{
    if (!iro_opt('preload_animation', 'true')) {
        return;
    }
    $c1 = iro_opt('preload_animation_color1', '#FCCD00');
    $c2 = iro_opt('preload_animation_color2', '#ffea99');
    ?>
<style id="ybh-preload-boot">
/* 第一帧：白底遮罩 + 双点动画，全部内联，不依赖任何外部 CSS/字体 */
html, body { background: #ffffff; }
html { overflow-y: hidden; overflow-x: hidden; }
html.ybh-preload-lock { overflow: hidden !important; }
#preload {
    position: fixed; top: 0; left: 0;
    width: 100%; height: 100%;
    margin: 0; padding: 0;
    background: #ffffff;
    z-index: 99999 !important;
    opacity: 1;
}
#preload li.active {
    position: absolute; top: 49%; left: 49%;
    margin: 0; padding: 0; list-style: none;
}
#preloader_3 { position: relative; }
#preloader_3:before,
#preloader_3:after {
    width: 20px; height: 20px;
    border-radius: 20px;
    background: <?php echo esc_attr($c1); ?>;
    position: absolute;
    content: '';
}
#preloader_3:before {
    background: <?php echo esc_attr($c2); ?>;
    animation: ybh_preloader_before 1.5s infinite ease-in-out;
}
#preloader_3:after {
    left: 22px;
    background: <?php echo esc_attr($c1); ?>;
    animation: ybh_preloader_after 1.5s infinite ease-in-out;
}
@keyframes ybh_preloader_before {
    0%   { transform: translateX(0) rotate(0deg); }
    50%  { transform: translateX(50px) scale(1.2) rotate(260deg); background: <?php echo esc_attr($c1); ?>; border-radius: 0; }
    100% { transform: translateX(0) rotate(0deg); }
}
@keyframes ybh_preloader_after {
    0%   { transform: translateX(0); }
    50%  { transform: translateX(-50px) scale(1.2) rotate(-260deg); background: <?php echo esc_attr($c2); ?>; border-radius: 0; }
    100% { transform: translateX(0); }
}
@media (prefers-reduced-motion: reduce) {
    #preloader_3:before, #preloader_3:after { animation-duration: 3s; }
}
</style>
<noscript><style>#preload{display:none!important}html{overflow-y:auto!important;overflow-x:auto!important}</style></noscript>
    <?php
}

/**
 * 只在「普通前台页面」启用资源改写：
 * 后台、定制器预览、登录/注册页都保持 WordPress 原样（登录页样式阻塞更稳）。
 */
function ybh_nonblock_assets_allowed()
{
    if (is_admin() || is_customize_preview()) {
        return false;
    }
    if (did_action('login_init')) {
        return false;
    }
    /*
     * T89：前台写作页不要做「jQuery defer / CSS preload」。
     *
     * 内核的媒体库（media-views / media-editor）、链接对话框（wplink）都是
     * **依赖 jQuery 的普通 footer 脚本**。jQuery 被 defer 后它们会在
     * jQuery 之前执行，实测直接抛 `jQuery is not defined`，连锁后果是
     * `wp.media.editor` 不存在、媒体库与链接按钮点了没反应。
     *
     * 写作页是登录用户专属、且本来就加载大量编辑器资源，不值得为这点
     * 首屏优化牺牲编辑器可靠性 —— 这里让资源回到正常的阻塞/顺序加载。
     */
    if (function_exists('ybh_front_editor_is_active') && ybh_front_editor_is_active()) {
        return false;
    }
    return true;
}

/**
 * ② 把 enqueue 出来的 `media=all` 样式表改成非阻塞加载。
 *
 * 输出形态（与 fonts-cdn.php 既有做法一致）：
 *   <link rel="preload" as="style" ... data-ybh-css="1" onload="this.onload=null;this.rel='stylesheet'">
 *   <noscript><link rel="stylesheet" ...></noscript>
 *
 * `data-ybh-css="1"` 是给 preload-tune.php 的放行信号：这些表都回来（或到硬上限）
 * 之后才撤遮罩，避免「样式还没到就把幕布掀了」的 FOUC。
 */
add_filter('style_loader_tag', 'ybh_filter_style_loader_tag', 20, 4);
function ybh_filter_style_loader_tag($tag, $handle, $href, $media)
{
    if (!YBH_NONBLOCK_CSS) {
        return $tag;
    }
    if (!ybh_nonblock_assets_allowed()) {
        return $tag;
    }
    // 已登录管理员：管理工具栏的 dashicons 保持阻塞，避免图标闪一下
    if (is_user_logged_in() && 'dashicons' === $handle) {
        return $tag;
    }
    // 只动 all / 空 media；print、screen and (...) 等保持原样
    $media = trim((string) $media);
    if ('' !== $media && 'all' !== $media) {
        return $tag;
    }
    if (!preg_match('/\brel=([\'"])stylesheet\1/i', $tag)) {
        return $tag;
    }
    if (false !== strpos($tag, 'data-ybh-css')) {
        return $tag;
    }

    $id = '';
    if (preg_match('/\bid=([\'"])(.*?)\1/i', $tag, $m)) {
        $id = $m[2];
    }
    $id_attr  = '' !== $id ? ' id="' . esc_attr($id) . '"' : '';
    $id_attr2 = '' !== $id ? ' id="' . esc_attr($id) . '-noscript"' : '';
    $url      = esc_url($href);

    $out  = '<link rel="preload" as="style"' . $id_attr . ' href="' . $url
          . '" media="all" data-ybh-css="1" onload="this.onload=null;this.rel=\'stylesheet\';this.setAttribute(\'data-ybh-loaded\',\'1\')" />' . "\n";
    $out .= '<noscript><link rel="stylesheet"' . $id_attr2 . ' href="' . $url . '" media="all" /></noscript>' . "\n";

    return $out;
}

/**
 * ③ head 里的 jQuery 不再阻塞解析器；page.js 依赖 jQuery，一并 defer
 *    （defer 脚本按文档顺序执行，jQuery 在 head、page.js 在 footer，顺序天然正确）。
 *
 * 为什么安全：
 *   · 实测首页 head 的内联脚本全部是数据配置（wp-i18n / pwa / mathjax args），
 *     没有一处同步调用 jQuery；
 *   · 主题里真正用 jQuery 的 page.js 只有 $(document).ready 一类用法，
 *     defer 执行时机在 DOMContentLoaded 之前，回调照常触发。
 * 若日后有插件在 footer 内联脚本里直接 `$()`，它会先于 defer 的 jQuery 执行而报错
 * —— 那种插件把开关 YBH_DEFER_JQUERY 定义为 false 即可，不必回滚本文件。
 */
add_filter('script_loader_tag', 'ybh_filter_script_loader_tag', 20, 2);
function ybh_filter_script_loader_tag($tag, $handle)
{
    if (!YBH_DEFER_JQUERY) {
        return $tag;
    }
    if (!ybh_nonblock_assets_allowed()) {
        return $tag;
    }
    static $defer = array('jquery-core', 'jquery-migrate', 'jquery', 'app-page');
    if (!in_array($handle, $defer, true)) {
        return $tag;
    }
    if (false !== strpos($tag, ' defer')) {
        return $tag;
    }
    // 已经有 async 的不要同时加 defer（两者语义冲突）
    if (false !== strpos($tag, ' async')) {
        return $tag;
    }
    return preg_replace('/<script\b/', '<script defer', $tag, 1);
}
