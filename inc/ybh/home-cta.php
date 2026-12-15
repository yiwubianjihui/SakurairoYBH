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
 * 2026-12-10（首页美化 + 功能扩充）：
 *   · 六个 label / 六条 sub / 两条 aria-label 全部过 ybh_t()。
 *     简中输出逐字节不变（ybh_t 在 zh-Hans 分支直接返回原串，见
 *     inc/ybh/i18n-strings.php:911），只是繁体与另外五种语言终于有词可查。
 *   · 按钮补 `title`=副题：定稿组合把 .ybh-cta-sub 用 display:none 藏了，
 *     悬停与读屏都拿不到那句话，现在从 title 拿。
 *   · 装饰子元素（.fx-edge 渐变描边、.ybh-cta-icon > .fx-halo 图标光环）
 *     与几何锁（六列 / 54px / 图标文字同行）互不干涉，见 css/ybh-home.css。
 *   · 末尾新增 ybh_render_home_chips() 站群直达胶囊（实现见 home-fx.php）。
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
        // T34：换个封面 —— 复用主题既有的骰子按钮 #bg-next（换封面逻辑在主题打包 JS 里，
        // 与其重写一份不如点它一下）。所以这一项不是链接，而是"触发器"。
        array(
            'trigger' => 'bg-next',
            'icon'    => 'fa-solid fa-dice',
            'label'   => ybh_t('换个封面'),
            'sub'     => ybh_t('首页封面随机换一张'),
            'primary' => false,
            'track'   => 'home:cta:cover',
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

    // 隐藏缺少目标的链接和已由后台关闭的换图入口。
    $items = array_values(array_filter($items, function ($it) {
        if (isset($it['trigger']) && 'bg-next' === $it['trigger']) {
            return iro_opt('cover_switch', true) && iro_opt('cover_random_graphs_switch', true);
        }
        return !empty($it['trigger']) || !empty($it['url']);
    }));

    if (!$items) {
        return;
    }
    ?>
    <?php
    /*
     * 2026-12-10 首页美化（实现说明见 css/ybh-home.css 与 design-kit）：
     *   · id + fx-spy-target：给吸顶章节导航当落点，滚动时用 scroll-margin-top 让开顶栏。
     *   · 六键单排的版式是站长 2026-10-18 定的（css/ybh.css 文末「定稿组合」，
     *     min-height 54px / 图标与文字同行 / 副题 display:none），本轮**一律不推翻**，
     *     装饰全部走"子元素 + 伪元素"，不改几何：
     *       - .ybh-cta-icon 包住 <i>，让 .fx-halo（图标旋转光环）有地方定位；
     *       - .fx-edge 是渐变描边（子元素，不抢 .fx-spot 的 ::before）；
     *       - .fx-reveal + --fx-i 做错峰淡入（定稿没有 !important 压 opacity，安全）。
     *   · 副题虽然被 CSS 藏了，仍照常输出（关掉「定稿组合」或换版式时信息还在），
     *     同时它进了无障碍树？—— 不会：display:none 的内容读屏也不念，
     *     所以给按钮补 title=副题，让指针悬停与读屏都能拿到这句说明。
     */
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
                <?php if (!empty($it['trigger'])) : ?>
                    <button type="button"
                            class="ybh-cta-btn fx-spot fx-lume fx-reveal<?php echo $it['primary'] ? ' ybh-cta-btn--primary' : ''; ?>"
                            style="<?php echo esc_attr('--fx-i:' . min($ybh_cta_i, 6)); ?>"
                            data-ybh-trigger="<?php echo esc_attr($it['trigger']); ?>"<?php
                            echo $ybh_cta_title; ?><?php
                            /* T83：UStat 点击埋点（开关关闭时返回空串，标记里不出现该属性） */
                            echo function_exists('ybh_ustat_attr') ? ybh_ustat_attr(isset($it['track']) ? $it['track'] : '') : ''; ?>>
                        <?php /* data-ybh-trigger 留在按钮本身：委托脚本用
                                 e.target.closest('[data-ybh-trigger]') 找它，并给它加
                                 .is-active/.is-failed —— 挪到子元素上反馈就加错地方了 */ ?>
                        <?php echo $ybh_cta_deco; // 装饰片段已在上方逐项转义 ?>
                        <span class="ybh-cta-label"><?php echo esc_html($it['label']); ?></span>
                        <?php if (!empty($it['sub'])) : ?>
                            <span class="ybh-cta-sub"><?php echo esc_html($it['sub']); ?></span>
                        <?php endif; ?>
                    </button>
                <?php else : ?>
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
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php ybh_render_cta_trigger_script(); ?>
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
 * 触发器按钮（如「换个封面」）的行为。
 *
 * 做法：找到目标元素（#bg-next）并点它一下 —— 换封面的逻辑在主题打包的 app.js 里，
 * 重写一份既会重复也会随主题升级失效，这里只做"代为点击"。
 * 目标不存在（非首页/封面关闭）时给出明确提示，而不是静默无反应。
 * 用事件委托绑定，避免脚本执行时站台还没输出的时序问题。
 */
function ybh_render_cta_trigger_script()
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    ?>
    <script>
    (function () {
      document.addEventListener('click', function (e) {
        var el = e.target;
        var btn = (el && el.closest) ? el.closest('[data-ybh-trigger]') : null;
        if (!btn) { return; }
        e.preventDefault();
        var id = btn.getAttribute('data-ybh-trigger');
        var target = document.getElementById(id);
        if (!target) {
          // 封面在非首页/被关掉时不渲染该按钮，明确说一句比什么都不发生好
          btn.classList.add('is-failed');
          setTimeout(function () { btn.classList.remove('is-failed'); }, 1200);
          return;
        }
        btn.classList.add('is-active');
        setTimeout(function () { btn.classList.remove('is-active'); }, 400);
        target.click();
      });
    })();
    </script>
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
