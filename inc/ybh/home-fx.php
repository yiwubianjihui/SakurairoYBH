<?php
/**
 * 首页接入共享美化组件（design kit）+ 首页专属区块。
 *
 * 只在首页生效：资源不 enqueue 到其它页面、body 也不加 fx-on，
 * 其它页面的渲染与性能不受任何影响。
 *
 * 与站点既有功能的关系（接入前逐条核对过，避免重复或打架）：
 *   · 滚动进度条：**不输出 .fx-progress**。主题已有 `.scrollbar#bar`（style.css:3471，
 *     z-index 999，由 js/app.js 驱动），再加一条会出现两条进度条。
 *   · 回到顶部：**不输出 .fx-top**。主题已有 `#moblieGoTop`（style.css:499，
 *     bottom:65px / right:10px，默认 scale(0)，滚动后由脚本放出）。
 *   · Toast：只提供 `YBH_FX.toast()` 接口，不主动弹。
 *   · 搜索 / 随机文章 / 深色切换 / 移动 TOC：主站都已有，本轮一个都没重造。
 *
 * 背景层（极光 blob + 星座粒子）**默认关闭**（YBH_HOME_FX_BG = false），站长 2026-12-10 拍板：
 *   实测开启后空闲帧时 16.7ms → 73ms（约 13fps，99/99 帧掉帧），
 *   根因是动画中的 `filter: blur(70px)`（去 blur 立刻回到 16.7ms / 0 掉帧）。
 *   所以本轮**不输出 .fx-bg，也不加 isolation / .headertop{z-index} 那一套方案 a**，
 *   `bgCount == 0` 的验收断言继续保持。要打开它，先解决 blur 动画的降级，
 *   再按 FINAL-HANDOFF §4.4 过预检。
 *
 * 2026-12-10 新增（本轮「首页美化 + 功能扩充」）：
 *   ① ybh_render_home_gateway()  文章列表前展示「刚刚发出」跑马灯和文章区链接
 *   ② ybh_render_home_secnav()   吸顶章节导航（滚动高亮，目标不存在或被 CSS 藏掉的条目自动消失）
 *   ③ ybh_render_home_chips()    站群直达胶囊（给 home-cta.php 末尾调用）
 *   ④ head 内联脚本 fx-js / fx-js-deadline —— 滚动入场的兜底，见函数注释
 *   ⑤ css/ybh-home.css 内联打印在 wp_head 优先级 20 —— **不新增阻塞请求**，
 *      且排在 ybh.css 之后，同级选择器不会被主题样式压住（见该处注释）
 *   ⑥ header.php 补了 wp_body_open()：本文件的背景层钩子挂在那个动作上。
 *      当前 YBH_HOME_FX_BG=false，钩子只 return，不输出任何标记；但这个动作一旦存在，
 *      其它挂在 wp_body_open 上的插件也会开始在**所有页面**的 <body> 开头输出 —— 这是
 *      唯一一处不只影响首页的改动，WP 标准做法，但部署时要按站点级回归看一眼。
 *
 * 套件副本与本轮的两处行为修正（改一边必须同步另一边）：
 *   · css/ybh-fx.css  md5 16a6de4996c9e803bec31074e9a957ae（2026-12-11 复测）
 *       - 补了 `body.dark` 这条深色路径（主站机制），原来只有 prefers-color-scheme，
 *         主站切深色时套件变量纹丝不动；
 *       - `.fx-js-deadline .fx-reveal` 与 reduce 分支不再写 transform:none ——
 *         那会把 .ybh-cta-btn.is-active 的按下反馈永久压平（实测还原为
 *         matrix(0.985,0,0,0.985,0,1)）。
 *   · js/ybh-fx.js    md5 e81d2b4a4925389e7e1a12e19eb52f33（2026-12-11 复测）
 *       - initSort 的方向语义 + 并列项次级键，详见 inc/ybh/home-tags.php 文件头 ⑤。
 *     ⚠️ 上面两个 md5 只是**当时**的存档值，别拿它当判据读：真正的判据是验收脚本，
 *     它每次运行都现算这两份文件与 design-kit/ 副本是否逐字节一致（日志里那行
 *     「防漂移检查：…两份套件副本一致」）。写死在注释里的哈希必然过期（本注释就过期过一次）。
 *   验收脚本见 ../ybh-sites/work/2026-12-09/verify_home.py（主站七档）与
 *   design-kit/verify_kit.py（套件五档）。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('YBH_HOME_FX_BG')) {
    define('YBH_HOME_FX_BG', false);
}

/** 只在首页为真：首页 = 站点首页或文章首页（与主题既有判定口径一致） */
function ybh_home_fx_is_home(): bool
{
    return (function_exists('is_front_page') && is_front_page())
        || (function_exists('is_home') && is_home());
}

/** 首页才 enqueue。版本串走 filemtime，改文件即刷新缓存。 */
add_action('wp_enqueue_scripts', function () {
    if (!ybh_home_fx_is_home()) {
        return;
    }
    $uri = get_template_directory_uri();
    $dir = get_template_directory();

    wp_enqueue_style(
        'ybh-fx',
        $uri . '/css/ybh-fx.css',
        array(),
        @filemtime($dir . '/css/ybh-fx.css') ?: '1'
    );
    wp_enqueue_script(
        'ybh-fx',
        $uri . '/js/ybh-fx.js',
        array(),
        @filemtime($dir . '/js/ybh-fx.js') ?: '1',
        true
    );
}, 20);

/**
 * 首页专属样式：内联打印，不 enqueue。
 *
 * 两个理由，缺一个都不成立：
 *
 * ① **不新增请求**。冷缓存基线 172 请求 / 8425 KB（字体占 86%）；再加一个
 *    render-blocking 的 <link> 就是多一次往返去换十几 KB CSS。内联进 HTML
 *    之后请求数一点没涨（HTML 本来就要下载），代价只是 HTML 大一点。
 *
 * ② **必须排在 ybh.css 之后**，否则同级选择器会被压住。本站的打印顺序是：
 *      wp_print_styles（优先级 8）→ 组合 CSS（8/9）→ ybh.css（10）→ 本函数（20）
 *    若走 wp_add_inline_style('ybh-fx')，这段样式会跟着 ybh-fx 落在优先级 8，
 *    **排在 ybh.css 前面** —— 那些 `(0,3,0)` 级的首页规则就会赢在层叠上，
 *    只能靠抬特异性硬扛。挂在 20 就自然压后，写普通选择器即可。
 *    （注意：定稿组合里带 `!important` 的规则仍然压过这里，那是有意的，
 *      本轮不推翻站长 2026-10-18 拍板的版式。）
 *
 * 文件仍是独立的 css/ybh-home.css，改起来和寻常样式表一样，版本串用 filemtime
 * 只为了在浏览器 devtools 里能对上是哪一次构建。
 */
add_action('wp_head', function () {
    if (!ybh_home_fx_is_home()) {
        return;
    }
    $file = get_template_directory() . '/css/ybh-home.css';
    if (!is_readable($file)) {
        return;
    }
    $css = (string) file_get_contents($file);
    if ('' === trim($css)) {
        return;
    }
    printf('<style id="ybh-home-css" data-ver="%s">%s</style>' . "\n",
        esc_attr((string) @filemtime($file)), $css);
}, 20);

/**
 * body 上的类。
 *
 * · fx-on          —— 整套 --fx-* 变量的作用域，其它页面不加，避免污染。
 * · fx-dark-class  —— 告诉套件「本页深色由 body.dark 决定，别只看系统偏好」。
 *                     主站深色是 #changskin 切换出来的**类名机制**，与
 *                     prefers-color-scheme 是两套独立系统；少了这个标记，
 *                     系统深色 + 站点浅色时套件会偷偷变深（套件里已配套实现
 *                     .fx-on:not(.fx-dark-class) 的媒体查询让位规则）。
 */
add_filter('body_class', function ($classes) {
    if (ybh_home_fx_is_home()) {
        $classes[] = 'fx-on';
        $classes[] = 'fx-dark-class';
    }
    return $classes;
});

/**
 * 滚动入场的兜底脚本（内联在 <head>，优先级 1 —— 必须在正文绘制前跑）。
 *
 * 要解决的问题：套件 .fx-reveal 入场前是 opacity:0。老写法的兜底"3 秒后强制显形"
 * 写在外部 ybh-fx.js 里 —— 那个脚本一旦没到货（网络失败 / 被扩展拦截 /
 * 前面某行报错中断），内容就**永久不可见**，兜底自己也一起没了。
 *
 * 现在把兜底搬到内联脚本：它跟着 HTML 一起到达，不存在"没到货"这种情况。
 *   · fx-js          —— 允许藏起来等入场（禁用 JS 时这个类不出现 ⇒ 全程可见）
 *   · fx-js-deadline —— 3 秒后无论外部脚本死活，一律显形
 * 两个类都打在 <html> 上，套件 CSS 用 `.fx-js .fx-reveal` 命中。
 */
add_action('wp_head', function () {
    if (!ybh_home_fx_is_home()) {
        return;
    }
    ?>
    <script>(function (d) {
        var h = d.documentElement;
        h.className += ' fx-js';
        setTimeout(function () { h.className += ' fx-js-deadline'; }, 3000);
        // Keep keyboard focus with the section that the scroll-spy has just revealed.
        d.addEventListener('click', function (event) {
            if (event.detail !== 0) return;
            var link = event.target.closest('.fx-secnav-item[href^="#"]');
            var target = link && d.getElementById(link.hash.slice(1));
            if (!target) return;
            if (!target.hasAttribute('tabindex')) target.tabIndex = -1;
            target.focus({ preventScroll: true });
        });
    })(document)</script>
    <?php
}, 1);

/** 背景层（默认关闭，见文件头） */
add_action('wp_body_open', function () {
    if (!ybh_home_fx_is_home()) {
        return;
    }
    if (YBH_HOME_FX_BG) {
        echo '<div class="fx-bg" aria-hidden="true">'
            . '<div class="fx-blob fx-blob--1"></div>'
            . '<div class="fx-blob fx-blob--2"></div>'
            . '<div class="fx-blob fx-blob--3"></div>'
            . '<div class="fx-grid"></div>'
            . '<div class="fx-noise"></div>'
            . '<canvas class="fx-stars"></canvas>'
            . '</div>';
    }
});

/* =========================================================================
   ① 过渡带 + 真实跑马灯
   ========================================================================= */

/**
 * 首页「时间标」的唯一口径（2026-12-11 修 E/F）。
 *
 * 为什么要有这个函数：跑马灯（本文件 ybh_home_recent_ticker）与首屏列表
 * （tpl/content-thumbcard.php:240）以前**各写一份判法**——列表直接调
 * poi_time_since()，跑马灯多一层守卫。而 poi_time_since 算差值用的是
 * abs($newer_date - $older_date)（inc/theme-plus.php:63），未来日期在它眼里
 * 和过去日期长得一样，于是 post_date 落在「今天稍晚」~30 天内的文章：
 *     列表 →「3 小时前」（假象，文章还没发出）
 *     跑马灯 → 留空
 * 同一篇文章两个答案，属于同一语义写了两遍的必然分叉。现在两侧都走这里。
 *
 * 三条边界（缺一不可，验收台 PHP_ONLY_GUARDS 逐条盯）：
 *   · $ts <= 0     列表保留公元 1–1969 年的有效日期；其余异常值不显示。
 *                  post_date 为空 / '0000-00-00 00:00:00' / 解析失败时 strtotime
 *                  返回 false（转成 int 就是 0）甚至负数，poi_time_since 会把它们
 *                  印成 1970-01-01、-0001-11-30 这种荒谬日期。两侧一律不给标。
 *   · $ts > $now   定时发布、iro_opt('time_zone_fix')、服务器时钟漂移都会让
 *                  post_date 晚于现在。列表侧回落到绝对日期 date('Y-m-d',$ts)
 *                  ——**与 poi_time_since 超过 30 天时那条分支同形**，所以既有
 *                  输出（例如线上那篇 9999-12-31 的「时光机」）逐字不变；
 *                  跑马灯侧留空，因为这条带子的眉标写的是「刚刚发出」。
 *   · 其余         原样交给 poi_time_since($ts, false, true)：30 天内相对量、
 *                  30 天外 Y-m-d，改动前后逐字节相同。
 *
 * @param int    $ts   strtotime($post->post_date) 的结果
 * @param int    $now  current_time('timestamp')；由调用方在循环外取一次
 * @param string $mode 'ticker' = 跑马灯眉标（未来/无效一律留空）
 *                     'list'   = 列表日期位（未来回落绝对日期，无效留空）
 * @return string 要打印的时间标，'' 表示不给标
 */
if (!function_exists('ybh_post_when')) {
    function ybh_post_when($ts, $now, $mode = 'list')
    {
        $ts  = (int) $ts;
        $now = (int) $now;

        if ($ts <= 0) {
            // Published works may intentionally predate 1970 (e.g. 0001-01-01).
            // Keep real dates on cards only. Epoch 0 is also the parse-failure
            // sentinel; WordPress zero dates normalize to a year before 0001.
            if ($mode === 'list' && $ts < 0 && (int) date('Y', $ts) >= 1) {
                return date('Y-m-d', $ts);
            }
            return '';
        }
        if ($ts > $now || !function_exists('poi_time_since')) {
            return $mode === 'list' ? date('Y-m-d', $ts) : '';
        }
        return (string) poi_time_since($ts, false, true);
    }
}

/**
 * 跑马灯缓存键的语言维度（2026-12-12 修 H2）。
 *
 * 为什么必须带语言：写进去的行是**按当前访客语言渲染完**才缓存的 ——
 * `when` 走 poi_time_since()（inc/theme-plus.php:55-84 内部 __()，且
 * inc/ybh/i18n-zh-hant.php:370 会按当前访客语言转繁），空标题兜底是 ybh_t('未命名')
 * （inc/ybh/i18n-strings.php:1194，7 种语言之一）。固定键意味着：5 分钟窗口内
 * 两个不同语言的访客先后访问首页，后到的会看到别人的语言，5 分钟后自愈 —— 难复现、
 * 且是"缓存串味"这一类，不是显示样式问题。
 *
 * 写法照抄本仓库已有的正确范本 inc/ybh/home-showcase.php:228-236
 * （ybh_showcase_cache_key）：同样先取 ybh_current_language()，空则退
 * ybh_default_language()，再退 'zh-Hans'。范本里还拼了 $ver（展示区有版本号选项），
 * 跑马灯没有对应的版本选项，**不自创一个**，所以这里只补语言维度。
 *
 * @return string
 */
function ybh_home_recent_ticker_key()
{
    $lang = function_exists('ybh_current_language') ? (string) ybh_current_language() : '';
    if ('' === $lang) {
        $lang = function_exists('ybh_default_language') ? (string) ybh_default_language() : 'zh-Hans';
    }
    return 'ybh_home_recent_ticker_' . $lang;
}

/**
 * 「刚刚发出」的数据源：最近 6 篇**真实**文章。
 *
 * 只取 post（与首页列表在「不显示说说」设置下的口径一致），
 * 5 分钟 transient 缓存 —— 新文章最多晚 5 分钟上墙，换来首页零额外查询；
 * 不做「最新」以外的任何加工，也不补任何编造的条目：取不到就整段不输出。
 *
 * 时间标（2026-12-10 P4 定语义、2026-12-11 E/F 收口）：走 ybh_post_when()，
 * 与首屏列表同一个函数、同一套边界，未来日期与无效日期都不给标。
 *
 * @return array<int, array{title:string,link:string,when:string}>
 */
function ybh_home_recent_ticker()
{
    $cached = get_transient(ybh_home_recent_ticker_key());
    if (is_array($cached)) {
        return $cached;
    }

    $posts = get_posts(array(
        'post_type'      => 'post',
        'post_status'    => 'publish',
        'posts_per_page' => 6,
        'orderby'        => 'date',
        'order'          => 'DESC',
        'no_found_rows'  => true,
    ));

    $now  = (int) current_time('timestamp');
    $rows = array();
    foreach ($posts as $p) {
        $title = trim((string) $p->post_title);
        if ('' === $title) {
            $title = ybh_t('未命名');
        }
        $ts    = (int) strtotime($p->post_date);

        /* 原来这里是 human_time_diff($from, $to)：它只返回**时长**，没有阈值，
           于是线上第 0 篇「时光机」（post_date = 9999-12-31）被排在最前并配一个
           「7998 年」级别的荒谬时间标；同时它对 30 天以外的文章也给相对量，
           和列表的绝对日期对不上。
           现在统一走 ybh_post_when()（本文件上方）：30 天内「N 天前/小时前/分钟前」，
           超出给 Y-m-d，未来与无效日期不给标 —— 逐字节与首屏列表同源同一个函数，
           验收台就是按这条等价关系做断言的（见 P6 与 2026-12-11 的 E/F）。
           跑马灯侧传 'ticker'：条目照给（标题、链接都是真的），只是不标时间，
           因为这条带子的眉标是「刚刚发出」，配一个未来日期自相矛盾。 */
        $when = ybh_post_when($ts, $now, 'ticker');

        $rows[] = array(
            'title' => $title,
            'link'  => (string) get_permalink($p),
            'when'  => $when,
        );
    }

    set_transient(ybh_home_recent_ticker_key(), $rows, 300);
    return $rows;
}

/**
 * 渲染封面 → 内容之间的过渡带。
 *
 * 位置：`#page` 内第一个输出（在 CTA 之前）。它**不碰**封面本身
 * （layouts/imgbox.php、#centerbg、IndexedDB 缓存 + cover_api 兜底一条都没动），
 * 只是在内容面板的顶端做一条「进入正文」的边带。
 *
 * 三层装饰全部是 CSS 画的（radial/linear 渐变 + 一个伪元素弧线），
 * 没有任何图片 / SVG 文件 / 外部素材；跑马灯是真实文章标题 + 真实链接。
 */
function ybh_render_home_gateway()
{
    if (!ybh_home_fx_is_home()) {
        return;
    }

    $rows = ybh_home_recent_ticker();

    // 「往下读」只在文章列表真的要渲染时才给：index.php 的组件顺序里没有
    // primary 时 #primary 不存在，那时这个按钮就是一个点了没反应的空壳。
    $order    = function_exists('iro_opt') ? iro_opt('homepage_components', array()) : array();
    $has_list = is_array($order) && in_array('primary', $order, true);

    // 无数据又无落点 ⇒ 整段不输出（不给读者一条空带子）
    if (!$rows && !$has_list) {
        return;
    }
    ?>
    <section class="ybh-home-gateway" aria-label="<?php echo esc_attr(ybh_t('最新动态')); ?>">
        <span class="ybh-gateway-arc" aria-hidden="true"></span>
        <span class="ybh-gateway-aura" aria-hidden="true"></span>
        <div class="ybh-gateway-inner">
            <?php if ($rows) : ?>
                <p class="fx-eyebrow ybh-gateway-eyebrow">
                    <span class="fx-dot" aria-hidden="true"></span><?php ybh_e('刚刚发出'); ?>
                </p>
                <?php
                /*
                 * 无缝循环 = **同一个 track 里**排两份内容，动画位移 -50%（正好一份的宽度）。
                 * 所以这里是一个 .fx-ticker 套两个 .fx-ticker-set，不是两条跑马灯；
                 * 第二份 aria-hidden，否则读屏会把每条标题念两遍。
                 */
                ?>
                <div class="fx-ticker">
                    <div class="fx-ticker-track">
                        <?php for ($ybh_gw_pass = 0; $ybh_gw_pass < 2; $ybh_gw_pass++) : ?>
                            <span class="fx-ticker-set"<?php echo $ybh_gw_pass ? ' aria-hidden="true"' : ''; ?>>
                                <?php foreach ($rows as $r) : ?>
                                    <a class="fx-ticker-item" href="<?php echo esc_url($r['link']); ?>"<?php echo $ybh_gw_pass ? ' tabindex="-1"' : ''; ?>>
                                        <i class="fa-regular fa-file-lines" aria-hidden="true"></i>
                                        <span class="fx-ticker-title"><?php echo esc_html($r['title']); ?></span>
                                        <?php if ('' !== $r['when']) : ?>
                                            <span class="fx-ticker-when"><?php echo esc_html($r['when']); ?></span>
                                        <?php endif; ?>
                                    </a>
                                <?php endforeach; ?>
                            </span>
                        <?php endfor; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($has_list) : ?>
                <a class="fx-cue ybh-gateway-cue" href="#primary">
                    <span><?php ybh_e('往下读'); ?></span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </a>
            <?php endif; ?>
        </div>
    </section>
    <?php
}

/* =========================================================================
   ② 吸顶章节导航
   ========================================================================= */

/**
 * 渲染章节导航。
 *
 * 条目按「真的存在吗」给，不按「配置里写了什么」给：
 *   · 展示区某段没数据 → tpl/home-showcase.php 整段不渲染 → id 不存在
 *   · 展示区被关掉     → 走旧展台，同样没有这些 id
 *   · 「新笺履痕」：2026-12-10 站长拍板**不再隐藏**（原 `body [data-section="latest"]
 *     {display:none!important}` 已从 css/ybh.css 删除），可见性从此只由后台选项
 *     ybh_showcase_sections 决定。所以这里 in_array('latest') 为真就必须给条目，
 *     不能再拿「反正 CSS 藏了」当理由。
 * 前两种由 PHP 的判断兜住；万一 CSS/数据让某个落点实际不可见，套件 initSpy()
 * 会用 offsetParent 复核并把死条目删掉，少于 2 项时整条导航不出现。
 */
function ybh_render_home_secnav()
{
    if (!ybh_home_fx_is_home()) {
        return;
    }

    $items = array();
    // 与 index.php 的组件顺序一致，含仅展示栏目、仅展示文章两种配置。
    $order = iro_opt('homepage_components', array()) ?: array();
    $titles = array('categories' => '墨境九野', 'collections' => '辑刊连载', 'latest' => '新笺履痕');
    foreach ($order as $component) {
        if ('exhibition' === $component && function_exists('ybh_showcase_should_render') &&
            function_exists('ybh_get_showcase_data') && ybh_showcase_should_render()) {
            // The template omits empty sections. Keep these links valid even before JS loads.
            $showcase = ybh_get_showcase_data();
            foreach (array_intersect(array_keys($titles), ybh_showcase_enabled_sections()) as $section) {
                if (empty($showcase[$section])) continue;
                $items[] = array('id' => 'ybh-sc-' . $section, 'label' => ybh_t($titles[$section]));
            }
        }
        if ('primary' === $component) {
            $items[] = array('id' => 'ybh-home-cta', 'label' => ybh_t('快捷入口'));
            $items[] = array('id' => 'primary', 'label' => ybh_t('文章列表'));
        }
    }
    if (!in_array('primary', $order, true)) {
        $items[] = array('id' => 'ybh-home-cta', 'label' => ybh_t('快捷入口'));
    }

    // 少于两项就不出现（initSpy 里还有一道同样的判断，这里先省掉整段标记）
    if (count($items) < 2) {
        return;
    }
    ?>
    <nav class="fx-secnav" aria-label="<?php echo esc_attr(ybh_t('章节导航')); ?>">
        <span class="fx-secnav-cursor" aria-hidden="true"></span>
        <?php foreach ($items as $ybh_sn_i => $it) : ?>
            <a class="fx-secnav-item" href="#<?php echo esc_attr($it['id']); ?>">
                <span class="fx-secnav-n" aria-hidden="true"><?php echo esc_html(str_pad((string) ($ybh_sn_i + 1), 2, '0', STR_PAD_LEFT)); ?></span>
                <?php echo esc_html($it['label']); ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php
}

/* =========================================================================
   ③ 站群直达胶囊
   ========================================================================= */

/**
 * 站群入口。
 *
 * 地址**逐条取自统一顶栏的菜单基线**（work/2026-12-09/shell-v3/ybh-shell-menu.json，
 * 2026-12-09 六站统一顶栏时定下来的同一份清单），不是凭空写的：
 * 顶栏菜单和这里必须一致，否则「统一导航」就成了半统一。
 * 想增删入口走 `ybh_home_sites` 过滤器，不用改主题文件。
 *
 * 为什么放在首页：这七个站点此前只在顶栏菜单里，而顶栏在手机上折叠成汉堡菜单 ——
 * 和当初做 CTA 按钮的理由是同一个（见 home-cta.php 文件头）。
 *
 * @return array<int, array{label:string, url:string, icon:string}>
 */
function ybh_home_site_links()
{
    $sites = array(
        array('label' => ybh_t('下载中心'), 'url' => 'https://download.yibianhui.cn/', 'icon' => 'fa-solid fa-download'),
        array('label' => ybh_t('生日日历'), 'url' => 'https://birthday.yibianhui.cn/', 'icon' => 'fa-solid fa-cake-candles'),
        array('label' => ybh_t('广播站'), 'url' => 'https://brs.yibianhui.cn', 'icon' => 'fa-solid fa-tower-broadcast'),
        array('label' => ybh_t('幸运摇人器'), 'url' => 'https://download.yibianhui.cn/luckyrandom/', 'icon' => 'fa-solid fa-dharmachakra'),
        array('label' => ybh_t('小游戏'), 'url' => 'https://game.yibianhui.cn', 'icon' => 'fa-solid fa-gamepad'),
        array('label' => ybh_t('问卷'), 'url' => 'https://qn.yibianhui.cn/', 'icon' => 'fa-regular fa-clipboard'),
        array('label' => ybh_t('电教委员会'), 'url' => 'https://zetc19.yibianhui.cn', 'icon' => 'fa-solid fa-chalkboard-user'),
        array('label' => ybh_t('API'), 'url' => 'https://api.yibianhui.cn', 'icon' => 'fa-solid fa-code'),
    );
    return apply_filters('ybh_home_sites', $sites);
}

/** 渲染胶囊行；一个可用地址都拿不到就整行不输出。 */
function ybh_render_home_chips()
{
    $sites = ybh_home_site_links();
    $sites = array_values(array_filter($sites, function ($s) {
        return !empty($s['url']) && !empty($s['label']);
    }));
    if (!$sites) {
        return;
    }
    ?>
    <div class="ybh-home-sites">
        <span class="fx-eyebrow ybh-home-sites-eyebrow"><?php ybh_e('站群直达'); ?></span>
        <div class="fx-chips fx-reveal">
            <?php foreach ($sites as $ybh_ch_i => $s) : ?>
                <a class="fx-chip" style="--fx-i:<?php echo (int) $ybh_ch_i; ?>" href="<?php echo esc_url($s['url']); ?>" rel="noopener">
                    <?php if ($s['icon'] === 'fa-solid fa-cake-candles') : ?>
                        <?php echo ybh_journal_icon('birthday'); ?>
                    <?php else : ?>
                        <i class="<?php echo esc_attr($s['icon']); ?>" aria-hidden="true"></i>
                    <?php endif; ?>
                    <?php echo esc_html($s['label']); ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}
