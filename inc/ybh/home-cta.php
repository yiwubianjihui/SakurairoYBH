<?php
/**
 * YBH · 主页行动按钮（任务清单第 5 项）
 *
 * 需求原话：「在主页增加更明显的按钮，特别是对手机端」。
 *
 * 问题：站点最关键的四个入口（我要投稿 / 加入 YBH / 全部文章 / 请给我们钱）
 *       此前只存在于顶栏菜单里，而顶栏在手机上折叠成汉堡菜单 ——
 *       读者与学生作者基本看不到，更不会主动去翻。
 *
 * 首页在文章列表之前集中显示快捷入口，手机另有底部操作栏。
 *
 * 链接策略：**按 slug 现查**（get_page_by_path / get_permalink），
 *       页面被改名或换模板都不用改代码；页面不存在时退回约定的路径，
 *       真找不到就跳过该按钮 —— 绝不输出死链。
 *
 * 投稿与换图优先保留在刊物封面，随机文章保留在导航。没有封面时恢复快捷投稿。
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 取一个页面的固定链接（按 slug 查，找不到用兜底路径）。
 *
 * @param string $slug     页面别名
 * @param string $fallback 页面不存在时使用的绝对路径
 * @return string
 */
function ybh_cta_page_url($slug, $fallback)
{
    $page = get_page_by_path($slug);
    if ($page && 'publish' === $page->post_status) {
        return get_permalink($page);
    }
    return home_url($fallback);
}

/**
 * 取一篇文章的固定链接（「请给我们钱」是文章而不是页面）。
 *
 * @param string $slug
 * @param string $fallback
 * @return string
 */
function ybh_cta_post_url($slug, $fallback)
{
    $post = get_page_by_path($slug, OBJECT, 'post');
    if ($post && 'publish' === $post->post_status) {
        return get_permalink($post);
    }
    return home_url($fallback);
}

/**
 * 「投稿」按钮的落点：**直接进编辑器**；没登录就先登录，登录完**直接落在编辑器**。
 *
 * 用户 2026-09-22 要求：点「投稿」不再先去 `/submit/` 说明页转一圈，而是直接进写作界面。
 *
 * - 已登录且有写作能力 → **前台编辑器 `/write/`**（T64 起，投稿同学不再进后台）
 *   ⚠️ 例外：能改他人文章的账号（编辑 / 管理员）仍走 `post-new.php` ——
 *   他们需要分类、标签、封面这些字段，前台写作页刻意不做这些。
 * - **未登录** → WP 登录页，并把 `redirect_to` 指回编辑器
 *   ⇒ 登录后**一步到位**进编辑器，不需要登录完再找一次入口
 * - 已登录但没有写作能力（例如订阅者）→ 退回 `/submit/` 说明页，
 *   否则他们只会撞上「抱歉，您不能创建文章」这种没有出路的后台错误页
 *
 * 为什么判断 `edit_posts` 而不是角色名：本站 `default_role = contributor`，
 * 且判断**能力**比判断角色名更经得起以后改角色设置（与 `admin-simplify.php` 同一套做法）。
 *
 * @return string
 */
function ybh_write_url()
{
    $editor = admin_url('post-new.php');

    /*
     * T64：写作入口指**前台编辑器** `/write/`。
     *
     * T68：**所有有写作权限的用户统一走前台编辑器**（站长要求）——
     * 以前编辑/管理员仍走 wp-admin（他们需要分类、标签、封面），现在前台编辑器
     * 也有了分类与标签（且分类单选、标签可搜索），管理员会在编辑器下方看到
     * "切换到后台编辑器"的链接，封面等少数后台专属操作从那里走。
     *
     * 判断用能力 `edit_posts`（比判断角色名更经得起以后改角色设置）。
     */
    $front = function_exists('ybh_front_editor_url') ? ybh_front_editor_url() : '';
    if ('' === $front) {
        $front = $editor;                       // 前台编辑器未启用时退回后台
    }

    if (!is_user_logged_in()) {
        return wp_login_url($front);            // 登录后直接落在写作页
    }

    if (!current_user_can('edit_posts')) {
        return ybh_cta_page_url('submit', '/submit/');
    }

    return $front;
}

/**
 * 渲染首页行动按钮。
 * 只在首页/静态首页输出（本函数虽从 index.php 调用，但 index.php 也是
 * 无专用模板时的兜底模板，加一道判断避免在归档页冒出来）。
 */
function ybh_render_home_cta()
{
    if (!is_home() && !is_front_page()) {
        return;
    }

    $items = array(
        array(
            'url'     => ybh_write_url(),
            'icon'    => 'fa-solid fa-pen-nib',
            'label'   => ybh_t('我要投稿'),
            'sub'     => ybh_t('把你的文字交给我们'),
            'primary' => true,
            'track'   => 'home:cta:write',
        ),
        array(
            'url'     => ybh_cta_page_url('all-articles', '/all-articles/'),
            'icon'    => 'fa-solid fa-book-open',
            'label'   => ybh_t('全部文章'),
            'sub'     => ybh_t('按时序与分类浏览'),
            'primary' => false,
            'track'   => 'home:cta:articles',
        ),
        // T34：随机文章 —— 直接复用主题既有的 /?random_post=1（template_redirect 302）。
        // 不用 JS，中键/新窗口打开也能用；爬虫看到的是 302 不会索引。
        array(
            'url'     => add_query_arg('random_post', '1', home_url('/')),
            'icon'    => 'fa-solid fa-shuffle',
            'label'   => ybh_t('随机文章'),
            'sub'     => ybh_t('让命运替你挑一篇'),
            'primary' => false,
            'track'   => 'home:cta:random',
        ),
        array(
            'url'     => ybh_cta_page_url('join-ybh', '/join-ybh/'),
            'icon'    => 'fa-solid fa-user-plus',
            'label'   => ybh_t('加入 YBH'),
            'sub'     => ybh_t('成为义务编辑会一员'),
            'primary' => false,
            'track'   => 'home:cta:join',
        ),
        array(
            'url'     => ybh_cta_post_url('tip', '/tip/'),
            'icon'    => 'fa-solid fa-heart',
            'label'   => ybh_t('请给我们钱'),
            'sub'     => ybh_t('支持我们继续做下去'),
            'primary' => false,
            'track'   => 'home:cta:tip',
        ),
    );

    // Keep the fallback write link if the cover or its information area is disabled.
    $has_cover_links = iro_opt('cover_switch') && iro_opt('infor_bar');
    $items = array_values(array_filter($items, function ($item) use ($has_cover_links) {
        if ($has_cover_links && $item['track'] === 'home:cta:write') { return false; }
        if (iro_opt('ybh_random_post_btn', true) && $item['track'] === 'home:cta:random') { return false; }
        return !empty($item['url']);
    }));

    if (!$items) {
        return;
    }
    $ybh_cta_i = 0;
    ?>
    <section class="ybh-home-cta fx-spy-target" id="ybh-home-cta" aria-label="<?php echo esc_attr(ybh_t('快捷入口')); ?>">
        <div class="ybh-cta-inner">
            <?php foreach ($items as $it) : ?>
                <?php
                $ybh_cta_i++;
                $ybh_cta_deco = '<span class="fx-edge" aria-hidden="true"></span>'
                    . '<span class="ybh-cta-icon"><i class="' . esc_attr($it['icon']) . '" aria-hidden="true"></i>'
                    . '<span class="fx-halo fx-halo--spin-on-hover" aria-hidden="true"></span></span>';
                $ybh_cta_title = !empty($it['sub']) ? ' title="' . esc_attr($it['sub']) . '"' : '';
                ?>
                    <a class="ybh-cta-btn fx-spot fx-lume fx-reveal<?php echo $it['primary'] ? ' ybh-cta-btn--primary' : ''; ?>"
                       style="<?php echo esc_attr('--fx-i:' . min($ybh_cta_i, 6)); ?>"
                       href="<?php echo esc_url($it['url']); ?>"<?php
                       echo $ybh_cta_title; ?><?php
                       echo function_exists('ybh_ustat_attr') ? ybh_ustat_attr(isset($it['track']) ? $it['track'] : '') : ''; ?>>
                        <?php echo $ybh_cta_deco; // 装饰片段已在上方逐项转义 ?>
                        <span class="ybh-cta-label"><?php echo esc_html($it['label']); ?></span>
                        <?php if (!empty($it['sub'])) : ?>
                            <span class="ybh-cta-sub"><?php echo esc_html($it['sub']); ?></span>
                        <?php endif; ?>
                    </a>
            <?php endforeach; ?>
        </div>
        <?php
        /* 站群直达胶囊：首页此前只有顶栏能进子站，手机端顶栏还是汉堡菜单。
           实现与地址来源见 inc/ybh/home-fx.php 的 ybh_home_site_links()。 */
        if (function_exists('ybh_render_home_chips')) {
            ybh_render_home_chips();
        }
        ?>
    </section>
    <?php
}

/**
 * 手机端吸底操作条（T33 第 5 项的第二半）。
 *
 * 为什么还要一条：首页封面是整屏高，上面那排按钮落在折线之下，
 * 手机用户第一屏看不到；而顶栏在手机上又是汉堡菜单。这里给三个最关键的
 * 入口做常驻吸底，≥861px 由 CSS 隐藏（桌面顶栏完整可见，不需要）。
 * 样式与避让规则见 css/ybh.css 第 14.1 节。
 */
function ybh_render_mobile_actions()
{
    if (!is_home() && !is_front_page()) {
        return;
    }

    $items = array(
        array(
            'url'     => ybh_write_url(),
            'icon'    => 'fa-solid fa-pen-nib',
            'label'   => ybh_t('投稿'),
            'primary' => true,
            'track'   => 'home:m:write',
        ),
        array(
            'url'     => ybh_cta_page_url('all-articles', '/all-articles/'),
            'icon'    => 'fa-solid fa-book-open',
            'label'   => ybh_t('全部文章'),
            'primary' => false,
            'track'   => 'home:m:articles',
        ),
        array(
            'url'     => ybh_cta_page_url('join-ybh', '/join-ybh/'),
            'icon'    => 'fa-solid fa-user-plus',
            'label'   => ybh_t('加入'),
            'primary' => false,
            'track'   => 'home:m:join',
        ),
    );

    $items = array_values(array_filter($items, function ($it) {
        return !empty($it['url']);
    }));

    if (!$items) {
        return;
    }
    ?>
    <nav class="ybh-mobile-actions" aria-label="<?php echo esc_attr(ybh_t('快捷操作')); ?>">
        <?php foreach ($items as $it) : ?>
            <a class="ybh-ma-btn<?php echo $it['primary'] ? ' ybh-ma-btn--primary' : ''; ?>"
               href="<?php echo esc_url($it['url']); ?>"<?php
               echo function_exists('ybh_ustat_attr') ? ybh_ustat_attr(isset($it['track']) ? $it['track'] : '') : ''; ?>>
                <i class="<?php echo esc_attr($it['icon']); ?>" aria-hidden="true"></i>
                <span><?php echo esc_html($it['label']); ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php
}
