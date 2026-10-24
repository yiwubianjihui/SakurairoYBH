<?php
/**
 * YBH · 首页展示区「三段式」数据层（T84）
 *
 * ===================================================================
 * 这是什么
 * ===================================================================
 *   首页「展台」原来把 8 个分类和 4 个活动/文集塞进同一个 Bento 网格，
 *   12 张卡尺寸字号悬停一模一样 —— 分类目录与连载专题视觉上零层级，
 *   篇数差异（小说 51 篇 vs 其他分类 2 篇）也被完全掩盖。
 *
 *   本文件提供三段式的**数据**（渲染在 `tpl/home-showcase.php`，样式在
 *   `css/ybh.css` T84 段）：
 *     ① 分类「书目卡」  = 展示名 / 雅称 / 描述 / 对数体量条
 *     ② 文集「期刊卡」  = 篇数 / 最近更新 / 活跃状态徽章 / 最新收录篇目
 *     ③ 最新 / 精选     = 人工指定 + 自动补齐的简报条
 *
 *   接口契约：`docs/T84-实现契约.md` §3（返回结构逐字段冻结）。
 *   设计方案：`docs/T84-首页展示区三段式设计方案.md` v3。
 *
 * ===================================================================
 * 三条最容易写错、这里刻意写死的规则
 * ===================================================================
 *   1) **排序沿用站长编排，绝不按篇数降序**。
 *      后台 `exhibition` 重复项的现有 12 项（8 分类 + 4 文集）是站长的
 *      **编辑元数据源**：既贡献展示名（「议论」而不是 WP 里的「学术议论」）
 *      与雅称（「凿光见真」），也贡献顺序。若按 count 降序渲染，
 *      站长起的名字和排好的顺序会一起被打乱 —— 这不是优化，是回退。
 *      未进重复项的新分类/新标签追加在最后（按名称），不会顶掉既有编排。
 *      （设计文档 §0.3-B / §1.3 线上实测）
 *
 *   2) **体量条对数归一化**：`W = max(12, ln(count+1)/ln(maxCount+1)*100)`。
 *      线性比例会把「1 篇」压成 2% 的一条缝，视觉上等于没有；对数把极差
 *      从 50 倍收到 5.6 倍，层级仍在但没有断崖。12 是防御性下限，
 *      只在 max 极大（如 500）或 count=0 时生效。
 *      ⚠️ `maxCount` 必须取**本次实际输出的分类**里的最大值，不是全站分类的
 *      最大值 —— 否则站长把显示数量改成 5 之后，条宽会整体缩水失真。
 *
 *   3) **缓存失效靠版本戳，不靠遍历删键**。
 *      评审原稿写 `delete_transient('…' . get_locale())` 是**真 bug**：
 *      后台保存文章时 `is_admin()` 为真，`ybh_i18n_filter_locale()`（i18n.php:164）
 *      会原样返回后台语言，于是这次删除只干掉后台语言的键，前台 7 种语言的
 *      缓存一个都没删，最长 1 小时不更新。改成"只 +1 一个整数"后，
 *      所有语言的键同时失配（设计文档 §4.1）。
 *
 * ===================================================================
 * 缓存失效：为什么 `deleted_post` **不能**省
 * ===================================================================
 *   `transition_post_status` 覆盖不了**永久删除**。WP 6.7 内核
 *   `wp_delete_post()` 函数体里 transition 调用为 0，只 fire
 *   `before_delete_post` / `delete_post` / `deleted_post` / `after_delete_post`。
 *   所以两套钩子必须并存：transition 管状态流转语义，`deleted_post` 管永久删除。
 *   省掉后者 → **删了文章首页还挂着它**（设计文档 §4.1-B、验收断言 14）。
 *
 * ===================================================================
 * 查询预算
 * ===================================================================
 *   分类 + 标签一次 `get_terms`、文集一次 `WP_Query`、精选一次 `WP_Query`；
 *   命中 Transient 时 **0 次**数据查询（唯一成本是 transient 自身一次 option 读）。
 *   同一请求内还有一层静态缓存，模板重复调用不会重复构建。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

/** 版本戳选项名。只存一个小整数：变了就让所有语言的缓存键一起失配。 */
if (!defined('YBH_SHOWCASE_VER_OPTION')) {
    define('YBH_SHOWCASE_VER_OPTION', 'ybh_showcase_data_ver');
}

/** 四段的名字（与后台 `ybh_showcase_sections` 的取值一致） */
if (!defined('YBH_SHOWCASE_SECTIONS')) {
    define('YBH_SHOWCASE_SECTIONS', 'stats,categories,collections,latest');
}

/* ===========================================================================
 * 一、选项读取（CSF 的取值形态很杂，统一在这里解释）
 *
 * CSF 的 switcher 在数据库里是字符串 `'1'` / `'0'`（线上实测），number/text
 * 清空后可能存成空串，多选未勾选时是 `array('')`。直接 `if ($v)` 判断会踩
 * "空串结尾的默认值"和"字符串 '0' 为假但 'false' 为真"这些坑，所以每个
 * 类型各给一个读取器。
 * ======================================================================== */

/**
 * 原始选项值（不做任何归一）。
 *
 * @param string $key
 * @return mixed 选项不存在时返回 null（**注意与"存在但为空串"区分**）
 */
function ybh_showcase_raw_option($key)
{
    return function_exists('iro_opt') ? iro_opt($key, null) : null;
}

/**
 * 布尔选项（switcher）。
 *
 * @param string $key
 * @param bool   $default
 * @return bool
 */
function ybh_showcase_flag($key, $default = true)
{
    $value = ybh_showcase_raw_option($key);

    /*
     * ⚠️ 空串必须判为 **false**，不能当成"未设置→用默认值"。
     *
     * 本项目用的是 CSF 框架，它的 `switcher` 字段关闭时写入的就是**空串**
     * （`opt/fields/switcher/switcher.php` 只渲染一个 hidden input，
     *  JS 在关闭时把它置为 ''）。若把空串当"未设置"，那么站长把
     * 「启用三段式展示区」关掉后，这里会回落到默认值 true ——
     * **开关看似关了、展示区照样渲染，一键回退旧展台直接失效。**
     * （实施期实测复现：`flag('ybh_showcase_enable')` 在值为 '' 时返回 true。）
     *
     * 真正"没保存过"的形态是 **key 不存在**，即 `null`，那才该用默认值。
     */
    if (null === $value || array() === $value) {
        return (bool) $default;            // key 不存在 / 空数组 → 用默认值
    }
    if ('' === $value) {
        return false;                      // CSF switcher 的"关" = 空串
    }
    if (is_bool($value)) {
        return $value;
    }
    return !in_array(strtolower((string) $value), array('0', 'false', 'off', 'no'), true);
}

/**
 * 整数选项（number）。空串、非数字一律回默认值 —— 让"清空输入框"等价于"用默认"。
 *
 * @param string $key
 * @param int    $default
 * @return int
 */
function ybh_showcase_int_option($key, $default)
{
    $value = ybh_showcase_raw_option($key);
    if (null === $value || '' === $value || is_array($value) || !is_numeric($value)) {
        return (int) $default;
    }
    return (int) $value;
}

/**
 * 文本选项。
 *
 * ⚠️ 这里**只在选项完全不存在时**才用默认值，站长主动清空要保留成空串 ——
 * 「其他分类的展示名」这个选项正是靠这个语义实现"留空则显示 WP 原名"。
 *
 * @param string $key
 * @param string $default
 * @return string
 */
function ybh_showcase_text_option($key, $default = '')
{
    $value = ybh_showcase_raw_option($key);
    if (null === $value || is_array($value)) {
        return (string) $default;
    }
    return (string) $value;
}

/**
 * 后台选了哪几段（`ybh_showcase_sections` 多选）。
 *
 * 段内顺序由模板决定（模板按固定顺序输出），数据层只负责"关掉的段给空数组"，
 * 这样模板的"空段不输出"（契约 §4-7）自然生效，不必再读一次选项。
 * ⚠️ 选项**存在但被全部取消**时必须返回空数组（真的什么都不渲染），
 *    只有选项从未设置过（null）才用默认四段全开。
 *
 * @return string[]
 */
function ybh_showcase_enabled_sections()
{
    $all = explode(',', YBH_SHOWCASE_SECTIONS);
    $raw = ybh_showcase_raw_option('ybh_showcase_sections');
    if (!is_array($raw)) {
        return $all;                       // 从未保存过 → 默认全开
    }
    $out = array();
    foreach ($raw as $one) {
        $one = (string) $one;
        if (in_array($one, $all, true) && !in_array($one, $out, true)) {
            $out[] = $one;
        }
    }
    return $out;
}

/* ===========================================================================
 * 二、对外接口（契约 §3.1 冻结的四个函数）
 * ======================================================================== */

/**
 * 首页展示区该不该渲染（integration 在 `index.php` 的 `case 'exhibition'` 里分流）。
 *
 * 为什么同时判 `is_front_page()` 与 `is_home()`：`index.php` 既是首页模板也是
 * 没有专用模板时的兜底模板（归档/搜索都会走到它），只判 `is_home()` 会让
 * 静态首页不显示，只判 `is_front_page()` 又会让"文章列表做首页"的配置漏掉。
 * 关掉总开关即回到旧展台（旧文件一个字节没动）。
 *
 * @return bool
 */
function ybh_showcase_should_render()
{
    if (!ybh_showcase_flag('ybh_showcase_enable', true)) {
        return false;
    }
    return (is_home() || is_front_page());
}

/**
 * 缓存键 = 版本戳 + 当前语言。
 *
 * 为什么把语言放进键里：三段文案与状态标签都要经 `ybh_t()`，7 种语言的结果
 * 不同，必须各存一份。为什么版本戳要放最前：`ybh_showcase_bump()` 只 +1
 * 一个整数，所有语言的键**同时失配**，不用遍历删除（也就避开了
 * `get_locale()` 在后台拿不到访客语言那个坑，见文件头注释）。
 *
 * @return string
 */
function ybh_showcase_cache_key()
{
    $ver  = max(1, (int) get_option(YBH_SHOWCASE_VER_OPTION, 1));
    $lang = function_exists('ybh_current_language') ? (string) ybh_current_language() : '';
    if ('' === $lang) {
        $lang = function_exists('ybh_default_language') ? (string) ybh_default_language() : 'zh-Hans';
    }
    return 'ybh_home_showcase_v' . $ver . '_' . $lang;
}

/**
 * 让所有语言的数据缓存一起失效（任何影响首页数据的写操作都调它）。
 *
 * 只 +1 一个整数，成本是一次极小的 option 写；换来的是"不必知道现在是哪种
 * 语言、也不必遍历 7 个键"。首次创建用 `add_option(..., 'no')` 关掉 autoload：
 * 它只在缓存重建时被读一次，没必要进每次请求都加载的 alloptions。
 *
 * 同一请求内只 bump 一次：一篇稿子保存会连着 fire `transition_post_status`、
 * `save_post`、`set_object_terms` 等好几个钩子，版本戳只需要"变化"，不需要
 * "变化 N 次"。
 *
 * @return void
 */
function ybh_showcase_bump()
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $current = get_option(YBH_SHOWCASE_VER_OPTION, null);
    if (null === $current) {
        // 首次：直接落到 2 —— 若落 1，可能与"从未 bump 过"的 1 号缓存撞键
        add_option(YBH_SHOWCASE_VER_OPTION, 2, '', 'no');
        return;
    }
    update_option(YBH_SHOWCASE_VER_OPTION, max(1, (int) $current) + 1, false);
}

/**
 * 取三段（含统计带）的数据。命中 Transient 时 0 次数据查询。
 *
 * @return array 见契约 §3.2
 */
function ybh_get_showcase_data()
{
    static $memo = array();

    $key = ybh_showcase_cache_key();
    if (isset($memo[$key])) {
        return $memo[$key];                 // 同一请求内重复调用（模板 + 埋点）不重建
    }

    $cached = get_transient($key);
    if (is_array($cached) && !empty($cached)) {
        $memo[$key] = $cached;
        return $cached;
    }

    $enabled = ybh_showcase_enabled_sections();
    $data = array(
        'stats'       => in_array('stats', $enabled, true) ? ybh_showcase_collect_stats() : array(),
        'categories'  => in_array('categories', $enabled, true) ? ybh_showcase_collect_categories() : array(),
        'collections' => in_array('collections', $enabled, true) ? ybh_showcase_collect_collections() : array(),
        'latest'      => in_array('latest', $enabled, true) ? ybh_showcase_collect_latest() : array(),
    );

    /*
     * TTL 默认 1 小时。它只影响"没有新动作时的重复访问能省多少查询" ——
     * 发文/改分类/删文都会立刻 bump 版本戳，所以站长永远看到最新数据，
     * 不存在"改完一小时才生效"。
     */
    $ttl = ybh_showcase_int_option('ybh_showcase_cache_ttl', 3600);
    $ttl = max(60, min(DAY_IN_SECONDS, $ttl));

    set_transient($key, $data, $ttl);
    $memo[$key] = $data;
    return $data;
}

/* ===========================================================================
 * 三、统计数据带
 *
 * 现线上 10 个独立胶囊挤在网格首行；三段式把它压成一条通栏薄横带。
 * 但**奖章不能丢**：现线上「映雪囊萤 / 流光迁徙」是带 data-achievement、
 * data-next-level、粒子动效与点击弹窗的金银铜胶囊（js/app.js 已有 click
 * 通路），压成纯文本就等于删掉站长的成就系统（设计文档 §7 决策 3 注）。
 * ======================================================================== */

/**
 * 统计项列表。
 *
 * 顺序沿用站长在「胶囊组件」（`capsule_components`）里的勾选与排序 ——
 * 与分类/文集同一条原则：编排权归站长，零后台重录。未配置时给一组最基础的计数。
 *
 * 2026-10-18 上线修订：公告与随机友链**不再跳过** —— 数据带已回归原版
 * `stat-capsules-container` 胶囊组件（公告两行文本 / 友链头像都装得下），
 * 由本函数直接产出对应行（type=announcement / random_link），标记同旧展台。
 *
 * @return array
 */
function ybh_showcase_collect_stats()
{
    if (!function_exists('get_site_stats')) {
        return array();
    }
    $site = get_site_stats();
    if (!is_array($site)) {
        return array();
    }

    $chosen = ybh_showcase_raw_option('capsule_components');
    if (!is_array($chosen)) {
        $chosen = array();
    }
    $chosen = array_values(array_filter(array_map('strval', $chosen), 'strlen'));
    if (!$chosen) {
        $chosen = array('post_count', 'comment_count', 'view_count', 'author_count', 'total_words', 'blog_days');
    }

    $out = array();
    foreach ($chosen as $component) {
        /*
         * 公告（2026-10-18 上线修订）：text 供模板强制两行；icon 与旧展台一致。
         * 文案取 `stat_announcement_text`，trim 后为空则不产出（不占位）。
         */
        if ('announcement' === $component) {
            $text = function_exists('iro_opt')
                ? (string) iro_opt('stat_announcement_text', __('Latest Announcement', 'sakurairo'))
                : '';
            if ('' !== trim($text)) {
                $out[] = array(
                    'type' => 'announcement',
                    'icon' => 'fa-solid fa-bullhorn',
                    'text' => $text,
                );
            }
            continue;
        }

        /* 随机友链：数据来自 get_site_stats()['random_link']（与旧展台同一对象） */
        if ('random_link' === $component) {
            $rl = isset($site['random_link']) ? $site['random_link'] : null;
            if (is_object($rl) && !empty($rl->link_url) && !empty($rl->link_name)) {
                $out[] = array(
                    'type' => 'random_link',
                    'url'  => (string) $rl->link_url,
                    'name' => (string) $rl->link_name,
                    'img'  => !empty($rl->link_image) ? (string) $rl->link_image : '',
                );
            }
            continue;
        }

        $row = ybh_showcase_stat_row($component, $site);
        if (null !== $row) {
            $row['type']      = 'stat';
            $row['component'] = (string) $component;   // 奖章胶囊要用它写 data-medal-type
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * 单个统计项。
 *
 * 文案（标签/单位）走主题自己的 `sakurairo` 文案域，**不**新增 `ybh_t()` 词条：
 * 这些说法（Content Count / posts / visits…）主题的 .mo 里 7 种语言都有，
 * 而契约 §7 分配给 integration 的 i18n 词条是"三段标题/段名/状态"那批。
 * 复用既有译文 = 英文页零中文残留，且与旧展台口径完全一致。
 *
 * @param string $component
 * @param array  $site `get_site_stats()` 的结果
 * @return array|null 未识别的组件返回 null，由调用方跳过（公告/随机友链在调用方先行处理）
 */
function ybh_showcase_stat_row($component, $site)
{
    $count = function ($key) use ($site) {
        return isset($site[$key]) ? (int) $site[$key] : 0;
    };

    switch ($component) {
        case 'post_count':
            return array(
                'icon'  => 'fa-regular fa-file-lines',
                'label' => __('Content Count', 'sakurairo'),
                'value' => number_format_i18n($count('post_count')) . ' ' . __('posts', 'sakurairo'),
                'medal' => null,
            );

        case 'comment_count':
            return array(
                'icon'  => 'fa-regular fa-comment',
                'label' => __('Comment Count', 'sakurairo'),
                'value' => number_format_i18n($count('comment_count')) . ' ' . __('comments', 'sakurairo'),
                'medal' => null,
            );

        case 'author_count':
            return array(
                'icon'  => 'fa-solid fa-users',
                'label' => __('Author Count', 'sakurairo'),
                'value' => number_format_i18n($count('author_count')) . ' ' . __('authors', 'sakurairo'),
                'medal' => null,
            );

        case 'view_count':
            return array(
                'icon'  => 'fa-regular fa-eye',
                'label' => __('Visitor Count', 'sakurairo'),
                'value' => number_format_i18n($count('visitor_count')) . ' ' . __('visits', 'sakurairo'),
                'medal' => ybh_showcase_medal('view_count', $count('visitor_count')),
            );

        case 'link_count':
            return array(
                'icon'  => 'fa-solid fa-link',
                'label' => __('Link Count', 'sakurairo'),
                'value' => number_format_i18n($count('link_count')) . ' ' . __('links', 'sakurairo'),
                'medal' => ybh_showcase_medal('link_count', $count('link_count')),
            );

        case 'total_words':
            return array(
                'icon'  => 'fa-solid fa-font',
                'label' => __('Total Words', 'sakurairo'),
                'value' => number_format_i18n($count('total_words')) . ' ' . __('words', 'sakurairo'),
                'medal' => ybh_showcase_medal('total_words', $count('total_words')),
            );

        case 'blog_days':
            return array(
                'icon'  => 'fa-solid fa-calendar-days',
                'label' => __('Blog Running', 'sakurairo'),
                'value' => number_format_i18n($count('blog_days')) . ' ' . __('days', 'sakurairo'),
                'medal' => ybh_showcase_medal('blog_days', $count('blog_days')),
            );

        case 'admin_online':
            $diff = $count('admin_last_online_diff');
            return array(
                'icon'  => 'fa-solid fa-user-clock',
                'label' => __('Last Online', 'sakurairo'),
                'value' => function_exists('format_time_diff') ? (string) format_time_diff($diff) : '',
                'medal' => null,
            );
    }

    return null;
}

/**
 * 成就徽章研判。
 *
 * ⚠️ 阈值与成就文案**照抄** `exhibition.php:117-306` 的四个徽章函数。
 *    为什么必须复制而不能直接调用：三段式启用后 `index.php` 不再
 *    `get_template_part('exhibition')`，那几个函数在该请求里**根本不存在**
 *    （它们声明在 exhibition.php 顶层），直接调用会 fatal。
 *    复制的是站长既有的成就规则；**改一处必须同步另一处**。
 *
 * 返回 `level`（契约 §3.2 冻结字段）+ `label`/`achievement`/`next_level`/`progress`。
 * `label` 是契约表格之外的补充键：不给出的话模板无法显示徽章名（"金牌博主"），
 * 只能自己再维护一份 level→文案的映射，反而更容易与这里分叉。
 *
 * @param string $component view_count|link_count|total_words|blog_days
 * @param int    $value
 * @return array|null 未达任何档位返回 null（模板据此不渲染徽章）
 */
function ybh_showcase_medal($component, $value)
{
    $table = ybh_showcase_medal_table($component);
    if (!$table) {
        return null;
    }

    $value = (int) $value;
    $hit = null;
    $tiers = $table['tiers'];
    foreach ($tiers as $i => $tier) {
        if ($value >= $tier['min']) {
            $hit = $i;                     // 逐档抬升，最后命中的就是最高一档
        }
    }
    if (null === $hit) {
        return null;
    }

    $tier = $tiers[$hit];
    $next = isset($tiers[$hit + 1]) ? $tiers[$hit + 1] : null;

    $progress = 100.0;
    if ($next) {
        $span = (int) $next['min'] - (int) $tier['min'];
        $progress = $span > 0
            ? min(100, max(0, ($value - (int) $tier['min']) / $span * 100))
            : 100;
    }

    return array(
        'level'       => $tier['level'],
        'label'       => $tier['label'],
        'achievement' => $tier['achievement'],
        'next_level'  => $next
            ? sprintf($table['next_tpl'], number_format_i18n((int) $next['min'] - $value))
            : null,
        'progress'    => round($progress, 1),
    );
}

/**
 * 徽章档位表（阈值 / 名称 / 成就文案，同 `exhibition.php` 四处）。
 *
 * 每项按 **bronze → silver → gold** 升序排列，研判逻辑才能"逐档抬升"。
 *
 * @param string $component
 * @return array|null
 */
function ybh_showcase_medal_table($component)
{
    switch ($component) {
        case 'blog_days':
            return array(
                'next_tpl' => __('%s more days to next level', 'sakurairo'),
                'tiers'    => array(
                    array('level' => 'bronze', 'min' => 100,  'label' => __('Bronze Blogger', 'sakurairo'),
                        'achievement' => __("The ship of creation has set sail, each wave carving the depth markers of your blog's journey.", 'sakurairo')),
                    array('level' => 'silver', 'min' => 500,  'label' => __('Silver Blogger', 'sakurairo'),
                        'achievement' => __('The wheel of creation has engaged the gears, each component calibrating the temporal precision of your blog.', 'sakurairo')),
                    array('level' => 'gold',   'min' => 1500, 'label' => __('Gold Blogger', 'sakurairo'),
                        'achievement' => __('The string of creation has vibrated the membrane, each resonance weaving the warp and weft of spacetime thoughts.', 'sakurairo')),
                ),
            );

        case 'view_count':
            return array(
                'next_tpl' => __('%s more visits to next level', 'sakurairo'),
                'tiers'    => array(
                    array('level' => 'bronze', 'min' => 5000,  'label' => __('Bronze Popularity', 'sakurairo'),
                        'achievement' => __('You have built a harbor of knowledge, the ripples of thought continuously spreading.', 'sakurairo')),
                    array('level' => 'silver', 'min' => 15000, 'label' => __('Silver Popularity', 'sakurairo'),
                        'achievement' => __('You have illuminated the star chart of reading, each piece of writing flowing through the galaxy.', 'sakurairo')),
                    array('level' => 'gold',   'min' => 40000, 'label' => __('Gold Popularity', 'sakurairo'),
                        'achievement' => __('You have planted a garden of wisdom, its fragrance now discovered by distant butterflies.', 'sakurairo')),
                ),
            );

        case 'link_count':
            return array(
                'next_tpl' => __('%s more links to next level', 'sakurairo'),
                'tiers'    => array(
                    array('level' => 'bronze', 'min' => 20, 'label' => __('Bronze Friendship', 'sakurairo'),
                        'achievement' => __('The journey of making friends has just begun, each encounter marks a new chapter.', 'sakurairo')),
                    array('level' => 'silver', 'min' => 40, 'label' => __('Silver Friendship', 'sakurairo'),
                        'achievement' => __('The network of friendship has been laid out, each resonance will eventually echo.', 'sakurairo')),
                    array('level' => 'gold',   'min' => 80, 'label' => __('Gold Friendship', 'sakurairo'),
                        'achievement' => __('The world of friendship has no boundaries, the starry river will mark your position.', 'sakurairo')),
                ),
            );

        case 'total_words':
            return array(
                'next_tpl' => __('%s more words to next level', 'sakurairo'),
                'tiers'    => array(
                    array('level' => 'bronze', 'min' => 2000,  'label' => __('Bronze Author', 'sakurairo'),
                        'achievement' => __('Sparks of words dance at your fingertips, as the faint light of thoughts quietly illuminates.', 'sakurairo')),
                    array('level' => 'silver', 'min' => 10000, 'label' => __('Silver Author', 'sakurairo'),
                        'achievement' => __('You have woven an extensive web of thoughts, the streams of inspiration are rushing into rivers.', 'sakurairo')),
                    array('level' => 'gold',   'min' => 50000, 'label' => __('Gold Author', 'sakurairo'),
                        'achievement' => __('The power of words has blossomed in your hands, rich creations have gathered into an ocean.', 'sakurairo')),
                ),
            );
    }
    return null;
}

/* ===========================================================================
 * 四、① 分类「书目卡」
 * ======================================================================== */

/** 分类的英文小标（卡片左上角 `01 / NOVEL` 的英文部分）。 */
if (!defined('YBH_SHOWCASE_LATIN')) {
    /**
     * 站点数据里**没有**这个字段，只能映射；映射不到的用 slug 兜底（大写、连字符换空格），
     * 这样站长新加一个分类也立刻有合理小标，不会开天窗。
     * key 是 WP 既有 slug，**不要"顺手改正"拼写**（`thsis` / `narritive` 是站上既有值）。
     */
    define('YBH_SHOWCASE_LATIN', 'novel=NOVEL,thsis=THESIS,modern-poems-and-lyrics=POETRY,ancient-passage=CLASSICS,additions=NOTES,narritive=NARRATIVE,huo=FUN,log-and-notification=LOG,uncategorized=MISCELLANY');
}

/**
 * 分类列表。
 *
 * 顺序 = `exhibition` 重复项顺序（站长编排）；重复项里没出现的新分类追加在末尾。
 *
 * @return array
 */
function ybh_showcase_collect_categories()
{
    $index = ybh_showcase_term_index('category');
    if (empty($index)) {
        return array();
    }

    $picked = array();          // array('term' => WP_Term, 'item' => array|null)
    $used   = array();          // term_id => true

    foreach (ybh_showcase_exhibition_items() as $item) {
        if (ybh_showcase_item_is_tag($item)) {
            continue;               // `/tag/xxx/` 是文集项，不属于分类段
        }
        $term = ybh_showcase_match_term($item, $index);
        if (!$term || isset($used[$term->term_id])) {
            continue;
        }
        $used[$term->term_id] = true;
        $picked[] = array('term' => $term, 'item' => $item);
    }

    // 未进重复项的新分类：追加在后。按名称（get_terms 默认顺序）而不是篇数 —— 编排权归站长。
    foreach (ybh_showcase_terms_of('category') as $term) {
        if (isset($used[$term->term_id])) {
            continue;
        }
        $used[$term->term_id] = true;
        $picked[] = array('term' => $term, 'item' => null);
    }

    // 截断：0 = 全部（默认 9，正好铺满 3×3）
    $limit = ybh_showcase_int_option('ybh_showcase_cat_count', 9);
    if ($limit > 0 && count($picked) > $limit) {
        $picked = array_slice($picked, 0, $limit);
    }
    if (!$picked) {
        return array();
    }

    $rows = array();
    foreach ($picked as $one) {
        $term = $one['term'];
        $link = get_term_link($term);
        $rows[] = array(
            'id'       => (int) $term->term_id,
            'name'     => ybh_showcase_display_name($term, $one['item']),
            'slug'     => (string) $term->slug,
            'count'    => (int) $term->count,
            'link'     => is_wp_error($link) ? '' : (string) $link,
            'desc'     => ybh_showcase_term_desc($term, $one['item']),
            'alias'    => ybh_showcase_alias($one['item']),
            'latin'    => ybh_showcase_latin_label($term->slug),
            'cover'    => ybh_showcase_cover_for($term, $one['item']),
            'bar'      => 12.0,                     // 下面按"实际输出"的最大值重算
            'is_empty' => (0 === (int) $term->count),
        );
    }

    return ybh_showcase_apply_bars($rows);
}

/**
 * 对数归一化体量条。
 *
 *   W = max(12, ln(count+1) / ln(maxCount+1) * 100)
 *
 * `maxCount` 取**本次实际输出**的分类最大值（截断之后！）——契约 §3.3-3 与
 * 设计文档 §2.2 都点明了这一点：若拿全站分类的最大值当分母，
 * 站长把显示数量改成 5 之后条宽会整体缩水。
 *
 * @param array $rows
 * @return array
 */
function ybh_showcase_apply_bars($rows)
{
    $max = 0;
    foreach ($rows as $row) {
        if ($row['count'] > $max) {
            $max = (int) $row['count'];
        }
    }

    $denominator = ($max > 0) ? log($max + 1) : 0.0;

    foreach ($rows as $i => $row) {
        $count = (int) $row['count'];
        if ($count <= 0 || $denominator <= 0) {
            $rows[$i]['bar'] = 12.0;    // 冷分类 / 全站皆空：取下限，不当成 0
            continue;
        }
        $width = log($count + 1) / $denominator * 100;
        $rows[$i]['bar'] = round(max(12.0, $width), 1);
    }
    return $rows;
}

/* ===========================================================================
 * 五、② 文集「期刊卡」
 * ======================================================================== */

/**
 * 文集列表（tag）。
 *
 * 顺序同样沿用 `exhibition` 重复项顺序（线上实测为 唐氏 → 随笔大赛 → 花与文艺 → 睡莲，
 * 即站长在后台排的顺序，**不是**篇数降序）。
 *
 * ⚠️ **这里不套用"未匹配的新 term 追加在后"，与分类段刻意不同** ——
 *    分类全站只有 9 个，追加新分类无害且必要（新分类不该从首页消失）；
 *    而 `post_tag` 线上有 **181 个**（实测），若把未匹配的标签追加进来，
 *    站长一旦把显示数量调到 5 以上，页面就会出现「314 / Adobe / Alice / BL…」
 *    这些普通标签，把"活动与文集"这个**手工精选**栏目彻底淹掉。
 *    本段的权威数据源就是站长在「展台」里手挑的那几项（设计文档附录 A：
 *    站长确认收「随笔大赛 / 这本小说真唐氏 / 花与文艺 / 睡莲文学社作品」）。
 *    ⇒ 只取 exhibition 里指向 `/tag/…` 的项，匹配不到就少出来（整段不输出），
 *      绝不用"随便哪几个标签"充数。
 *
 * 最近更新日期与"最新收录篇目"由**一次** `WP_Query` 一并取出（契约 §3.3-10）。
 *
 * @return array
 */
function ybh_showcase_collect_collections()
{
    $index = ybh_showcase_term_index('post_tag');
    if (empty($index)) {
        return array();
    }

    $picked = array();
    $used   = array();

    foreach (ybh_showcase_exhibition_items() as $item) {
        if (!ybh_showcase_item_is_tag($item)) {
            continue;
        }
        $term = ybh_showcase_match_term($item, $index);
        if (!$term || isset($used[$term->term_id])) {
            continue;
        }
        $used[$term->term_id] = true;
        $picked[] = array('term' => $term, 'item' => $item);
    }

    $limit = ybh_showcase_int_option('ybh_showcase_col_count', 4);
    if ($limit > 0 && count($picked) > $limit) {
        $picked = array_slice($picked, 0, $limit);
    }
    if (!$picked) {
        return array();
    }

    $terms = array();
    foreach ($picked as $one) {
        $terms[] = $one['term'];
    }
    $recent = ybh_showcase_recent_by_tag($terms);

    $rows = array();
    foreach ($picked as $one) {
        $term = $one['term'];
        $tid  = (int) $term->term_id;
        $last = isset($recent[$tid]) ? $recent[$tid] : null;

        $last_date = ($last && '' !== $last['post_date']) ? substr($last['post_date'], 0, 10) : '';
        $days_ago  = ('' !== $last_date) ? ybh_showcase_days_ago($last_date) : null;
        $status    = ybh_showcase_collection_status($term, $days_ago);
        $link      = get_term_link($term);

        $rows[] = array(
            'id'           => $tid,
            'name'         => ybh_showcase_display_name($term, $one['item']),
            'slug'         => (string) $term->slug,
            'count'        => (int) $term->count,
            'link'         => is_wp_error($link) ? '' : (string) $link,
            'desc'         => ybh_showcase_term_desc($term, $one['item']),
            'cover'        => ybh_showcase_cover_for($term, $one['item']),
            'last_date'    => $last_date,
            'days_ago'     => $days_ago,
            'status'       => $status,
            'status_label' => ybh_t(ybh_showcase_status_text($status)),
            'latest_title' => $last ? (string) $last['title'] : '',
            'latest_link'  => $last ? (string) $last['link'] : '',
        );
    }
    return $rows;
}

/**
 * 每个标签的「最近一篇」：日期 + 标题 + 链接。
 *
 * 做法：一次 `WP_Query`（按日期倒序）取回这些标签下的全部文章，再**一次**
 * `wp_get_object_terms()` 批量取回这些文章的标签关系，最后按文章顺序遍历，
 * **首次遇到即该标签的最新一篇**（因为已按日期倒序）。4 个文集共用两次查询，
 * 而不是每个文集查一回（契约 §3.3-10）。
 *
 * ⚠️ 这里**不能**逐篇 `wp_get_post_tags()`：线上实测 86 篇会发 **86 次**查询
 *    （每篇一次 `SELECT … IN (post_id)`），整段首页查询数直接炸到 88 ——
 *    远超契约 §3.3-10 的"新增 ≤3 次"。改成 `fields=all_with_object_id` 的一次
 *    批量调用后是 **1 次**（实测 441 条关系一次取回）。
 *    代价是 `update_post_meta_cache => false` 仍然成立，且批量调用顺带预热了
 *    对象术语缓存，后续 `get_the_tags()` 之类不会重复查。
 *
 * 其余省查询的开关：`no_found_rows`（不需要分页总数）、
 * `update_post_meta_cache => false`（只读日期/标题，不读 meta）。
 *
 * ⚠️ tax_query 用 **term_id** 而不是 slug：tag 的 slug 之后可以被站长改，
 *    而 term_id 不会。虽然匹配阶段用的是 slug（重复项的链接形态如此），
 *    但那个 slug 是刚从数据库读出来的当前值，转成 ID 后就免疫后续改名。
 *
 * @param WP_Term[] $terms
 * @return array term_id => array('post_date'=>…, 'title'=>…, 'link'=>…)
 */
function ybh_showcase_recent_by_tag($terms)
{
    $ids   = array();
    $allow = array();
    foreach ((array) $terms as $term) {
        if (!($term instanceof WP_Term)) {
            continue;
        }
        $ids[] = (int) $term->term_id;
        $allow[(int) $term->term_id] = true;
    }
    if (!$ids) {
        return array();
    }

    $query = new WP_Query(array(
        'post_type'              => 'post',
        'post_status'            => 'publish',
        'posts_per_page'         => -1,
        'ignore_sticky_posts'    => true,
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'orderby'                => 'date',
        'order'                  => 'DESC',
        'tax_query'              => array(
            array(
                'taxonomy' => 'post_tag',
                'field'    => 'term_id',
                'terms'    => $ids,
            ),
        ),
    ));
    if (empty($query->posts)) {
        return array();
    }

    // 文章 ID → 它命中的标签 ID（一次批量查询，不逐篇查）
    $post_ids = array();
    foreach ($query->posts as $post) {
        $post_ids[] = (int) $post->ID;
    }
    $relationships = wp_get_object_terms($post_ids, 'post_tag', array('fields' => 'all_with_object_id'));
    $tags_by_post  = array();
    if (!is_wp_error($relationships) && is_array($relationships)) {
        foreach ($relationships as $rel) {
            $object_id = isset($rel->object_id) ? (int) $rel->object_id : 0;
            $term_id   = isset($rel->term_id) ? (int) $rel->term_id : 0;
            if ($object_id && isset($allow[$term_id])) {
                $tags_by_post[$object_id][] = $term_id;
            }
        }
    }

    $out = array();
    foreach ($query->posts as $post) {
        $pid = (int) $post->ID;
        if (empty($tags_by_post[$pid])) {
            continue;
        }
        foreach ($tags_by_post[$pid] as $tag_id) {
            if (isset($out[$tag_id])) {
                continue;                   // 倒序遍历：先到的那篇就是最新
            }
            $out[$tag_id] = array(
                'post_date' => (string) $post->post_date,
                'title'     => (string) $post->post_title,
                'link'      => (string) get_permalink($post),
            );
        }
    }
    return $out;
}

/**
 * 距今天数（**按日历日**）。
 *
 * 为什么不用 `(now - post_time) / 86400` 取整：那算的是"满 24 小时数"，
 * 站长看到「10-06 的稿子」与「今天 10-08」会认为是 2 天，而按小时算可能得到 1。
 * 状态徽章必须与站长肉眼看到的日期差一致（验收断言 12），所以按日期相减。
 *
 * 未来时间（预发布/时区误差）一律归 0，不显示负数。
 *
 * @param string $date Y-m-d 或 Y-m-d H:i:s
 * @return int
 */
function ybh_showcase_days_ago($date)
{
    $stamp = strtotime((string) $date);
    if (!$stamp) {
        return 0;
    }
    $now   = function_exists('current_time') ? current_time('timestamp') : time();
    $today = strtotime(date('Y-m-d', $now));
    $that  = strtotime(date('Y-m-d', $stamp));
    $days  = (int) round(($today - $that) / DAY_IN_SECONDS);
    return $days < 0 ? 0 : $days;
}

/**
 * 活跃状态研判：手工覆盖 > 自动研判。
 *
 * - tag meta `ybh_showcase_status`（站长可在标签元数据里写 active/recent/archived，
 *   也认中文词，免得记英文）优先级最高；
 * - 否则按距今天数：≤15 活跃连载 / ≤60 近期归卷 / >60 结存典藏；
 * - 阈值可被 `ybh_showcase_status_days`（格式 `15,60`）覆盖；
 * - 一篇都没有（`days_ago` 为 null）→ 结存典藏（⚪），这是冷文集防御（设计文档 §4.4）。
 *
 * @param WP_Term $term
 * @param int|null $days_ago
 * @return string active|recent|archived
 */
function ybh_showcase_collection_status($term, $days_ago)
{
    $manual = get_term_meta($term->term_id, 'ybh_showcase_status', true);
    $manual = is_string($manual) ? strtolower(trim($manual)) : '';
    $map = array(
        'active'   => 'active',
        'recent'   => 'recent',
        'archived' => 'archived',
        '活跃连载中' => 'active',
        '近期归卷'   => 'recent',
        '结存典藏'   => 'archived',
    );
    if ('' !== $manual && isset($map[$manual])) {
        return $map[$manual];
    }

    if (null === $days_ago) {
        return 'archived';
    }

    $thresholds = ybh_showcase_status_thresholds();
    if ($days_ago <= $thresholds[0]) {
        return 'active';
    }
    if ($days_ago <= $thresholds[1]) {
        return 'recent';
    }
    return 'archived';
}

/**
 * 两档天数阈值（`ybh_showcase_status_days`，格式「近,远」，默认 15,60）。
 *
 * 站长把数字填反（例如 `60,15`）时，让"远"自动大于"近"再加 45 天：
 * 宁可退化成"两档仍能区分"，也不要两档重叠导致徽章永远只命中第一档。
 *
 * @return int[] array(近, 远)
 */
function ybh_showcase_status_thresholds()
{
    $raw   = ybh_showcase_text_option('ybh_showcase_status_days', '15,60');
    $parts = preg_split('/[\s,，]+/u', trim($raw));
    $near  = (isset($parts[0]) && is_numeric($parts[0])) ? (int) $parts[0] : 15;
    $far   = (isset($parts[1]) && is_numeric($parts[1])) ? (int) $parts[1] : 60;
    if ($near < 1) {
        $near = 15;
    }
    if ($far <= $near) {
        $far = $near + 45;
    }
    return array($near, $far);
}

/**
 * 状态 → 中文文案（key 交给 `ybh_t()` 翻译；en / zh-Hant 词条由 integration 提供）。
 *
 * @param string $status
 * @return string
 */
function ybh_showcase_status_text($status)
{
    switch ($status) {
        case 'active':
            return '活跃连载中';
        case 'recent':
            return '近期归卷';
    }
    return '结存典藏';
}

/* ===========================================================================
 * 六、③ 最新 / 精选「简报条」
 * ======================================================================== */

/**
 * 最新/精选列表：人工指定优先，不足用最新文章补齐。
 *
 * 三个指定框是**三个独立选项 ID**（`…_latest_ids` / `…_2` / `…_3`），
 * 不是同一个 ID 的三个框：CSF 的 text 字段只输出一个 `<input name="…">`，
 * 同 ID 的三个框在后端只会存下最后一个（契约 §3.3-6 的 Lead 裁定）。
 *
 * 保证：按框序保持顺序 → 逐项校验 must be `publish` 的 `post` → 去重（含跨框）→
 * 不足补齐 → **恰好目标数**（全站不足时有多少给多少），无重复、不空窗。
 *
 * @return array
 */
function ybh_showcase_collect_latest()
{
    $target = ybh_showcase_int_option('ybh_showcase_latest_count', 3);
    if ($target < 1) {
        $target = 3;
    }
    if ($target > 10) {
        $target = 10;                       // 首屏简报条，不是文章列表
    }

    $ids    = array();
    $source = array();                      // post_id => curated|auto

    foreach (array('ybh_showcase_latest_ids', 'ybh_showcase_latest_ids_2', 'ybh_showcase_latest_ids_3') as $option) {
        $raw = trim((string) ybh_showcase_raw_option($option));
        if ('' === $raw) {
            continue;
        }
        // 一个框里误填多个 ID（逗号/顿号/空格分隔）也认：成本为零，总比静默失效好
        foreach (preg_split('/[\s,，、]+/u', $raw) as $one) {
            $one = trim($one);
            if ('' === $one || !ctype_digit($one)) {
                continue;
            }
            $id = (int) $one;
            if ($id <= 0 || isset($source[$id])) {
                continue;                   // 非法或跨框重复
            }
            $post = get_post($id);
            if (!$post || 'publish' !== $post->post_status || 'post' !== $post->post_type) {
                continue;                   // 草稿/回收站/页面/已删：静默跳过并自动补齐
            }
            $ids[] = $id;
            $source[$id] = 'curated';
            if (count($ids) >= $target) {
                break 2;                    // 填多了按框序取前 target 个
            }
        }
    }

    if (count($ids) < $target) {
        $fill = new WP_Query(array(
            'post_type'              => 'post',
            'post_status'            => 'publish',
            'posts_per_page'         => $target - count($ids),
            'post__not_in'           => $ids,
            'orderby'                => 'date',
            'order'                  => 'DESC',
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
        ));
        foreach ($fill->posts as $post) {
            if (isset($source[$post->ID])) {
                continue;
            }
            $ids[] = (int) $post->ID;
            $source[$post->ID] = 'auto';
        }
    }

    if (!$ids) {
        return array();                     // 全站一篇文章都没有：整段不输出
    }

    /*
     * 一次批量预热这些文章的术语缓存与 meta 缓存。
     *
     * 为什么必须预热：
     *   · `get_the_category()` / `get_the_post_thumbnail_url()` / 阅读时间三者都要读缓存，
     *     `WP_Query` 那两个开关（`update_object_term_cache` 默认开、`update_post_meta_cache`
     *     我们关闭了）覆盖不全 —— 人工指定的 ID 更是根本没经过 WP_Query；
     *   · 不预热就会**逐篇**发查询（线上实测精选 3 条 = 3 次 postmeta 查询），
     *     而这两个批量入口各只花 1 次。
     *   · `update_meta_cache()` 只查缺的那些，已被 WP_Query 预热的不会重复查。
     */
    if (function_exists('update_object_term_cache')) {
        update_object_term_cache($ids, 'post');
    }
    if (function_exists('update_meta_cache')) {
        update_meta_cache('post', $ids);
    }

    $out = array();
    foreach ($ids as $id) {
        $post = get_post($id);
        if (!$post) {
            continue;
        }
        $cats = get_the_category($id);
        $cat  = (!empty($cats) && isset($cats[0])) ? $cats[0] : null;

        /*
         * 缩略图：只认真实特色图，**不做随机封面兜底**。
         * 契约明确写了 `thumb` 可能为空串，模板那侧"空则不渲染"；给正文型文章配一张
         * 随机山水图是噪音，不是补全。
         */
        $thumb = get_the_post_thumbnail_url($id, 'thumbnail');

        /*
         * 阅读时间：`get_meta_estimate_reading_time()` 读 `post_words_count` 元数据，
         * 老文章可能没有 → 返回 null。**取不到就给空串**，模板整段不输出，
         * 不显示"0 分钟"这种假数据（设计文档 §2.4 / §0.2-7）。
         */
        $reading = function_exists('get_meta_estimate_reading_time')
            ? get_meta_estimate_reading_time($id)
            : '';

        $out[] = array(
            'id'        => (int) $id,
            'title'     => (string) $post->post_title,
            'link'      => (string) get_permalink($post),
            'date'      => substr((string) $post->post_date, 0, 10),
            'cat_name'  => $cat ? (string) $cat->name : '',
            'cat_link'  => $cat ? (string) get_category_link($cat->term_id) : '',
            'thumb'     => is_string($thumb) ? $thumb : '',
            'reading'   => is_string($reading) ? $reading : '',
            'source'    => isset($source[$id]) ? $source[$id] : 'auto',
        );
    }
    return $out;
}

/* ===========================================================================
 * 七、term / exhibition 匹配（整套"零后台重录"的基础）
 *
 * exhibition 重复项的 link 形如 `https://www.yibianhui.cn/novel/`（分类）
 * 或 `https://www.yibianhui.cn/tag/zt/`（标签）。这里把 term 与重复项都归一成
 * 一组"键"（完整 URL / 路径 / slug / 名称）再互查。
 *
 * 匹配优先级：完整 URL → 路径 → slug → 名称。
 * 名称放在最后是有用的兜底：站长把某分类重命名过（WP 里叫「学术议论」，
 * 重复项里写的是「议论|凿光见真」）时 URL 仍能对上；万一链接被改坏，
 * 主标题名也能救回来。
 * ======================================================================== */

/**
 * exhibition 重复项（顺序即站长编排顺序）。
 *
 * @return array[] 只保留用得到的四个字段
 */
function ybh_showcase_exhibition_items()
{
    static $items = null;
    if (null !== $items) {
        return $items;
    }

    $items = array();
    $raw = ybh_showcase_raw_option('exhibition');
    if (is_array($raw)) {
        foreach ($raw as $one) {
            if (!is_array($one)) {
                continue;                   // 后台可能存进空行
            }
            $items[] = array(
                'title'       => isset($one['title']) ? (string) $one['title'] : '',
                'link'        => isset($one['link']) ? (string) $one['link'] : '',
                'img'         => isset($one['img']) ? (string) $one['img'] : '',
                'description' => isset($one['description']) ? (string) $one['description'] : '',
            );
        }
    }
    return $items;
}

/**
 * 全部 term，按 taxonomy 分组（缓存一次）。
 *
 * ⚠️ 用 `'hide_empty' => false`：冷分类（0 篇）必须留在结构里，
 * 否则站长刚建的空分类会直接从首页消失（契约 §3.3-7）。
 *
 * @return array taxonomy => WP_Term[]
 */
function ybh_showcase_all_terms()
{
    static $by_tax = null;
    if (null !== $by_tax) {
        return $by_tax;
    }

    $by_tax = array();
    $terms = get_terms(array(
        'taxonomy'   => array('category', 'post_tag'),
        'hide_empty' => false,
    ));

    if (is_wp_error($terms) || !is_array($terms)) {
        return $by_tax;
    }
    foreach ($terms as $term) {
        if (!isset($by_tax[$term->taxonomy])) {
            $by_tax[$term->taxonomy] = array();
        }
        $by_tax[$term->taxonomy][] = $term;
    }
    return $by_tax;
}

/**
 * 某个 taxonomy 的 term 列表。
 *
 * @param string $taxonomy
 * @return WP_Term[]
 */
function ybh_showcase_terms_of($taxonomy)
{
    $all = ybh_showcase_all_terms();
    return isset($all[$taxonomy]) ? $all[$taxonomy] : array();
}

/**
 * 匹配索引：键 => WP_Term（同名/同 slug 撞车时先到先得，term 已按名称排序）。
 *
 * @param string $taxonomy
 * @return array
 */
function ybh_showcase_term_index($taxonomy)
{
    static $index = array();
    if (isset($index[$taxonomy])) {
        return $index[$taxonomy];
    }

    $index[$taxonomy] = array();
    foreach (ybh_showcase_terms_of($taxonomy) as $term) {
        foreach (ybh_showcase_term_keys($term) as $key) {
            if (!isset($index[$taxonomy][$key])) {
                $index[$taxonomy][$key] = $term;
            }
        }
    }
    return $index[$taxonomy];
}

/**
 * 一个 term 的全部匹配键（纯字符串运算，不查库）。
 *
 * @param WP_Term $term
 * @return string[]
 */
function ybh_showcase_term_keys($term)
{
    $keys = array();

    $slug = strtolower(trim((string) $term->slug));
    if ('' !== $slug) {
        $keys[] = 'slug:' . $slug;
    }
    $name = strtolower(trim((string) $term->name));
    if ('' !== $name) {
        $keys[] = 'name:' . $name;
    }

    $link = get_term_link($term);
    if (!is_wp_error($link) && '' !== $link) {
        $url = ybh_showcase_norm_url($link);
        if ('' !== $url) {
            $keys[] = 'url:' . $url;
        }
        $path = ybh_showcase_url_path($link);
        if ('' !== $path) {
            $keys[] = 'path:' . $path;
        }
    }
    return $keys;
}

/**
 * 重复项的全部匹配键。
 *
 * @param array $item
 * @return string[]
 */
function ybh_showcase_item_keys($item)
{
    $keys = array();

    if ('' !== $item['link']) {
        $url = ybh_showcase_norm_url($item['link']);
        if ('' !== $url) {
            $keys[] = 'url:' . $url;
        }
        $path = ybh_showcase_url_path($item['link']);
        if ('' !== $path) {
            $keys[] = 'path:' . $path;
            $slug = strtolower(trim((string) strrchr('/' . $path, '/')));
            $slug = ltrim($slug, '/');
            if ('' !== $slug) {
                $keys[] = 'slug:' . $slug;
            }
        }
    }

    // 主标题（`|` 之前那半）：站长把「分类|雅称」写在一起，主标题往往就是分类名
    $parts = preg_split('/[|｜]/u', $item['title'], 2);
    $main  = strtolower(trim((string) $parts[0]));
    if ('' !== $main) {
        $keys[] = 'name:' . $main;
    }
    return $keys;
}

/**
 * 用重复项去索引里找 term。
 *
 * @param array $item
 * @param array $index
 * @return WP_Term|null
 */
function ybh_showcase_match_term($item, $index)
{
    foreach (ybh_showcase_item_keys($item) as $key) {
        if (isset($index[$key])) {
            return $index[$key];
        }
    }
    return null;
}

/**
 * 这个重复项指向标签还是分类（靠 `/tag/` 前缀区分，线上实测两类链接形态稳定）。
 *
 * @param array $item
 * @return bool
 */
function ybh_showcase_item_is_tag($item)
{
    $path = ybh_showcase_url_path($item['link']);
    return (0 === strpos($path, 'tag/'));
}

/**
 * URL 归一化：小写主机 + 去协议/查询/末尾斜杠，便于跨 `www.` 写法比对。
 *
 * @param string $url
 * @return string
 */
function ybh_showcase_norm_url($url)
{
    $parts = parse_url(trim((string) $url));
    if (!is_array($parts)) {
        return '';
    }
    $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
    $path = isset($parts['path']) ? (string) $parts['path'] : '';
    $path = preg_replace('~/+~', '/', $path);
    return $host . strtolower(rtrim($path, '/'));
}

/**
 * 取 URL 的路径部分并归一（`https://a.cn/tag/zt/` → `tag/zt`）。
 *
 * @param string $url
 * @return string
 */
function ybh_showcase_url_path($url)
{
    $path = parse_url(trim((string) $url), PHP_URL_PATH);
    if (!is_string($path) || '' === $path) {
        return '';
    }
    $path = preg_replace('~/+~', '/', $path);
    return strtolower(trim($path, '/'));
}

/* ===========================================================================
 * 八、展示名 / 描述 / 封面 / 英文小标
 * ======================================================================== */

/**
 * 展示名：重复项主标题 > WP 分类名；「其他」分类可被选项改成雅称。
 *
 * 站长把标题写成「分类|雅称」（T55 约定，全角 `｜` 一并认），
 * 主标题是展示名，副标题（雅称）由 `ybh_showcase_alias()` 单独取。
 *
 * 只改展示名、**不碰数据库里的分类名** —— 「其他」这个糙名字改起来
 * 一行代码就够，没必要动数据（设计文档 §9 风险 5）。
 *
 * @param WP_Term    $term
 * @param array|null $item
 * @return string
 */
function ybh_showcase_display_name($term, $item)
{
    $name = '';
    if (is_array($item) && '' !== trim($item['title'])) {
        $parts = preg_split('/[|｜]/u', $item['title'], 2);
        $name  = trim((string) $parts[0]);
    }
    if ('' === $name) {
        $name = (string) $term->name;
    }

    if ('uncategorized' === $term->slug) {
        $rename = trim(ybh_showcase_text_option('ybh_showcase_rename_uncategorized', '拾遗'));
        if ('' !== $rename) {
            $name = $rename;
        }
    }
    return $name;
}

/**
 * 副标题（站长雅称）：重复项标题里 `|` 之后那半；没有则空串。
 *
 * @param array|null $item
 * @return string
 */
function ybh_showcase_alias($item)
{
    if (!is_array($item) || '' === trim($item['title'])) {
        return '';
    }
    $parts = preg_split('/[|｜]/u', $item['title'], 2);
    return isset($parts[1]) ? trim((string) $parts[1]) : '';
}

/**
 * 描述：term description 为主，重复项的 description 兜底。
 *
 * 为什么是这个顺序（契约 §3.2 明写 `desc` = term description；§3.3-2 明写
 * 重复项的 `description` 是兜底）：分类的 WP 描述站长填过（「虚构作品/小说/同人文」），
 * 应当以数据库里那份为准；而**4 个文集的 tag description 实测全是空串**
 * （设计文档 §0.3-A），必须由重复项的 description 顶上（「神秘的文字碎片生产地」
 * 就是重复项里的，不是 tag 描述）。
 *
 * 顺手 trim：线上有条分类描述尾部带着 `\r\n`。
 *
 * @param WP_Term    $term
 * @param array|null $item
 * @return string
 */
function ybh_showcase_term_desc($term, $item)
{
    $desc = trim((string) $term->description);
    if ('' !== $desc) {
        return $desc;
    }
    return (is_array($item) && '' !== trim($item['description'])) ? trim($item['description']) : '';
}

/**
 * 封面三级回退（契约 §3.3-4）。
 *
 *   ① term meta `ybh_showcase_cover`  —— 将来可按分类/标签单独换图
 *   ② exhibition 重复项里的 img       —— 复用站长现有那 12 张，零数据改动
 *   ③ `ybh_next_cover('w')` 主题图库   —— 新增分类/文集不开天窗
 *
 * 取 kind `'w'`（横图）是按契约 §3.3-4 冻结的取值。设计文档 §2.3 的期刊卡
 * 是"左竖版封面"的构图，若最终要竖图，改这一处即可（'l'），此处不改契约。
 *
 * @param WP_Term    $term
 * @param array|null $item
 * @return string 取不到时返回空串，模板自行兜底
 */
function ybh_showcase_cover_for($term, $item)
{
    $meta = get_term_meta($term->term_id, 'ybh_showcase_cover', true);
    if (is_string($meta) && '' !== trim($meta)) {
        return trim($meta);
    }

    if (is_array($item) && '' !== trim($item['img'])) {
        return trim($item['img']);
    }

    if (function_exists('ybh_next_cover')) {
        $url = ybh_next_cover('w');
        if (is_string($url) && '' !== $url) {
            return $url;
        }
    }
    return '';
}

/**
 * 英文小标（`01 / NOVEL` 里的 NOVEL）。
 *
 * 站点数据里没有这个字段，所以：已知的 9 个 slug 查映射表（拼写是站上既有值，
 * **不要"顺手改正"**），未知 slug 用大写并把连字符换成空格 —— 保持"新分类立刻有像样小标"。
 *
 * @param string $slug
 * @return string
 */
function ybh_showcase_latin_label($slug)
{
    static $map = null;
    if (null === $map) {
        $map = array();
        foreach (explode(',', YBH_SHOWCASE_LATIN) as $pair) {
            $kv = explode('=', $pair, 2);
            if (2 === count($kv)) {
                $map[strtolower(trim($kv[0]))] = trim($kv[1]);
            }
        }
    }

    $slug = strtolower(trim((string) $slug));
    if (isset($map[$slug])) {
        return $map[$slug];
    }
    return strtoupper(str_replace('-', ' ', $slug));
}

/* ===========================================================================
 * 九、缓存失效钩子（挂载点）
 *
 * 原则：宁可多失效一次（多花一次重建），不可漏失效（首页挂着已删/未发布的文章）。
 * 设计文档 §4.1-A/B 与验收断言 9/14/15 都盯着这里。
 * ======================================================================== */

/**
 * 状态流转总闸：草稿→发布、定时→发布、发布→草稿、回收站往返……一个钩子全覆盖。
 *
 * 立论已按内核事实改写（设计文档 §4.1-A）：`wp_publish_post()` **同时** fire
 * transition 与 `save_post`，所以加它不是为了补"定时发布滞后"那个不存在的漏洞 ——
 * 真实价值是"状态变了"这个语义比"被保存了"更准，且不必为每种流转单独挂钩子。
 *
 * @param string  $new_status
 * @param string  $old_status
 * @param WP_Post $post
 * @return void
 */
function ybh_showcase_on_transition_post_status($new_status, $old_status, $post)
{
    if ('publish' !== $new_status && 'publish' !== $old_status) {
        return;                             // 草稿⇄待审之类不影响前台展示
    }
    if (!$post instanceof WP_Post) {
        return;
    }
    if (!in_array($post->post_type, array('post', 'page'), true)) {
        return;
    }
    ybh_showcase_bump();
}

/**
 * 常规编辑/新建。
 *
 * 排除 autosave 与 revision：自动保存几秒一次、修订每次保存都新增，
 * 不排除的话版本戳会被刷爆（每次都要重建缓存）。
 *
 * @param int     $post_id
 * @param WP_Post $post
 * @return void
 */
function ybh_showcase_on_save_post($post_id, $post)
{
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }
    if (function_exists('wp_is_post_autosave') && wp_is_post_autosave($post_id)) {
        return;
    }
    if (function_exists('wp_is_post_revision') && wp_is_post_revision($post_id)) {
        return;
    }
    if (!$post instanceof WP_Post) {
        return;
    }
    if (!in_array($post->post_type, array('post', 'page'), true)) {
        return;
    }
    ybh_showcase_bump();
}

/**
 * term meta（`ybh_showcase_cover` / `ybh_showcase_status`）改动。
 *
 * 为什么单独挂：`edited_term` 只在**词条本身**（名称/别名/描述）被保存时触发，
 * 而自定义字段写的是 term meta，走的是 `*_term_meta` 这一组钩子。
 * 不挂的话，站长换了封面、改了状态徽章，首页要等 1 小时才动。
 *
 * @param mixed  $meta_id
 * @param int    $object_id
 * @param string $meta_key
 * @param mixed  $meta_value
 * @return void
 */
function ybh_showcase_on_term_meta($meta_id, $object_id, $meta_key, $meta_value)
{
    if (in_array((string) $meta_key, array('ybh_showcase_cover', 'ybh_showcase_status'), true)) {
        ybh_showcase_bump();
    }
}

add_action('transition_post_status', 'ybh_showcase_on_transition_post_status', 10, 3);
add_action('save_post', 'ybh_showcase_on_save_post', 10, 2);

/*
 * ★ `deleted_post` 不可省：永久删除**不触发** `transition_post_status`
 *   （WP 6.7 `wp_delete_post()` 内核实证），少了它就会"文章删了、首页还挂着"。
 */
add_action('deleted_post', 'ybh_showcase_bump');
add_action('trashed_post', 'ybh_showcase_bump');
add_action('untrashed_post', 'ybh_showcase_bump');          // 还原也要失效：篇数与最新篇目都变了

/* 分类 / 标签的增删改与重新归类（篇数全在里面） */
add_action('edited_term', 'ybh_showcase_bump');
add_action('created_term', 'ybh_showcase_bump');
add_action('delete_term', 'ybh_showcase_bump');
add_action('set_object_terms', 'ybh_showcase_bump');

/* term 自定义字段：封面 / 状态徽章 */
add_action('added_term_meta', 'ybh_showcase_on_term_meta', 10, 4);
add_action('updated_term_meta', 'ybh_showcase_on_term_meta', 10, 4);
add_action('deleted_term_meta', 'ybh_showcase_on_term_meta', 10, 4);

/*
 * 展示区自身的设置变更。
 * 除了 `ybh_showcase_*`，还要挂 `iro_options` —— 展台内容（`exhibition`）与
 * 胶囊组件（`capsule_components`）都存在这一个数组选项里，站长改展台顺序
 * 同样要立刻生效。
 */
foreach (array(
    'ybh_showcase_enable',
    'ybh_showcase_sections',
    'ybh_showcase_plain_sub',
    'ybh_showcase_cat_count',
    'ybh_showcase_col_count',
    'ybh_showcase_latest_count',
    'ybh_showcase_latest_ids',
    'ybh_showcase_latest_ids_2',
    'ybh_showcase_latest_ids_3',
    'ybh_showcase_obscure',
    'ybh_showcase_status_days',
    'ybh_showcase_rename_uncategorized',
    'ybh_showcase_cache_ttl',
    'exhibition',
    'capsule_components',
    'iro_options',
) as $ybh_showcase_opt) {
    add_action('update_option_' . $ybh_showcase_opt, 'ybh_showcase_bump');
    add_action('add_option_' . $ybh_showcase_opt, 'ybh_showcase_bump');
}
unset($ybh_showcase_opt);
