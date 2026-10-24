<?php
/**
 * YBH · 预加载遮罩（#preload）的「短等待 + 就绪即撤」控制（T39 → T85 重写）
 *
 * 站长需求（2026-10-21）：加载动画要**尽早出现**，允许用户等一小段时间让其它
 * 资源就位；字体不必等到齐，版式与首屏图就绪即可放行，字体随后 swap 进去。
 *
 * 与旧版（wp_footer + 只等首屏图）的区别：
 *   1. 输出位置从 `wp_footer` 移到 `header.php` 的 #preload 之后 —— 首帧就开始计时，
 *      不会被后面的长任务顶到最后；
 *   2. 放行条件增加「所有 data-ybh-css 样式表已提升为 stylesheet」——
 *      样式非阻塞后，必须等它们到齐再撤幕布，否则会露出无样式页面（FOUC）；
 *      字体 CSS（faces.css）**不在**这个集合里，字体晚到只触发 swap，不延长白幕；
 *   3. 最短展示 600ms，最长 2600ms，硬上限 3600ms；任何一条 CSS 失败也不会把
 *      用户永久锁在白幕里。最长/硬上限的区别：2600ms 到点若 HTML 仍在解析会继续等
 *      （避免露出半截页面），3600ms 才无条件放行；
 *   4. 撤除时同时解锁 html 的 overflow（主题 decorate.php 里有 `html{overflow-y:hidden}`，
 *      加载期还临时禁了横向滚动，避免未上样式的 DOM 撑出横向滚动条）；
 *      沿用旧版经验，避免「遮罩没了但页面滚不动」。
 *
 * `preload_animation` 关闭时页面上没有 #preload，本脚本直接 no-op。
 */

if (!defined('ABSPATH')) {
    exit;
}

/** 最短展示时长（毫秒）：太短会像闪一下，太长会让快网用户白等。 */
if (!defined('YBH_PRELOAD_MIN_MS')) {
    define('YBH_PRELOAD_MIN_MS', 600);
}
/** 从脚本执行开始最多等多久（毫秒）。 */
if (!defined('YBH_PRELOAD_MAX_MS')) {
    define('YBH_PRELOAD_MAX_MS', 2600);
}
/** 绝对硬上限：即便样式表请求挂住也放行。 */
if (!defined('YBH_PRELOAD_HARD_MS')) {
    define('YBH_PRELOAD_HARD_MS', 3600);
}

/**
 * 由 header.php 在 #preload 之后直接调用（不再挂 wp_footer）。
 */
function ybh_preload_tune_inline()
{
    if (!iro_opt('preload_animation', 'true')) {
        return;
    }
    ?>
<script id="ybh-preload-tune">
(function () {
  'use strict';

  var pre = document.getElementById('preload');
  if (!pre) { return; }

  // 加载期间用 class + !important 锁住双轴滚动，压过 app.js 的
  // `documentElement.style.overflowY="unset"`（它会在 load / 3s 时抢先解锁）。
  var root = document.documentElement;
  root.classList.add('ybh-preload-lock');

  var MIN_MS  = <?php echo (int) YBH_PRELOAD_MIN_MS; ?>;
  var MAX_MS  = <?php echo (int) YBH_PRELOAD_MAX_MS; ?>;
  var HARD_MS = <?php echo (int) YBH_PRELOAD_HARD_MS; ?>;
  var t0 = (window.performance && performance.now) ? performance.now() : Date.now();
  var done = false;

  function elapsed() {
    return ((window.performance && performance.now) ? performance.now() : Date.now()) - t0;
  }

  /** 所有由本主题改成非阻塞的样式表是否已经回到 DOM（rel=stylesheet 且 sheet 可用）。 */
  function cssReady() {
    var links = document.querySelectorAll('link[data-ybh-css]');
    for (var i = 0; i < links.length; i++) {
      var l = links[i];
      if (l.getAttribute('data-ybh-loaded') === '1') { continue; }
      if (l.rel !== 'stylesheet') { return false; }
      try { if (!l.sheet) { return false; } } catch (e) { /* 跨域也应有 sheet，读不到就放行 */ }
    }
    return true;
  }

  /** 首屏内的图片是否都就绪（只算视口内的，页面下方那些不等）。 */
  function aboveFoldReady() {
    var imgs = document.images, vh = window.innerHeight || 800;
    for (var i = 0; i < imgs.length; i++) {
      var img = imgs[i];
      if (!img.getAttribute('src')) { continue; }
      var r;
      try { r = img.getBoundingClientRect(); } catch (e) { continue; }
      if (r.bottom < 0 || r.top > vh) { continue; }
      if (!img.complete) { return false; }
    }
    return true;
  }

  function ready() {
    // DOM 还在解析时 imgs 列表不完整，直接判 true 会过早撤幕布
    if (document.readyState === 'loading') { return false; }
    return cssReady() && aboveFoldReady();
  }

  /** 遮罩真正退场时才解锁滚动，避免淡出 200ms 里露出底层滚动条。 */
  function teardown() {
    root.classList.remove('ybh-preload-lock');
    // 只删遮罩不解锁滚动的话，页面会滚不动（decorate.php 里 html{overflow-y:hidden}）
    // 横向也要还原：加载期间未上样式的 DOM 可能比视口宽，遮罩期临时 overflow-x:hidden。
    root.style.overflowY = 'unset';
    root.style.overflowX = 'unset';
    if (pre.parentNode) { pre.remove(); }
  }

  // app.js 自带「load 或 3s 后删 #preload」的旧逻辑：它若抢先删掉遮罩，
  // 立刻解除我们的滚动锁，避免出现「遮罩没了但页面滚不动」。
  try {
    var host = pre.parentNode;
    if (host) {
      new MutationObserver(function () {
        if (!document.getElementById('preload') && !done) {
          done = true;
          teardown();
        }
      }).observe(host, { childList: true });
    }
  } catch (e) {}

  function dismiss() {
    if (done) { return; }
    done = true;
    // 让提示条收口到 100%（preload-hint 监听此事件），再淡出，避免停在半截
    try { document.dispatchEvent(new CustomEvent('ybh:preload-done')); } catch (e) {}
    pre.style.pointerEvents = 'none';
    pre.classList.add('hide');
    pre.classList.remove('show');
    try {
      pre.animate(
        [{ opacity: 1 }, { opacity: 0 }],
        { duration: 200, fill: 'forwards', easing: 'ease' }
      ).onfinish = teardown;
      // 动画没跑起来（老浏览器/被禁）也不能把遮罩留在页面上
      setTimeout(teardown, 280);
    } catch (e) {
      teardown();
    }
  }

  function tick() {
    if (done) { return; }
    var el = elapsed();
    // 到 MAX 也要等 DOM 解析完：HTML 还在流式输出时撤幕布会露出半截页面，
    // 而 Cookie 条等尾部节点尚未解析，用户会看到弹窗「迟到」。
    // 只有 HARD 才无条件放行，保证样式表挂死时不会永久白屏。
    if (el >= HARD_MS ||
        (el >= MAX_MS && document.readyState !== 'loading') ||
        (el >= MIN_MS && ready())) { dismiss(); return; }
    setTimeout(tick, 100);
  }

  // 从 #preload 刚进入 DOM 就开始计时；DOM 未就绪也先跑起来，
  // ready() 内部会用 readyState 挡住「imgs 还没解析完」的误判。
  tick();
  // 绝对兜底：即使某个样式表 onload 永远不触发，也不能让用户一直看白幕
  setTimeout(dismiss, HARD_MS);
})();
</script>
    <?php
}
