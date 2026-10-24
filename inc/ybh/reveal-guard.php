<?php
/**
 * ============================================================================
 * T82-3 · E-13 揭示守卫（Reveal Guard）
 * ============================================================================
 *
 * ## 背景（实测证据见 handoff/T82-七项任务-立项计划.md §T82-3）
 *
 *   首页卡片的初始隐藏是上游 `style.css` 的
 *     `.post-list-thumb / .bento-item { opacity:0; content-visibility:hidden }`，
 *   揭示完全靠上游打包 JS 的 IntersectionObserver 给卡片加 `.post-list-show`。
 *   两条已实测的脆弱性：
 *     ① 链路一断（JS 未跑完 / pjax 后未重新观察 / 任何异常），卡片**整片空白**
 *        ——`content-visibility:hidden` 连内容都不渲染，比"没动效"严重得多；
 *     ② 上游观察器的触发阈值存在约 42% 的"盲区"（卡片入视口 42% 才揭示），
 *        且每张卡片 `io.unobserve()` ——滚出再滚回不再有动效。
 *
 * ## 本守卫做什么（只兜底、不替换上游）
 *
 *   · **1px 即揭**：自建 IntersectionObserver（rootMargin 底部外扩 1px），
 *     卡片露 1px 就揭示——盲区消失；
 *   · **错峰**：按揭示顺序写 `--ybh-d`（≤270ms），首帧同时建合成层的卡片
 *     从 6 张降到 1~2 张；
 *   · **三重接管**：DOMContentLoaded / pjax:complete+success+popstate /
 *     MutationObserver(childList)——pjax 换页后新卡片必然被重新观察；
 *   · **可见性兜底**：pjax 事件后 2.5s 强制揭示一次；全局 8s 后强制揭示并给
 *     `body.ybh-reveal-fallback`（CSS 侧 !important 揭示，见 ybh.css T82 段）
 *     ——**动效链无论怎么挂，内容都不会停在 opacity:0**；
 *   · `prefers-reduced-motion` 用户直接全部揭示（无动效需求）。
 *
 *   ⚠️ 与上游的关系：上游 IO 仍照常工作（它加同一个类）；本守卫的 IO 用
 *      `:not(.post-list-show)` 过滤，谁先命中都算数，互不冲突。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_footer', 'ybh_reveal_guard_print', 99);
function ybh_reveal_guard_print()
{
    // 后台 / feed 不输出
    if (is_admin() || is_feed()) {
        return;
    }
    $sel = '.post-list-thumb, .bento-item, .fes-title, .main-title, .stat-capsule';
    $js = <<< 'JS'
(() => {
  'use strict';
  if (window.__ybhRevealGuard) return;
  window.__ybhRevealGuard = true;
  /* T84：三段式展示区的新卡片（.ybh-sc-*）必须进 SEL。
     它们在揭示链之外，一旦上游动画没跑到就会停在 opacity:0 / content-visibility:hidden
     —— 整片空白，比"没动效"严重。此处是**唯一生效**的选择器常量。
     样式侧务必配复合选择器 `.ybh-sc-card.post-list-show`：类加在元素自身，不是祖先。 */
  const SEL = '.post-list-thumb, .bento-item, .ybh-sc-card, .ybh-sc-col, .ybh-sc-feed-item, .fes-title, .main-title, .stat-capsule';
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
  let seq = 0, io = null;

  const reveal = (el) => {
    if (el.classList.contains('post-list-show')) return;
    el.style.setProperty('--ybh-d', Math.min(seq++ * 40, 270) + 'ms');
    el.classList.add('post-list-show');
  };
  const forceAll = () => document.querySelectorAll(SEL).forEach(reveal);

  const attach = () => {
    const els = document.querySelectorAll(SEL + ':not(.post-list-show)');
    if (!els.length) return;
    if (reduced || !('IntersectionObserver' in window)) { forceAll(); return; }
    if (!io) {
      io = new IntersectionObserver((entries) => {
        for (const en of entries) if (en.isIntersecting) { reveal(en.target); io.unobserve(en.target); }
      }, { rootMargin: '0px 0px 1px 0px', threshold: 0 });
    }
    els.forEach((el) => io.observe(el));
  };

  /* 三重接管 */
  document.addEventListener('DOMContentLoaded', attach);
  ['pjax:complete', 'pjax:success', 'popstate'].forEach((ev) =>
    document.addEventListener(ev, () => {
      attach();
      setTimeout(attach, 300);
      setTimeout(forceAll, 2500);   /* pjax 后 2.5s 强制揭示（兜底） */
    })
  );
  new MutationObserver(() => attach())
    .observe(document.documentElement, { childList: true, subtree: true });

  /* 全局兜底：8s 后强制揭示 + CSS fallback 类（ybh.css T82 段接手） */
  setTimeout(() => { forceAll(); document.body.classList.add('ybh-reveal-fallback'); }, 8000);

  attach();
})();
JS;
    echo '<script data-ybh="reveal-guard">' . $js . '</script>' . "\n";
}
