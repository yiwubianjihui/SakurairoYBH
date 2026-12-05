/**
 * YBH · 前台编辑器控制器（T89 · TinyMCE 版）
 *
 * ===================================================================
 * 与第一版（WangEditor）的区别
 * ===================================================================
 *   编辑器本体换成 WordPress 内核 TinyMCE（见 inc/ybh/frontend-editor-mce.php），
 *   这里只负责「编辑器外壳」：
 *
 *     · 保存 / 首次保存后换地址栏 / 空行提示与一键清理；
 *     · 标签搜索与新建、分类单选、源语言切换；
 *     · 脏标记与 beforeunload；
 *     · 查找替换（工具栏按钮 + Ctrl+F / Ctrl+H）；
 *     · 源码视图（工具栏「源码」按钮）；
 *     · 字数统计、暗色适配、pjax 清理。
 *
 *   脚注 / 上下标 / 首行缩进 / 查找按钮由后台同一个 TinyMCE 插件
 *   （js/ybh-editor.js）注册；注音 / 代码 / 公式 / 源码由
 *   js/ybh-editor-mce-extra.js 注册。它们都通过 window.YBH_Editor
 *   调用本文件的保存、查找、源码与 toast。
 *
 * ===================================================================
 * 为什么不用 pjax 重进写作页
 * ===================================================================
 *   TinyMCE 的初始化脚本是 WordPress 在 wp_footer 里内联打印的，pjax 换页
 *   不会重跑它。所以写作页里的所有链接都会被打上 `data-no-pjax`，离开时走
 *   整页导航；同时保留 pjax:complete 的清理，防止从别处意外切走时留下
 *   一个活着的编辑器实例（它会让 beforeunload 一直弹）。
 */
(function () {
  'use strict';

  var cfg = window.YBH_FE || {};
  var EDITOR_ID = cfg.editorId || 'ybh_fe_body';

  var ed = null;
  var booting = false;
  var busy = false;
  var dirty = false;
  var suppressDirty = true;
  var postId = 0;

  var rootEl, hostEl, statusEl, titleEl, langEl, tagsEl, catsEl;
  var btnDraft, btnSubmit, linkView, blankBox, blankText, blankBtn, countEl;
  var sideBtn;

  var findPanel = null;
  var sourceModal = null;
  var lastFind = '';
  var revision = 0;
  var countTimer = 0;

  /* -----------------------------------------------------------------------
   * 基础
   * --------------------------------------------------------------------- */

  function setStatus(text, kind) {
    if (!statusEl) { return; }
    statusEl.textContent = text || '';
    statusEl.setAttribute('data-kind', kind || 'idle');
  }

  function onBeforeUnload(e) {
    if (!dirty || !hostEl || !document.body.contains(hostEl)) {
      window.removeEventListener('beforeunload', onBeforeUnload);
      return undefined;
    }
    e.preventDefault();
    e.returnValue = '';
    return '';
  }

  function markDirty(v) {
    if (v === dirty) { return; }
    dirty = v;
    if (dirty) {
      window.addEventListener('beforeunload', onBeforeUnload);
    } else {
      window.removeEventListener('beforeunload', onBeforeUnload);
    }
  }

  function currentHtml() {
    try {
      return ed ? ed.getContent() : '';
    } catch (e) {
      return '';
    }
  }

  function updateCount() {
    if (!countEl) { return; }
    var text = '';
    try { text = ed.getContent({ format: 'text' }); } catch (e) { text = ''; }
    text = String(text).replace(/\u00a0/g, ' ').replace(/[\s\u200b\ufeff]/g, '');
    countEl.textContent = text ? ('字数：' + text.length) : '';
  }

  /** 把文章语言同步到 iframe 的 <body lang> 与字体 class */
  function applyLang(value) {
    if (!ed) { return; }
    var body;
    try { body = ed.getBody(); } catch (e) { return; }
    if (!body) { return; }

    var v = String(value || '');
    if (v) {
      body.setAttribute('lang', v);
    } else {
      body.removeAttribute('lang');
    }

    var cls = 'ybh-lang-' + v.toLowerCase().replace(/-/g, '');
    var keep = String(body.className || '')
      .split(/\s+/)
      .filter(function (c) { return c && c.indexOf('ybh-lang-') !== 0; });
    if (v) { keep.push(cls); }
    body.className = keep.join(' ').trim();
  }

  /** 让媒体库知道「附件属于哪篇文章」（新建时 0，首次保存后更新） */
  function syncMediaPostId() {
    try {
      if (window.wp && wp.media && wp.media.view && wp.media.view.settings
        && wp.media.view.settings.post) {
        wp.media.view.settings.post.id = postId;
      }
    } catch (e) { /* 媒体库不可用时忽略 */ }
  }

  /** 暗色：TinyMCE 在 iframe 里，主题的 body.dark 传不进去，手动同步 */
  function applyDark() {
    if (!ed) { return; }
    var dark = document.body.classList.contains('dark');
    try {
      var body = ed.getBody();
      if (body) { body.classList.toggle('ybh-fe-dark', dark); }
    } catch (e) { /* 忽略 */ }
    var wrap = document.getElementById('wp-' + EDITOR_ID + '-wrap');
    if (wrap) { wrap.classList.toggle('ybh-fe-dark', dark); }
  }

  /* -----------------------------------------------------------------------
   * 启动：等 TinyMCE 实例就绪
   * --------------------------------------------------------------------- */

  function findEditor() {
    if (typeof window.tinymce === 'undefined') { return null; }
    var instance = null;
    try { instance = window.tinymce.get(EDITOR_ID); } catch (e) { instance = null; }
    if (instance && instance.initialized) { return instance; }
    return null;
  }

  function boot(tries) {
    hostEl = document.getElementById('ybh-fe-editor');
    if (!statusEl) { statusEl = document.getElementById('ybh-fe-status'); }
    if (!hostEl || !cfg.ajaxUrl) { return; }
    if (hostEl.getAttribute('data-ybh-fe-init') === '1') { return; }

    var instance = findEditor();
    if (instance) {
      start(instance);
      return;
    }

    if (typeof window.tinymce === 'undefined') {
      if (tries > 0) {
        setTimeout(function () { boot(tries - 1); }, 150);
      } else {
        setStatus('编辑器脚本没加载成功，请刷新页面重试。', 'err');
      }
      return;
    }

    var pending = null;
    try { pending = window.tinymce.get(EDITOR_ID); } catch (e) { pending = null; }
    if (pending) {
      pending.on('init', function () { start(pending); });
      return;
    }

    if (!window.__ybhFeAddEditorBound) {
      window.__ybhFeAddEditorBound = true;
      window.tinymce.on('AddEditor', function (evt) {
        var editor = evt && evt.editor;
        if (!editor || editor.id !== EDITOR_ID) { return; }
        editor.on('init', function () { start(editor); });
      });
    }

    if (tries > 0) {
      setTimeout(function () { boot(tries - 1); }, 150);
    } else {
      setStatus('编辑器初始化超时，请刷新页面重试。', 'err');
    }
  }

  function start(editor) {
    if (!editor || booting) { return; }
    hostEl = document.getElementById('ybh-fe-editor');
    if (!hostEl || hostEl.getAttribute('data-ybh-fe-init') === '1') { return; }
    booting = true;
    hostEl.setAttribute('data-ybh-fe-init', '1');

    ed = editor;
    postId = parseInt(hostEl.getAttribute('data-post') || '0', 10)
      || parseInt(cfg.postId || '0', 10) || 0;
    syncMediaPostId();

    statusEl = document.getElementById('ybh-fe-status');
    titleEl = document.getElementById('ybh-fe-title');
    langEl = document.getElementById('ybh-fe-lang');
    tagsEl = document.getElementById('ybh-fe-tags');
    catsEl = document.getElementById('ybh-fe-cats');
    btnDraft = document.getElementById('ybh-fe-save-draft');
    btnSubmit = document.getElementById('ybh-fe-submit');
    linkView = document.getElementById('ybh-fe-view');
    blankBox = document.getElementById('ybh-fe-blank');
    blankText = document.getElementById('ybh-fe-blank-text');
    blankBtn = document.getElementById('ybh-fe-blank-clean');
    countEl = document.getElementById('ybh-fe-count');
    sideBtn = document.getElementById('ybh-fe-side-toggle');
    rootEl = document.querySelector('.ybh-fe');

    window.wpActiveEditor = EDITOR_ID;
    ed.on('focus', function () { window.wpActiveEditor = EDITOR_ID; });

    /* 初始状态：等 TinyMCE 把初始 HTML 写完，再开始计脏 */
    suppressDirty = true;
    applyLang(hostEl.getAttribute('data-lang') || (langEl ? langEl.value : ''));
    applyDark();
    updateCount();
    setTimeout(function () {
      suppressDirty = false;
      markDirty(false);
    }, 450);

    /* ---------- 宿主 API：供 TinyMCE 插件（脚注/查找/源码/缩进）调用 ---------- */
    window.YBH_Editor = {
      save: function () { save('draft'); },
      openFindReplace: openFindReplace,
      openSource: openSource,
      toast: function (msg, kind) { setStatus(msg, kind || 'ok'); }
    };

    /* ---------- 编辑器事件 ---------- */
    function scheduleCount() {
      clearTimeout(countTimer);
      countTimer = setTimeout(updateCount, 160);
    }

    ed.on('change', function () {
      if (suppressDirty) { return; }
      revision++;
      markDirty(true);
      setStatus('有未保存的改动', 'warn');
      scheduleCount();
    });
    ed.on('keyup', scheduleCount);
    ed.on('SetContent', scheduleCount);

    /* Ctrl+S：iframe 内的按键由 js/ybh-editor.js 转发到宿主；
       外层文档（标题框、侧栏）再补一层。 */
    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.keyCode === 83)) {
        e.preventDefault();
        save('draft');
      }
    }, true);

    /* ---------- 按钮 ---------- */
    if (btnDraft) { btnDraft.addEventListener('click', function () { save('draft'); }); }
    if (blankBtn) { blankBtn.addEventListener('click', function () { save('draft', true); }); }
    if (btnSubmit) {
      btnSubmit.addEventListener('click', function () {
        save(btnSubmit.getAttribute('data-status') || 'pending');
      });
    }
    if (titleEl) { titleEl.addEventListener('input', function () { markDirty(true); }); }
    if (catsEl) { catsEl.addEventListener('change', function () { markDirty(true); }); }

    /* ---------- 语言切换：立刻改编辑区字形 ---------- */
    if (langEl) {
      langEl.addEventListener('change', function () {
        markDirty(true);
        applyLang(langEl.value);
        setStatus(langEl.value
          ? ('已切换为 ' + langEl.options[langEl.selectedIndex].text + '（保存后生效）')
          : '已切回跟随站点（保存后生效）', 'warn');
      });
    }

    initTags();
    initFormats();
    initSideToggle();
    initDarkWatcher();
    markNoPjax();

    setStatus((cfg.i18n && cfg.i18n.ready) || '就绪：写好后点「保存草稿」或「提交审核」', 'idle');
    booting = false;
  }

  /* -----------------------------------------------------------------------
   * 投稿形式（文字 / 音乐 / 绘画）
   * --------------------------------------------------------------------- */

  function currentFormat() {
    var el = document.querySelector('input[name="ybh_format"]:checked');
    var v = el ? el.value : 'text';
    return ['text', 'music', 'drawing'].indexOf(v) >= 0 ? v : 'text';
  }

  function mediaId(id) {
    var el = document.getElementById(id);
    var v = el ? parseInt(el.value, 10) : 0;
    return isFinite(v) && v > 0 ? v : 0;
  }

  function initFormats() {
    var radios = document.querySelectorAll('input[name="ybh_format"]');
    if (!radios.length) { return; }

    var musicBox = document.getElementById('ybh-fe-media-music');
    var drawingBox = document.getElementById('ybh-fe-media-drawing');
    var audioIdEl = document.getElementById('ybh-fe-audio-id');
    var drawingIdEl = document.getElementById('ybh-fe-drawing-id');
    var audioPreview = document.getElementById('ybh-fe-audio-preview');
    var drawingPreview = document.getElementById('ybh-fe-drawing-preview');
    var audioName = document.getElementById('ybh-fe-audio-name');
    var drawingName = document.getElementById('ybh-fe-drawing-name');
    var audioClear = document.getElementById('ybh-fe-clear-audio');
    var drawingClear = document.getElementById('ybh-fe-clear-drawing');
    var pickAudio = document.getElementById('ybh-fe-pick-audio');
    var pickDrawing = document.getElementById('ybh-fe-pick-drawing');

    function applyFormat() {
      var fmt = currentFormat();
      if (musicBox) { musicBox.hidden = fmt !== 'music'; }
      if (drawingBox) { drawingBox.hidden = fmt !== 'drawing'; }
    }

    function pickMedia(kind) {
      if (typeof window.wp === 'undefined' || typeof window.wp.media !== 'function') {
        setStatus('媒体库还没有加载好，请刷新页面重试。', 'err');
        return;
      }
      if (!cfg.canUpload) {
        setStatus('当前账号没有上传权限，暂时不能选择媒体。', 'err');
        return;
      }
      var isAudio = kind === 'audio';
      var library = { type: kind };
      if (!cfg.canEditOthersMedia && cfg.userId) {
        library.author = cfg.userId;
      }
      var frame = window.wp.media({
        title: isAudio ? '选择音乐' : '选择绘画作品',
        button: { text: isAudio ? '使用这个音频' : '使用这张图片' },
        library: library,
        multiple: false
      });
      frame.on('select', function () {
        var selection = frame.state().get('selection');
        var att = selection && selection.first();
        if (!att) { return; }
        var data = att.toJSON();
        if (!data || !data.url) {
          setStatus('没有拿到媒体地址，请换一个文件试试。', 'err');
          return;
        }
        if (isAudio) {
          if (audioIdEl) { audioIdEl.value = String(data.id || ''); }
          if (musicBox) { musicBox.setAttribute('data-url', data.url); }
          if (audioPreview) {
            audioPreview.src = data.url;
            audioPreview.hidden = false;
            try { audioPreview.load(); } catch (e) {}
          }
          if (audioName) { audioName.textContent = data.filename || data.title || ''; }
          if (audioClear) { audioClear.hidden = false; }
          setStatus('已选择音频：' + (data.title || data.filename || ''), 'ok');
        } else {
          var url = (data.sizes && data.sizes.large && data.sizes.large.url) || data.url;
          if (drawingIdEl) { drawingIdEl.value = String(data.id || ''); }
          if (drawingBox) { drawingBox.setAttribute('data-url', url); }
          if (drawingPreview) { drawingPreview.src = url; drawingPreview.hidden = false; }
          if (drawingName) { drawingName.textContent = data.filename || data.title || ''; }
          if (drawingClear) { drawingClear.hidden = false; }
          setStatus('已选择绘画作品：' + (data.title || data.filename || ''), 'ok');
        }
        markDirty(true);
        applyFormat();
      });
      frame.open();
    }

    Array.prototype.forEach.call(radios, function (radio) {
      radio.addEventListener('change', function () {
        if (!radio.checked) { return; }
        markDirty(true);
        applyFormat();
        var label = radio.parentNode ? radio.parentNode.textContent.trim() : radio.value;
        setStatus('投稿形式：' + label + '（保存后生效）', 'warn');
      });
    });

    if (pickAudio) {
      pickAudio.addEventListener('click', function () { pickMedia('audio'); });
    }
    if (pickDrawing) {
      pickDrawing.addEventListener('click', function () { pickMedia('image'); });
    }

    if (audioClear) {
      audioClear.addEventListener('click', function () {
        if (audioIdEl) { audioIdEl.value = '0'; }
        if (musicBox) { musicBox.setAttribute('data-url', ''); }
        if (audioPreview) {
          try { audioPreview.pause(); } catch (e) {}
          audioPreview.removeAttribute('src');
          audioPreview.hidden = true;
          try { audioPreview.load(); } catch (e) {}
        }
        if (audioName) { audioName.textContent = ''; }
        audioClear.hidden = true;
        markDirty(true);
        setStatus('已移除音频', 'warn');
      });
    }
    if (drawingClear) {
      drawingClear.addEventListener('click', function () {
        if (drawingIdEl) { drawingIdEl.value = '0'; }
        if (drawingBox) { drawingBox.setAttribute('data-url', ''); }
        if (drawingPreview) {
          drawingPreview.removeAttribute('src');
          drawingPreview.hidden = true;
        }
        if (drawingName) { drawingName.textContent = ''; }
        drawingClear.hidden = true;
        markDirty(true);
        setStatus('已移除绘画作品', 'warn');
      });
    }

    applyFormat();
  }

  /* -----------------------------------------------------------------------
   * 保存
   * --------------------------------------------------------------------- */

  function save(status, clean) {
    if (busy || !ed) { return; }

    var format = currentFormat();
    var audioId = mediaId('ybh-fe-audio-id');
    var drawingId = mediaId('ybh-fe-drawing-id');
    if (format === 'music' && !audioId) {
      setStatus('音乐投稿要先选择音频文件。', 'err');
      return;
    }
    if (format === 'drawing' && !drawingId) {
      setStatus('绘画投稿要先选择作品图片。', 'err');
      return;
    }

    busy = true;
    setStatus('正在保存……', 'busy');

    var data = new FormData();
    data.append('action', cfg.saveAction);
    data.append('nonce', cfg.saveNonce);
    data.append('post_id', String(postId));
    data.append('status', status || 'draft');
    if (clean) { data.append('ybh_clean', '1'); }
    data.append('post_title', titleEl ? titleEl.value : '');
    data.append('post_content', currentHtml());
    if (langEl) { data.append('ybh_lang', langEl.value); }
    if (tagsEl) { data.append('ybh_tags', tagsEl.value); }
    data.append('ybh_format', format);
    if (audioId) { data.append('ybh_audio_id', String(audioId)); }
    if (drawingId) { data.append('ybh_drawing_id', String(drawingId)); }

    var cats = selectedCats();
    if (cats.length) { data.append('ybh_cats', cats[0]); }

    var sentRevision = revision;

    fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body: data
    }).then(function (r) {
      return r.text().then(function (t) {
        var json = null;
        try { json = JSON.parse(t); } catch (e) { json = null; }
        if (!json) {
          throw new Error(r.ok ? '服务器返回了无法识别的内容' : ('保存失败（HTTP ' + r.status + '）'));
        }
        return json;
      });
    }).then(function (res) {
      busy = false;
      if (!res || !res.success) {
        setStatus((res && res.data && res.data.message) || '保存失败，请重试。', 'err');
        return;
      }

      var d = res.data || {};

      if (d.id && !postId) {
        postId = parseInt(d.id, 10) || 0;
        if (hostEl) { hostEl.setAttribute('data-post', String(postId)); }
        syncMediaPostId();
        if (d.editUrl && window.history && window.history.replaceState) {
          try { window.history.replaceState(null, '', d.editUrl); } catch (e) { /* 忽略 */ }
        }
      }
      if (linkView && d.viewUrl) {
        linkView.href = d.viewUrl;
        linkView.hidden = false;
      }

      if (revision === sentRevision) {
        markDirty(false);
        setStatus(d.message || '已保存', 'ok');
      } else {
        // 保存请求期间又有新输入：不能把脏标记清掉，否则会静默丢改动
        markDirty(true);
        setStatus((d.message || '已保存') + '；保存期间又有新改动，请再保存一次。', 'warn');
      }

      if (typeof d.blank_count === 'number') { showBlankNotice(d.blank_count); }
      if (d.cleaned > 0) {
        if (d.html) { replaceHtml(d.html); }
        showBlankNotice(0);
      }
    }).catch(function (err) {
      busy = false;
      setStatus((err && err.message) ? err.message : '网络异常，没保存上。内容还在页面上，请重试。', 'err');
    });
  }

  function selectedCats() {
    if (!catsEl) { return []; }
    var out = [];
    [].forEach.call(catsEl.querySelectorAll('input[name="ybh_cats"]:checked'), function (i) {
      if (i.value) { out.push(i.value); }
    });
    return out;
  }

  /** 用服务端清理后的正文写回编辑面（不触发未保存标记） */
  function replaceHtml(html) {
    if (!ed || !html) { return; }
    suppressDirty = true;
    try {
      if (ed.undoManager && typeof ed.undoManager.ignore === 'function') {
        ed.undoManager.ignore(function () { ed.setContent(html); });
      } else {
        ed.setContent(html);
      }
    } catch (e) { /* 写不回去时至少库里已经清理过了 */ }
    setTimeout(function () {
      suppressDirty = false;
      markDirty(false);
      updateCount();
    }, 400);
  }

  /** 多余空行提示（保存后由服务端的 blank_count 驱动；不自动改内容） */
  function showBlankNotice(count) {
    if (!blankBox) { return; }
    count = parseInt(count, 10) || 0;
    if (count > 0) {
      if (blankText) {
        blankText.textContent = '检测到 ' + count + ' 处多余空行（被两个正文段落包夹的空段，'
          + '通常是保存链路带进来的，不是你敲的）。连续空档与脚注、代码块内部不受影响。';
      }
      blankBox.hidden = false;
    } else {
      blankBox.hidden = true;
    }
  }

  /* -----------------------------------------------------------------------
   * 标签（搜索 / 新建 / 胶囊）
   * --------------------------------------------------------------------- */

  function parseTags(v) {
    return String(v || '').split(/[,，、;；]+/).map(function (s) { return s.trim(); }).filter(Boolean);
  }

  function initTags() {
    var hidden = document.getElementById('ybh-fe-tags');
    var vis = document.getElementById('ybh-fe-tag-input');
    var box = document.getElementById('ybh-fe-tags-box');
    var list = document.getElementById('ybh-fe-tag-list');
    if (!hidden || !vis || !box || !list || box.getAttribute('data-tags-init') === '1') { return; }
    box.setAttribute('data-tags-init', '1');

    var tags = parseTags(hidden.value);
    var timer = 0;

    function sync() {
      hidden.value = tags.join('，');
      render();
      markDirty(true);
    }

    function render() {
      [].slice.call(box.querySelectorAll('.ybh-fe__tag')).forEach(function (ch) {
        if (ch.parentNode) { ch.parentNode.removeChild(ch); }
      });
      tags.forEach(function (t, idx) {
        var chip = document.createElement('span');
        chip.className = 'ybh-fe__tag';
        var label = document.createElement('span');
        label.textContent = t;
        chip.appendChild(label);
        var x = document.createElement('button');
        x.type = 'button';
        x.textContent = '×';
        x.setAttribute('aria-label', '移除标签 ' + t);
        x.addEventListener('click', function () { tags.splice(idx, 1); sync(); });
        chip.appendChild(x);
        box.insertBefore(chip, vis);
      });
    }

    function addTag(t) {
      t = (t || '').trim();
      if (!t) { return; }
      if (tags.length >= 20) { setStatus('标签最多 20 个。', 'warn'); return; }
      if (tags.indexOf(t) === -1) { tags.push(t); sync(); }
    }

    function showSuggestions(names, q) {
      list.textContent = '';
      var qNorm = (q || '').trim();
      var hasExact = names.some(function (n) { return n === qNorm; });
      if (!names.length && !qNorm) { list.hidden = true; return; }
      names.forEach(function (n) {
        var li = document.createElement('li');
        li.textContent = n;
        li.addEventListener('mousedown', function (e) {
          e.preventDefault();
          addTag(n);
          vis.value = '';
          list.hidden = true;
        });
        list.appendChild(li);
      });
      if (qNorm && !hasExact) {
        var li = document.createElement('li');
        li.className = 'is-new';
        li.textContent = '＋ 新建「' + qNorm + '」';
        li.addEventListener('mousedown', function (e) {
          e.preventDefault();
          addTag(qNorm);
          vis.value = '';
          list.hidden = true;
        });
        list.appendChild(li);
      }
      list.hidden = false;
    }

    function search(q) {
      var base = cfg.restTags || '/wp-json/wp/v2/tags';
      fetch(base + '?search=' + encodeURIComponent(q) + '&per_page=8', { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (arr) {
          showSuggestions((Array.isArray(arr) ? arr : []).map(function (x) { return x.name; }), q);
        })
        .catch(function () { list.hidden = true; });
    }

    vis.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ',' || e.key === '，') {
        e.preventDefault();
        addTag(vis.value);
        vis.value = '';
        list.hidden = true;
      } else if (e.key === 'Backspace' && vis.value === '' && tags.length) {
        tags.pop();
        sync();
      }
    });
    vis.addEventListener('input', function () {
      var q = vis.value.trim();
      clearTimeout(timer);
      if (!q) { list.hidden = true; return; }
      timer = setTimeout(function () { search(q); }, 220);
    });
    document.addEventListener('click', function (e) {
      if (list.hidden) { return; }
      if (!box.contains(e.target)) { list.hidden = true; }
    });

    render();
  }

  /* -----------------------------------------------------------------------
   * 选项栏折叠（状态记在 localStorage）
   * --------------------------------------------------------------------- */

  function initSideToggle() {
    var root = document.querySelector('.ybh-fe');
    var btn = document.getElementById('ybh-fe-side-toggle');
    if (!root || !btn) { return; }

    var KEY = 'ybh_fe_side_collapsed';
    var collapsed = false;
    try { collapsed = localStorage.getItem(KEY) === '1'; } catch (e) {}

    function apply() {
      root.classList.toggle('is-side-collapsed', collapsed);
      btn.textContent = collapsed ? '显示选项栏' : '收起选项栏';
      btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    }

    if (btn.getAttribute('data-side-init') !== '1') {
      btn.setAttribute('data-side-init', '1');
      btn.addEventListener('click', function () {
        collapsed = !collapsed;
        try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) {}
        apply();
      });
    }
    apply();
  }

  function initDarkWatcher() {
    document.addEventListener('darkmode', function () { setTimeout(applyDark, 0); });
    if (window.MutationObserver) {
      try {
        new MutationObserver(applyDark).observe(document.body, { attributes: true, attributeFilter: ['class'] });
      } catch (e) { /* 忽略 */ }
    }
  }

  /* -----------------------------------------------------------------------
   * 查找 / 替换
   * --------------------------------------------------------------------- */

  function textMap() {
    var body = ed.getBody();
    var walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT, {
      acceptNode: function (node) {
        var p = node.parentNode;
        if (p && /^(SCRIPT|STYLE|NOSCRIPT)$/i.test(p.nodeName)) {
          return NodeFilter.FILTER_REJECT;
        }
        return NodeFilter.FILTER_ACCEPT;
      }
    }, false);

    var nodes = [];
    var text = '';
    var n;
    while ((n = walker.nextNode())) {
      var v = n.nodeValue || '';
      if (!v) { continue; }
      nodes.push({ node: n, start: text.length, end: text.length + v.length });
      text += v;
    }
    return { text: text, nodes: nodes };
  }

  function posAt(map, index) {
    if (!map.nodes.length) { return null; }
    if (index <= 0) { return { node: map.nodes[0].node, offset: 0 }; }
    for (var i = 0; i < map.nodes.length; i++) {
      var item = map.nodes[i];
      if (index <= item.end) {
        return {
          node: item.node,
          offset: Math.max(0, Math.min(index - item.start, item.node.nodeValue.length))
        };
      }
    }
    var last = map.nodes[map.nodes.length - 1];
    return { node: last.node, offset: last.node.nodeValue.length };
  }

  function caretIndex(map) {
    var rng;
    try { rng = ed.selection.getRng(); } catch (e) { return 0; }
    if (!rng || !rng.startContainer) { return 0; }
    for (var i = 0; i < map.nodes.length; i++) {
      if (map.nodes[i].node === rng.startContainer) {
        return map.nodes[i].start + rng.startOffset;
      }
    }
    return 0;
  }

  function selectRange(map, start, end) {
    var a = posAt(map, start);
    var b = posAt(map, end);
    if (!a || !b) { return false; }
    var rng = ed.getDoc().createRange();
    rng.setStart(a.node, a.offset);
    rng.setEnd(b.node, b.offset);
    ed.selection.setRng(rng);
    try {
      var host = a.node.parentNode;
      if (host && host.scrollIntoView) {
        host.scrollIntoView({ block: 'center', inline: 'nearest' });
      }
    } catch (e) { /* 忽略：滚动只是便利 */ }
    return true;
  }

  function findNext(query, backwards) {
    if (!ed || !query) { return false; }
    var map = textMap();
    if (!map.text) { return false; }

    var from = caretIndex(map);
    var selected = '';
    try { selected = ed.selection.getContent({ format: 'text' }) || ''; } catch (e) { selected = ''; }
    if (selected === query) {
      from += backwards ? 0 : selected.length;
    }

    var idx;
    if (backwards) {
      idx = map.text.lastIndexOf(query, Math.max(0, from - 1));
      if (idx < 0) { idx = map.text.lastIndexOf(query); }
    } else {
      idx = map.text.indexOf(query, Math.max(0, from));
      if (idx < 0) { idx = map.text.indexOf(query); }
    }
    if (idx < 0) { return false; }

    selectRange(map, idx, idx + query.length);
    return true;
  }

  function replaceCurrent(query, replacement) {
    if (!ed || !query) { return false; }
    var selected = '';
    try { selected = ed.selection.getContent({ format: 'text' }) || ''; } catch (e) { selected = ''; }
    if (selected !== query) {
      if (!findNext(query, false)) { return false; }
    }
    ed.selection.setContent(ed.dom.encode(replacement || ''));
    ed.nodeChanged();
    findNext(query, false);
    return true;
  }

  function replaceAll(query, replacement) {
    if (!ed || !query) { return 0; }
    var map = textMap();
    var positions = [];
    var idx = map.text.indexOf(query);
    while (idx >= 0) {
      positions.push(idx);
      idx = map.text.indexOf(query, idx + query.length);
    }
    if (!positions.length) { return 0; }

    var doc = ed.getDoc();
    for (var i = positions.length - 1; i >= 0; i--) {
      var a = posAt(map, positions[i]);
      var b = posAt(map, positions[i] + query.length);
      if (!a || !b) { continue; }
      var rng = doc.createRange();
      rng.setStart(a.node, a.offset);
      rng.setEnd(b.node, b.offset);
      rng.deleteContents();
      rng.insertNode(doc.createTextNode(replacement || ''));
    }
    ed.nodeChanged();
    return positions.length;
  }

  function buildFindPanel() {
    if (findPanel) { return findPanel; }

    var wrap = document.createElement('div');
    wrap.className = 'ybh-fe-fr';
    wrap.hidden = true;
    wrap.innerHTML = ''
      + '<div class="ybh-fe-fr__head"><strong>查找 / 替换</strong>'
      + '<button type="button" class="ybh-fe-fr__close" aria-label="关闭">×</button></div>'
      + '<label class="ybh-fe-fr__row">查找<input type="text" class="ybh-fe-fr__input" data-fr="find" /></label>'
      + '<label class="ybh-fe-fr__row" data-fr="replace-row" hidden>替换为<input type="text" class="ybh-fe-fr__input" data-fr="replace" /></label>'
      + '<div class="ybh-fe-fr__acts">'
      + '<button type="button" data-fr="prev">上一个</button>'
      + '<button type="button" data-fr="next">下一个</button>'
      + '<button type="button" data-fr="replace" hidden>替换</button>'
      + '<button type="button" data-fr="all" hidden>全部替换</button>'
      + '</div>'
      + '<p class="ybh-fe-fr__status" data-fr="status" aria-live="polite"></p>';

    (rootEl || document.body).appendChild(wrap);

    var findInput = wrap.querySelector('[data-fr="find"]');
    var replaceInput = wrap.querySelector('[data-fr="replace"]');
    var status = wrap.querySelector('[data-fr="status"]');
    var replaceRow = wrap.querySelector('[data-fr="replace-row"]');
    var btnReplace = wrap.querySelector('[data-fr="replace"]');
    var btnAll = wrap.querySelector('[data-fr="all"]');

    function say(text) { if (status) { status.textContent = text || ''; } }

    wrap.querySelector('.ybh-fe-fr__close').addEventListener('click', function () {
      wrap.hidden = true;
      if (ed) { ed.focus(); }
    });

    wrap.querySelector('[data-fr="next"]').addEventListener('click', function () {
      var q = findInput.value;
      if (!q) { say('先输入要查找的文字'); return; }
      lastFind = q;
      say(findNext(q, false) ? ('已定位「' + q + '」') : ('没有找到「' + q + '」'));
    });
    wrap.querySelector('[data-fr="prev"]').addEventListener('click', function () {
      var q = findInput.value;
      if (!q) { say('先输入要查找的文字'); return; }
      lastFind = q;
      say(findNext(q, true) ? ('已定位「' + q + '」') : ('没有找到「' + q + '」'));
    });
    btnReplace.addEventListener('click', function () {
      var q = findInput.value;
      if (!q) { say('先输入要查找的文字'); return; }
      var ok = replaceCurrent(q, replaceInput.value);
      say(ok ? '已替换 1 处' : ('没有找到「' + q + '」'));
    });
    btnAll.addEventListener('click', function () {
      var q = findInput.value;
      if (!q) { say('先输入要查找的文字'); return; }
      var n = replaceAll(q, replaceInput.value);
      say(n ? ('已替换 ' + n + ' 处') : ('没有找到「' + q + '」'));
      updateCount();
    });

    findInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        var q = findInput.value;
        if (!q) { return; }
        var ok = findNext(q, e.shiftKey);
        say(ok ? ('已定位「' + q + '」') : ('没有找到「' + q + '」'));
      }
    });
    replaceInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        btnReplace.click();
      }
    });
    wrap.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        wrap.hidden = true;
        if (ed) { ed.focus(); }
      }
    });

    findPanel = {
      wrap: wrap,
      find: findInput,
      replace: replaceInput,
      replaceRow: replaceRow,
      btnReplace: btnReplace,
      btnAll: btnAll,
      say: say
    };
    return findPanel;
  }

  function openFindReplace(withReplace) {
    var panel = buildFindPanel();
    if (!panel || !ed) { return; }

    // 前台直接给出「查找 + 替换」完整面板：按钮叫「查找」，
    // 但替换行一直可见，作者不用先知道 Ctrl+H 才能发现替换。
    panel.replaceRow.hidden = false;
    panel.btnReplace.hidden = false;
    panel.btnAll.hidden = false;
    panel.wrap.hidden = false;
    panel.say('');

    if (withReplace) {
      setTimeout(function () { panel.replace.focus(); }, 30);
    }

    var selected = '';
    try { selected = ed.selection.getContent({ format: 'text' }) || ''; } catch (e) { selected = ''; }
    selected = selected.trim();
    if (selected && selected.length <= 60) {
      panel.find.value = selected;
    } else if (!panel.find.value && lastFind) {
      panel.find.value = lastFind;
    }
    panel.find.focus();
    panel.find.select();
  }

  /* -----------------------------------------------------------------------
   * 源码视图
   * --------------------------------------------------------------------- */

  function buildSourceModal() {
    if (sourceModal) { return sourceModal; }

    var wrap = document.createElement('div');
    wrap.className = 'ybh-fe-src';
    wrap.hidden = true;
    wrap.innerHTML = ''
      + '<div class="ybh-fe-src__box" role="dialog" aria-modal="true" aria-label="HTML 源码">'
      + '<div class="ybh-fe-src__head"><strong>HTML 源码</strong>'
      + '<button type="button" class="ybh-fe-src__close" aria-label="关闭">×</button></div>'
      + '<p class="ybh-fe-src__hint">脚注在源码里显示为 <code>[fn]…[/fn]</code>；'
      + '修改后点「应用」才会写回编辑区。</p>'
      + '<textarea class="ybh-fe-src__text" spellcheck="false" aria-label="HTML 源码"></textarea>'
      + '<div class="ybh-fe-src__acts">'
      + '<button type="button" data-src="cancel">取消</button>'
      + '<button type="button" class="primary" data-src="apply">应用</button>'
      + '</div></div>';

    document.body.appendChild(wrap);

    var textarea = wrap.querySelector('.ybh-fe-src__text');

    function close() {
      wrap.hidden = true;
      if (ed) { ed.focus(); }
    }

    wrap.querySelector('.ybh-fe-src__close').addEventListener('click', close);
    wrap.querySelector('[data-src="cancel"]').addEventListener('click', close);
    wrap.addEventListener('mousedown', function (e) {
      if (e.target === wrap) { close(); }
    });
    wrap.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { close(); }
    });
    wrap.querySelector('[data-src="apply"]').addEventListener('click', function () {
      if (!ed) { return; }
      var html = textarea.value;
      suppressDirty = true;
      try {
        if (ed.undoManager && typeof ed.undoManager.ignore === 'function') {
          ed.undoManager.ignore(function () { ed.setContent(html); });
        } else {
          ed.setContent(html);
        }
        ed.undoManager.add();
      } catch (e) { /* 忽略 */ }
      setTimeout(function () {
        suppressDirty = false;
        markDirty(true);
        setStatus('已应用源码改动（还没保存）', 'warn');
        updateCount();
      }, 250);
      close();
    });

    sourceModal = { wrap: wrap, textarea: textarea };
    return sourceModal;
  }

  function openSource() {
    if (!ed) { return; }
    var modal = buildSourceModal();
    if (!modal) { return; }
    var html = '';
    try { html = ed.getContent(); } catch (e) { html = ''; }
    modal.textarea.value = html;
    modal.wrap.hidden = false;
    modal.textarea.focus();
  }

  /* -----------------------------------------------------------------------
   * pjax / 链接
   * --------------------------------------------------------------------- */

  function markNoPjax() {
    var links = document.querySelectorAll('a[href]');
    for (var i = 0; i < links.length; i++) {
      var href = links[i].getAttribute('href') || '';
      if (!href || href.charAt(0) === '#') { continue; }
      if (links[i].getAttribute('data-no-pjax') === null) {
        links[i].setAttribute('data-no-pjax', '');
      }
    }
  }

  function teardown() {
    markDirty(false);
    try {
      if (window.tinymce) { window.tinymce.remove('#' + EDITOR_ID); }
    } catch (e) { /* 忽略 */ }
    ed = null;
    if (hostEl) { hostEl.removeAttribute('data-ybh-fe-init'); }
    try { delete window.YBH_Editor; } catch (e) { window.YBH_Editor = null; }
  }

  window.__ybhFeTeardown = teardown;

  document.addEventListener('pjax:complete', function () {
    var host = document.getElementById('ybh-fe-editor');
    if (!host) {
      teardown();
      return;
    }
    // 页面仍是写作页：实例还在就继续用；实例已随旧 DOM 被换掉则提示刷新
    var alive = false;
    try {
      var container = ed && ed.getContainer ? ed.getContainer() : null;
      alive = !!(container && document.body.contains(container));
    } catch (e) { alive = false; }
    if (!alive) {
      teardown();
      setStatus('页面已由 pjax 切换，请刷新以重新载入编辑器。', 'warn');
    }
  });

  /* -----------------------------------------------------------------------
   * 启动
   * --------------------------------------------------------------------- */

  function onReady() {
    boot(30);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', onReady);
  } else {
    onReady();
  }
})();
