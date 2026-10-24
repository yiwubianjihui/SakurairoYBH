<?php
/**
 * Preloader 提示语 + 真实信号进度（T82 · 2026-10-07；v2 修订 · 2026-10-18 上线）
 *
 * 站长需求（U17-2）：「在页面加载的时候，加上几句话（功能提示）或者显示一个大概进度」。
 * v2 追加需求（2026-10-18）：「更早加载出这个加载提示，防止用户认为网站故障」。
 *
 * 背景：主题首屏自带 #preload 遮罩（header.php，iro_opt('preload_animation') 控制），
 * 只有一个转圈动画。本站首访要拉字库分片，冷加载可到秒级（审计 N4：17s），
 * 遮罩期间用户只看到 spinner，没有"它在干活"的反馈。
 *
 * 实现方式 —— **纯注入，不碰任何上游文件**：
 *   · 撤掉 #preload 的逻辑分两层：js/app.js（window load 或 3s 超时）与
 *     inc/ybh/preload-tune.php（页面可用即撤，DOM 就绪后最多再等 900ms）。
 *     本模块在 `wp_footer` 把提示语和进度条**塞进 #preload 内部**——遮罩退场时
 *     它们随之消失，时序天然同步；pjax 换页不会重复出现（#preload 已不在 DOM）。
 *   · v2 的"进度"不再靠瞎猜：字库（45%）+ 首屏图片（35%）+ window load（20%）
 *     三路真实信号；未完成段最多随时间爬升到该段的 82%，不虚报。
 *   · 防闪烁 + 早现身：0.12s 内就绪则整套提示从未出现；否则 0.12s 就现身
 *     （v1 是 0.3s）——尽早给出反馈，这正是 2026-10-18 的点名要求。
 *   · 慢网兜底：>4s 切换解释性文案 + 补充行（"进度暂停是在等字体分片，并非卡死"）。
 *   · 8s 硬上限：无论如何收口 100%（遮罩本身仍由主题/preload-tune 撤除）。
 *   · 无障碍：role=status + aria-live=polite；进度条 role=progressbar，
 *     aria-valuenow 每 +8% 才更新一次，避免读屏器刷屏。
 *
 * 与其它模块的关系：
 *   · iro_opt('preload_animation') 关闭时 #preload 不存在 ⇒ 本脚本直接 no-op，
 *     不需要自己的开关。
 *   · 不进 pjax 替换范围（#page 等），只在整页加载时执行一次。
 */

if (!defined('ABSPATH')) {
    exit;
}

// 由 header.php 在 <body> 内 #preload 之后直接调用（原 wp_footer 输出会被首屏
// 长任务顶到最后，用户只能看到进度条最后 ~267ms）。此函数自带幂等守卫。
// add_action('wp_footer', 'ybh_preload_hint_footer', 20);
function ybh_preload_hint_footer()
{
    ?>
<style id="ybh-preload-hint-css">
  /* 仅在 #preload 存在时可见；颜色取中间灰，明暗两套遮罩上都可读 */
  #preload .ybh-pre-hint {
    position: absolute; left: 50%; transform: translateX(-50%);
    top: calc(50% + 50px);
    font-size: 13px; line-height: 1.6; letter-spacing: 0.04em;
    color: #7d8280; white-space: nowrap; max-width: 88vw;
    overflow: hidden; text-overflow: ellipsis;
    opacity: 0; transition: opacity .35s ease;
    pointer-events: none;
  }
  #preload .ybh-pre-hint.show { opacity: 1; }
  #preload .ybh-pre-hint .ybh-pre-pct {
    margin-left: 10px; font-weight: 600; color: #6a6f6d;
    font-variant-numeric: tabular-nums; font-feature-settings: "tnum";
  }
  #preload .ybh-pre-sub {
    position: absolute; left: 50%; transform: translateX(-50%);
    top: calc(50% + 74px);
    font-size: 11.5px; letter-spacing: 0.03em; color: #9aa09d;
    white-space: nowrap; max-width: 88vw;
    overflow: hidden; text-overflow: ellipsis;
    opacity: 0; transition: opacity .35s ease;
    pointer-events: none;
  }
  #preload .ybh-pre-sub.show { opacity: 1; }
  #preload .ybh-pre-bar {
    position: absolute; left: 50%; transform: translateX(-50%);
    top: calc(50% + 100px);
    width: 200px; height: 4px; border-radius: 99px;
    background: rgba(127, 127, 127, 0.2);
    overflow: hidden; pointer-events: none;
  }
  #preload .ybh-pre-bar > i {
    display: block; height: 100%; width: 0%;
    border-radius: 99px; background: #8a8f8e;
    transition: width .3s ease-out;
  }
  @media (prefers-reduced-motion: reduce) {
    #preload .ybh-pre-hint,
    #preload .ybh-pre-sub { transition: none; }
    #preload .ybh-pre-bar > i { transition: none; }
  }
</style>
<script>
(function () {
  'use strict';
  var pre = document.getElementById('preload');
  if (!pre || pre.querySelector('.ybh-pre-hint')) return;   // pjax / 已注入：no-op

  var REVEAL_AFTER = 120;    // 0.12s 内就绪就不打扰（尽早出现，防用户误判站点故障）
  var SLOW_AFTER   = 4000;   // 慢网文案阈值
  var HARD_CAP     = 12000;   // 兜底收口

  var t0 = Date.now();
  var segOk = [false, false, false];   // 字库 / 首屏图片 / load
  var shown = false, slow = false, finished = false;
  var lastAria = -10;

  /* ---------- DOM ---------- */
  var hint = document.createElement('div');
  hint.className = 'ybh-pre-hint';
  hint.setAttribute('role', 'status');
  hint.setAttribute('aria-live', 'polite');
  var txt = document.createElement('span');
  var pctEl = document.createElement('span');
  pctEl.className = 'ybh-pre-pct';
  hint.appendChild(txt); hint.appendChild(pctEl);

  var sub = document.createElement('div');
  sub.className = 'ybh-pre-sub';

  var bar = document.createElement('div');
  bar.className = 'ybh-pre-bar';
  bar.setAttribute('role', 'progressbar');
  bar.setAttribute('aria-valuemin', '0');
  bar.setAttribute('aria-valuemax', '100');
  var fill = document.createElement('i');
  bar.appendChild(fill);

  pre.appendChild(hint); pre.appendChild(sub); pre.appendChild(bar);

  /* ---------- 进度模型 ---------- */
  var SEG = [45, 35, 20];   // 字库 / 首屏图片 / load

  function pct() {
    var el = Date.now() - t0;
    var p = 0, pending = 0, i;
    for (i = 0; i < 3; i++) {
      if (segOk[i]) { p += SEG[i]; } else { pending += SEG[i]; }
    }
    var creep = 1 - Math.exp(-el / 2600);   // 未完成段随时间缓慢爬升
    p += pending * creep * 0.82;            // 但最多吃掉该段的 82%
    return Math.min(99, Math.round(p));
  }

  function render() {
    if (finished) { return; }
    var p = pct();
    fill.style.width = p + '%';
    pctEl.textContent = p + '%';
    if (p - lastAria >= 8) {
      bar.setAttribute('aria-valuenow', String(p));
      lastAria = p;
    }
  }
  var tick = setInterval(render, 200);

  function show() {
    if (shown || finished) { return; }
    shown = true;
    txt.textContent = '正在加载版式与首屏…';
    render();
    requestAnimationFrame(function () { hint.classList.add('show'); });
  }

  function slowMode() {
    if (!shown || slow || finished) { return; }
    slow = true;
    txt.textContent = '首次访问需要下载版式与首屏图片，之后会明显变快';
    sub.textContent = '字体在后台继续下载，加载完成后会自动换上';
    sub.classList.add('show');
  }

  function finish() {
    if (finished) { return; }
    finished = true;
    clearInterval(tick);
    fill.style.width = '100%';
    if (shown) { pctEl.textContent = '100%'; }
    bar.setAttribute('aria-valuenow', '100');
  }

  function doneAll() { return segOk[0] && segOk[1] && segOk[2]; }

  /* T85：遮罩由 preload-tune 按「版式就绪」放行，可能早于字体完成。
     放行时让进度条立刻收口到 100%，避免用户看到 30% 突然消失。 */
  try {
    document.addEventListener('ybh:preload-done', function () { finish(); });
  } catch (e) {}

  /* ---------- 信号绑定 ---------- */
  function aboveFoldReady() {
    var imgs = document.images, vh = window.innerHeight || 800;
    // 插入点在 <body> 顶部后，DOM 尚未解析到图片时 imgs 是空的，
    // 直接判 true 会让进度条一上来就 80%+ 然后长时间不动。等解析出图片再判。
    if (!imgs.length) { return document.readyState !== 'loading'; }
    for (var i = 0; i < imgs.length; i++) {
      var img = imgs[i];
      if (!img.getAttribute('src')) { continue; }
      var r;
      try { r = img.getBoundingClientRect(); } catch (e) { continue; }
      if (r.bottom < 0 || r.top > vh) { continue; }   // 不在首屏不管
      if (!img.complete) { return false; }
    }
    return true;
  }

  /* 插入点在 <body> 顶部，此时还没开始请求字体，fonts.status 直接就是 loaded。
     不能据此判定「字库段完成」，否则进度条一上来就 45% 且再不反映字体进度。
     只有真的见过 loading、或整页 load 完成，才算这一段落定。 */
  var fontSeen = false;
  function fontDone() {
    if (!document.fonts) { return true; }
    if (document.fonts.status === 'loading') { fontSeen = true; return false; }
    return fontSeen || document.readyState === 'complete';
  }

  function check() {
    if (finished) { return; }
    if (!segOk[0] && fontDone()) { segOk[0] = true; }
    if (!segOk[1] && aboveFoldReady()) { segOk[1] = true; }
    if (!segOk[2] && document.readyState === 'complete') { segOk[2] = true; }
    if (doneAll()) { finish(); }
  }
  setInterval(check, 150);

  try {
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(function () { check(); });
    }
  } catch (e) {}
  if (document.readyState === 'complete') { segOk[2] = true; }
  else { window.addEventListener('load', function () { segOk[2] = true; check(); }, { once: true }); }

  /* ---------- 时间轴 ---------- */
  setTimeout(function () {
    check();
    if (finished) { return; }               // 早就绪：提示从未出现
    show();                                  // 仍在加载：出提示
    setTimeout(slowMode, SLOW_AFTER - REVEAL_AFTER);
    setTimeout(function () { check(); finish(); }, HARD_CAP);
  }, REVEAL_AFTER);
})();
</script>
    <?php
}
