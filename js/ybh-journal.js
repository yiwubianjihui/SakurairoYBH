/* YBH · 刊物封面。沿用 Sakurairo 的随机图库、缓存和 coverBG_change 事件。 */
(function () {
  'use strict';

  const masthead = document.querySelector('.site-header');
  const cover = document.querySelector('#centerbg.ybh-cover');
  const onHome = () => document.body.classList.contains('fx-on');
  if (cover && 'IntersectionObserver' in window) {
    new IntersectionObserver(([entry]) => {
      const dock = document.querySelector('.ybh-mobile-actions');
      if (dock) dock.toggleAttribute('inert', entry.isIntersecting);
    }, { rootMargin: '-52px 0px 0px' }).observe(cover);
  }

  function syncHeader() {
    if (!masthead) return;
    const over = !!cover && onHome() && window.scrollY < 36;
    if (masthead.classList.contains('over-cover') !== over) {
      masthead.classList.toggle('over-cover', over);
    }
  }

  syncHeader();
  if (cover) window.addEventListener('scroll', syncHeader, { passive: true });
  document.addEventListener('pjax:complete', syncHeader);

  // 只暂停装饰层。PJAX 更换正文后释放旧节点，不碰功能按钮和加载动画。
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {
      for (const entry of entries) {
        entry.target.classList.toggle('ybh-offscreen', !entry.isIntersecting);
      }
    }, { rootMargin: '64px 0px' });
    function observeDecorations() {
      observer.disconnect();
      if (!onHome()) return;
      document.querySelectorAll('.ybh-constellation, .medal-capsule, .fx-ticker, .sakura-svg, .ybh-sc-col-status.is-active').forEach(el => observer.observe(el));
    }
    observeDecorations();
    document.addEventListener('pjax:complete', observeDecorations);
  }

  if (!cover) return;
  const screen = matchMedia('(max-width: 720px)');
  const artwork = () => screen.matches && cover.dataset.portrait
    ? cover.dataset.portrait : cover.dataset.original;
  const original = () => 'url(' + JSON.stringify(artwork()) + ')';
  if (artwork()) cover.style.backgroundImage = original();
  let random = false;
  let lastGood = cover.style.backgroundImage;
  function resizeArtwork() {
    if (random || !artwork()) return;
    lastGood = original();
    cover.style.backgroundImage = lastGood;
  }
  if (screen.addEventListener) screen.addEventListener('change', resizeArtwork);
  else screen.addListener(resizeArtwork);
  const tools = cover.querySelector('.ybh-cover-tools');
  const shuffle = document.getElementById('bg-next');
  if (!tools || !shuffle) return;

  const next = tools.querySelector('[data-cover-next]');
  const reset = tools.querySelector('[data-cover-reset]');
  const error = tools.querySelector('[data-cover-error]');
  let pending = false;
  let timer;
  let request = 0;

  function finish(failed) {
    clearTimeout(timer);
    pending = false;
    next.disabled = false;
    tools.removeAttribute('aria-busy');
    error.hidden = !failed;
    cover.style.backgroundImage = lastGood;
    reset.hidden = !random;
    cover.classList.toggle('is-random', !reset.hidden);
  }

  // 先解码再替换，图床失败时仍能阅读上一张。忽略快速连续换图时的旧响应。
  function show(src) {
    const id = ++request;
    const image = new Image();
    cover.style.backgroundImage = lastGood;
    image.onload = function () {
      if (id !== request || !pending) return;
      random = true;
      lastGood = 'url(' + JSON.stringify(image.src) + ')';
      finish(false);
    };
    image.onerror = function () {
      if (id === request && pending) finish(true);
    };
    image.src = src;
  }

  function begin() {
    if (!onHome()) return;
    if (cover.getBoundingClientRect().bottom < 80) {
      window.scrollTo({ top: 0, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    }
    clearTimeout(timer);
    ++request;
    pending = true;
    error.hidden = true;
    next.disabled = true;
    tools.setAttribute('aria-busy', 'true');
    timer = setTimeout(() => finish(true), 12000);
    // 独立导航布局或缓存初始化失败时，沿用主题给出的同一个图片端点。
    const id = request;
    setTimeout(function () {
      if (id !== request || !pending) return;
      if (!window._iro || !_iro.cover_api) return finish(true);
      const url = new URL(_iro.cover_api, location.href);
      url.searchParams.set('v', Date.now());
      show(url.href);
    }, 1200);
  }

  tools.hidden = false;
  next.addEventListener('click', () => shuffle.click());
  shuffle.addEventListener('click', begin, true);
  document.addEventListener('coverBG_change', function (event) {
    if (!onHome()) return;
    if (pending && event.detail) show(event.detail);
    else cover.style.backgroundImage = lastGood;
  });
  reset.addEventListener('click', function () {
    ++request;
    random = false;
    lastGood = original();
    finish(false);
    document.dispatchEvent(new CustomEvent('coverBG_change', { detail: artwork() }));
    next.focus({ preventScroll: true });
  });
})();
