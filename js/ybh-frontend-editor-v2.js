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

  function label(text) { return (cfg.labels && Object.prototype.hasOwnProperty.call(cfg.labels,text)) ? cfg.labels[text] : text; }
  function setStatus(text, kind) {
    if (!statusEl) { return; }
    statusEl.textContent = label(text) || '';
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
    // A title, language, category, format or tag edit can also arrive during a save.
    if (v) {
      if(studio) byId('studio-local').hidden=true;
      revision++;
      if (!dirty && !busy && studio) setStatus('有未保存的修改','warn');
      clearTimeout(studioTimer);
      studioTimer=setTimeout(cacheDraft,750);
    }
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

  function headings() {
    return Array.from(ed.getBody().querySelectorAll('h1,h2,h3,h4,h5,h6'))
      .filter(function(h) { return h.textContent.trim(); });
  }

  function refreshOutline() {
    var select = byId('studio-outline');
    if (!select) return;
    var names = headings().map(function(h) {
      return '　'.repeat(Math.max(0, Number(h.nodeName.slice(1))-2)) + h.textContent.trim().slice(0,100);
    });
    var key = JSON.stringify(names);
    if (select._outlineKey === key) return;
    select._outlineKey = key;
    select.disabled = !names.length;
    select.title = label(names.length ? '章节导航' : '添加小标题后可跳转');
    select.replaceChildren(new Option(label('章节导航') + (names.length ? ' · ' + names.length : ''), ''));
    names.forEach(function(name, i) { select.add(new Option(name, String(i))); });
  }

  function bindManuscript() {
    var select = byId('studio-outline');
    select.onchange = function() {
      if (select.value === '') return;
      var h = headings()[Number(select.value)];
      select.value = '';
      if (!h) return;
      ed.focus();
      ed.selection.setCursorLocation(h,0);
      ed.getWin().scrollBy(0,h.getBoundingClientRect().top - 20);
      var frame = ed.getContentAreaContainer().getBoundingClientRect();
      if (frame.top < 110 || frame.top > innerHeight*0.6) hostEl.scrollIntoView({block:'start'});
    };
    byId('studio-export').onclick = function() {
      exportText(titleEl.value,ed.getContent({format:'text'}));
    };
  }
  function exportText(name, text) {
    var title = name.trim() || label('无标题');
    var plain = text.replace(/\r?\n/g,'\r\n');
    var file = new Blob(['\ufeff',title,'\r\n\r\n',plain],{type:'text/plain;charset=utf-8'});
    var link = document.createElement('a');
    link.href = URL.createObjectURL(file);
    link.download = title.replace(/[\\/:*?"<>|\u0000-\u001f]/g,'_').slice(0,80)+'.txt';
    link.click();
    setTimeout(function(){URL.revokeObjectURL(link.href);},30000);
  }

  function syncReceipt(saved) {
    var panel=byId('studio-receipt'), note=byId('studio-live');
    var state=rootEl.dataset.state, proof=rootEl.dataset.proof;
    var statuses={draft:'改稿草稿',pending:'改稿待审',returned:'改稿已退回'};
    var title=proof ? statuses[proof] : state==='pending' ? '待审核' : state==='future' ? '定时发布' : '';
    panel.hidden=!title;
    if(title) {
      panel.querySelector('strong').textContent=label(title)+' · #'+postId;
      panel.querySelector('span').textContent=proof ? label('审核通过前，读者仍可阅读原文。') :
        state==='pending' ? label('已提交审核，等待站长处理') :
        (byId('studio-date')?.value||'').replace('T',' ');
    }
    if (state==='publish') {
      if(saved) note.textContent=label(cfg.canPublish ? '这篇文章已发布。保存修改会立即更新原文。' : '审核通过前，读者仍可阅读原文。');
      note.hidden=!!proof && proof!=='returned';
    }
    if(saved && state==='pending' && !proof) note.hidden=true;
    if(saved)byId('studio-local').hidden=true;
  }

  function statLine(scope, stats) {
    return label(scope)+' '+stats.chars+' '+label('字')+' · '+stats.han+' '+label('汉字')+
      (stats.minutes ? ' · '+stats.minutes+' '+label('分钟') : '');
  }

  function updateSelection() {
    var output=byId('studio-selection');
    if (!ed || !output || !window.YBHManuscript) return;
    var text='';
    try {
      var range=ed.selection.getRng();
      if (range && !range.collapsed) text=ed.selection.getContent({format:'text'}) || range.toString();
    } catch (e) { /* A toolbar or a dialog may own the focus. */ }
    var stats=window.YBHManuscript.writingStats('',text).selection;
    output.hidden=!stats;
    output.textContent=stats ? statLine('选区',stats) : '';
  }

  function updateCount() {
    if (!ed || !countEl) return;
    var text;
    try { text=ed.getContent({format:'text'}); } catch (e) { return; }
    if (window.YBHManuscript) {
      countEl.textContent=statLine('全文',window.YBHManuscript.writingStats(text).full);
      updateSelection();
    } else {
      // Cached editor shells may still use the original text counter.
      var n=Array.from(String(text).replace(/[\s\u200b\ufeff]/g,'')).length;
      countEl.textContent=n+' '+label('字')+(n ? ' · '+Math.ceil(n/400)+' '+label('分钟') : '');
    }
    refreshOutline();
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
      if (!revision) { markDirty(false); }
    }, 450);

    /* ---------- 宿主 API：供 TinyMCE 插件（脚注/查找/源码/缩进）调用 ---------- */
    window.YBH_Editor = {
      save: function () { save('keep'); },
      openFindReplace: openFindReplace,
      openSource: openSource,
      toast: function (msg, kind) { setStatus(msg, kind || 'ok'); }
    };

    /* ---------- 编辑器事件 ---------- */
    function scheduleCount() {
      clearTimeout(countTimer);
      countTimer = setTimeout(updateCount, 160);
    }

    // TinyMCE can defer change until blur. Native input must survive the
    // brief programmatic cleanup window as well as an in-flight request.
    // WordPress TinyMCE emits SetContent + Undo/Redo without a separate change.
    // Keep ordinary SetContent clean during initialization and server cleanup.
    ed.on('change input undo redo', function (e) {
      if (suppressDirty && e.type === 'change') { return; }
      markDirty(true);
      if (!busy) { setStatus('有未保存的修改', 'warn'); }
      scheduleCount();
    });
    ed.on('SetContent', scheduleCount);
    // Selecting text never changes the draft. Keep selection scans independent of long full-text scans.
    if (byId('studio-selection') && window.YBHManuscript) {
      var selectionTimer;
      function scheduleSelection() {
        clearTimeout(selectionTimer);
        selectionTimer=setTimeout(updateSelection,100);
      }
      var frameDocument=ed.getDoc();
      frameDocument.addEventListener('selectionchange',scheduleSelection);
      ed.on('SelectionChange mouseup touchend keyup',scheduleSelection);
      ed.on('remove',function(){
        clearTimeout(selectionTimer);
        clearTimeout(countTimer);
        frameDocument.removeEventListener('selectionchange',scheduleSelection);
      });
    }

    /* Ctrl+S：iframe 内的按键由 js/ybh-editor.js 转发到宿主；
       外层文档（标题框、侧栏）再补一层。 */
    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.keyCode === 83)) {
        e.preventDefault();
        save('keep');
      }
    }, true);

    /* ---------- 按钮 ---------- */
    if (btnDraft) { btnDraft.addEventListener('click', function () { save('keep'); }); }
    if (blankBtn) { blankBtn.addEventListener('click', function () { save('keep', true); }); }
    if (btnSubmit) {
      btnSubmit.addEventListener('click', function () {
        if (btnSubmit.disabled) { return; }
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
          ? label('已切换为 %s（保存后生效）').replace('%s',function(){return langEl.options[langEl.selectedIndex].text;})
          : '已切回跟随站点（保存后生效）', 'warn');
      });
    }

    initTags();
    initFormats();
    initSideToggle();
    initDarkWatcher();
    markNoPjax();
    initStudio();
    bindManuscript();
    syncReceipt(false);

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


  // All changes (including custom fields and the preview) use the live TinyMCE instance.
  var studioTimer, queuedSave, studio;
  function byId(id) { return document.getElementById(id); }
  function draftKey() { return 'ybh:studio:' + cfg.userId + ':' + (postId || 'new'); }
  function syncActions() {
    var live = rootEl.dataset.state === 'publish';
    var proof = live && !cfg.canPublish;
    btnDraft.textContent = proof ? '保存改稿' : rootEl.dataset.state === 'draft' ? '保存草稿' : '保存修改';
    btnSubmit.hidden = live && !proof || rootEl.dataset.state === 'future' || rootEl.dataset.state === 'private' || (rootEl.dataset.state === 'pending' && !cfg.canPublish);
    btnSubmit.textContent = proof ? '提交改稿' : cfg.canPublish ? '发布' : '提交审核';
    if (byId('studio-history')) byId('studio-history').hidden = !postId;
    btnDraft.textContent=label(btnDraft.textContent);
    btnSubmit.textContent=label(btnSubmit.textContent);
    byId('studio-focus').textContent=label(rootEl.classList.contains('is-focused')?'退出专注':'专注模式');
  }
  function requestStudio(fields) {
    var body = new FormData();
    Object.entries(Object.assign({action:'ybh_studio', post_id:postId, nonce:cfg.saveNonce},fields))
      .forEach(function(e){body.append(e[0],e[1]);});
    return fetch(cfg.ajaxUrl, {method:'POST',body:body,credentials:'same-origin',signal:window.AbortSignal?.timeout?.(18000)})
      .catch(function(){throw Error(label('无法读取稿件。'));})
      .then(function(r){if(!r.ok)throw Error(label('请求失败，请检查登录状态。'));return r.json();})
      .then(function(r){if(!r.success)throw Error(label('无法读取稿件。'));return r.data;});
  }
  var extraFields = {cover:'studio-cover', author_id:'studio-author', publish_at:'studio-date',
    comment_status:'studio-comments', ping_status:'studio-pings', rebase:'studio-rebase'};
  function settings() {
    var fields = {};
    Object.keys(extraFields).forEach(function(k){
      var e = byId(extraFields[k]);
      if (e) fields[k] = e.type === 'checkbox' ? (e.checked?'open':'closed') : e.value;
    });
    return fields;
  }
  function showCover(id,url) {
    byId('studio-cover').value=id;
    var img=byId('studio-cover-preview');
    if(url) img.src=url; else img.removeAttribute('src');
    img.hidden=byId('studio-remove').hidden=!id;
    markDirty(true);
  }
  // One slot per open editor. Keep the original key readable for pre-1.4.3 drafts.
  var editorSlot = Date.now().toString(36)+'-'+Math.random().toString(36).slice(2);
  var copyNumber=0,activeSlot, restoredCopy, dismissedPrefix, storageRefresh;
  function slotKey() {
    var base=draftKey();
    if (!activeSlot || activeSlot.base!==base) {
      var key=base+':copy:'+editorSlot+'-'+(++copyNumber);
      if (!byId('studio-copies') && !localStorage.getItem(base)) key=base;
      activeSlot={base:base,key:key};
    }
    return activeSlot.key;
  }
  function readCopy(key) {
    try {
      var raw=localStorage.getItem(key);
      var d=JSON.parse(raw);
      if (!d || !Number.isFinite(d.time) || typeof d.title!=='string' || typeof d.html!=='string') return null;
      if (!Array.isArray(d.cats)) d.cats=[];
      if (!d.fields || typeof d.fields!=='object') d.fields={};
      if (!d.media || typeof d.media!=='object') d.media={};
      return {key:key,raw:raw,data:d,changed:d.version!==rootEl.dataset.version};
    } catch(e) { return null; }
  }
  function unchanged(copy) {
    try { return !!copy && localStorage.getItem(copy.key)===copy.raw; }
    catch(e) { return false; }
  }
  function forgetCopy(copy) {
    if (!unchanged(copy)) return false;
    try { localStorage.removeItem(copy.key);return true; }
    catch(e) { return false; }
  }
  function cacheDraft(snapshotHtml) {
    if (!dirty || !ed || !studio || !hostEl.isConnected) return null;
    var media={};
    ['audio','drawing'].forEach(function(k){
      var p=byId('ybh-fe-'+k+'-preview');
      if (p) media[k]={id:mediaId('ybh-fe-'+k+'-id'),url:p.getAttribute('src')||'',name:byId('ybh-fe-'+k+'-name').textContent};
    });
    try {
      // A failed editor read must never replace a good draft with an empty string.
      // Manual saves already captured the exact bytes being sent. A pagehide
      // event or timer must still read the live editor.
      var html=typeof snapshotHtml==='string' ? snapshotHtml : ed.getContent();
      if(typeof html!=='string') throw Error();
      var key=slotKey();
      var data={title:titleEl.value,html:html,lang:langEl.value,
        tags:tagsEl.value,cats:selectedCats(),media:media,format:currentFormat(),fields:settings(),
        cover:byId('studio-cover-preview')?.getAttribute('src')||'',version:rootEl.dataset.version};
      // pagehide/visibilitychange can fire during a save. Preserve the original timestamp for unchanged bytes.
      var previous=readCopy(key);
      data.time=previous?.data.time;
      if (previous && JSON.stringify(data)===previous.raw) return previous;
      data.time=Date.now();
      var raw=JSON.stringify(data);
      localStorage.setItem(key,raw);
      var local=byId('studio-local');
      local.hidden=false;
      local.textContent=label('已保存在本机')+' · '+new Date().toLocaleTimeString();
      return {key:key,raw:raw};
    } catch(e) { byId('studio-local').hidden=true;setStatus('本地存储不可用，请及时手动保存。','warn');return null; }
  }
  function copies() {
    var prefix=draftKey(),out=[],html;
    try {
      for (var i=0;i<localStorage.length;i++) {
        var key=localStorage.key(i);
        if (!key || (key!==prefix && !key.startsWith(prefix+':copy:')) || key===activeSlot?.key) continue;
        var copy=readCopy(key);
        if (!copy || (restoredCopy && key===restoredCopy.key && copy.raw===restoredCopy.raw)) continue;
        // Most sessions have no other draft to compare.
        if (html===undefined) html=currentHtml();
        var old=copy.data;
        if (old.html===html && old.title===titleEl.value && !copy.changed &&
          old.tags===tagsEl.value && old.lang===langEl.value && old.format===currentFormat() &&
          JSON.stringify(old.fields)===JSON.stringify(settings()) && JSON.stringify(old.cats)===JSON.stringify(selectedCats()) &&
          ['audio','drawing'].every(function(k){return !old.media[k] || old.media[k].id===mediaId('ybh-fe-'+k+'-id');})) continue;
        out.push(copy);
      }
    }catch(e){}
    return out.sort(function(a,b){return b.data.time-a.data.time;});
  }
  function textCopy() {return {title:titleEl.value,html:currentHtml()};}
  function applyCopy(item,history) {
    if (busy) return '正在保存……';
    if (!history && !unchanged(item)) return '副本已变化，请重新打开核对。';
    var preserveCurrent=dirty;
    if(preserveCurrent && !cacheDraft()) return '本地存储不可用，请及时手动保存。';
    if (preserveCurrent) activeSlot=null;
    var old=item.data;
    // A version mismatch deliberately leaves the current author's publishing settings intact.
    titleEl.value=old.title;
    ed.undoManager.transact(function(){ed.setContent(old.html);});
    if (!item.changed && !history) {
      if (typeof old.lang==='string') {langEl.value=old.lang;applyLang(langEl.value);}
      if (typeof old.tags==='string') {tagsEl.value=old.tags;tagsEl.dispatchEvent(new Event('studio-restore'));}
      rootEl.querySelectorAll('[name=ybh_cats]').forEach(function(c){c.checked=c.value===(old.cats[0]||'');});
      Object.keys(extraFields).forEach(function(k){
        var e=byId(extraFields[k]);
        if (!e || k==='rebase' || typeof old.fields[k]!=='string') return;
        if (e.type==='checkbox') e.checked=old.fields[k]==='open';
        else if (e.tagName!=='SELECT'||Array.from(e.options).some(function(o){return o.value===old.fields[k];})) e.value=old.fields[k];
      });
      if (byId('studio-cover') && old.fields.cover!==undefined)
        showCover(Number(old.fields.cover)||0,/^https?:\/\//i.test(old.cover||'')?old.cover:'');
      rootEl.querySelectorAll('[name=ybh_format]').forEach(function(r){
        if (!r.disabled && r.value===old.format) {r.checked=true;r.dispatchEvent(new Event('change'));}
      });
      ['audio','drawing'].forEach(function(k){
        var m=old.media[k],prefix='ybh-fe-'+k+'-',p=byId(prefix+'preview');
        if(!p||!m)return;
        byId(prefix+'id').value=Number(m.id)||0;byId(prefix+'name').textContent=m.name||'';
        if(m.id && /^https?:\/\//i.test(m.url)) p.src=m.url;else p.removeAttribute('src');
        p.hidden=byId('ybh-fe-clear-'+k).hidden=!m.id;
      });
    }
    restoredCopy=history?null:item;
    markDirty(true);updateCount();
    dismissedPrefix=draftKey();
    offerRecovery();
    setStatus(history?'已载入历史版本，尚未保存。':'已载入本地副本，尚未保存。','warn');
  }
  function reviewCopies(mode,entries,other) {
    if (busy || !entries.length || !window.YBHDraftReview) return;
    window.YBHDraftReview.open({
      mode:mode,t:label,entries:entries,left:other||textCopy(),
      onExport:function(d,text){exportText(d.title,text);},
      onRemove:function(item){var ok=forgetCopy(item);offerRecovery();return ok;},
      onUse:function(item){
        if(mode!=='conflict') return applyCopy(item,mode==='history');
        // Never reuse a newer revision token with an old document. Reopen the server version first.
        if (busy) return '正在保存……';
        var saved=cacheDraft();
        if(!unchanged(saved))return '本地存储不可用，请及时手动保存。';
        markDirty(false);
        window.location.reload();
      }
    });
  }
  function offerRecovery() {
    var panel=rootEl.querySelector('.studio-restore'),manage=byId('studio-copies');
    var list=copies(),first=list[0];
    panel.hidden=!first || dismissedPrefix===draftKey();
    function review() {
      var latest=copies();
      if (!latest.length) {offerRecovery();return;}
      if (window.YBHDraftReview) reviewCopies('local',latest);
      else if (!manage) applyCopy(latest[0],false);
      else setStatus('编辑器脚本没加载成功，请刷新页面后重试。','err');
    }
    if (manage) {
      manage.hidden=!list.length;
      manage.textContent=label('本地副本')+' · '+list.length;
      manage.onclick=review;
    }
    if(!first)return;
    var buttons=panel.querySelectorAll('button');
    panel.querySelector('span').textContent=label(first.changed?'线上版本已变化，恢复后请核对':'发现本地副本')+
      ' · '+new Date(first.data.time).toLocaleString()+'　'+(first.data.title||label('无标题')).slice(0,70);
    buttons[0].onclick=review;
    buttons[1].onclick=function(){
      dismissedPrefix=draftKey();panel.hidden=true;
      // On older cached pages keep a dismissed legacy draft available to the new manager.
      if(!manage && first.key===draftKey() && unchanged(first)){
        try {localStorage.setItem(first.key+':copy:kept-'+editorSlot,first.raw);forgetCopy(first);}catch(e){}
      }
    };
  }

  function initStudio() {
    var reader=byId('studio-reader'),preview=byId('studio-preview'),focus=byId('studio-focus');
    var bookmark,scroll,requestNumber=0,insideScroll=0;
    studio={baseline:settings()};
    syncActions();
    rootEl.querySelectorAll('.studio-more input,.studio-more select,#studio-rebase').forEach(function(e){
      e.addEventListener('change',function(){markDirty(true);});
    });
    var pick=byId('studio-pick');
    if(pick){
      pick.onclick=function(){
        if(!window.wp?.media){setStatus('媒体库未就绪，请刷新重试。','err');return;}
        var library={type:'image'};
        if(!cfg.canEditOthersMedia)library.author=cfg.userId;
        var frame=wp.media({title:'选择封面',library:library,multiple:false,button:{text:'选择封面'}});
        frame.on('select',function(){var file=frame.state().get('selection').first().toJSON();showCover(file.id,file.url);});
        frame.open();
      };
      byId('studio-remove').onclick=function(){showCover(0,'');};
    }
    focus.onclick=function(){
      var on=rootEl.classList.toggle('is-focused');
      document.body.classList.toggle('ybh-focus-writing',on);
      focus.textContent=label(on?'退出专注':'专注模式');focus.setAttribute('aria-pressed',String(on));
    };
    reader.querySelectorAll('nav button').forEach(function(button,i,all){
      button.onclick=function(){
        reader.classList.toggle('is-phone',!!i);
        all.forEach(function(b){b.setAttribute('aria-pressed',String(b===button));});
      };
    });
    preview.onclick=async function(){
      var entering=reader.hidden,seq=++requestNumber;
      if(entering){
        updateCount();
        bookmark=ed.selection.getBookmark(2,true);scroll=window.scrollY;insideScroll=ed.getWin().scrollY;
      }
      reader.hidden=!entering;rootEl.classList.toggle('is-reading',entering);
      preview.textContent=label(entering?'返回写作':'预览');preview.setAttribute('aria-pressed',String(entering));
      if(!entering){
        reader.querySelectorAll('audio,video').forEach(function(m){m.pause();});
        ed.focus();try{ed.selection.moveToBookmark(bookmark);}catch(e){}
        ed.getWin().scrollTo(0,insideScroll);window.scrollTo(0,scroll);return;
      }
      var article=reader.querySelector('article'),body=article.querySelector('.entry-content'),cover=article.querySelector('img');
      article.querySelector('h1').textContent=titleEl.value||label('无标题');
      article.querySelector('small').textContent=[byId('studio-author')?.selectedOptions[0]?.textContent||cfg.authorName,
        byId('studio-date')?.value.replace('T',' ')||new Date().toLocaleDateString(),countEl.textContent].filter(Boolean).join('　·　');
      var media=article.querySelector('.studio-media');media.replaceChildren();
      var fmt=currentFormat(),m=byId(fmt==='music'?'ybh-fe-audio-preview':'ybh-fe-drawing-preview');
      var src=byId('studio-cover-preview')?.getAttribute('src');
      cover.hidden=!src;if(src)cover.src=src;
      if(fmt!=='text' && m?.getAttribute('src') && m.src!==src){
        var el=document.createElement(fmt==='music'?'audio':'img');el.src=m.src;el.controls=true;el.alt=titleEl.value;media.append(el);
      }
      body.textContent=label('正在排版…');rootEl.scrollIntoView({block:'start'});
      try{
        var r=await requestStudio({content:currentHtml()});
        if(seq!==requestNumber)return;
        if(window.MathJax?.typesetClear)window.MathJax.typesetClear([body]);
        body.innerHTML=r.html;
        if(window.ybhTypesetStudio && /\\\(|\\\[|\$\$/.test(body.textContent))window.ybhTypesetStudio(body);
      }catch(e){if(seq===requestNumber)body.textContent=e.message;}
    };
    var historyBox=byId('studio-history');
    if(historyBox)historyBox.ontoggle=async function(){
      if(!historyBox.open)return;
      var box=historyBox.querySelector('div');box.textContent=label('载入中…');
      try{
        var items=await requestStudio({history:'1'});box.textContent=items.length?'':label('尚无历史版本');
        items.forEach(function(item){
          var b=document.createElement('button');b.type='button';b.className='ybh-fe__btn';
          b.textContent=item.time+' · '+item.title;
          b.onclick=function(){
            reviewCopies('history',[{data:{title:item.title,html:item.content},changed:true}]);
          };box.append(b);
        });
      }catch(e){box.textContent=e.message;}
    };
    var drawer=byId('ybh-fe-side'),close=document.createElement('button');
    close.type='button';close.textContent=label('完成');close.className='studio-close ybh-fe__btn';drawer.prepend(close);
    close.onclick=function(){sideBtn.click();sideBtn.focus();};
    drawer.addEventListener('keydown',function(e){
      if(e.key!=='Tab'||!drawer.hasAttribute('aria-modal'))return;
      var buttons=Array.from(drawer.querySelectorAll('input:not([disabled]),button:not([disabled]),select,summary,a[href],textarea'))
        .filter(function(x){return x.getClientRects().length && x.tabIndex>=0;});
      var first=buttons[0],last=buttons[buttons.length-1];
      if(e.shiftKey && e.target===first){e.preventDefault();last.focus();}
      else if(!e.shiftKey && e.target===last){e.preventDefault();first.focus();}
    });
    document.addEventListener('keydown',function(e){
      if(e.key!=='Escape' || document.querySelector('.media-modal:not([hidden]),.ybh-ruby-ed:not([hidden]),.ybh-math-ed:not([hidden])'))return;
      if(!reader.hidden)preview.click();else if(matchMedia('(max-width:900px)').matches && !rootEl.classList.contains('is-side-collapsed'))close.click();
      else if(rootEl.classList.contains('is-focused'))focus.click();
    });
    ed.on('keydown',function(e){
      if(e.key==='Escape' && rootEl.classList.contains('is-focused'))focus.click();
    });
    var rows=hostEl.querySelectorAll('.mce-toolbar-grp .mce-toolbar');
    if(rows.length>1){
      var tabs=document.createElement('div');tabs.className='studio-tabs';
      tabs.setAttribute('role','group');
      tabs.setAttribute('aria-label',label('工具'));
      tabs.addEventListener('keydown',function(e){
        if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
        var at=Array.prototype.indexOf.call(tabs.children,e.target);
        if (at<0) return;
        var next={ArrowLeft:at-1,ArrowRight:at+1,Home:0,End:rows.length-1}[e.key];
        // TinyMCE also handles arrows at the toolbar root. Keep group navigation local.
        if (e.key==='ArrowDown' || Number.isInteger(next)) e.stopPropagation();
        if (e.key==='ArrowDown') {
          e.preventDefault();
          e.target.click();
          var first=rows[at].querySelector('.mce-btn:not(.mce-disabled) button:not(:disabled)');
          if (first) first.focus();
        } else if (Number.isInteger(next)) {
          e.preventDefault();
          var tab=tabs.children[(next+rows.length)%rows.length];
          tab.focus();tab.click();
        } else if(e.key==='Escape'){
          e.stopPropagation();e.preventDefault();ed.focus();
        }
      });
      rows[0].parentNode.insertBefore(tabs,rows[0]);
      rows.forEach(function(row,i){
        var b=document.createElement('button');b.type='button';b.textContent=label(['常用','段落','插入','工具'][i]||'更多');
        b.onmousedown=function(e){e.preventDefault();};
        if(row.id)b.setAttribute('aria-controls',row.id);
        row.setAttribute('aria-label',b.textContent);
        row.addEventListener('focusin',function(e){
          var target=e.target.closest('.mce-btn');
          if (!target || row.scrollWidth<=row.clientWidth) return;
          var container=row.getBoundingClientRect(),cmd=target.getBoundingClientRect();
          if(cmd.left<container.left) row.scrollLeft-=container.left-cmd.left+4;
          else if(cmd.right>container.right) row.scrollLeft+=cmd.right-container.right+4;
        });
        b.onclick=function(){
          rows.forEach(function(r,j){r.style.setProperty('display',j===i?'block':'none','important');});
          Array.from(tabs.children).forEach(function(t){t.setAttribute('aria-pressed',String(t===b));});
        };
        tabs.appendChild(b);
      });tabs.firstChild.click();
    }
    offerRecovery();
    window.addEventListener('storage',function(e){
      if (!hostEl.isConnected || (e.key!==null && e.key!==draftKey() && !e.key.startsWith(draftKey()+':copy:'))) return;
      clearTimeout(storageRefresh);
      storageRefresh=setTimeout(offerRecovery,250);
    });
    window.addEventListener('pagehide',cacheDraft);
    document.addEventListener('visibilitychange',function(){if(document.hidden)cacheDraft();});
  }

  function save(status, clean) {
    if (!ed || document.querySelector('.studio-compare[open]')) return;
    if (busy) {
      // A later Ctrl+S must not cancel a queued submission.
      if (!queuedSave || status!=='keep' || queuedSave[0]==='keep') queuedSave=[status,clean];
      return;
    }
    var sentHtml;
    try { sentHtml=ed.getContent(); } catch(e) {}
    if (typeof sentHtml!=='string') {setStatus('无法读取稿件。','err');return;}
    var previousId=postId;
    var ordinary=status==='keep';
    if(ordinary)status=rootEl.dataset.state==='publish' && !cfg.canPublish
      ? (rootEl.dataset.proof==='pending'?'pending':'draft') : rootEl.dataset.state;
    var snapshot=settings();
    // A scheduled backup of the same revision must not leave a phantom draft after a slow save.
    clearTimeout(studioTimer);
    var sentCopy=cacheDraft(sentHtml);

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
    data.append('intent',ordinary?'save':'submit');
    data.append('version',rootEl.dataset.version);
    Object.entries(snapshot).forEach(function(pair){
      if(pair[0]==='rebase'){if(pair[1]==='open')data.append('rebase','1');}
      else if(pair[1]!==studio.baseline[pair[0]] || (pair[0]==='publish_at' && !ordinary && snapshot.publish_at))data.append(pair[0],pair[1]);
    });
    data.append('status', status || 'draft');
    if (clean) { data.append('ybh_clean', '1'); }
    data.append('post_title', titleEl ? titleEl.value : '');
    data.append('post_content', sentHtml);
    if (langEl) { data.append('ybh_lang', langEl.value); }
    if (tagsEl) { data.append('ybh_tags', tagsEl.value); }
    data.append('ybh_format', format);
    if (audioId) { data.append('ybh_audio_id', String(audioId)); }
    if (drawingId) { data.append('ybh_drawing_id', String(drawingId)); }

    var cats = selectedCats();
    if (cats.length) { data.append('ybh_cats', cats[0]); }

    var sentRevision = revision;

    // Block a second publish/submit click while we await its receipt. A draft
    // save still allows a subsequent submit to be queued with the new post ID.
    if (!ordinary && btnSubmit) { btnSubmit.disabled = true; }
    var controller=new AbortController();
    var deadline=setTimeout(function(){controller.abort();},35000);
    function finishRequest() {
      clearTimeout(deadline);
      busy = false;
      if (!ordinary && btnSubmit) { btnSubmit.disabled = false; }
    }

    fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      signal: controller.signal,
      body: data
    }).then(function (r) {
      return r.text().then(function (t) {
        var json = null;
        try { json = JSON.parse(t); } catch (e) { json = null; }
        if (!json || typeof json.success!=='boolean' || (json.success && !r.ok)) {
          throw new Error(r.ok ? label('服务器返回了无法识别的内容') : label('保存失败（HTTP %d）').replace('%d', String(r.status)));
        }
        return json;
      });
    }).then(function (res) {
      finishRequest();
      if (!res || !res.success) {
        queuedSave=null;
        setStatus(res?.data?.message || '保存失败，请重试。', 'err');
        if(res?.data?.code==='version_conflict' && typeof res.data.current?.html==='string' && typeof res.data.current.title==='string') {
          markDirty(true);cacheDraft();
          reviewCopies('conflict',[{data:textCopy()}],res.data.current);
        }
        return;
      }

      var d = res.data || {};
      // A malformed or unrelated receipt must never retire the only local copy.
      if (!Number.isSafeInteger(d.id) || d.id<=0 || (previousId && d.id!==previousId) ||
          typeof d.version!=='string' || !d.version || typeof d.status!=='string' || !d.status) {
        throw new Error(label('服务器返回了无法识别的内容'));
      }
      if (!postId) {
        postId = d.id;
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

      rootEl.dataset.version=d.version||rootEl.dataset.version;
      rootEl.dataset.state=d.status;
      rootEl.dataset.proof=d.proof||'';
      if (byId('studio-rebase')) byId('studio-rebase').parentNode.remove();
      studio.baseline=snapshot;
      syncActions();
      // Only remove the exact bytes submitted. A concurrent tab owns a different slot.
      forgetCopy(sentCopy);
      forgetCopy(restoredCopy);
      restoredCopy=null;
      if(postId!==previousId && sentCopy && activeSlot?.key===sentCopy.key && dirty && revision!==sentRevision){
        var carried=readCopy(sentCopy.key);
        if(carried && cacheDraft()) forgetCopy(carried);
      }
      offerRecovery();
      if(!d.viewUrl && linkView)linkView.hidden=true;
      syncReceipt(true);
      var confirmed = d.status === 'pending' && (!d.message || d.message === '已提交审核')
        ? '已提交审核，等待站长处理' : (d.message || '已保存');
      if (d.proof) confirmed=label('已保存')+' · '+label('原文仍在线');
      // Re-read after the request even if TinyMCE emitted no input event.
      var changed=revision!==sentRevision || currentHtml()!==sentHtml;
      if (queuedSave) {
        var next=queuedSave;queuedSave=null;
        if (changed || next[0]!=='keep' || next[1]) {
          markDirty(true);save(next[0],next[1]);return;
        }
      }
      if (changed) {
        // Preserve edits under the newly assigned post ID before leaving this page.
        markDirty(true);
        cacheDraft();
        setStatus(label(confirmed) + ' · ' + label('保存期间又有新改动，尚未保存，请再保存一次。'), 'warn');
        return;
      }
      markDirty(false);
      setStatus(confirmed, 'ok');

      if (typeof d.blank_count === 'number') { showBlankNotice(d.blank_count); }
      if (d.cleaned > 0) {
        if (d.html) { replaceHtml(d.html); }
        showBlankNotice(0);
      }
    }).catch(function (err) {
      finishRequest();queuedSave=null;
      markDirty(true);
      var reason = err && err.name === 'TypeError' ? '网络连接异常' : ((err && err.message) || '请求异常');
      cacheDraft();
      if(err?.name==='AbortError'){setStatus('保存超时，请先导出文本并在我的文章中核对。','err');return;}
      if(err?.name==='TypeError'){setStatus('网络连接异常，请先导出文本。','err');return;}
      setStatus(label(reason) + ' · ' + label('未能确认保存结果。请勿刷新，先复制本页内容备份，连接恢复后查看「我的文章」再决定是否重试。'), 'err');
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
    var beforeCleanup = revision;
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
      if (revision === beforeCleanup) { markDirty(false); }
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

    hidden.addEventListener('studio-restore',function(){tags=parseTags(hidden.value);sync();});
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
        var tagLabel = document.createElement('span');
        tagLabel.textContent = t;
        chip.appendChild(tagLabel);
        var x = document.createElement('button');
        x.type = 'button';
        x.textContent = '×';
        x.setAttribute('aria-label', label('移除标签 %s').replace('%s',function(){return t;}));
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

    var compact=matchMedia('(max-width:900px)'), desktopCollapsed=collapsed;
    var drawer=byId('ybh-fe-side');
    var shade=document.createElement('div');
    shade.className='studio-shade';
    drawer.before(shade);
    shade.onclick=function(){btn.click();btn.focus();};
    if(compact.matches)collapsed=true;
    compact.addEventListener('change',function(){
      collapsed=compact.matches || desktopCollapsed;
      apply();
    });
    function apply() {
      var modal=compact.matches && !collapsed;
      root.classList.toggle('is-side-collapsed', collapsed);
      shade.hidden=!modal;
      drawer.setAttribute('role',modal?'dialog':'complementary');
      if (modal) drawer.setAttribute('aria-modal','true');else drawer.removeAttribute('aria-modal');
      root.querySelectorAll('.ybh-fe__main,.ybh-fe__bar,.studio-restore,#studio-receipt').forEach(function(n){n.inert=modal;});
      document.body.classList.toggle('studio-drawer-open',modal);
      if(modal) drawer.querySelector('.studio-close')?.focus({preventScroll:true});
      btn.textContent = label(collapsed ? '文章设置' : '收起设置');
      btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    }

    if (btn.getAttribute('data-side-init') !== '1') {
      btn.setAttribute('data-side-init', '1');
      btn.addEventListener('click', function () {
        collapsed = !collapsed;
        if(!compact.matches) {
          desktopCollapsed=collapsed;
          try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) {}
        }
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
