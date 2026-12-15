<?php
get_header();

// 先呈现栏目，文章流之前集中放动态、快捷入口和站群链接。
$component_order = iro_opt('homepage_components', array()) ?: array();
ybh_render_home_secnav();
ybh_render_mobile_actions();

// 按顺序动态渲染组件
foreach ($component_order as $component) {
    switch ($component) {
        // 静态页面
        case 'static_page':
            $static_page_id = iro_opt("static_page_id");
            if ($static_page_id && ($static_page = get_post($static_page_id))) :
                ?>
                <section class="custom-static-section">
                    <h1 class="main-title static-page-title">
                        <?php if (!(strpos(get_the_title($static_page), "_")===0)){
                            # '_'开头的静态页面不显示标题
                         echo esc_html(get_the_title($static_page));
                        }
                         ?>
                    </h1>
                    <div class="static-page-content">
                        <?php echo apply_filters('the_content', $static_page->post_content); ?>
                    </div>
                </section>
            <?php
            endif;
            break;
            
        // 特色区域
        case 'exhibition':
                /*
                 * T84：展台分流。
                 * 新版三段式展示区（tpl/home-showcase.php）是否接管，由数据层的
                 * ybh_showcase_should_render() 决定（总开关 && is_home()/is_front_page()）。
                 * function_exists 兜底：万一数据层没被加载（子主题/半升级的中间态），
                 * 调用不存在的函数会白屏 —— 这里退回旧展台，与"开关关掉"是同一条路径。
                 * 注意：exhibition.php **一个字节都没动**，它始终是回退路径。
                 */
                if (function_exists('ybh_showcase_should_render') && ybh_showcase_should_render()) {
                    get_template_part('tpl/home-showcase');
                } else {
                    get_template_part('exhibition');   // 旧展台，原样回退
                }
            break;

        // 文章列表
        case 'primary':
            ybh_render_home_gateway();
            ybh_render_home_cta();
            // YBH：主页标签行（文章数最多的前 30 个 + 「显示更多」折叠，最多取 160 个；
            //      另带就地筛选/排序工具条，见 inc/ybh/home-tags.php 文件头）
            ybh_render_home_tag_row();
            ?>
            <?php /* fx-spy-target：吸顶章节导航的「文章列表」落点。
                     滚动让位是靠这个类上的 scroll-margin-top 做的
                     （css/ybh-home.css 3 段），少了它，落点标题会被吸顶导航压住。
                     只在 body.fx-on（首页）下有样式，归档页/搜索页的 #primary 不受影响。 */ ?>
            <div id="primary" class="content-area fx-spy-target">
                <main id="main" class="site-main" role="main">
                    <h1 class="main-title posts-area-title">
                        <i class="<?php echo esc_attr(iro_opt('post_area_icon', 'fa-regular fa-bookmark')); ?>" aria-hidden="true"></i>
                        <?php
                        // 默认文案与章节导航使用同一词条，自定义文案保留原值。
                        $default_posts_area_title = '文章列表';
                        $posts_area_title = (string) iro_opt('post_area_title', $default_posts_area_title);
                        if (trim($posts_area_title) === '' || $posts_area_title === $default_posts_area_title) {
                            $posts_area_title = function_exists('ybh_t')
                                ? ybh_t($default_posts_area_title)
                                : $default_posts_area_title;
                        }
                        echo esc_html($posts_area_title);
                        ?>
                    </h1>

                    <?php if (have_posts()) : ?>
                        <?php if (is_home() && !is_front_page()) : ?>
                            <header class="archive-header">
                                <h1 class="page-title screen-reader-text"><?php single_post_title(); ?></h1>
                            </header>
                        <?php endif; ?>

                        <?php get_template_part('tpl/content', 'thumb'); ?>

                    <?php else : ?>
                        <?php get_template_part('tpl/content', 'none'); ?>
                    <?php endif; ?>
                </main>

                <?php if (iro_opt('pagenav_style') == 'ajax') : ?>
                    <div id="pagination"><?php next_posts_link(__(' Previous', 'sakurairo')); ?></div>
                    <div id="add_post">
                        <span id="add_post_time" style="visibility: hidden;" 
                            title="<?php echo esc_attr(iro_opt('page_auto_load', '')); ?>">
                        </span>
                    </div>
                <?php else : ?>
                    <?php
                    /*
                     * T62：分页统一到 ybh_render_pagination()（实现见 tpl/pagination.php）。
                     *
                     * 这里原来是一整段内联实现（paginate_links + 手写 `#main` 锚点补丁 +
                     * 跳页表单）。函数化之后主页、作者页、归档页、搜索页共用同一份实现，
                     * 观感与 URL 形态保持不变：
                     *   · 首页仍是 `/page/2/#main`（锚点只在 ≥2 页加，理由见函数文件头）；
                     *   · 跳页框的 URL 由 PHP 给出 `data-pattern`，不再硬拼 `/page/N/`
                     *     —— 那样在搜索页（`?paged=N&s=…`）是坏的；
                     *   · 跳页输入框补上了 `name="paged"`：没有 JS 时表单也能真正跳转
                     *     （老实现没有 name，所谓"降级可用"是假的）。
                     */
                    echo ybh_render_pagination(array(
                        'total'   => (int) $wp_query->max_num_pages,
                        'current' => max(1, (int) get_query_var('paged')),
                        'label'   => __('文章分页', 'sakurairo'),
                        'context' => 'home',
                    ));
                    ?>
                <?php endif; ?>
            </div>
            <?php
            break;
    }
}

if (!in_array('primary', $component_order)) :
    ybh_render_home_gateway();
    ybh_render_home_cta();
    // 保留首页标记，关掉文章流时封面仍可正常初始化。
    ?>
        <main id="main" class="site-main">
            <h1 class="main-title posts-area-title" style="display:none;">
            </h1>
        </main>
<?php
endif;

get_footer();
?>
