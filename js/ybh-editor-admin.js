/**
 * YBH · 后台经典编辑器增强工具（T89）
 *
 * 两个「焕然一新」的编辑器组件，只在 wp-admin 加载：
 *
 *   1. 公式可视化编辑器
 *      · 常用结构 / 希腊字母 / 数学符号面板，点一下插入 LaTeX 模板；
 *      · 实时 MathJax 预览（优先用站点本地 TeX 字体）；
 *      · 行内 \\(…\\) / 独立 \\[…\\] 两种模式；
 *      · 光标在已有公式里时自动识别并进入编辑。
 *
 *   2. 注音（Ruby）编辑器
 *      · 选中文字自动填入「汉字」；
 *      · 编辑已有 <ruby> 时直接替换，不留嵌套；
 *      · 逐字注音：汉字与空格分隔的读音数量一致时，自动拆成多个 <ruby>；
 *      · 实时预览、删除注音。
 *
 * 按钮由 mce_external_plugins 注册，工具栏数组在 inc/ybh/editor.php。
 * 浮层样式在 css/admin-editor.css（只进后台）。
 */
(function () {
  'use strict';

  if (typeof window.tinymce === 'undefined' || !window.tinymce.PluginManager) {
    return;
  }
  if (!window.YBH_EditorData) {
    return;
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function toast(msg, kind) {
    try {
      if (window.YBH_Editor && typeof window.YBH_Editor.toast === 'function') {
        window.YBH_Editor.toast(msg, kind || 'ok');
      }
    } catch (e) { /* 忽略 */ }
  }

  function addBtn(editor, name, cfg) {
    if (editor.ui && editor.ui.registry && editor.ui.registry.addButton) {
      editor.ui.registry.addButton(name, {
        icon: cfg.icon,
        tooltip: cfg.tooltip,
        onAction: cfg.action
      });
      return;
    }
    if (editor.addButton) {
      editor.addButton(name, {
        icon: cfg.icon,
        tooltip: cfg.tooltip,
        onclick: cfg.action
      });
    }
  }

  /* ==========================================================================
   * MathJax：按需加载 + 本地 TeX 字体
   * ======================================================================== */

  var mj = { loading: false, failed: false, waiters: [] };

  function flushMathWaiters(ok) {
    var list = mj.waiters;
    mj.waiters = [];
    for (var i = 0; i < list.length; i++) { list[i](ok); }
  }

  function mathFontURL() {
    return (window.YBH_EditorData && window.YBH_EditorData.mathFontURL) || '';
  }

  function initMathConfig() {
    if (window.MathJax) { return; }
    window.MathJax = {
      tex: {
        inlineMath: [['\\(', '\\)'], ['$', '$']],
        displayMath: [['\\[', '\\]'], ['$$', '$$']]
      },
      startup: { typeset: false },
      chtml: { fontURL: mathFontURL(), mathmlSpacing: true }
    };
  }

  function waitForMathJax(done) {
    var tries = 0;
    (function poll() {
      if (window.MathJax && typeof window.MathJax.typesetPromise === 'function') {
        try {
          if (window.MathJax.config && window.MathJax.config.chtml && mathFontURL()) {
            window.MathJax.config.chtml.fontURL = mathFontURL();
          }
        } catch (e) { /* 忽略 */ }
        done(true);
        return;
      }
      if (tries++ > 120) { done(false); return; }
      setTimeout(poll, 100);
    })();
  }

  /** 加载主题本地打包的 MathJax（js/4247.js，webpack chunk） */
  function loadLocalMathJax(done) {
    var src = (window.YBH_EditorData && window.YBH_EditorData.mathChunk) || '';
    if (!src) { done(false); return; }

    try {
      var arr = window.webpackChunksakurairo_scripts = window.webpackChunksakurairo_scripts || [];
      if (!arr.__ybhMathPatched) {
        arr.__ybhMathPatched = true;
        arr.push = function (data) {
          try {
            var mods = (data && data[1]) || {};
            for (var k in mods) {
              if (typeof mods[k] === 'function') { mods[k](); }
            }
          } catch (e) { /* chunk 内部错误交给超时处理 */ }
          return 0;
        };
      }
    } catch (e) { done(false); return; }

    var s = document.createElement('script');
    s.src = src;
    s.async = true;
    s.onload = function () { waitForMathJax(done); };
    s.onerror = function () { done(false); };
    document.head.appendChild(s);
  }

  function loadCdnMathJax(done) {
    var s = document.createElement('script');
    s.src = 'https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-chtml.js';
    s.async = true;
    s.onload = function () { waitForMathJax(done); };
    s.onerror = function () { done(false); };
    document.head.appendChild(s);
  }

  function ensureMathJax(cb) {
    if (window.MathJax && typeof window.MathJax.typesetPromise === 'function') {
      cb(true);
      return;
    }
    if (mj.failed) { cb(false); return; }

    mj.waiters.push(cb);
    if (mj.loading) { return; }
    mj.loading = true;
    initMathConfig();

    // 本地 chunk 优先（不依赖外网，字体也走本站）；失败再退回 CDN
    loadLocalMathJax(function (ok) {
      if (ok) {
        mj.loading = false;
        flushMathWaiters(true);
        return;
      }
      loadCdnMathJax(function (ok2) {
        mj.loading = false;
        if (!ok2) { mj.failed = true; }
        flushMathWaiters(ok2);
      });
    });
  }



  /* ==========================================================================
   * 公式可视化编辑器
   * ======================================================================== */

  var MATH_STRUCT = [
    { label: 'a/b', tex: '\\frac{}{}', title: '分式' },
    { label: '√', tex: '\\sqrt{}', title: '根号' },
    { label: 'x²', tex: '^{}', title: '上标' },
    { label: 'xᵢ', tex: '_{}', title: '下标' },
    { label: '∑', tex: '\\sum_{}^{}', title: '求和' },
    { label: '∏', tex: '\\prod_{}^{}', title: '连乘' },
    { label: '∫', tex: '\\int_{}^{}', title: '积分' },
    { label: 'lim', tex: '\\lim_{ \\to }', title: '极限' },
    { label: '( )', tex: '\\left(  \\right)', title: '自动伸缩括号' },
    { label: 'x→', tex: '\\vec{}', title: '向量' },
    { label: '矩阵', tex: '\\begin{pmatrix}  &  \\\\  &  \\end{pmatrix}', title: '2×2 矩阵' }
  ];

  var MATH_GREEK = [
    ['α', '\\alpha '], ['β', '\\beta '], ['γ', '\\gamma '], ['δ', '\\delta '],
    ['ε', '\\varepsilon '], ['θ', '\\theta '], ['λ', '\\lambda '], ['μ', '\\mu '],
    ['π', '\\pi '], ['ρ', '\\rho '], ['σ', '\\sigma '], ['φ', '\\varphi '],
    ['ω', '\\omega '], ['Δ', '\\Delta '], ['Σ', '\\Sigma '], ['Ω', '\\Omega ']
  ];

  var MATH_SYMBOLS = [
    ['±', '\\pm '], ['×', '\\times '], ['÷', '\\div '], ['≤', '\\le '],
    ['≥', '\\ge '], ['≠', '\\ne '], ['≈', '\\approx '], ['∞', '\\infty '],
    ['→', '\\to '], ['⇒', '\\Rightarrow '], ['∈', '\\in '], ['∉', '\\notin '],
    ['∪', '\\cup '], ['∩', '\\cap '], ['∠', '\\angle '], ['°', '^{\\circ}']
  ];

  var mathUI = null;

  function buildMathUI() {
    if (mathUI) { return mathUI; }

    var wrap = document.createElement('div');
    wrap.className = 'ybh-math-ed';
    wrap.hidden = true;
    wrap.innerHTML = ''
      + '<div class="ybh-math-ed__box" role="dialog" aria-modal="true" aria-label="公式编辑器">'
      + '  <div class="ybh-math-ed__head"><strong>公式编辑器</strong>'
      + '    <span class="ybh-math-ed__sub">点符号插入 LaTeX，右侧实时预览</span>'
      + '    <button type="button" class="ybh-math-ed__x" aria-label="关闭">×</button>'
      + '  </div>'
      + '  <div class="ybh-math-ed__body">'
      + '    <aside class="ybh-math-ed__palette">'
      + '      <div class="ybh-math-ed__group"><h4>结构</h4><div class="ybh-math-ed__grid" data-group="struct"></div></div>'
      + '      <div class="ybh-math-ed__group"><h4>希腊字母</h4><div class="ybh-math-ed__grid" data-group="greek"></div></div>'
      + '      <div class="ybh-math-ed__group"><h4>符号</h4><div class="ybh-math-ed__grid" data-group="symbols"></div></div>'
      + '    </aside>'
      + '    <section class="ybh-math-ed__main">'
      + '      <label class="ybh-math-ed__label" for="ybh-math-tex">LaTeX</label>'
      + '      <textarea id="ybh-math-tex" class="ybh-math-ed__tex" spellcheck="false" placeholder="例如 \\frac{a}{b} + \\sqrt{x}"></textarea>'
      + '      <div class="ybh-math-ed__preview" aria-live="polite"></div>'
      + '      <p class="ybh-math-ed__hint">提示：光标在已有公式里时点「公式」可以直接修改；Ctrl+Enter 插入。</p>'
      + '    </section>'
      + '  </div>'
      + '  <div class="ybh-math-ed__foot">'
      + '    <label class="ybh-math-ed__mode"><input type="radio" name="ybh-math-mode" value="inline" checked> 行内</label>'
      + '    <label class="ybh-math-ed__mode"><input type="radio" name="ybh-math-mode" value="display"> 独立公式</label>'
      + '    <span class="ybh-math-ed__status"></span>'
      + '    <button type="button" class="ybh-math-ed__btn" data-act="cancel">取消</button>'
      + '    <button type="button" class="ybh-math-ed__btn is-primary" data-act="insert">插入</button>'
      + '  </div>'
      + '</div>';

    document.body.appendChild(wrap);

    var ui = {
      wrap: wrap,
      box: wrap.querySelector('.ybh-math-ed__box'),
      tex: wrap.querySelector('.ybh-math-ed__tex'),
      preview: wrap.querySelector('.ybh-math-ed__preview'),
      status: wrap.querySelector('.ybh-math-ed__status'),
      inline: wrap.querySelector('input[value="inline"]'),
      display: wrap.querySelector('input[value="display"]'),
      bookmark: null,
      replaceRange: null
    };

    function makePalette(container, items, isPair) {
      for (var i = 0; i < items.length; i++) {
        var item = isPair ? { label: items[i][0], tex: items[i][1], title: items[i][1] } : items[i];
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'ybh-math-ed__chip';
        b.textContent = item.label;
        b.title = item.title || item.tex;
        b.setAttribute('data-tex', item.tex);
        container.appendChild(b);
      }
    }

    makePalette(wrap.querySelector('[data-group="struct"]'), MATH_STRUCT, false);
    makePalette(wrap.querySelector('[data-group="greek"]'), MATH_GREEK, true);
    makePalette(wrap.querySelector('[data-group="symbols"]'), MATH_SYMBOLS, true);

    function insertTex(tex) {
      var ta = ui.tex;
      var start = ta.selectionStart || 0;
      var end = ta.selectionEnd || 0;
      var val = ta.value || '';
      ta.value = val.slice(0, start) + tex + val.slice(end);
      var inside = tex.indexOf('{}');
      var pos = inside >= 0 ? start + inside + 1 : start + tex.length;
      ta.focus();
      ta.setSelectionRange(pos, pos);
      schedulePreview();
    }

    wrap.addEventListener('click', function (e) {
      var chip = e.target && e.target.closest ? e.target.closest('.ybh-math-ed__chip') : null;
      if (chip) {
        insertTex(chip.getAttribute('data-tex') || '');
      }
    });

    var previewTimer = 0;
    function schedulePreview() {
      clearTimeout(previewTimer);
      previewTimer = setTimeout(updatePreview, 220);
    }

    function previewText() {
      var latex = (ui.tex.value || '').trim();
      var display = !!(ui.display && ui.display.checked);
      var open = display ? '\\[' : '\\(';
      var close = display ? '\\]' : '\\)';
      return { latex: latex, text: latex ? (open + latex + close) : '' };
    }

    function updatePreview() {
      var p = previewText();
      ui.preview.textContent = p.text || '在上方输入 LaTeX，或点左侧符号';
      if (!p.text) {
        ui.status.textContent = '';
        return;
      }
      ui.status.textContent = '预览渲染中…';
      ensureMathJax(function (ok) {
        if (!ok) {
          ui.status.textContent = '预览服务不可用，仍可插入';
          return;
        }
        try {
          if (window.MathJax.typesetClear) { window.MathJax.typesetClear([ui.preview]); }
          var pr = window.MathJax.typesetPromise([ui.preview]);
          if (pr && pr.then) {
            pr.then(function () { ui.status.textContent = ''; })
              .catch(function () { ui.status.textContent = '预览渲染失败，仍可插入'; });
          } else {
            ui.status.textContent = '';
          }
        } catch (e) {
          ui.status.textContent = '预览渲染失败，仍可插入';
        }
      });
    }

    ui.tex.addEventListener('input', schedulePreview);
    ui.tex.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        insertFormula();
      }
      if (e.key === 'Escape') {
        e.preventDefault();
        closeMath();
      }
    });
    if (ui.inline) { ui.inline.addEventListener('change', schedulePreview); }
    if (ui.display) { ui.display.addEventListener('change', schedulePreview); }

    wrap.addEventListener('mousedown', function (e) {
      if (e.target === wrap) { closeMath(); }
    });
    wrap.querySelector('.ybh-math-ed__x').addEventListener('click', closeMath);
    wrap.querySelector('[data-act="cancel"]').addEventListener('click', closeMath);
    wrap.querySelector('[data-act="insert"]').addEventListener('click', insertFormula);

    ui.schedulePreview = schedulePreview;
    ui.updatePreview = updatePreview;
    mathUI = ui;
    return ui;
  }

  function closeMath() {
    if (!mathUI) { return; }
    mathUI.wrap.hidden = true;
    mathUI.bookmark = null;
    mathUI.replaceRange = null;
  }

  function formulaAtCaret(editor) {
    try {
      var rng = editor.selection.getRng();
      var node = rng.startContainer;
      if (!node || node.nodeType !== 3) { return null; }
      var text = node.nodeValue || '';
      var pos = rng.startOffset;
      var pairs = [['\\(', '\\)', false], ['\\[', '\\]', true]];
      for (var i = 0; i < pairs.length; i++) {
        var open = pairs[i][0], close = pairs[i][1], display = pairs[i][2];
        var start = text.lastIndexOf(open, pos);
        if (start < 0 || start + open.length > pos) { continue; }
        var end = text.indexOf(close, pos);
        if (end < 0) { continue; }
        var r = editor.dom.createRng();
        r.setStart(node, start);
        r.setEnd(node, end + close.length);
        return { latex: text.slice(start + open.length, end), display: display, range: r };
      }
    } catch (e) { /* 忽略 */ }
    return null;
  }

  function openMath(editor) {
    var ui = buildMathUI();
    var selected = '';
    try { selected = editor.selection.getContent({ format: 'text' }) || ''; } catch (e) { selected = ''; }

    var m = selected.match(/^\s*(\\\(|\\\[)([\s\S]*?)(\\\)|\\\])\s*$/);
    var latex = '';
    var display = false;
    var replaceRange = null;

    if (m) {
      latex = m[2];
      display = (m[1] === '\\[');
    } else {
      var at = formulaAtCaret(editor);
      if (at) {
        latex = at.latex;
        display = at.display;
        replaceRange = at.range;
      }
    }

    ui.bookmark = null;
    try { ui.bookmark = editor.selection.getBookmark(2, true); } catch (e) { ui.bookmark = null; }
    ui.replaceRange = replaceRange;

    ui.tex.value = latex;
    if (ui.display) { ui.display.checked = display; }
    if (ui.inline) { ui.inline.checked = !display; }
    ui.wrap.hidden = false;
    ui.status.textContent = '';
    ui.updatePreview();

    setTimeout(function () {
      ui.tex.focus();
      if (latex) { ui.tex.select(); }
    }, 30);
  }

  function insertFormula() {
    if (!mathUI) { return; }
    var editor = mathUI.editor;
    if (!editor) { return; }
    var latex = (mathUI.tex.value || '').trim();
    if (!latex) {
      mathUI.status.textContent = '先写一点 LaTeX 再插入';
      mathUI.tex.focus();
      return;
    }
    var display = !!(mathUI.display && mathUI.display.checked);
    var open = display ? '\\[' : '\\(';
    var close = display ? '\\]' : '\\)';
    var text = open + latex + close;

    try {
      if (mathUI.replaceRange) {
        editor.selection.setRng(mathUI.replaceRange);
      } else if (mathUI.bookmark) {
        editor.selection.moveToBookmark(mathUI.bookmark);
      }
    } catch (e) { /* 选区失效就插到当前光标 */ }

    try {
      editor.selection.setContent(editor.dom.encode(text));
      editor.setDirty(true);
      editor.nodeChanged();
      editor.focus();
      toast('公式已插入', 'ok');
    } catch (e) {
      mathUI.status.textContent = '插入失败：' + ((e && e.message) || '未知错误');
      return;
    }
    closeMath();
  }

  /* ==========================================================================
   * 注音（Ruby）编辑器
   * ======================================================================== */

  var rubyUI = null;

  function buildRubyUI() {
    if (rubyUI) { return rubyUI; }

    var wrap = document.createElement('div');
    wrap.className = 'ybh-ruby-ed';
    wrap.hidden = true;
    wrap.innerHTML = ''
      + '<div class="ybh-ruby-ed__box" role="dialog" aria-modal="true" aria-label="注音编辑器">'
      + '  <div class="ybh-ruby-ed__head"><strong>注音 / Ruby</strong>'
      + '    <button type="button" class="ybh-ruby-ed__x" aria-label="关闭">×</button>'
      + '  </div>'
      + '  <div class="ybh-ruby-ed__body">'
      + '    <label class="ybh-ruby-ed__row"><span>汉字</span><input type="text" data-field="base" placeholder="要注音的汉字 / 词语"></label>'
      + '    <label class="ybh-ruby-ed__row"><span>读音</span><input type="text" data-field="rt" placeholder="拼音 / 假名"></label>'
      + '    <label class="ybh-ruby-ed__check"><input type="checkbox" data-field="perchar"> 逐字注音（读音用空格分隔，例如：hàn zì）</label>'
      + '    <div class="ybh-ruby-ed__preview" aria-live="polite"></div>'
      + '    <p class="ybh-ruby-ed__hint">选中文字会自动填入「汉字」；编辑已有注音时会直接替换。</p>'
      + '  </div>'
      + '  <div class="ybh-ruby-ed__foot">'
      + '    <span class="ybh-ruby-ed__status"></span>'
      + '    <button type="button" class="ybh-ruby-ed__btn is-danger" data-act="delete" hidden>删除注音</button>'
      + '    <button type="button" class="ybh-ruby-ed__btn" data-act="cancel">取消</button>'
      + '    <button type="button" class="ybh-ruby-ed__btn is-primary" data-act="insert">插入 / 更新</button>'
      + '  </div>'
      + '</div>';

    document.body.appendChild(wrap);

    var ui = {
      wrap: wrap,
      box: wrap.querySelector('.ybh-ruby-ed__box'),
      base: wrap.querySelector('[data-field="base"]'),
      rt: wrap.querySelector('[data-field="rt"]'),
      perChar: wrap.querySelector('[data-field="perchar"]'),
      preview: wrap.querySelector('.ybh-ruby-ed__preview'),
      status: wrap.querySelector('.ybh-ruby-ed__status'),
      del: wrap.querySelector('[data-act="delete"]'),
      liveRuby: null,
      bookmark: null,
      perCharTouched: false
    };

    function readingTokens() {
      return String(ui.rt.value || '').trim().split(/[\s,，、;；]+/).filter(Boolean);
    }

    function buildHtml() {
      var base = String(ui.base.value || '').trim();
      var rt = String(ui.rt.value || '').trim();
      if (!base || !rt) { return ''; }
      var per = !!(ui.perChar && ui.perChar.checked);
      var chars = Array.from(base);
      var parts = readingTokens();
      if (per && chars.length > 1 && parts.length === chars.length) {
        return chars.map(function (ch, i) {
          return '<ruby>' + esc(ch) + '<rt>' + esc(parts[i]) + '</rt></ruby>';
        }).join('');
      }
      return '<ruby>' + esc(base) + '<rt>' + esc(rt) + '</rt></ruby>';
    }

    function updatePreview() {
      var base = Array.from(String(ui.base.value || '').trim());
      var parts = readingTokens();
      if (ui.perChar && !ui.perCharTouched && !ui.liveRuby) {
        var wantPer = base.length > 1 && parts.length === base.length;
        if (ui.perChar.checked !== wantPer) { ui.perChar.checked = wantPer; }
      }
      var html = buildHtml();
      ui.preview.innerHTML = html || '<span class="ybh-ruby-ed__empty">输入汉字和读音后在这里预览</span>';
      if (ui.perChar && ui.perChar.checked && base.length > 1 && parts.length !== base.length) {
        ui.status.textContent = '字数与读音数量不一致，将按整条插入';
      } else {
        ui.status.textContent = '';
      }
    }

    ui.base.addEventListener('input', updatePreview);
    ui.rt.addEventListener('input', updatePreview);
    if (ui.perChar) {
      ui.perChar.addEventListener('change', function () {
        ui.perCharTouched = true;
        updatePreview();
      });
    }
    wrap.addEventListener('mousedown', function (e) {
      if (e.target === wrap) { closeRuby(); }
    });
    wrap.querySelector('.ybh-ruby-ed__x').addEventListener('click', closeRuby);
    wrap.querySelector('[data-act="cancel"]').addEventListener('click', closeRuby);
    wrap.querySelector('[data-act="insert"]').addEventListener('click', insertRuby);
    ui.del.addEventListener('click', deleteRuby);

    ui.updatePreview = updatePreview;
    ui.buildHtml = buildHtml;
    rubyUI = ui;
    return ui;
  }

  function closeRuby() {
    if (!rubyUI) { return; }
    rubyUI.wrap.hidden = true;
    rubyUI.liveRuby = null;
    rubyUI.bookmark = null;
  }

  function rubyParts(ruby) {
    var base = '';
    var rt = '';
    Array.prototype.forEach.call(ruby.childNodes || [], function (n) {
      if (n.nodeType === 1 && n.tagName === 'RT') { rt += n.textContent || ''; }
      else if (n.nodeType === 1 && n.tagName === 'RP') { /* 忽略 */ }
      else { base += n.textContent || ''; }
    });
    return { base: base.trim(), rt: rt.trim() };
  }

  function openRuby(editor) {
    var ui = buildRubyUI();
    var live = null;
    try { live = editor.dom.getParent(editor.selection.getNode(), 'ruby'); } catch (e) { live = null; }

    var selected = '';
    try { selected = editor.selection.getContent({ format: 'text' }) || ''; } catch (e) { selected = ''; }

    var base = '';
    var rt = '';
    if (live) {
      var parts = rubyParts(live);
      base = parts.base;
      rt = parts.rt;
    } else {
      base = selected.trim();
    }

    ui.liveRuby = live;
    ui.bookmark = null;
    try { ui.bookmark = editor.selection.getBookmark(2, true); } catch (e) { ui.bookmark = null; }

    ui.base.value = base;
    ui.rt.value = rt;
    var chars = Array.from(base);
    var tokens = rt.split(/[\s,，、;；]+/).filter(Boolean);
    ui.perCharTouched = false;
    if (ui.perChar) { ui.perChar.checked = false; }
    ui.del.hidden = !live;
    ui.wrap.hidden = false;
    ui.updatePreview();

    setTimeout(function () {
      if (rt) { ui.rt.focus(); ui.rt.select(); }
      else { ui.base.focus(); ui.base.select(); }
    }, 30);
  }

  function insertRuby() {
    var ui = rubyUI;
    if (!ui || !ui.editor) { return; }
    var editor = ui.editor;
    var html = ui.buildHtml();
    if (!html) {
      ui.status.textContent = '汉字和读音都要填';
      return;
    }

    try {
      if (ui.liveRuby && ui.liveRuby.parentNode) {
        var tmp = document.createElement('div');
        tmp.innerHTML = html;
        var parent = ui.liveRuby.parentNode;
        while (tmp.firstChild) { parent.insertBefore(tmp.firstChild, ui.liveRuby); }
        parent.removeChild(ui.liveRuby);
      } else {
        if (ui.bookmark) {
          try { editor.selection.moveToBookmark(ui.bookmark); } catch (e) { /* 忽略 */ }
        }
        editor.selection.setContent(html);
      }
      editor.setDirty(true);
      editor.nodeChanged();
      editor.focus();
      toast('注音已写入', 'ok');
    } catch (e) {
      ui.status.textContent = '写入失败：' + ((e && e.message) || '未知错误');
      return;
    }
    closeRuby();
  }

  function deleteRuby() {
    var ui = rubyUI;
    if (!ui || !ui.liveRuby || !ui.liveRuby.parentNode) { return; }
    var base = rubyParts(ui.liveRuby).base;
    var textNode = document.createTextNode(base);
    ui.liveRuby.parentNode.replaceChild(textNode, ui.liveRuby);
    try {
      ui.editor.setDirty(true);
      ui.editor.nodeChanged();
      ui.editor.focus();
    } catch (e) { /* 忽略 */ }
    toast('已删除注音', 'ok');
    closeRuby();
  }

  /* ==========================================================================
   * 插件注册
   * ======================================================================== */

  if (window.YBH_FE) {
    window.ybhTypesetStudio=function(el){
      ensureMathJax(function(ok){ if(ok)window.MathJax.typesetPromise([el]).catch(function(){}); });
    };
  }
  tinymce.PluginManager.add('ybh_admin_tools', function (editor) {
    addBtn(editor, 'ybh_math', {
      icon: 'dashicon dashicons-calculator',
      tooltip: '公式（可视化编辑 + 实时预览）',
      action: function () {
        openMath(editor);
        if (mathUI) { mathUI.editor = editor; }
      }
    });

    addBtn(editor, 'ybh_ruby', {
      icon: 'dashicon dashicons-translation',
      tooltip: '注音（支持逐字注音、编辑已有注音）',
      action: function () {
        openRuby(editor);
        if (rubyUI) { rubyUI.editor = editor; }
      }
    });
  });
})();
