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
 *   · 观察新增子树，PJAX 和历史导航后重新接管。常规滚动时只对进屏元素做入场动画。
 *   · 屏外卡片分批静态揭示，保留首屏 8s、换页后 2.5s 的硬期限。
 *     仅在观察器失效或积压超时才用全页 CSS 保险，避免定时重算整页样式。
 *   · 减少动态或缺少 IntersectionObserver 时直接展示全部内容。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

// 延时兜底不重播入场动画，不覆盖卡片自身的悬停、点击样式。
add_action('wp_head', 'ybh_reveal_guard_styles', 99);
function ybh_reveal_guard_styles()
{
    if (!is_admin() && !is_feed()) {
        echo '<style id="ybh-reveal-guard-css">.post-list-show.ybh-reveal-still{animation:none!important}'
            . '@media(prefers-reduced-motion:reduce){.post-list-show{animation:none!important;transition:none!important}}</style>' . "\n";
    }
}

add_action('wp_footer', 'ybh_reveal_guard_print', 99);
function ybh_reveal_guard_print()
{
    // 后台 / feed 不输出
    if (is_admin() || is_feed()) {
        return;
    }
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
  const motion = matchMedia('(prefers-reduced-motion: reduce)');
  const pending = new Set();
  let io, batch, deadline, seq = 0;

  const reveal = (el, animate) => {
    if (pending.delete(el)) io.unobserve(el);
    if (!el.isConnected || el.classList.contains('post-list-show')) return;
    if (animate) {
      el.style.setProperty('--ybh-d', Math.min(seq++ * 40, 270) + 'ms');
      el.classList.add('post-list-show');
    } else {
      el.classList.add('post-list-show', 'ybh-reveal-still');
    }
  };

  const cancel = () => {
    clearTimeout(batch);
    clearTimeout(deadline);
    deadline = null;
  };
  const fallback = () => {
    cancel();
    if (!pending.size) return;
    document.body.classList.add('ybh-reveal-fallback');
    pending.forEach(el => reveal(el, false));
  };
  // 独立的定时器避免在同一帧集中写入，延时过程中可见卡片仍由 IO 优先接管。
  const drain = () => {
    const el = pending.values().next().value;
    if (el) reveal(el, false);
    if (pending.size) batch = setTimeout(drain, 48);
    else cancel();
  };

  if (typeof IntersectionObserver === 'function') {
    io = new IntersectionObserver(entries => {
      for (const entry of entries) {
        if (entry.isIntersecting && pending.has(entry.target)) reveal(entry.target, true);
      }
      if (!pending.size) cancel();
    }, { rootMargin: '0px 0px 1px 0px', threshold: 0 });
  }
  const watch = el => {
    if (el.classList.contains('post-list-show') || pending.has(el)) return;
    if (!io || motion.matches) return reveal(el, false);
    pending.add(el);
    io.observe(el);
  };
  const scan = (root, initial = false) => {
    if (root.nodeType === 1 && root.matches(SEL)) watch(root);
    root.querySelectorAll(SEL).forEach(watch);
    if (pending.size && !deadline) {
      batch = setTimeout(drain, initial ? 3600 : 480);
      deadline = setTimeout(fallback, initial ? 8000 : 2500);
    }
  };

  const reset = () => {
    cancel();
    if (io) io.disconnect();
    pending.clear();
    seq = 0;
    scan(document);
  };
  ['pjax:complete', 'pjax:success'].forEach(ev => document.addEventListener(ev, reset));
  window.addEventListener('popstate', reset, true);
  if (motion.addEventListener) motion.addEventListener('change', reset);

  // 只扫描新增元素，忽略计数器、时钟等仅替换文本的更新。
  if (typeof MutationObserver === 'function') new MutationObserver(records => {
    for (const record of records) {
      for (const el of record.addedNodes) {
        if (el.nodeType === 1 && el.isConnected) scan(el);
      }
    }
  }).observe(document.documentElement, { childList: true, subtree: true });

  document.addEventListener('DOMContentLoaded', () => scan(document, true), { once: true });
  scan(document, true);
})();
JS;
    echo '<script data-ybh="reveal-guard">' . $js . '</script>' . "\n";
}
