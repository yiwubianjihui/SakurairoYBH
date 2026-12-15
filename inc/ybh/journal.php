<?php
/** 星鲸 · 刊物视觉和分类配图 */
if (!defined('ABSPATH')) {
    exit;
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
