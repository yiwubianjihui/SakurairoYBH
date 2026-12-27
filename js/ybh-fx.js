/* ============================================================
   YBH 共享美化组件 · 交互层
   ------------------------------------------------------------
   全部动效受 prefers-reduced-motion 保护；reduce 下走"直接给结果"的分支，
   不做动画但不丢功能（计数显示终值、打字机显示全文、入场直接可见）。
   ============================================================ */
(function () {
  'use strict';

  var mq = window.matchMedia('(prefers-reduced-motion: reduce)');
  var reduce = mq.matches;
  if (mq.addEventListener) {
    mq.addEventListener('change', function (e) { reduce = e.matches; });
  }
  var finePointer = window.matchMedia('(hover:hover) and (pointer:fine)').matches;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* ---------------- Toast ---------------- */
  var toastEl = null, toastTimer = null;
  function toast(msg, ms) {
    if (!toastEl) {
      toastEl = document.createElement('div');
      toastEl.className = 'fx-toast';
      toastEl.setAttribute('role', 'status');
      document.body.appendChild(toastEl);
    }
    toastEl.textContent = msg;
    toastEl.classList.add('is-on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove('is-on'); }, ms || 1800);
  }

  /* ---------------- 星座粒子 ---------------- */
  function initStars() {
    var cv = $('.fx-stars');
    if (!cv) { return; }
    var ctx = cv.getContext('2d');
    var W = 0, H = 0, dpr = 1, pts = [];
    var mouse = { x: -9999, y: -9999, on: false };
    var LINK = 120, MOUSE_R = 170;

    function resize() {
      dpr = Math.min(window.devicePixelRatio || 1, 2);
      W = cv.clientWidth || window.innerWidth;
      H = cv.clientHeight || window.innerHeight;
      cv.width = Math.round(W * dpr);
      cv.height = Math.round(H * dpr);
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      var n = Math.max(28, Math.min(90, Math.round((W * H) / 16000)));
      pts = [];
      for (var i = 0; i < n; i++) {
        pts.push({
          x: Math.random() * W,
          y: Math.random() * H,
          vx: (Math.random() - 0.5) * 0.35,
          vy: (Math.random() - 0.5) * 0.35,
          r: Math.random() * 1.6 + 0.6
        });
      }
    }

    function frame() {
      if (document.hidden) { requestAnimationFrame(frame); return; }
      ctx.clearRect(0, 0, W, H);

      for (var i = 0; i < pts.length; i++) {
        var p = pts[i];
        if (mouse.on) {
          var dx = mouse.x - p.x, dy = mouse.y - p.y;
          var d = Math.sqrt(dx * dx + dy * dy);
          if (d < MOUSE_R && d > 1) {
            p.vx += (dx / d) * 0.012;
            p.vy += (dy / d) * 0.012;
          }
        }
        p.vx *= 0.99; p.vy *= 0.99;
        p.x += p.vx; p.y += p.vy;
        if (p.x < 0) { p.x = W; } else if (p.x > W) { p.x = 0; }
        if (p.y < 0) { p.y = H; } else if (p.y > H) { p.y = 0; }

        ctx.beginPath();
        ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
        ctx.fillStyle = 'rgba(120,150,200,0.55)';
        ctx.fill();

        for (var j = i + 1; j < pts.length; j++) {
          var q = pts[j];
          var ex = p.x - q.x, ey = p.y - q.y;
          var dist = Math.sqrt(ex * ex + ey * ey);
          if (dist < LINK) {
            ctx.beginPath();
            ctx.moveTo(p.x, p.y);
            ctx.lineTo(q.x, q.y);
            ctx.strokeStyle = 'rgba(120,150,200,' + (0.16 * (1 - dist / LINK)).toFixed(3) + ')';
            ctx.lineWidth = 1;
            ctx.stroke();
          }
        }
      }
      requestAnimationFrame(frame);
    }

    window.addEventListener('resize', resize, { passive: true });
    window.addEventListener('pointermove', function (e) {
      mouse.x = e.clientX; mouse.y = e.clientY; mouse.on = true;
    }, { passive: true });
    window.addEventListener('pointerleave', function () { mouse.on = false; }, { passive: true });

    resize();
    if (reduce) {
      // 减少动态效果：只画静态一层，不跑循环
      ctx.clearRect(0, 0, W, H);
      pts.forEach(function (p) {
        ctx.beginPath();
        ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
        ctx.fillStyle = 'rgba(120,150,200,0.4)';
        ctx.fill();
      });
    } else {
      requestAnimationFrame(frame);
    }
  }

  /* ---------------- 卡片：聚光灯 + 3D 倾斜 ---------------- */
  function initCards() {
    $$('.fx-spot, .fx-tilt').forEach(function (card) {
      // 倾斜只给精细指针：触屏上拖动会跟着晃，观感像抖动
      var tilt = card.classList.contains('fx-tilt') && finePointer;

      card.addEventListener('pointermove', function (e) {
        var r = card.getBoundingClientRect();
        var x = e.clientX - r.left, y = e.clientY - r.top;
        card.style.setProperty('--mx', x + 'px');
        card.style.setProperty('--my', y + 'px');
        if (tilt && !reduce) {
          var rx = ((y / r.height) - 0.5) * -8;
          var ry = ((x / r.width) - 0.5) * 8;
          card.style.transform =
            'perspective(900px) rotateX(' + rx.toFixed(2) + 'deg) rotateY(' + ry.toFixed(2) + 'deg)';
        }
      });

      card.addEventListener('pointerleave', function () {
        if (tilt) { card.style.transform = ''; }
      });
    });
  }

  /* ---------------- 打字机 ---------------- */
  function initType() {
    $$('.fx-type').forEach(function (el) {
      var full = el.getAttribute('data-text') || el.textContent || '';
      if (reduce || !full) { return; }
      el.textContent = '';
      var i = 0;
      (function step() {
        if (i <= full.length) {
          el.textContent = full.slice(0, i++);
          setTimeout(step, 45);
        }
      })();
    });
  }

  /* ---------------- 滚动计数 ---------------- */
  function initCount() {
    var els = $$('[data-fx-count]');
    if (!els.length) { return; }

    function run(el) {
      var target = parseFloat(el.getAttribute('data-fx-count')) || 0;
      if (reduce) { el.textContent = String(target); return; }
      var start = performance.now(), dur = 1100;
      (function tick(now) {
        var t = Math.min(1, (now - start) / dur);
        var eased = 1 - Math.pow(1 - t, 3);
        el.textContent = String(Math.round(target * eased));
        if (t < 1) { requestAnimationFrame(tick); }
      })(start);
    }

    if (!('IntersectionObserver' in window)) {
      els.forEach(run);
      return;
    }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting) { run(en.target); io.unobserve(en.target); }
      });
    }, { threshold: 0.35 });
    els.forEach(function (el) { io.observe(el); });
  }

  /* ---------------- 磁吸按钮 ---------------- */
  function initMagnet() {
    if (!finePointer || reduce) { return; }
    $$('.btn--primary').forEach(function (b) {
      b.addEventListener('pointermove', function (e) {
        var r = b.getBoundingClientRect();
        b.style.transform = 'translate(' +
          ((e.clientX - r.left - r.width / 2) * 0.18).toFixed(1) + 'px,' +
          ((e.clientY - r.top - r.height / 2) * 0.18).toFixed(1) + 'px)';
      });
      b.addEventListener('pointerleave', function () { b.style.transform = ''; });
    });
  }

  /* ---------------- 点击爆发粒子 ---------------- */
  function initBurst() {
    if (reduce) { return; }
    document.addEventListener('click', function (e) {
      var t = e.target.closest ? e.target.closest('.btn, [data-fx-burst]') : null;
      if (!t) { return; }
      for (var i = 0; i < 12; i++) {
        var s = document.createElement('span');
        var ang = (Math.PI * 2 * i) / 12, dist = 26 + Math.random() * 26;
        s.style.cssText = 'position:fixed;left:' + e.clientX + 'px;top:' + e.clientY + 'px;' +
          'width:6px;height:6px;border-radius:50%;pointer-events:none;z-index:1000;' +
          'background:' + ['#a4cdf6', '#fccd00', '#e0568b', '#294aa4'][i % 4] + ';' +
          'transition:transform .55s cubic-bezier(.22,.61,.36,1),opacity .55s;';
        document.body.appendChild(s);
        (function (node) {
          requestAnimationFrame(function () {
            node.style.transform = 'translate(' + (Math.cos(ang) * dist).toFixed(1) + 'px,' +
              (Math.sin(ang) * dist).toFixed(1) + 'px) scale(0.2)';
            node.style.opacity = '0';
          });
          setTimeout(function () { node.remove(); }, 620);
        })(s);
      }
    });
  }

  /* ---------------- 滚动进度条 + 回到顶部 ---------------- */
  function initScroll() {
    var bar = $('.fx-progress');
    var fill = bar ? bar.querySelector('i') : null;
    var top = $('.fx-top');
    if (!fill && !top) { return; }

    var queued = false;
    function onScroll() {
      if (queued) return;
      queued = true;
      requestAnimationFrame(function () {
        queued = false;
        var y = window.scrollY;
        if (fill) {
          var max = document.documentElement.scrollHeight - window.innerHeight;
          var fraction = max > 0 ? Math.min(1, Math.max(0, y / max)) : 0;
          fill.style.transform = 'scaleX(' + fraction.toFixed(4) + ')';
        }
        if (top) top.classList.toggle('is-on', y > 400);
      });
    }

    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('resize', onScroll, { passive: true });
    onScroll();

    if (top) {
      top.addEventListener('click', function () {
        window.scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' });
      });
    }
  }

  /* ---------------- 滚动入场 ---------------- */
  function initReveal() {
    var els = $$('.fx-reveal');
    if (!els.length) { return; }

    function showAll() { els.forEach(function (el) { el.classList.add('is-in'); }); }

    if (reduce || !('IntersectionObserver' in window)) { showAll(); return; }

    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); }
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });
    els.forEach(function (el) { io.observe(el); });

    // 兜底：3 秒后仍未触发的一律显示，避免内容永久不可见
    setTimeout(function () {
      els.forEach(function (el) {
        if (!el.classList.contains('is-in')) { el.classList.add('is-in'); }
      });
    }, 3000);
  }

  /* ---------------- 章节导航：滚动高亮 + 滑动光标 ----------------
     两个容易忽略的点，都写在代码里而不是靠约定：
       ① 目标不存在或被宿主用 CSS 藏掉的条目**直接删掉**。主站的「定稿组合」
          把 `[data-section="latest"]` 整段 `display:none`，导航里留着那条
          就是一个点下去什么都不会发生的死链（`offsetParent` 对 display:none
          的后代为 null，这条判定同时覆盖"数据没渲染出来"和"被 CSS 藏掉"两种情况）。
       ② 光标位置用 nav 自己的坐标系（含 scrollLeft），导航条在窄屏是横滑容器，
          直接用 getBoundingClientRect 的 left 差值会随横向滚动漂掉。 */
  function initSpy() {
    $$('.fx-secnav').forEach(function (nav) {
      var items = $$('.fx-secnav-item', nav).filter(function (a) {
        var id = decodeURIComponent((a.getAttribute('href') || '').replace(/^#/, ''));
        var t = id ? document.getElementById(id) : null;
        if (!t || t.offsetParent === null) {
          a.remove();
          return false;
        }
        return true;
      });

      // 只剩一个入口的导航没有导航价值，不如不出现
      if (items.length < 2) {
        nav.remove();
        return;
      }

      var cursor = $('.fx-secnav-cursor', nav);
      var targets = items.map(function (a) {
        return document.getElementById(decodeURIComponent(a.getAttribute('href').slice(1)));
      });
      var active = null;

      function moveCursor(a) {
        if (!cursor || !a) { return; }
        var nr = nav.getBoundingClientRect();
        var r = a.getBoundingClientRect();
        cursor.style.setProperty('--fx-sw', Math.round(r.width) + 'px');
        cursor.style.setProperty('--fx-sx', Math.round(r.left - nr.left + nav.scrollLeft) + 'px');
        nav.classList.add('is-ready');
        // 窄屏：让当前项保持在导航条可视区里，否则高亮跑到屏幕外等于没有
        var want = r.left - nr.left + nav.scrollLeft - (nav.clientWidth - r.width) / 2;
        var max = nav.scrollWidth - nav.clientWidth;
        if (max > 0) {
          nav.scrollLeft = Math.max(0, Math.min(max, Math.round(want)));
        }
      }

      function offset() {
        var h = nav.getBoundingClientRect().height;
        // H3（2026-12-12）：原来读的是 `--ybh-shell-h`，而这个变量**主站从未定义**
        // （css/ybh-home.css:234-235 明确记着它是"套件对宿主的约定，只有静态站 shell v3 提供，
        // 主站靠 70px 兜底"），于是这里恒取 `|| 70`。CSS 侧真正用的是 `--fx-shell-h`
        // （css/ybh-fx.css:61 = var(--ybh-shell-h, 70px)），手机档由 css/ybh-home.css:250/:256
        // 在两态间覆写成 50px / 0px。读错层 ⇒ 手机档章节高亮的切换点比真实吸顶位早 20~70px
        // （只影响高亮，跳转落点走 scroll-margin-top，是对的）。
        //
        // 两个必须同时改到的点，少改一个这条修复就是空的：
        // ① **从 nav 读，不能从 documentElement 读**：--fx-shell-h 声明在 `.fx-on`（即 body，
        //    inc/ybh/home-fx.php:139 的 body_class）上，html 上取不到，照旧从 documentElement
        //    读只会拿到空串再落回兜底值——等于换了个名字继续错。
        // ② **不能用 `|| 70` 兜底**：顶栏收起态（js/nav.js 加 .mo-hide）这个变量的合法值就是
        //    `0px`，`parseFloat(...) || 70` 会把合法的 0 当假值又送回 70，正好在"顶栏已隐藏、
        //    吸顶位最高"的那一档错得最离谱。改成只在 NaN/Infinity 时兜底。
        var shell = parseFloat(getComputedStyle(nav).getPropertyValue('--fx-shell-h'));
        if (!isFinite(shell)) { shell = 70; }   // 变量缺失/不可解析才兜底（桌面主站即 70px 那条链）
        // 为什么不用 nav.getBoundingClientRect().bottom 直接量：导航是 position:sticky，
        // 还没吸顶时那个 bottom 是它在文档流里的位置（整页高度级别），会把阈值算成天文数字。
        // 这里要的是"吸顶之后"的设计让位量，所以必须读变量本身。
        return shell + h + 16;
      }

      function refresh() {
        var y = offset();
        var pick = 0;
        for (var i = 0; i < targets.length; i++) {
          if (targets[i].getBoundingClientRect().top - y <= 4) { pick = i; }
        }
        if (pick !== active) {
          active = pick;
          items.forEach(function (a, i) { a.classList.toggle('is-active', i === pick); });
          moveCursor(items[pick]);
        }
      }

      var queued = false;
      function onScroll() {
        if (!nav.isConnected) {
          window.removeEventListener('scroll', onScroll);
          window.removeEventListener('resize', onScroll);
          return;
        }
        if (queued) { return; }
        queued = true;
        requestAnimationFrame(function () { queued = false; refresh(); });
      }

      window.addEventListener('scroll', onScroll, { passive: true });
      window.addEventListener('resize', onScroll, { passive: true });
      refresh();

      items.forEach(function (a) {
        a.addEventListener('click', function (e) {
          var id = decodeURIComponent(a.getAttribute('href').slice(1));
          var t = document.getElementById(id);
          if (!t) { return; }
          e.preventDefault();
          // scroll-margin-top（CSS 给的让位量）只在 scrollIntoView 这条路生效，
          // 所以这里不用 window.scrollTo —— 那样标题会被吸顶层压住。
          t.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
          if (history.replaceState) { history.replaceState(null, '', '#' + id); }
          active = -1; // 强制下一帧重算，别让高亮停在点之前那一项
          onScroll();
        });
      });
    });
  }

  /* ---------------- 跑马灯：按内容宽度定速度 ----------------
     写死 animation-duration 的话，短带子转得像幻灯片、长带子半天不动。
     这里按 52px/s 反算时长（无缝循环的轨道是两份内容，取一半宽）。 */
  function initTicker() {
    $$('.fx-ticker').forEach(function (box) {
      var track = $('.fx-ticker-track', box);
      if (!track) { return; }
      var half = track.scrollWidth / 2;
      if (half < 40) { return; }
      box.style.setProperty('--fx-ticker-dur', Math.max(20, Math.min(120, Math.round(half / 52))) + 's');
    });
  }

  /* ---------------- 客户端过滤（大列表就地筛，不请求服务器） ----------------
     标签墙有 30 + N 个条目，靠翻找效率很低；数据本来就在 DOM 里，
     直接前端筛最快，也不需要新接口。宿主用法：
       <input data-fx-filter="#目标列表" data-fx-hit="#计数位" data-fx-more="#折叠开关"
              data-fx-empty="#空态提示">
  ---------------- */
  function initFilter() {
    $$('[data-fx-filter]').forEach(function (input) {
      var scope = document.querySelector(input.getAttribute('data-fx-filter'));
      if (!scope) { return; }
      var items = $$('.fx-filterable', scope);
      if (!items.length) { return; }

      var host = scope.closest('[data-fx-filter-host]') || scope;
      var hitEl = input.getAttribute('data-fx-hit')
        ? document.querySelector(input.getAttribute('data-fx-hit')) : null;
      // 「显示更多」这类折叠开关：搜索时必须让路 ——
      // 否则第 31 个之后的标签永远搜不到，用户会以为这个标签不存在。
      // 这里只打一个 is-locked 标记，具体怎么让路由宿主的 CSS 决定
      // （主站标签行是纯 CSS 折叠，靠 :checked ~ 选择器，JS 改不动它）。
      var moreEl = input.getAttribute('data-fx-more')
        ? document.querySelector(input.getAttribute('data-fx-more')) : null;
      /* 空态提示（主站标签行 P8）：宿主把话写在标记里、初值 hidden，
         这里只负责「有关键词且命中 0 条」时把它解开。
         选择器为空就不管 ⇒ 别的页面用 initFilter 时不会被迫配空态。 */
      var emptyEl = input.getAttribute('data-fx-empty')
        ? document.querySelector(input.getAttribute('data-fx-empty')) : null;

      function run() {
        var q = (input.value || '').trim().toLowerCase();
        var n = 0;
        host.classList.toggle('is-searching', q !== '');
        items.forEach(function (el) {
          var hay = (el.getAttribute('data-fx-key') || el.textContent || '').toLowerCase();
          var hit = q === '' || hay.indexOf(q) >= 0;
          el.classList.toggle('fx-hidden', !hit);
          if (hit) { n++; }
        });
        if (hitEl) { hitEl.textContent = String(n); }
        if (moreEl) { moreEl.classList.toggle('is-locked', q !== ''); }
        if (emptyEl) { emptyEl.hidden = !(q !== '' && n === 0); }
      }

      input.addEventListener('input', run);
      input.addEventListener('search', run);
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { input.value = ''; run(); }
      });
    });
  }

  /* ---------------- 排序切换（数量 / 名称） ----------------
     ⚠️ 只重排带 .fx-sortable 的节点，其余节点（如「显示更多」的 label）
     保持在外：整段插到**第一个非排序节点之前**，而不是 appendChild 到末尾 ——
     后者会把「显示更多」挤到列表中间。

     方向语义（2026-12-10 改，改前有实打实的 bug）：
       · 旧写法 `dir = up ? -1 : 1` 把「当前是不是按下态」直接当方向用，于是
         ① 点已按下的那颗会把它**取消**（两个按钮全 false，可排序列表其实一直在排），
         ② 从「按名称」切回「按热度」得到的是数量**升序** —— 而首屏是 PHP
           `orderby=count DESC` 渲染的降序，用户切走再切回，顺序回不到原点。
       · 新写法：模式互斥且**必有一个生效**（点谁谁亮，永不全灭）；
         首次激活某个模式用它的默认方向（热度=降序，与首屏一致；名称=升序），
         同一个模式再点一次才翻转方向。每个按钮记住自己的 dir。
       · 影响面：`data-fx-sort` 目前只有主站首页标签墙在用（design-kit 里
         demo.html 与四个静态页都没用），所以这次语义修正不会动到已上线页面。

     次级键（同一天补的第二个坑）：JS 的 Array#sort 是**稳定**的，只比主键的话，
     「先按名称、再切回按热度」时数量相同的一批标签会留在名称序上，永远回不到
     首屏那个顺序。首页 160 个标签只有 24 种不同数量（大量并列），这个现象一眼可见。
     所以排序在打平的时候一律用「boot 时抓到的原始 DOM 序号」兜底：
     首屏是 PHP `orderby=count DESC` 输出的，序号序 == 同数量标签的原始相对顺序，
     于是数量降序 + 序号兜底 ≡ 精确还原首屏；反复翻转方向也不会让并列项乱跳。 */
  function initSort() {
    var fxIdxSeq = 0;
    $$('[data-fx-sort]').forEach(function (btn) {
      var scopeSel = btn.getAttribute('data-fx-sort-scope') || '';
      var scope = document.querySelector(scopeSel);
      if (!scope) { return; }
      /* 互斥范围只在"同一组"里生效：同一 scope 的按钮才互相排斥，
         否则将来页面上出现第二个排序组时会互相踩掉 aria-pressed。 */
      var siblings = $$('[data-fx-sort]').filter(function (o) {
        return (o.getAttribute('data-fx-sort-scope') || '') === scopeSel;
      });
      var base = (btn.getAttribute('data-fx-mode') || 'name') === 'num' ? -1 : 1;

      /* 只在第一次见到这批节点时编号（= 页面加载时的原始顺序）。
         编号写在内存里，不碰 DOM 属性，免得服务端模板要多出一个字段。 */
      $$('.fx-sortable', scope).forEach(function (el) {
        if (typeof el._fxIdx === 'undefined') { el._fxIdx = fxIdxSeq++; }
      });

      btn.addEventListener('click', function () {
        var wasActive = btn.getAttribute('aria-pressed') === 'true';
        siblings.forEach(function (o) {
          if (o !== btn) { o.setAttribute('aria-pressed', 'false'); }
        });
        btn.setAttribute('aria-pressed', 'true');
        var dir = wasActive ? -(btn._fxDir || base) : base;
        btn._fxDir = dir;

        var nodes = $$('.fx-sortable', scope);
        var mode = btn.getAttribute('data-fx-mode') || 'name';
        nodes.sort(function (a, b) {
          var d;
          if (mode === 'num') {
            d = (parseFloat(a.getAttribute('data-fx-n')) || 0)
              - (parseFloat(b.getAttribute('data-fx-n')) || 0);
          } else {
            d = String(a.getAttribute('data-fx-key') || a.textContent || '')
              .localeCompare(String(b.getAttribute('data-fx-key') || b.textContent || ''), 'zh-Hans-CN');
          }
          /* 打平就用原始序号兜底，方向不跟着翻 —— 这样并列项的相对顺序恒定，
             切走再切回才能精确还原首屏（见上面「次级键」注释）。 */
          if (d === 0) { return (a._fxIdx || 0) - (b._fxIdx || 0); }
          return dir * d;
        });

        var firstOther = null;
        for (var i = 0; i < scope.children.length; i++) {
          if (!scope.children[i].classList.contains('fx-sortable')) {
            firstOther = scope.children[i];
            break;
          }
        }
        var frag = document.createDocumentFragment();
        nodes.forEach(function (el) { frag.appendChild(el); });
        scope.insertBefore(frag, firstOther);
      });
    });
  }

  /* ---------------- 启动 ----------------
     每个模块单独 try：一个模块因为宿主 DOM 结构和预期不符而抛错时，
     不能连累其它模块 —— 尤其不能让 initReveal 没跑成、内容又已经被
     `fx-js` 藏起来（那一幕由 <head> 的内联脚本兜底，3 秒后一律显形）。 */
  var pageInits = [initCards, initType, initCount, initMagnet,
    initReveal, initSpy, initTicker, initFilter, initSort];
  var lastContent;

  function run(modules) {
    modules.forEach(function (fn) {
      try {
        fn();
      } catch (err) {
        if (window.console && console.warn) {
          console.warn('[YBH_FX] 模块跳过：' + (fn.name || 'anonymous'), err);
        }
      }
    });
  }

  // PJAX 只置换 #page 内的内容。星空画布和文档级事件只启动一次。
  function refreshContent() {
    var content = document.getElementById('content');
    if (content && content === lastContent) { return; }
    lastContent = content;
    if (document.body.classList.contains('fx-on')) { run(pageInits); }
  }
  var booted = false;
  function boot() {
    if (!booted) {
      booted = true;
      run([initStars, initBurst, initScroll]);
    }
    refreshContent();
  }
  document.addEventListener('pjax:complete', refreshContent);
  window.YBH_FX = { toast: toast, boot: boot };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
