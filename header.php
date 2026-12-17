<?php

/**
 * The header for our theme.
 *
 * This is the template that displays all of the <head> section and everything up until <div id="content">
 *
 * @link https://developer.wordpress.org/themes/basics/template-files/#template-partials
 *
 * @package Sakurairo
 */

// Prevent direct access to the file
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

function use_customize_data() { // 模版中加载，解决其他位置获取不到临时值的问题
    $persistent_options = get_theme_mod( 'iro_options', [] );
    $mapping = get_theme_mod( 'iro_options_map', [] );
    
    foreach ( $mapping as $setting_id => $map ) {
        $preview_value = get_theme_mod( $setting_id, null );
        if ( null !== $preview_value ) {
            $iro_key = isset( $map['iro_key'] ) ? $map['iro_key'] : $setting_id;
            $iro_subkey = isset( $map['iro_subkey'] ) ? $map['iro_subkey'] : '';
            if ( $iro_subkey ) {
                if ( ! isset( $persistent_options[ $iro_key ] ) || ! is_array( $persistent_options[ $iro_key ] ) ) {
                    $persistent_options[ $iro_key ] = [];
                }
                $persistent_options[ $iro_key ][ $iro_subkey ] = $preview_value;
            } else {
                $persistent_options[ $iro_key ] = $preview_value;
            }
        }
    }
    set_theme_mod( 'iro_options', $persistent_options );
}
if ( is_customize_preview() ) { use_customize_data(); } //预览模式将临时值写入theme_mod中的iro_options

$core_lib_basepath = iro_opt('core_library_basepath') ? get_template_directory_uri() : (iro_opt('lib_cdn_path', 'https://fastly.jsdelivr.net/gh/mirai-mamori/Sakurairo@') . IRO_VERSION);
$nav_text_logo = iro_opt('nav_text_logo');

/**
 * T70 事故修复：顶栏「YBH」站名消失。
 *
 * 背景：自定义器里「站名文字」存的是 `text_logo`（见 inc/customizer.php:429-431），
 *   而 header.php 判断是否输出站名块用的是 `nav_text_logo` —— 两者是**不同的键**。
 *   本站 `text_logo.text = 'YBH'`、`nav_text_logo.text = ''`，
 *   于是 `if (iro_opt('iro_logo') || !empty($nav_text_logo['text']))` 恒为假，
 *   整块 `.site-branding` 连同 `.site-title` 都不输出（顶栏就少了站名）。
 *
 * 这里让站名块优先用自定义器真正写入的 `text_logo`，其次才回退 `nav_text_logo`，
 * 且两者的字体/字号/颜色都能带上。原先的判断与输出逻辑保持不变。
 */
$ybh_text_logo = iro_opt('text_logo');
if (is_array($ybh_text_logo) && !empty($ybh_text_logo['text'])
    && (empty($nav_text_logo['text']) || iro_opt('text_logo_options'))) {
    $nav_text_logo = array_merge(
        is_array($nav_text_logo) ? $nav_text_logo : array(),
        array_filter(array(
            'text'      => $ybh_text_logo['text'],
            'font_name' => !empty($ybh_text_logo['font']) ? $ybh_text_logo['font'] : null,
            'size'      => !empty($ybh_text_logo['size']) ? $ybh_text_logo['size'] : null,
            'color'     => !empty($ybh_text_logo['color']) ? $ybh_text_logo['color'] : null,
        ), function ($v) { return $v !== null; })
    );
}

$vision_resource_basepath = iro_opt('vision_resource_basepath');
header('X-Frame-Options: SAMEORIGIN');
?>
<!DOCTYPE html>
<!-- 
            ◢＼　 ☆　　 ／◣
           ∕　　﹨　╰╮∕　　﹨
           ▏　　～～′′～～ 　｜
           ﹨／　　　　　　 　＼∕
           ∕ 　　●　　　 ●　＼
        ＝＝　○　∴·╰╯　∴　○　＝＝
           ╭──╮　　　　　╭──╮
  ╔═ ∪∪∪═Mashiro&Hitomi═∪∪∪═╗
-->
<html <?php language_attributes(); ?>>

<head>
    <meta name="theme-color"  content="<?php echo iro_opt('theme_skin'); ?>">
    <meta charset="<?php bloginfo('charset'); ?>">
    <?php
    /*
     * T85：加载层「秒现」关键样式。
     * 必须紧跟在 <meta charset> 之后、任何外部资源之前输出：
     * 遮罩与双点动画全部内联，不依赖后面的 6 个 render-blocking 样式表。
     * 见 inc/ybh/preload-boot.php。
     */
    if (function_exists('ybh_preload_boot_css')) {
        ybh_preload_boot_css();
    }
    ?>
    <?php
    /*
     * T60：viewport 两处修正 ——
     *   · 加 `viewport-fit=cover`：没有它，iOS 上 `env(safe-area-inset-*)` **恒为 0**，
     *     全站所有"安全区"处理（吸底条、Cookie 横幅、PWA 条）实际都是失效的；
     *   · 去掉 `maximum-scale=1.0, user-scalable=0`：禁用双指缩放不利于阅读
     *     （WCAG 1.4.4 要求内容可放大到 200%）。
     */
    ?>
    <meta content="width=device-width, initial-scale=1.0, viewport-fit=cover" name="viewport">

    <!-- 优化资源加载 -->
    <meta http-equiv="x-dns-prefetch-control" content="on">
    <?php if (!iro_opt('ybh_trim_gfonts', true)): ?><link rel="preconnect" href="https://<?= esc_attr(iro_opt('gfonts_api', 'fonts.googleapis.com')); ?>"><?php endif; ?>
    <link rel="preconnect" href="https://s4.zstatic.net" crossorigin>
    <?php $ybh_img_base = defined('YBH_GALLERY_BASE') ? YBH_GALLERY_BASE : ''; if ($ybh_img_base !== ''): ?>
    <link rel="preconnect" href="<?= esc_attr($ybh_img_base) ?>">
    <link rel="dns-prefetch" href="//<?= esc_attr(preg_replace('#^https?://#', '', $ybh_img_base)) ?>">
    <?php endif; ?>

    <?php
    // T85：FontAwesome 改为非阻塞（preload → onload 提升），不再挡首帧。
    $ybh_fa_css = iro_opt('fontawesome_source', 'https://s4.zstatic.net/ajax/libs/font-awesome/6.7.2/css/all.min.css');
    if (empty($ybh_fa_css)) {
        $ybh_fa_css = 'https://s4.zstatic.net/ajax/libs/font-awesome/6.7.2/css/all.min.css';
    }
    ?>
    <link rel="preload" as="style" href="<?php echo esc_url($ybh_fa_css); ?>" data-ybh-css="1" onload="this.onload=null;this.rel='stylesheet';this.setAttribute('data-ybh-loaded','1')">
    <noscript><link rel="stylesheet" href="<?php echo esc_url($ybh_fa_css); ?>" type="text/css" media="all" /></noscript>
    
    <link rel="shortcut icon" href="<?= esc_url(iro_opt('favicon_link', '')); ?>" />
    
    <?php wp_head(); ?>
    <link rel="alternate" type="application/rss+xml" title="<?php bloginfo('name'); ?>｜<?php bloginfo('description'); ?>" href="<?php bloginfo('rss2_url'); ?>" />
    
    <?php if (!iro_opt('ybh_trim_gfonts', true)): ?>
    <?php $ybh_gf_css = 'https://' . iro_opt('gfonts_api', 'fonts.googleapis.com') . '/css?family=Noto+Serif+SC|Noto+Sans+SC|Fira+Code' . iro_opt('gfonts_add_name') . '&display=swap'; ?>
    <link rel="preload" as="style" href="<?php echo esc_url($ybh_gf_css); ?>" data-ybh-css="1" onload="this.onload=null;this.rel='stylesheet';this.setAttribute('data-ybh-loaded','1')">
    <noscript><link rel="stylesheet" href="<?php echo esc_url($ybh_gf_css); ?>" media="all"></noscript>
    <?php endif; //YBH：默认裁剪 Google Fonts（国内阻塞源），需要时在「YBH 魔改」里关掉开关即可恢复 ?>
    <?php if (iro_opt('google_analytics_id')) : ?>
        <!-- Global site tag (gtag.js) - Google Analytics -->
        <script async src="https://www.googletagmanager.com/gtag/js?id=<?= esc_attr(iro_opt('google_analytics_id')); ?>"></script>
        <script>
            window.dataLayer = window.dataLayer || [];

            function gtag() {
                dataLayer.push(arguments)
            }
            gtag('js', new Date());
            gtag('config', '<?= esc_attr(iro_opt('google_analytics_id')); ?>');
        </script>
    <?php endif; ?>
    <?= iro_opt("site_header_insert"); ?>

    <?php if (iro_opt('poi_pjax')) {
        $script_leep_loading_list = iro_opt("pjax_keep_loading");
        if (strlen($script_leep_loading_list) > 0) :
    ?>
            <script>
                const srcs = `<?php echo iro_opt("pjax_keep_loading"); ?>`;
                document.addEventListener("pjax:complete", () => {
                    srcs.split(/[\n,]+/).forEach(path => {
                        path = path.trim();
                        if (!path) return;
                        if (path.endsWith('.js')) {
                            const script = document.createElement('script');
                            script.src = path;
                            script.async = true;
                            document.body.appendChild(script);
                        } else if (path.endsWith('.css')) {
                            const style = document.createElement('link');
                            style.rel = 'stylesheet';
                            style.href = path;
                            document.head.appendChild(style);
                        }
                    })
                });
            </script>
    <?php endif;
    } ?>

    <!--WordPress 脚注仅在本页内跳转-->
    <script  type="text/javascript" defer>
    document.addEventListener('DOMContentLoaded', function () {
        // Ensure all footnote links jump within the same page
        document.querySelectorAll('a[href^="#"]').forEach(function (link) {
            link.addEventListener('click', function (event) {
                // Prevent default behavior if unnecessary
                event.preventDefault();
                // Find the target element
                const targetId = this.getAttribute('href').substring(1);
                const targetElement = document.getElementById(targetId);
                if (targetElement) {
                // Scroll to the target element
                targetElement.scrollIntoView({ behavior: 'smooth' });
                }
            });
        });
    });
	</script>
    <?php
    $nav_src = $core_lib_basepath . '/js/nav.js';
    if ($core_lib_basepath === get_template_directory_uri() && function_exists('ybh_asset_ver')) {
        $nav_src = add_query_arg('ver', ybh_asset_ver('js/nav.js'), $nav_src);
    }
    ?>
    <script src="<?= esc_url($nav_src) ?>" defer></script>
</head>

<body <?php body_class(); ?>>
    <?php wp_body_open(); ?>
    <?php if (iro_opt('preload_animation', 'true')) : ?>
        <div id="preload">
            <li data-id="3" class="active">
                <div id="preloader_3"></div>
            </li>
        </div>
    <?php endif; ?>
    <?php if (function_exists('ybh_preload_hint_footer')) { ybh_preload_hint_footer(); } ?>
    <?php if (function_exists('ybh_preload_tune_inline')) { ybh_preload_tune_inline(); } ?>
    <div class="scrollbar" id="bar"></div>

    <!-- 导航菜单 -->
     <?php if(iro_opt('choice_of_nav_style') == 'sakura'){
        get_template_part('layouts/' . 'sakura_header');
     } else {
        $show_search = (bool)iro_opt('nav_menu_search');
    ?>
    
    <header class="site-header no-select" role="banner">
        <?php //移动端结构开始 ?>
        <div class="mo-nav-button">
            <i class="fa-solid fa-bars"></i>
        </div>
        <div class="mobile-nav">
        <?php echo ybh_inbox_trigger(true); ?>

        <?php if($show_search) : ?>
        <div class="mo-menu-search">
            <form class="search-form" method="get" action="<?php echo esc_url(home_url()); ?>" role="search">
                <input class="search-input" type="search" name="s" placeholder="<?php esc_attr_e('Search...', 'sakurairo'); ?>" required>
            </form>
        </div>
        <?php endif; ?>

        <?php wp_nav_menu([
            'depth' => 2, 
            'theme_location' => 'primary', 
            'container' => 'div', 
            'container_class' => 'mo_nav_item',
            'walker' => new Iro_mo_nav(),
            ]); ?>
        </div>
        <?php //移动端结构结束 ?>

        <?php
        // Logo Section - Only process if logo or text is configured
        if (iro_opt('iro_logo') || !empty($nav_text_logo['text'])): ?>
            <div class="site-branding">
                <a href="<?= esc_url(home_url('/')); ?>" data-no-pjax>
                    <?php if (iro_opt('iro_logo')): ?>
                        <div class="site-title-logo">
                            <img alt="<?= esc_attr(get_bloginfo('name')); ?>"
                                src="<?= esc_url(iro_opt('iro_logo')); ?>"
                                width="auto" height="auto"
                                loading="eager"
                                decoding="async"
                                fetchpriority="high">
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($nav_text_logo['text'])): ?>
                        <div class="site-title"<?php
                        // T70：自定义器的「站名字号」是给独立标题块用的（站长填的是 100px），
                        // 直接内联进 45px 高的顶栏胶囊会把它撑爆、挤掉右侧按钮。
                        // 这里不内联字号，改由 CSS 按顶栏高度等比收敛（见 ybh.css）。
                        // 字体与颜色仍尊重自定义器的设置。
                        $ybh_title_style = '';
                        if (!empty($nav_text_logo['font_name'])) {
                            $ybh_title_style .= 'font-family:' . esc_attr($nav_text_logo['font_name']) . '!important;';
                        }
                        if (!empty($nav_text_logo['color'])) {
                            $ybh_title_style .= 'color:' . esc_attr($nav_text_logo['color']) . '!important;';
                        }
                        echo $ybh_title_style !== '' ? ' style="' . $ybh_title_style . '"' : '';
                        ?>>
                            <?php if (!iro_opt('iro_logo') && strtoupper(trim($nav_text_logo['text'])) === 'YBH') : ?>
                                <svg class="ybh-nib" width="33" height="33" viewBox="0 0 36 36" fill="currentColor" aria-hidden="true">
                                    <path d="M4 27C7 13 17 6 34 3l-5 10-7 3 5-1c-5 8-10 11-19 12l15-14C14 19 8 24 2 34l-1-1z"/>
                                    <path d="M24 26q0 4 5 5-5 0-5 5-1-5-5-5 4-1 5-5M7 1q0 5 5 5-5 0-5 5-1-5-5-5 4 0 5-5"/>
                                </svg>
                            <?php endif; ?>
                            <?php echo esc_html($nav_text_logo['text']); ?>
                        </div>
                    <?php endif; ?>
                </a>
            </div>
        <?php endif;

        // Cache commonly used options
        $show_user_avatar = (bool)iro_opt('nav_user_menu',true);
        $enable_random_graphs = (bool)iro_opt('cover_switch', true) && (bool)iro_opt('cover_random_graphs_switch', true);
        ?>

        <!-- Navigation and Search Section -->
        <?php
        /*
         * T74b：功能按钮（分隔线 / 搜索 / 随机背景 / 随机文章 / 语言+反馈）
         *       全部**放进 `<nav>` 内**，与菜单项同属那一层「毛玻璃遮罩」。
         *
         * 为什么必须在 nav 内（而不是像 T74 初版那样做 nav 的兄弟）：
         *   文章页上滑后出现的 `.nav-article-title` 是 position:absolute，
         *   其定位基准是**外层 .nav-search-wrapper**（上游设计里那是个铺满的透明层）。
         *   所以外层必须保持铺满、透明、不画外观；
         *   真正画胶囊外观的是内层 nav。
         *   若按钮留在 nav 外，它们就会浮在胶囊之外（因为外层是透明的整条）。
         *
         * 结构因此变成：
         *   .nav-search-wrapper（铺满·透明·居中·绝对定位基准）
         *     └─ nav（毛玻璃遮罩）
         *          ├─ ul.menu            ← 第 1 组：菜单选项
         *          ├─ .nav-search-divider
         *          └─ 5 个功能按钮        ← 第 2 组
         */
        ?>
        <div class="nav-search-wrapper">
            <nav>
                <?php
                wp_nav_menu([
                    'depth' => 2,
                    'theme_location' => 'primary',
                    'container' => false
                    ]);
                ?>

                <!-- Search and background switch -->
                <?php if ($enable_random_graphs || $show_search): ?>
                    <div class="nav-search-divider"></div>
                <?php endif; ?>

                <?php if ($show_search): ?>
                    <div class="searchbox js-toggle-search">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <span class="screen-reader-text">
                            <?php esc_html_e('Search', 'sakurairo'); ?>
                        </span>
                    </div>
                <?php endif; ?>

                <?php if ($enable_random_graphs): ?>
                    <div class="bg-switch" id="bg-next" style="display:none">
                        <i class="fa-solid fa-dice" aria-hidden="true"></i>
                        <span class="screen-reader-text">
                            <?php esc_html_e('Random Background', 'sakurairo'); ?>
                        </span>
                    </div>
                <?php endif; ?>

                <?php if (iro_opt('ybh_random_post_btn', true)): ?>
                    <a class="bg-switch" id="ybh-random-post"
                       href="<?php echo esc_url(add_query_arg('random_post', '1', home_url('/'))); ?>"
                       title="<?php esc_attr_e('随机文章', 'sakurairo'); ?>">
                        <i class="fa-solid fa-shuffle" aria-hidden="true"></i>
                        <span class="screen-reader-text">
                            <?php esc_html_e('随机文章', 'sakurairo'); ?>
                        </span>
                    </a>
                <?php endif; ?>

                <?php
                /* T69 的右上角工具区（语言 + 反馈），T74b 起并入遮罩内作为第 2 组。 */
                $ybh_top_btns = ybh_inbox_trigger();
                if (function_exists('ybh_lang_pill_button')) {
                    $ybh_top_btns .= ybh_lang_pill_button();
                }
                if (function_exists('ybh_feedback_icon_button')) {
                    $ybh_top_btns .= ybh_feedback_icon_button();
                }
                if ($ybh_top_btns !== '') {
                    echo '<div class="ybh-topbar-tools">' . $ybh_top_btns . '</div>';
                }
                ?>
            </nav>
        </div>

        <div class="mo-toc-button">
            <i class="fa-solid fa-bookmark"></i>
        </div>

        <?php get_template_part('layouts/mo_toc_menu');?> 

        <!-- User Menu Section -->
        <?php /* T74：语言/反馈工具区已移入上面的 .nav-search-wrapper（见那里的注释），
                     此处不再输出，避免出现两个 .ybh-topbar-tools。 */ ?>
        <?php if ($show_user_avatar): ?>
            <div class="user-menu-wrapper">
                <?php header_user_menu(); ?>
            </div>
        <?php endif; ?>
    </header>
    <!-- 导航菜单结束 -->
     <?php
     }
     ?>
     
    <section id="main-container">
        <?php
        if (iro_opt('cover_switch')) {
            $filter = iro_opt('random_graphs_filter');
            $cover_height = (iro_opt('cover_full_screen',true)&&is_home()) ? '' : 'headertop-bar';
        ?>
            <div class="headertop <?= esc_attr($filter .' '. $cover_height); ?>">
                <?php get_template_part('layouts/imgbox'); ?>
            </div>
        <?php } ?>
        <div id="page" class="site wrapper">
            <?php
            $use_as_thumb = get_post_meta(get_the_ID(), 'use_as_thumb', true); //'true','only',(default)
            if ($use_as_thumb != 'only') {
                $cover_type = get_post_meta(get_the_ID(), 'cover_type', true);
                if ($cover_type == 'hls') {
                    the_video_headPattern(true);
                } elseif ($cover_type == 'normal') {
                    the_video_headPattern(false);
                } else {
                    the_headPattern();
                }
            } else {
                the_headPattern();
            } ?>
            <div id="content" class="site-content">
