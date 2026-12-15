<?php
/**
 * ============================================================================
 * T84 · 首页「展示区」三段式模板（① 分类 ② 文集 ③ 精选/最新）
 * ============================================================================
 *
 * 接口契约见 docs/T84-实现契约.md §4 —— **本文件的类名逐字冻结**：
 * CSS（css/ybh.css 文末 T84 段）与静态预览都按同一份清单写，任何一处改名都会
 * 让样式/预览对不上。数据全部来自 inc/ybh/home-showcase.php 的
 * ybh_get_showcase_data()（结构见契约 §3.2），**模板只渲染，不做任何查询、
 * 不做任何再计算**（体量条宽度是数据层算好的对数值）。
 *
 * 三处最容易写错、这里刻意写清楚的地方：
 *
 *   ① 图片策略（契约 §4-2）：分类**前 3 张** eager，其中**仅第 1 张**给
 *      `fetchpriority="high"`；其余一律 lazy。全部 `decoding="async"` + `sizes`。
 *      **不写 srcset** —— 站内多数封面不是媒体库附件（12 张里仅 3 张查得到
 *      attachment），拿不到尺寸，硬接只会输出空属性（设计文档 §0.5/§3.2-b）。
 *
 *   ② 精选条目的 `reading` 为空串时**整段不输出**（不显示「0 分钟」，也不留
 *      空括号）：阅读时间依赖 post_words_count 元数据，老文章可能没有，
 *      取不到就不渲染，不造假数据（契约 §4-4）。
 *
 *   ③ 空数据优雅退化（契约 §4-7）：某一段没有数据 → 该段整段不输出，
 *      不输出空壳；四段全空 → 连外层 section 都不输出。
 *
 * 揭示动效（契约 §5）：三个卡片根元素分别是 .ybh-sc-card / .ybh-sc-col /
 * .ybh-sc-feed-item。reveal-guard 把 `.post-list-show` 加在**被观察元素自身**
 * （不是祖先），CSS 侧用复合选择器 `.ybh-sc-card.post-list-show` 命中 ——
 * 模板**不需要也不应该**输出 `post-list-show`，那由 JS 加。
 *
 * 无障碍：每段 section 用 aria-labelledby 指向段内 h2 的 id；装饰性序号
 * （段序号 / 卡片编号 / 蒙版）一律 aria-hidden；文集滑轨是可横向滚动区域，
 * 必须 tabindex="0" + role="group" + aria-label，否则键盘用户够不到被裁掉的卡片。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

// 数据层没就绪（半升级中间态 / 子主题）：安静退出。
// index.php 那边同样用 function_exists 兜底退回旧展台，模板单独被 include 时也不能白屏。
if (!function_exists('ybh_get_showcase_data')) {
    return;
}

$ybh_sc = ybh_get_showcase_data();
if (!is_array($ybh_sc)) {
    return;
}

$ybh_sc_stats  = (isset($ybh_sc['stats']) && is_array($ybh_sc['stats'])) ? $ybh_sc['stats'] : array();
$ybh_sc_cats   = (isset($ybh_sc['categories']) && is_array($ybh_sc['categories'])) ? $ybh_sc['categories'] : array();
$ybh_sc_cols   = (isset($ybh_sc['collections']) && is_array($ybh_sc['collections'])) ? array_filter($ybh_sc['collections'], 'is_array') : array();
$ybh_sc_latest = (isset($ybh_sc['latest']) && is_array($ybh_sc['latest'])) ? $ybh_sc['latest'] : array();

// 四段全空：宁可不出现，也不给读者一个空壳
if (!$ybh_sc_stats && !$ybh_sc_cats && !$ybh_sc_cols && !$ybh_sc_latest) {
    return;
}

/*
 * 标题风格开关（设计文档 §2.1 / §11 待定 5）：
 *   关（默认）→ 诗意主标题 + 段首中文功能副题 + 英文小标（英文小标 = 「ARCHIVES & REALMS」）
 *   开       → 纯双语（无中文副题，只留英文小标，评审原稿样式）
 * 抬头类名冻结：-zh / -en 不变；T86 把中文副题拆成 -zh 与 -en 之间的独立一行，
 * h2 仍是 flex-column，不新增包裹层。
 */
$ybh_sc_plain_sub = function_exists('iro_opt') ? (bool) iro_opt('ybh_showcase_plain_sub', false) : false;

// 行动链接：复用既有的死链过滤（页面被改名/删除也不会留 404），函数缺失时退回约定路径
$ybh_sc_all_url = function_exists('ybh_cta_page_url')
    ? ybh_cta_page_url('all-articles', '/all-articles/')
    : home_url('/all-articles/');
$ybh_sc_write_url = function_exists('ybh_write_url')
    ? ybh_write_url()
    : (function_exists('ybh_cta_page_url') ? ybh_cta_page_url('submit', '/submit/') : home_url('/submit/'));

// 契约 §4-3 逐字固定的 sizes（srcset 不写，理由见文件头）
$ybh_sc_sizes = '(max-width: 560px) 48px, (max-width: 1080px) 33vw, 360px';

if (!function_exists('ybh_sc_icon_class')) {
    /**
     * 净化 FontAwesome 图标类名。
     *
     * 这个值是唯一会被**拆成多个 class 令牌**输出的数据（`class="a b c"`），
     * esc_attr() 只能保证不越出属性引号，挡不住"数据里多带空格 + 任意词"往
     * class 属性里塞令牌。契约 §3.2 写明这里是 FontAwesome 类，所以按 FontAwesome
     * 的实际形态做**白名单**（`fa` / `fas` / `far` / `fab` / `fa-xxx`），
     * 非图标令牌一律丢弃 —— 脏值直接落空，而不是变成一串可疑的类名。
     *
     * @param string $cls
     * @return string
     */
    function ybh_sc_icon_class($cls)
    {
        $out = array();
        foreach (preg_split('/\s+/', trim((string) $cls)) as $tok) {
            if ('' !== $tok && preg_match('/^(fa|fas|far|fab|fa-[a-z0-9-]+)$/i', $tok)) {
                $out[] = $tok;
            }
        }
        return implode(' ', $out);
    }
}

if (!function_exists('ybh_sc_render_head')) {
    /**
     * 渲染一段的诗意抬头：序号 + 双语标题 + 行动链接。
     *
     * 抽成函数只是为了避免同一段标记抄三遍后各自漂移（三段的类名必须完全一致，
     * CSS 只写一套）。函数体里所有输出都过 ybh_e()/esc_html()/esc_url()。
     *
     * @param string $idx        段序号（"01"），装饰性，aria-hidden
     * @param string $id         段内 h2 的 id（供 section[aria-labelledby] 指向）
     * @param string $zh         诗意主标题（ybh_t 的 key）
     * @param string $sub        段首中文功能副题（ybh_t 的 key），plain_sub 打开时不输出
     * @param string $en         英文小标（ybh_t 的 key）
     * @param bool   $plain_sub  纯双语模式
     * @param string $act_label  行动链接文案（ybh_t 的 key），空则不输出
     * @param string $act_url    行动链接地址，空则不输出
     */
    function ybh_sc_render_head($idx, $id, $zh, $sub, $en, $plain_sub, $act_label, $act_url)
    {
        ?>
        <div class="ybh-sc-head fx-reveal">
            <span class="ybh-sc-head-idx" aria-hidden="true"><?php echo esc_html($idx); ?></span>
            <h2 class="ybh-sc-head-title" id="<?php echo esc_attr($id); ?>">
                <span class="ybh-sc-head-zh"><?php ybh_e($zh); ?></span>
                <?php if (!$plain_sub) : ?>
                    <span class="ybh-sc-head-kicker"><?php ybh_e($sub); ?></span>
                <?php endif; ?>
                <span class="ybh-sc-head-en"><?php ybh_e($en); ?></span>
            </h2>
            <?php if ('' !== $act_label && '' !== $act_url) : ?>
                <div class="ybh-sc-head-action">
                    <a class="fx-lume" href="<?php echo esc_url($act_url); ?>"><?php ybh_e($act_label); ?> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
?>
<section class="ybh-showcase" data-ybh-showcase="1">
    <?php if ($ybh_sc_stats) : ?>
        <?php /*
         * 数据胶囊：Sakurairo 原版组件（stat-capsules-container + stat-capsule）。
         * 2026-10-18 上线修订：由「薄横带」改回旧展台同款胶囊 —— 公告两行胶囊、
         * 计数胶囊、金银铜奖章胶囊、随机友链胶囊，四种标记与 exhibition.php 的
         * 字面结构一致，视觉直接吃 style.css / dark.css 的既有胶囊样式。
         * 奖章胶囊的 .medal-capsule + data-* 是 js/app.js 的硬契约
         * （click → #medal-detail-modal 弹窗、粒子动效、从 capsule 里取首个
         * <i> 做降级处理），改名/删属性会连弹窗一起丢，勿动。
         * 顺序仍由「胶囊组件」（capsule_components）的勾选与排序决定（数据层已排好）。
         */ ?>
        <div class="stat-capsules-container">
            <?php
            foreach ($ybh_sc_stats as $ybh_sc_stat) :
                if (!is_array($ybh_sc_stat)) {
                    continue;
                }
                $st_type = isset($ybh_sc_stat['type']) ? (string) $ybh_sc_stat['type'] : 'stat';

                /* —— 公告胶囊：强制两行（优先 <br>/换行，单行则对半切，同原版） —— */
                if ('announcement' === $st_type) {
                    $st_text = isset($ybh_sc_stat['text']) ? (string) $ybh_sc_stat['text'] : '';
                    if ('' === trim($st_text)) {
                        continue;
                    }
                    $st_lines = preg_split('/<br\s*\/?>|\n/', $st_text, 2);
                    if (count($st_lines) < 2) {
                        $st_half   = (int) ceil(mb_strlen($st_lines[0]) / 2);
                        $st_first  = mb_substr($st_lines[0], 0, $st_half);
                        $st_second = mb_substr($st_lines[0], $st_half);
                    } else {
                        $st_first  = $st_lines[0];
                        $st_second = $st_lines[1];
                    }
                    ?>
                    <div class="stat-capsule announcement-capsule">
                        <i class="<?php echo esc_attr(ybh_sc_icon_class(isset($ybh_sc_stat['icon']) ? $ybh_sc_stat['icon'] : 'fa-solid fa-bullhorn')); ?>" aria-hidden="true"></i>
                        <div class="capsule-content">
                            <span class="announcement-line first-line"><?php echo esc_html(trim($st_first)); ?></span>
                            <span class="announcement-line second-line"><?php echo esc_html(trim($st_second)); ?></span>
                        </div>
                    </div>
                    <?php
                    continue;
                }

                /* —— 随机友链胶囊：头像 + 名称 + 「Meet my friend!」（同原版） —— */
                if ('random_link' === $st_type) {
                    $rl_url  = isset($ybh_sc_stat['url']) ? (string) $ybh_sc_stat['url'] : '';
                    $rl_name = isset($ybh_sc_stat['name']) ? (string) $ybh_sc_stat['name'] : '';
                    $rl_img  = isset($ybh_sc_stat['img']) ? (string) $ybh_sc_stat['img'] : '';
                    if ('' === $rl_url || '' === $rl_name) {
                        continue;
                    }
                    if ('' === $rl_img) {
                        $rl_img = 'https://weavatar.com/avatar/?s=80&d=mm&r=g';
                    }
                    ?>
                    <div class="stat-capsule link-capsule">
                        <div class="link-avatar"><img src="<?php echo esc_url($rl_img); ?>" alt="<?php echo esc_attr($rl_name); ?>" /></div>
                        <div class="link-info">
                            <a href="<?php echo esc_url($rl_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($rl_name); ?></a>
                            <span class="link-description"><?php echo esc_html__('Meet my friend!', 'sakurairo'); ?></span>
                        </div>
                    </div>
                    <?php
                    continue;
                }

                $st_icon  = isset($ybh_sc_stat['icon']) ? ybh_sc_icon_class($ybh_sc_stat['icon']) : '';
                $st_label = isset($ybh_sc_stat['label']) ? (string) $ybh_sc_stat['label'] : '';
                $st_value = isset($ybh_sc_stat['value']) ? (string) $ybh_sc_stat['value'] : '';
                $st_comp  = isset($ybh_sc_stat['component']) ? (string) $ybh_sc_stat['component'] : '';
                $st_medal = (isset($ybh_sc_stat['medal']) && is_array($ybh_sc_stat['medal'])) ? $ybh_sc_stat['medal'] : null;

                // 标签与数值都空的行没有意义，跳过（数据层正常不会产出这种行）
                if ('' === $st_label && '' === $st_value) {
                    continue;
                }

                if ($st_medal) :
                    $m_level = isset($st_medal['level']) ? (string) $st_medal['level'] : 'bronze';
                    if (!in_array($m_level, array('gold', 'silver', 'bronze'), true)) {
                        $m_level = 'bronze';   // 白名单：类名要进 CSS，不能让数据决定出任意类名
                    }
                    $m_label = isset($st_medal['label']) ? (string) $st_medal['label'] : '';
                    $m_ach   = isset($st_medal['achievement']) ? (string) $st_medal['achievement'] : '';
                    $m_next  = isset($st_medal['next_level']) ? (string) $st_medal['next_level'] : '';
                    $m_prog  = isset($st_medal['progress']) ? (string) $st_medal['progress'] : '';
                    ?>
                    <div class="stat-capsule medal-capsule <?php echo esc_attr($m_level); ?>"
                         data-medal-type="<?php echo esc_attr($st_comp); ?>"
                         data-medal-level="<?php echo esc_attr($m_level); ?>"<?php
                         if ('' !== $m_ach) {
                             echo ' data-achievement="' . esc_attr($m_ach) . '"';
                         }
                         if ('' !== $m_next) {
                             echo ' data-next-level="' . esc_attr($m_next) . '"';
                         }
                         if ('' !== $m_prog) {
                             echo ' data-progress="' . esc_attr($m_prog) . '"';
                         } ?>>
                        <div class="medal-particles-container"><div class="medal-particles"></div></div>
                        <i class="fa-solid fa-medal" aria-hidden="true"></i>
                        <div class="capsule-content">
                            <span class="capsule-label"><?php echo esc_html('' !== $m_label ? $m_label : $st_label); ?></span>
                            <span class="capsule-value"><?php echo esc_html($st_value); ?></span>
                        </div>
                        <div class="medal-info-tooltip">
                            <?php if ('' !== $m_ach) : ?>
                                <div class="medal-achievement"><?php echo esc_html($m_ach); ?></div>
                            <?php endif; ?>
                            <?php if ('' !== $m_next) : ?>
                                <div class="medal-next-level"><?php echo esc_html($m_next); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="stat-capsule">
                        <?php if ('' !== $st_icon) : ?>
                            <i class="<?php echo esc_attr($st_icon); ?>" aria-hidden="true"></i>
                        <?php endif; ?>
                        <div class="capsule-content">
                            <span class="capsule-label"><?php echo esc_html($st_label); ?></span>
                            <span class="capsule-value"><?php echo esc_html($st_value); ?></span>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($ybh_sc_cats) : ?>
        <?php /*
         * ① 分类「书目卡」：3×3 满格（断点由 CSS 决定）。
         * 排序沿用站长编排，模板**不重排**（契约 §3.3-1）。
         */ ?>
        <section class="ybh-sc-section fx-spy-target" id="ybh-sc-categories" data-section="categories" aria-labelledby="ybh-sc-head-categories">
            <?php ybh_sc_render_head('01', 'ybh-sc-head-categories', '墨境九野', '分类文存', 'ARCHIVES & REALMS', $ybh_sc_plain_sub, '浏览全部分类', $ybh_sc_all_url); ?>
            <div class="ybh-sc-grid">
                <?php
                $ybh_sc_i = 0;
                foreach ($ybh_sc_cats as $ybh_sc_cat) :
                    if (!is_array($ybh_sc_cat)) {
                        continue;
                    }
                    $cat_name  = isset($ybh_sc_cat['name']) ? (string) $ybh_sc_cat['name'] : '';
                    $cat_link  = isset($ybh_sc_cat['link']) ? (string) $ybh_sc_cat['link'] : '';
                    $cat_slug  = isset($ybh_sc_cat['slug']) ? (string) $ybh_sc_cat['slug'] : '';
                    $cat_desc  = isset($ybh_sc_cat['desc']) ? (string) $ybh_sc_cat['desc'] : '';
                    $cat_alias = isset($ybh_sc_cat['alias']) ? (string) $ybh_sc_cat['alias'] : '';
                    $cat_latin = isset($ybh_sc_cat['latin']) ? (string) $ybh_sc_cat['latin'] : '';
                    $cat_cover = isset($ybh_sc_cat['cover']) ? (string) $ybh_sc_cat['cover'] : '';
                    $cat_cover = ybh_journal_category_cover($cat_slug, $cat_cover);
                    $cat_count = isset($ybh_sc_cat['count']) ? (int) $ybh_sc_cat['count'] : 0;
                    $cat_bar   = isset($ybh_sc_cat['bar']) ? (float) $ybh_sc_cat['bar'] : 12.0;
                    $cat_empty = !empty($ybh_sc_cat['is_empty']);

                    // 副标题：站长雅称（exhibition 副标题）优先，退到分类描述
                    $cat_sub = ('' !== $cat_alias) ? $cat_alias : $cat_desc;

                    $cat_num = str_pad((string) ($ybh_sc_i + 1), 2, '0', STR_PAD_LEFT);

                    // 图片优先级：分类前 3 张 eager，仅第 1 张 high（契约 §4-2）
                    $cat_eager = ($ybh_sc_i < 3);
                    $cat_first = (0 === $ybh_sc_i);

                    // 体量条宽度：数据层已做对数归一化（12..100），模板只负责落地。
                    // 同时写 width 与 --ybh-bar：CSS 无论按哪个取值都能拿到正确宽度。
                    $cat_bar_txt = number_format($cat_bar, 1, '.', '');
                    $ybh_sc_i++;
                    ?>
                    <?php /* --fx-i 是错峰索引，封顶 11 格。 */ ?>
                    <article class="ybh-sc-card fx-reveal"
                             style="<?php echo esc_attr('--fx-i:' . min($ybh_sc_i - 1, 11)); ?>"
                             data-cat-slug="<?php echo esc_attr($cat_slug); ?>"
                             data-bar="<?php echo esc_attr($cat_bar_txt); ?>"
                             data-empty="<?php echo $cat_empty ? 'true' : 'false'; ?>">
                        <span class="ybh-sc-card-num" aria-hidden="true"><?php echo esc_html($cat_num); ?><?php if ($cat_latin) : ?><span lang="en"> / <?php echo esc_html($cat_latin); ?></span><?php endif; ?></span>
                        <?php if ('' !== $cat_cover) : ?>
                            <?php
                            /*
                             * 封面：外层用**冻结类名所在的 span**，链接（若有）套在内层。
                             *
                             * 为什么不直接把 <a> 当外层：CSS 里有一条 `.ybh-sc-card > a`
                             * （给"整卡内容包在一个 <a> 里"的写法用的条件规则，特异性 0,1,1），
                             * 而我们并没有整卡包 <a>。若封面直接用 <a> 当直接子元素，就会
                             * 误命中那条规则；同类的 `.ybh-sc-col > a` / `.ybh-sc-feed-item > a`
                             * 还会盖掉 `.ybh-sc-col-cover{flex:0 0 84px}` /
                             * `.ybh-sc-feed-thumb{flex:0 0 48px}`（0,1,0 的特异性更低），
                             * 把封面/缩略图撑变形。
                             * 所以外层固定为 span（正是 CSS 选择器瞄准的元素），链接只在有地址时
                             * 套在内层 —— 既保住点击区，又不触发那三条条件规则。
                             */
                            ?>
                            <span class="ybh-sc-card-cover">
                                <?php if ('' !== $cat_link) : ?>
                                    <?php // 与标题链接同目标：这份 aria-hidden + 不可聚焦，避免读屏/键盘重复播报同一个链接 ?>
                                    <a href="<?php echo esc_url($cat_link); ?>" tabindex="-1" aria-hidden="true">
                                <?php endif; ?>
                                    <img src="<?php echo esc_url($cat_cover); ?>"
                                         alt="<?php echo esc_attr($cat_name); ?>"
                                         loading="<?php echo $cat_eager ? 'eager' : 'lazy'; ?>"
                                         decoding="async"
                                         sizes="<?php echo esc_attr($ybh_sc_sizes); ?>"<?php echo $cat_first ? ' fetchpriority="high"' : ''; ?>>
                                <?php if ('' !== $cat_link) : ?>
                                    </a>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <span class="ybh-sc-card-mask" aria-hidden="true"></span>
                        <div class="ybh-sc-card-body">
                            <h3 class="ybh-sc-card-title">
                                <?php if ('' !== $cat_link) : ?>
                                    <a href="<?php echo esc_url($cat_link); ?>"<?php if ($cat_desc && $cat_desc !== $cat_sub) : ?> title="<?php echo esc_attr($cat_desc); ?>"<?php endif; ?>><?php echo esc_html($cat_name); ?></a>
                                <?php else : ?>
                                    <?php echo esc_html($cat_name); ?>
                                <?php endif; ?>
                            </h3>
                            <?php if ('' !== $cat_sub) : ?>
                                <p class="ybh-sc-card-sub"><?php echo esc_html($cat_sub); ?></p>
                            <?php endif; ?>
                            <?php
                            /*
                             * 详细叙述（2026-10-18 上线）：副标题之后的独立一行，取分类描述（term description）。
                             * 与副标题同句时不重复输出 —— 无雅称的分类，副题本来就落在描述上（如「日志通知」）；
                             * 描述为空（如「其他」）自然不出行。样式见 css/ybh.css 文末「定稿组合」段。
                             */
                            if ('' !== $cat_desc && $cat_desc !== $cat_sub) :
                                ?>
                                <p class="ybh-sc-card-desc"><?php echo esc_html($cat_desc); ?></p>
                            <?php endif; ?>
                            <div class="ybh-sc-card-meter">
                                <span class="ybh-sc-card-bar"
                                      style="<?php echo esc_attr('width:' . $cat_bar_txt . '%;--ybh-bar:' . $cat_bar_txt . '%'); ?>"
                                      aria-hidden="true"></span>
                                <span class="ybh-sc-card-count"><?php echo esc_html($cat_empty ? ybh_t('蓄墨以待') : ybh_sprintf('%d 篇', $cat_count)); ?></span>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($ybh_sc_cols) : ?>
        <?php $has_more_collections = count($ybh_sc_cols) > 1; ?>
        <?php /*
         * ② 文集「期刊卡」。
         * 滑轨容器必须可键盘聚焦（tabindex="0" + role="group" + aria-label）：
         * ≤560px 走横向 scroll-snap，不能聚焦的话键盘用户永远看不到被裁掉的卡（设计文档 §3.2）。
         * 滑轨与吸附全部用纯 CSS 实现（无 JS）—— 站点有 pjax，纯 CSS 没有生命周期问题。
         */ ?>
        <section class="ybh-sc-section fx-spy-target" id="ybh-sc-collections" data-section="collections" aria-labelledby="ybh-sc-head-collections">
            <?php ybh_sc_render_head('02', 'ybh-sc-head-collections', '辑刊连载', '活动与文集', 'SERIALS & SPECIALS', $ybh_sc_plain_sub, '我要投稿', $ybh_sc_write_url); ?>
            <?php if ($has_more_collections) : ?>
                <p class="ybh-sc-swipe-hint"><span aria-hidden="true">↔</span> <?php echo esc_html(ybh_t('左右滑动查看更多辑刊')); ?></p>
            <?php endif; ?>
            <?php /* 整条滑轨做**一次**淡入，不逐卡做：IntersectionObserver 连横向
                      出屏也算「未进入视口」，逐卡入场会让滑轨右侧那几张一直空着，
                      用户不横滑就看不到——这是这个组件特有、必须避开的坑。 */ ?>
            <div class="ybh-sc-snap-track fx-reveal<?php echo $has_more_collections ? ' has-more-collections' : ''; ?>" tabindex="0" role="group" aria-label="<?php echo esc_attr(ybh_t('辑刊连载')); ?>">
                <?php foreach ($ybh_sc_cols as $ybh_sc_col) :
                    $col_name   = isset($ybh_sc_col['name']) ? (string) $ybh_sc_col['name'] : '';
                    $col_link   = isset($ybh_sc_col['link']) ? (string) $ybh_sc_col['link'] : '';
                    $col_desc   = isset($ybh_sc_col['desc']) ? (string) $ybh_sc_col['desc'] : '';
                    $col_cover  = isset($ybh_sc_col['cover']) ? (string) $ybh_sc_col['cover'] : '';
                    $col_count  = isset($ybh_sc_col['count']) ? (int) $ybh_sc_col['count'] : 0;
                    $col_date   = isset($ybh_sc_col['last_date']) ? (string) $ybh_sc_col['last_date'] : '';
                    $col_days   = (isset($ybh_sc_col['days_ago']) && null !== $ybh_sc_col['days_ago']) ? (int) $ybh_sc_col['days_ago'] : null;
                    $col_status = isset($ybh_sc_col['status']) ? (string) $ybh_sc_col['status'] : '';
                    $col_slabel = isset($ybh_sc_col['status_label']) ? (string) $ybh_sc_col['status_label'] : '';
                    $col_ltitle = isset($ybh_sc_col['latest_title']) ? (string) $ybh_sc_col['latest_title'] : '';
                    $col_llink  = isset($ybh_sc_col['latest_link']) ? (string) $ybh_sc_col['latest_link'] : '';

                    // 状态白名单：类名 .is-* 要进 CSS，不能让数据决定出任意类名
                    if (!in_array($col_status, array('active', 'recent', 'archived'), true)) {
                        $col_status = 'archived';
                    }
                    if ('' === $col_slabel) {
                        // 数据层正常会给已过 ybh_t() 的 status_label；缺失时按状态兜底
                        if ('active' === $col_status) {
                            $col_slabel = ybh_t('活跃连载中');
                        } elseif ('recent' === $col_status) {
                            $col_slabel = ybh_t('近期归卷');
                        } else {
                            $col_slabel = ybh_t('结存典藏');
                        }
                    }

                    /*
                     * 相对时间：站点既有 format_time_diff() 的输入单位是**分钟**，
                     * 所以 days_ago × 1440（设计文档 §2.4 / §1.7）。
                     * 两个来源都取不到就整条不输出，不显示空占位。
                     *
                     * 这里用**可译标签 + 拼接**（`最近更新` 已是 i18n 词条），
                     * 而不是造 `最近更新 %s（%s）` 这种未登记的长 key —— 后者在
                     * 七种语言里都命中不到、只能回退中文原文，等于这段永远不翻译。
                     * 拼接后各语言都能拿到已译的标签，日期是数字无需翻译。
                     */
                    $col_rel = '';
                    if (null !== $col_days && function_exists('format_time_diff')) {
                        $col_rel = (string) format_time_diff($col_days * 1440);
                    }
                    $col_short = (10 === strlen($col_date)) ? substr($col_date, 5) : $col_date;   // Y-m-d → m-d
                    $col_time  = '';
                    if ('' !== $col_rel && '' !== $col_short) {
                        $col_time = ybh_t('最近更新') . ' ' . $col_rel . '（' . $col_short . '）';
                    } elseif ('' !== $col_rel) {
                        $col_time = ybh_t('最近更新') . ' ' . $col_rel;
                    } elseif ('' !== $col_short) {
                        $col_time = ybh_t('最近更新') . ' ' . $col_short;
                    }
                    ?>
                    <article class="ybh-sc-col" data-status="<?php echo esc_attr($col_status); ?>">
                        <?php if ('' !== $col_cover) : ?>
                            <?php /* 外层必须是 span：`.ybh-sc-col > a`（特异性 0,1,1）会盖掉 `.ybh-sc-col-cover{flex:0 0 84px}`，理由同 ① 分类封面处 */ ?>
                            <span class="ybh-sc-col-cover">
                                <?php if ('' !== $col_link) : ?>
                                    <a href="<?php echo esc_url($col_link); ?>" tabindex="-1" aria-hidden="true">
                                <?php endif; ?>
                                    <img src="<?php echo esc_url($col_cover); ?>"
                                         alt="<?php echo esc_attr($col_name); ?>"
                                         loading="lazy"
                                         decoding="async"
                                         sizes="<?php echo esc_attr($ybh_sc_sizes); ?>">
                                <?php if ('' !== $col_link) : ?>
                                    </a>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <div class="ybh-sc-col-body">
                            <h3 class="ybh-sc-col-title">
                                <?php if ('' !== $col_link) : ?><a href="<?php echo esc_url($col_link); ?>"><?php echo esc_html($col_name); ?></a><?php else : ?><?php echo esc_html($col_name); ?><?php endif; ?>
                            </h3>
                            <?php if ('' !== $col_desc) : ?>
                                <p class="ybh-sc-col-sub"><?php echo esc_html($col_desc); ?></p>
                            <?php endif; ?>
                            <p class="ybh-sc-col-meta">
                                <span class="ybh-sc-col-count"><?php echo esc_html(ybh_sprintf('%d 篇作品', $col_count)); ?></span>
                                <?php if ('' !== $col_time) : ?>
                                    <span class="ybh-sc-col-time"><?php echo esc_html($col_time); ?></span>
                                <?php endif; ?>
                            </p>
                            <?php if ('' !== $col_ltitle) : ?>
                                <p class="ybh-sc-col-latest"><?php echo esc_html(ybh_t('最新篇目')); ?>：<?php if ('' !== $col_llink) : ?><a href="<?php echo esc_url($col_llink); ?>"><?php echo esc_html($col_ltitle); ?></a><?php else : ?><?php echo esc_html($col_ltitle); ?><?php endif; ?></p>
                            <?php endif; ?>
                        </div>
                        <span class="ybh-sc-col-status is-<?php echo esc_attr($col_status); ?>" data-status="<?php echo esc_attr($col_status); ?>"><?php echo esc_html($col_slabel); ?></span>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($ybh_sc_latest) : ?>
        <?php /*
         * ③ 精选 / 最新「简报条」：★ 精选 = 后台人工指定，● 最新 = 自动补齐。
         * 元信息（分类 · 日期 · 阅读时间）逐项判断：**阅读时间取不到就不出现**，
         * 连分隔符也不留（契约 §4-4）。
         */ ?>
        <section class="ybh-sc-section fx-spy-target" id="ybh-sc-latest" data-section="latest" aria-labelledby="ybh-sc-head-latest">
            <?php ybh_sc_render_head('03', 'ybh-sc-head-latest', '新笺履痕', '最新', 'RECENT DISPATCHES', $ybh_sc_plain_sub, '检视全部文章', $ybh_sc_all_url); ?>
            <div class="ybh-sc-feed">
                <?php foreach ($ybh_sc_latest as $ybh_sc_item) :
                    if (!is_array($ybh_sc_item)) {
                        continue;
                    }
                    $fd_title   = isset($ybh_sc_item['title']) ? (string) $ybh_sc_item['title'] : '';
                    $fd_link    = isset($ybh_sc_item['link']) ? (string) $ybh_sc_item['link'] : '';
                    $fd_date    = isset($ybh_sc_item['date']) ? (string) $ybh_sc_item['date'] : '';
                    $fd_cat     = isset($ybh_sc_item['cat_name']) ? (string) $ybh_sc_item['cat_name'] : '';
                    $fd_catlink = isset($ybh_sc_item['cat_link']) ? (string) $ybh_sc_item['cat_link'] : '';
                    $fd_thumb   = isset($ybh_sc_item['thumb']) ? (string) $ybh_sc_item['thumb'] : '';
                    $fd_reading = isset($ybh_sc_item['reading']) ? (string) $ybh_sc_item['reading'] : '';
                    $fd_source  = isset($ybh_sc_item['source']) ? (string) $ybh_sc_item['source'] : 'auto';
                    $fd_curated = ('curated' === $fd_source);

                    if ('' === $fd_title) {
                        continue;
                    }

                    // 元信息逐项拼：空串的字段完全不参与（不产生多余的分隔符）
                    $fd_meta = array();
                    if ('' !== $fd_cat) {
                        $fd_meta[] = ('' !== $fd_catlink)
                            ? '<a href="' . esc_url($fd_catlink) . '">' . esc_html($fd_cat) . '</a>'
                            : esc_html($fd_cat);
                    }
                    if ('' !== $fd_date) {
                        $fd_meta[] = esc_html($fd_date);
                    }
                    if ('' !== $fd_reading) {
                        $fd_meta[] = esc_html($fd_reading);
                    }
                    ?>
                    <article class="ybh-sc-feed-item">
                        <span class="ybh-sc-feed-flag <?php echo $fd_curated ? 'is-curated' : 'is-auto'; ?>"><?php echo esc_html($fd_curated ? ybh_t('精选') : ybh_t('最新')); ?></span>
                        <?php if ('' !== $fd_thumb) : ?>
                            <?php /* 外层必须是 span：`.ybh-sc-feed-item > a`（特异性 0,1,1）会盖掉 `.ybh-sc-feed-thumb{flex:0 0 48px}`，理由同 ① 分类封面处 */ ?>
                            <span class="ybh-sc-feed-thumb">
                                <?php if ('' !== $fd_link) : ?>
                                    <a href="<?php echo esc_url($fd_link); ?>" tabindex="-1" aria-hidden="true">
                                <?php endif; ?>
                                    <img src="<?php echo esc_url($fd_thumb); ?>"
                                         alt="<?php echo esc_attr($fd_title); ?>"
                                         loading="lazy"
                                         decoding="async"
                                         sizes="<?php echo esc_attr($ybh_sc_sizes); ?>">
                                <?php if ('' !== $fd_link) : ?>
                                    </a>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <div class="ybh-sc-feed-body">
                            <h3 class="ybh-sc-feed-title">
                                <?php if ('' !== $fd_link) : ?><a href="<?php echo esc_url($fd_link); ?>"><?php echo esc_html($fd_title); ?></a><?php else : ?><?php echo esc_html($fd_title); ?><?php endif; ?>
                            </h3>
                            <?php if ($fd_meta) : ?>
                                <div class="ybh-sc-feed-meta"><?php echo implode(' · ', $fd_meta); // 各片段已分别转义 ?></div>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</section>
