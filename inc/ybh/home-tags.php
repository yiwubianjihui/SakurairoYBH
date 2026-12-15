<?php
/**
 * YBH · 主页标签行（标签探索器）
 *
 * 展示文章数最多的标签（默认前 30 个，最多取 160 个），纯文字超链接 + 前置标签图标；
 * 其余标签折叠在「显示更多」之后 —— 用 checkbox + CSS 展开，不依赖 JavaScript。
 *
 * 挂载点：index.php 的 primary 组件（见该文件 case 'primary'）。
 *
 * 2026-12-10（首页美化 + 功能扩充）
 * ----------------------------------------------------------------
 * ① 文案全部过 ybh_t()：'标签' / '显示更多' / '收起' / '（%d 篇）'。
 *    简中输出逐字节不变（ybh_t 在 zh-Hans 分支直接返回原串，
 *    inc/ybh/i18n-strings.php:911；'（%d 篇）' 经 ybh_sprintf 也是同串），
 *    渲染结果与改动前一致，只是其它语言有了词可查。
 * ② 真实篇数从 title 里**搬出来上墙**（$tag->count 本来就有，不编数字）：
 *    小字等宽上标，≤480px 收起，避免最窄屏挤成一片。
 * ③ 新增「就地筛选 + 切换排序」工具条（功能扩充的主体）：
 *    标签墙最多 160 条，靠翻找效率太低；数据已经在 DOM 里，前端筛最快，
 *    不需要新接口、不请求服务器。行为在 design-kit/ybh-fx.js 的
 *    initFilter() / initSort() 里，本文件只负责把钩子（data-* 与类名）给全。
 *    ⚠️ 工具条默认 display:none，只有 <html> 带 fx-js（那个内联脚本，
 *    见 inc/ybh/home-fx.php）时才显示 ⇒ **禁用 JS 时这一行的外观与改动前完全一致**，
 *    不会出现一个打字没反应的输入框。
 * ④ 搜索时「显示更多」自动让路（is-searching / is-locked，见 css/ybh-home.css）：
 *    否则第 31 个之后的标签永远搜不到，用户会以为这个标签不存在。
 * ⑤ 排序语义（本轮在 design-kit/ybh-fx.js 的 initSort 里修正，本文件的
 *    aria-pressed 初值就是按这套语义给的，改一边必须同步另一边）：
 *    · 两个按钮互斥且**必有一个亮**——首屏 PHP 已按 count DESC 输出，
 *      所以「按热度」的 aria-pressed 初值是 true，不是两个都 false；
 *    · 首次激活某个模式用它的默认方向（热度=降序、名称=升序），
 *      同一个模式再点一次才翻转方向；
 *    · 主键打平时用「页面加载时的原始序号」兜底。这里 160 个标签只有
 *      二十几种不同数量，并列极多，没有次级键的话「切走再切回」会停在
 *      名称序上回不到首屏顺序（JS 的 Array#sort 是稳定的，只比主键不够）。
 *    当前两份套件副本：js/ybh-fx.js 与 design-kit/ybh-fx.js 同 md5。
 * ⑥ 空态（2026-12-10 P8）：搜不到时给一句「没有匹配的标签」，不再只留
 *    一片空白 + 计数器 0/160。文案走 ybh_t()，六种语言都上了表。
 *    开关钩子是 input 上的 data-fx-empty="#<id>"，显隐由 initFilter() 做，
 *    标记里初值写 hidden ⇒ 禁用 JS 时这句话根本不出现。
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('ybh_render_home_tag_row')) {

    /**
     * @param int $visible 默认展示数量
     * @param int $max     最多取多少个（防止标签极多时渲染过量）
     */
    function ybh_render_home_tag_row($visible = 30, $max = 160)
    {
        static $seq = 0;
        $seq++;

        $tags = get_tags(array(
            'orderby'    => 'count',
            'order'      => 'DESC',
            'number'     => $max,
            'hide_empty' => true,
        ));

        if (is_wp_error($tags) || empty($tags)) {
            return;
        }

        $shown = array_slice($tags, 0, $visible);
        $rest  = array_slice($tags, $visible);
        $uid   = 'ybh-tag-toggle' . ($seq > 1 ? '-' . $seq : '');
        $lid   = 'ybh-tag-list' . ($seq > 1 ? '-' . $seq : '');
        $hid   = 'ybh-tag-hit' . ($seq > 1 ? '-' . $seq : '');
        $iid   = 'ybh-tag-q' . ($seq > 1 ? '-' . $seq : '');
        $eid   = 'ybh-tag-empty' . ($seq > 1 ? '-' . $seq : '');
        /* 折叠开关也用 id 交给 initFilter（data-fx-more）：套件里是
           document.querySelector()，写类名只会取到页面上**第一个** .ybh-tag-more，
           万一将来有两行标签墙，第二行的让路就失效了。 */
        $mid   = 'ybh-tag-more' . ($seq > 1 ? '-' . $seq : '');
        $total = count($tags);
        ?>
        <section class="ybh-tag-row fx-reveal" data-fx-filter-host="1" aria-label="<?php echo esc_attr(ybh_t('标签')); ?>">
            <?php if (!empty($rest)) : ?>
                <input type="checkbox" id="<?php echo esc_attr($uid); ?>" class="ybh-tag-toggle" hidden>
            <?php endif; ?>

            <span class="ybh-tag-row-icon" aria-hidden="true">
                <i class="fa-solid fa-tags"></i>
            </span>

            <?php /* 工具条：无 JS 时整条隐藏（CSS 里 .ybh-tag-tools{display:none}，
                     由 html.fx-js 放开）。放在 flex 容器末尾，不影响原有版心。 */ ?>
            <span class="ybh-tag-tools">
                <label class="ybh-tag-search" for="<?php echo esc_attr($iid); ?>">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" id="<?php echo esc_attr($iid); ?>" class="ybh-tag-input"
                           placeholder="<?php echo esc_attr(ybh_t('搜索标签')); ?>"
                           aria-label="<?php echo esc_attr(ybh_t('搜索标签')); ?>"
                           autocomplete="off"
                           data-fx-filter="#<?php echo esc_attr($lid); ?>"
                           data-fx-hit="#<?php echo esc_attr($hid); ?>"
                           data-fx-more="#<?php echo esc_attr($mid); ?>"
                           data-fx-empty="#<?php echo esc_attr($eid); ?>">
                </label>
                <button type="button" class="ybh-tag-sort" aria-pressed="true"
                        data-fx-sort="1" data-fx-mode="num" data-fx-sort-scope="#<?php echo esc_attr($lid); ?>">
                    <?php ybh_e('按热度'); ?>
                </button>
                <button type="button" class="ybh-tag-sort" aria-pressed="false"
                        data-fx-sort="1" data-fx-mode="name" data-fx-sort-scope="#<?php echo esc_attr($lid); ?>">
                    <?php ybh_e('按名称'); ?>
                </button>
                <span class="ybh-tag-count"><span id="<?php echo esc_attr($hid); ?>"><?php echo (int) $total; ?></span>/<span><?php echo (int) $total; ?></span></span>
            </span>

            <span class="ybh-tag-list" id="<?php echo esc_attr($lid); ?>">
                <?php foreach ($shown as $tag) : ?>
                    <a class="ybh-tag fx-filterable fx-sortable" href="<?php echo esc_url(get_tag_link($tag->term_id)); ?>"
                       data-fx-key="<?php echo esc_attr($tag->name); ?>" data-fx-n="<?php echo (int) $tag->count; ?>"
                       title="<?php echo esc_attr($tag->name . ybh_sprintf('（%d 篇）', (int) $tag->count)); ?>"><?php
                        echo esc_html($tag->name);
                        ?><sup class="ybh-tag-n"><?php echo (int) $tag->count; ?></sup></a>
                <?php endforeach; ?>
                <?php foreach ($rest as $tag) : ?>
                    <a class="ybh-tag ybh-tag-extra fx-filterable fx-sortable" href="<?php echo esc_url(get_tag_link($tag->term_id)); ?>"
                       data-fx-key="<?php echo esc_attr($tag->name); ?>" data-fx-n="<?php echo (int) $tag->count; ?>"
                       title="<?php echo esc_attr($tag->name . ybh_sprintf('（%d 篇）', (int) $tag->count)); ?>"><?php
                        echo esc_html($tag->name);
                        ?><sup class="ybh-tag-n"><?php echo (int) $tag->count; ?></sup></a>
                <?php endforeach; ?>
                <?php if (!empty($rest)) : ?>
                    <?php /* 「显示更多」放在列表内部末尾，跟随最后一个标签流动，
                             而不是独立 flex item 飘到行右侧（那样与标签流脱节）。
                             checkbox 在列表外，用 for 关联，展开仍由纯 CSS 完成。 */ ?>
                    <label for="<?php echo esc_attr($uid); ?>" id="<?php echo esc_attr($mid); ?>" class="ybh-tag-more">
                        <span class="ybh-tag-more-open"><?php ybh_e('显示更多'); ?><i class="fa-solid fa-angle-down"></i></span>
                        <span class="ybh-tag-more-close"><?php ybh_e('收起'); ?><i class="fa-solid fa-angle-up"></i></span>
                    </label>
                <?php endif; ?>
                <?php /* 空态（2026-12-10 P8）：筛不到东西时原来只剩一片空白 + 计数器 0/160，
                         看不出是「搜完了没有」还是「这块坏了」。
                         初值 hidden 写死在标记里 ⇒ **禁用 JS 时永远不出现**
                         （没人给它解开），与本轮「不出现一个打字没反应的输入框」是同一条口径；
                         由套件 initFilter() 在「有关键词且命中 0 条」时解开。
                         不是 .fx-filterable / .fx-sortable，所以不会被筛掉也不会被排序搬走。 */ ?>
                <span class="ybh-tag-empty" id="<?php echo esc_attr($eid); ?>" role="status" hidden>
                    <?php ybh_e('没有匹配的标签'); ?>
                </span>
            </span>
        </section>
        <?php
    }
}
