<?php
/** 星鲸 · 刊物视觉和分类配图 */
if (!defined('ABSPATH')) {
    exit;
}

/** Small navigation glyphs must remain visible while external icon fonts load. */
function ybh_journal_icon($name)
{
    static $icons = array(
        'search' => '<circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>',
        'random' => '<path d="M3 6h3c5 0 7 12 12 12h3m-3-3 3 3-3 3M3 18h3c1.5 0 2.7-1.1 4-3m4-6c1.4-2 2.3-3 4-3h3m-3-3 3 3-3 3"/>',
        'language' => '<path d="M2 5h12M8 2v3M12 5C11 11 7 15 3 17M5 9c1 2.5 3 4.5 6 6M12 21l5-12 5 12m-8-4h6"/>',
        'feedback' => '<path d="M6 4h12a3 3 0 0 1 3 3v8a3 3 0 0 1-3 3h-7l-5 4v-4a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3ZM8 11h.1m3.9 0h.1m3.9 0h.1"/>',
        'birthday' => '<path d="M3 20h18M4 20v-8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v8M4 14q2 3 4 0t4 0 4 0 4 0M8 10V7m4 3V7m4 3V7M8 4v-.5m4 .5v-.5m4 .5v-.5"/>',
        'wechat' => '<path d="M10 16H8l-4 2 .7-3C3 14 2 12 2 10a8 7 0 0 1 16-1M7 9h.2M12 9h.2"/><path d="M22 15a6 5.5 0 1 0-6 5.5h1.5L20 22l-.3-2.7A5 5 0 0 0 22 15ZM14 14h.2m3.8 0h.2"/>',
        'github' => '<path d="M9 22v-3.5c0-1 .2-1.6.8-2.2C6 16 4.5 14 4.5 10.8c0-1.4.4-2.5 1.3-3.4-.3-1.1-.4-2.3 0-3.6 1.2 0 2.6.6 3.7 1.3a12 12 0 0 1 5 0c1.1-.7 2.5-1.3 3.7-1.3.4 1.3.3 2.5 0 3.6.9.9 1.3 2 1.3 3.4 0 3.2-1.5 5.2-5.3 5.5.6.6.8 1.2.8 2.2V22M9 20c-5 1-4-3-7-3"/>',
    );
    return isset($icons[$name]) ? '<svg class="ybh-glyph" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $icons[$name] . '</svg>' : '';
}

// PJAX 只更新 #page，不替换外面的首页封面和首页专属资源。
add_filter('nav_menu_link_attributes', function ($atts) {
    if (isset($atts['href']) && untrailingslashit($atts['href']) === untrailingslashit(home_url('/'))) {
        $atts['data-no-pjax'] = '1';
    }
    return $atts;
});

// CSS 背景图无法由 HTML 预扫描器直接发现。按实际屏宽预取一张封面。
add_action('wp_head', function () {
    if (!(is_home() || is_front_page()) || !iro_opt('cover_switch')) {
        return;
    }
    $art = get_template_directory_uri() . '/img/ybh-sky-whale';
    printf('<link rel="preload" as="image" href="%s" media="(max-width: 720px)">' . "\n", esc_url($art . '-portrait.webp'));
    printf('<link rel="preload" as="image" href="%s" media="(min-width: 721px)">' . "\n", esc_url($art . '.webp'));
}, 2);

add_action('wp_head', function () {
    $url = get_template_directory_uri() . '/css/ybh-journal.css?ver=' . ybh_asset_ver('css/ybh-journal.css');
    printf('<link rel="stylesheet" id="ybh-journal-css" href="%s">' . "\n", esc_url($url));
}, 25);
add_action('wp_enqueue_scripts', function () {
    $uri = get_template_directory_uri();
    // 阅读工具监听 pjax:complete，从文章列表进入单篇时同样生效。
    wp_enqueue_style('ybh-reading', $uri . '/css/ybh-reading.css', array(), ybh_asset_ver('css/ybh-reading.css'));
    foreach (array('ybh-journal', 'ybh-reading') as $handle) {
        $file = 'js/' . $handle . '.js';
        wp_enqueue_script($handle, $uri . '/' . $file, array(), ybh_asset_ver($file), true);
    }
});

add_action('login_enqueue_scripts', function () {
    if (iro_opt('custom_login_switch')) {
        wp_enqueue_style('ybh-login', get_template_directory_uri() . '/css/ybh-login.css',
            array(), ybh_asset_ver('css/ybh-login.css'));
    }
});

/** 首页和分类页共用一幅画，改变排列顺序不会串图。未知分类保留原有封面。 */
function ybh_journal_category_cover($slug, $fallback = '')
{
    $slugs = array('novel', 'thsis', 'modern-poems-and-lyrics', 'ancient-passage',
        'additions', 'narritive', 'huo', 'log-and-notification', 'uncategorized');
    // 当前站点第九栏是翻译作品，沿用漂流瓶插画，同时兼容早期的拾遗分类。
    $art = 'translation' === $slug ? 'uncategorized' : $slug;
    if (!in_array($art, $slugs, true) || !apply_filters('ybh_journal_category_art', true, $slug)) {
        return $fallback;
    }
    return get_template_directory_uri() . '/img/journal/' . $art . '.webp';
}
