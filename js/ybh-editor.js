/**
 * YBH · 经典编辑器「脚注 / 首行缩进 / 查找」按钮 + 编辑器内可视化（T89 重做）
 *
 * ===================================================================
 * 这一版改了什么
 * ===================================================================
 *   1. **图标**：脚注 / 首行缩进 / 查找都改用 dashicons，与后台原生按钮同一套视觉；
 *   2. **脚注浮层编辑**（仅后台）：点一下编号徽章就打开浮层，浮层里是真正的
 *      可编辑区域 —— 光标可以精确落在任意一个字上，不再「一点就全选」；
 *      浮层支持加粗 / 斜体 / 下划线 / 链接、删除、Ctrl+Enter 保存、Esc 取消。
 *      插入脚注后浮层会自动打开，填完结账即可；
 *   3. **首行缩进菜单**：从「开/关」改成 0/1/2/3/4 字的菜单，可批量作用于选区；
 *   4. **查找**：按钮改用放大镜图标；面板的连续回车问题在 js/ybh-post-editor.js 修。
 *
 * ===================================================================
 * 脚注的两类形态（同一份内容的两种表示）
 * ===================================================================
 *   源码形态（数据库里真正存的）   [fn]注释文字[/fn]
 *   可视形态（编辑器里看到的）      <span class="ybh-fn-chip">注释文字</span>
 *
 *   保存 → GetContent 把可视形态换回源码形态；
 *   载入 → BeforeSetContent 把源码形态换成可视形态。
 *   数据库里永远只有 [fn]…[/fn]，前台渲染由 inc/ybh/footnotes.php 负责。
 *
 *   ⚠️ 浮层只在**后台**启用（window.YBH_EditorData 存在时）。前台写作页
 *      仍走原来的行内展开逻辑，避免把后台浮层样式带进前台。
 *
 * ===================================================================
 * 与其它部分的关系
 * ===================================================================
 *   · 工具栏数组由 inc/ybh/editor.php 的 prio 999 过滤器写死；
 *     按钮名（ybh_footnote / ybh_indent / ybh_findreplace）必须写进那个数组；
 *   · 公式 / 注音的浮层在 js/ybh-editor-admin.js（只进后台）；
 *   · 查找替换面板在 js/ybh-post-editor.js（页面级，文本/可视化两个标签页共用）。
 */
(function () {
  'use strict';

  if (typeof window.tinymce === 'undefined' || !window.tinymce.PluginManager) {
    return;
  }

  var OPEN = '[fn]';
  var CLOSE = '[/fn]';
  var CHIP = 'ybh-fn-chip';
  var CHIP_ACTIVE = 'is-active';
  var CHIP_EDITING = 'is-editing';
  var PLACEHOLDER = '脚注内容';
  var USE_FOOTNOTE_DIALOG = !!window.YBH_EditorData;
  var INDENT_LEVELS = [1, 2, 3, 4];
  var INDENT_CLASSES = ['ybh-indent', 'ybh-indent-1', 'ybh-indent-2', 'ybh-indent-3', 'ybh-indent-4'];
  var BLOCK_SEL = 'p,blockquote,h2,h3,h4,h5,h6';

  var SRC_RE = /\[fn\]([\s\S]*?)\[\/fn\]/g;
  var VIS_RE = /<span[^>]*class="[^"]*\bybh-fn-chip\b[^"]*"[^>]*>([\s\S]*?)<\/span>/g;

  function toVisual(html) {
    if (typeof html !== 'string' || html.indexOf(OPEN) === -1) {
      return html;
    }
    return html.replace(SRC_RE, function (m, inner) {
      return '<span class="' + CHIP + '">' + inner + '</span>';
    });
  }

  function toSource(html) {
    if (typeof html !== 'string' || html.indexOf(CHIP) === -1) {
      return html;
    }
    return html.replace(VIS_RE, function (m, inner) {
      return OPEN + inner + CLOSE;
    });
  }

  function host() {
    try {
      return (window.parent && window.parent.YBH_Editor) ? window.parent.YBH_Editor : null;
    } catch (e) {
      return null;
    }
  }

  function toast(msg, kind) {
    var h = host();
    if (h && h.toast) { h.toast(msg, kind || 'ok'); }
  }

  /** 转义纯文本，供拼 HTML 使用 */
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  tinymce.PluginManager.add('ybh_footnote', function (editor) {
    /* ==================================================================
     * 脚注：形态互转
     * ================================================================ */
    editor.on('BeforeSetContent', function (e) {
      e.content = toVisual(e.content);
    });
    editor.on('GetContent', function (e) {
      e.content = toSource(e.content);
    });
    editor.on('PostProcess', function (e) {
      e.content = toSource(e.content);
    });

    /* ==================================================================
     * 脚注：徽章 / 预览标记
     * ================================================================ */

    function chipNodes() {
      return editor.dom.select('span.' + CHIP);
    }

    function decorateChips() {
      var chips = chipNodes();
      for (var i = 0; i < chips.length; i++) {
        var t = (chips[i].textContent || '').replace(/\s+/g, ' ').trim();
        chips[i].setAttribute('title', t ? ('脚注 ' + (i + 1) + '：' + t) : ('脚注 ' + (i + 1) + '（尚未填写内容，点击编辑）'));
      }
    }

    function chipAtCaret() {
      try {
        var rng = editor.selection.getRng();
        var node = rng.startContainer;
        if (node && node.nodeType === 3) { node = node.parentNode; }
        return editor.dom.getParent(node, 'span.' + CHIP) || null;
      } catch (e) {
        return null;
      }
    }

    function markActiveChip() {
      var chips = chipNodes();
      var act = chipAtCaret();
      for (var i = 0; i < chips.length; i++) {
        editor.dom.removeClass(chips[i], CHIP_ACTIVE);
      }
      if (act) {
        editor.dom.addClass(act, CHIP_ACTIVE);
      }
    }

    editor.on('SetContent', function () {
      decorateChips();
      markActiveChip();
    });
    editor.on('nodeChange', markActiveChip);

    /* ==================================================================
     * 脚注：后台浮层编辑器
     * ================================================================ */

    var fnUI = null;

    function focusEnd(el) {
      try {
        var range = document.createRange();
        range.selectNodeContents(el);
        range.collapse(false);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        el.focus();
      } catch (e) { /* 忽略 */ }
    }

    function inlineIsEmpty(html) {
      var d = document.createElement('div');
      d.innerHTML = html;
      var text = (d.textContent || '').replace(/[\s\u00a0\u200b\ufeff]/g, '');
      return text === '' && !d.querySelector('img,br,sup,sub');
    }

    /** 只保留脚注内允许的行内标签，剥掉属性与危险协议 */
    function sanitizeInline(html) {
      var allowed = {
        B: 1, STRONG: 1, I: 1, EM: 1, U: 1, S: 1, STRIKE: 1, DEL: 1,
        CODE: 1, A: 1, SPAN: 1, SUP: 1, SUB: 1, BR: 1
      };
      var doc = document.implementation.createHTMLDocument('ybh-fn');
      var root = doc.createElement('div');
      root.innerHTML = String(html || '');

      (function walk(node) {
        var child = node.firstChild;
        while (child) {
          var next = child.nextSibling;
          if (child.nodeType === 1) {
            var tag = child.tagName;
            if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'IFRAME' || tag === 'OBJECT') {
              node.removeChild(child);
            } else if (!allowed[tag]) {
              // 不允许的块级标签：拆掉外壳，保留文字/子节点
              while (child.firstChild) { node.insertBefore(child.firstChild, child); }
              node.removeChild(child);
            } else {
              var attrs = Array.prototype.slice.call(child.attributes || []);
              for (var i = 0; i < attrs.length; i++) {
                var name = attrs[i].name;
                if (tag === 'A' && (name === 'href' || name === 'title' || name === 'target')) { continue; }
                child.removeAttribute(name);
              }
              if (tag === 'A') {
                var href = child.getAttribute('href') || '';
                if (href && !/^(https?:|mailto:|tel:|#|\/)/i.test(href)) {
                  child.removeAttribute('href');
                }
                if (child.getAttribute('target')) {
                  child.setAttribute('rel', 'noopener');
                }
              }
              walk(child);
            }
          }
          child = next;
        }
      })(root);

      return root.innerHTML.trim();
    }

    function buildFnUI() {
      if (fnUI) { return fnUI; }

      var wrap = document.createElement('div');
      wrap.className = 'ybh-fn-ed';
      wrap.hidden = true;
      wrap.innerHTML = ''
        + '<div class="ybh-fn-ed__box" role="dialog" aria-modal="true" aria-label="编辑脚注">'
        + '  <div class="ybh-fn-ed__head"><strong>编辑脚注</strong>'
        + '    <span class="ybh-fn-ed__num" aria-hidden="true"></span>'
        + '    <button type="button" class="ybh-fn-ed__x" aria-label="关闭">×</button>'
        + '  </div>'
        + '  <div class="ybh-fn-ed__tools" role="toolbar" aria-label="脚注格式">'
        + '    <button type="button" data-cmd="bold" title="加粗"><b>B</b></button>'
        + '    <button type="button" data-cmd="italic" title="斜体"><i>I</i></button>'
        + '    <button type="button" data-cmd="underline" title="下划线"><u>U</u></button>'
        + '    <span class="ybh-fn-ed__sep"></span>'
        + '    <button type="button" data-cmd="link" title="插入链接">链接</button>'
        + '    <button type="button" data-cmd="unlink" title="取消链接">取消链接</button>'
        + '  </div>'
        + '  <div class="ybh-fn-ed__edit" contenteditable="true" spellcheck="true" role="textbox" aria-multiline="false"></div>'
        + '  <div class="ybh-fn-ed__foot">'
        + '    <span class="ybh-fn-ed__hint">Ctrl+Enter 保存 · Esc 取消</span>'
        + '    <button type="button" class="ybh-fn-ed__btn is-danger" data-act="delete">删除脚注</button>'
        + '    <button type="button" class="ybh-fn-ed__btn" data-act="cancel">取消</button>'
        + '    <button type="button" class="ybh-fn-ed__btn is-primary" data-act="save">保存</button>'
        + '  </div>'
        + '</div>';
      document.body.appendChild(wrap);

      var ui = {
        wrap: wrap,
        box: wrap.querySelector('.ybh-fn-ed__box'),
        edit: wrap.querySelector('.ybh-fn-ed__edit'),
        num: wrap.querySelector('.ybh-fn-ed__num'),
        chip: null,
        isNew: false,
        fallback: ''
      };

      ui.edit.addEventListener('paste', function (e) {
        e.preventDefault();
        var text = '';
        try {
          text = (e.clipboardData || window.clipboardData).getData('text/plain') || '';
        } catch (err) { text = ''; }
        text = text.replace(/\r\n?/g, '\n').replace(/\n+/g, ' ');
        if (text) { document.execCommand('insertText', false, text); }
      });

      ui.edit.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
          e.preventDefault();
          cancelFn();
          return;
        }
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
          e.preventDefault();
          saveFn();
          return;
        }
        if (e.key === 'Enter') {
          // 脚注是行内内容，回车用空格代替，避免插入 <div> 把正文结构撑开
          e.preventDefault();
          document.execCommand('insertText', false, ' ');
        }
      });

      Array.prototype.forEach.call(wrap.querySelectorAll('[data-cmd]'), function (btn) {
        btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
        btn.addEventListener('click', function () {
          var cmd = btn.getAttribute('data-cmd');
          if (cmd === 'link') {
            var url = window.prompt('链接地址（https://…）', 'https://');
            if (url) { document.execCommand('createLink', false, url); }
          } else if (cmd === 'unlink') {
            document.execCommand('unlink', false, null);
          } else {
            document.execCommand(cmd, false, null);
          }
          ui.edit.focus();
        });
      });

      wrap.querySelector('.ybh-fn-ed__x').addEventListener('click', cancelFn);
      wrap.querySelector('[data-act="cancel"]').addEventListener('click', cancelFn);
      wrap.querySelector('[data-act="save"]').addEventListener('click', saveFn);
      wrap.querySelector('[data-act="delete"]').addEventListener('click', function () {
        if (!ui.chip) { return; }
        removeChip(ui.chip, true);
        closeFn();
        editor.nodeChanged();
        toast('已删除脚注', 'ok');
      });

      wrap.addEventListener('mousedown', function (e) {
        if (e.target === wrap) { cancelFn(); }
      });

      fnUI = ui;
      return ui;
    }

    function positionFnUI() {
      if (!fnUI || !fnUI.chip) { return; }
      var iframe = editor.iframeElement;
      if (!iframe && editor.getContentAreaContainer) {
        iframe = editor.getContentAreaContainer().querySelector('iframe');
      }
      if (!iframe) { return; }

      try { fnUI.chip.scrollIntoView({ block: 'center' }); } catch (e) { /* 忽略 */ }

      var ir = iframe.getBoundingClientRect();
      var r = fnUI.chip.getBoundingClientRect();
      var bw = fnUI.box.offsetWidth || 360;
      var bh = fnUI.box.offsetHeight || 220;
      var top = ir.top + r.bottom + 10;
      var left = ir.left + r.left;

      if (top + bh > window.innerHeight - 8) {
        top = ir.top + r.top - bh - 10;
      }
      if (top < 8) { top = 8; }
      if (left + bw > window.innerWidth - 8) {
        left = window.innerWidth - bw - 8;
      }
      if (left < 8) { left = 8; }

      fnUI.box.style.top = top + 'px';
      fnUI.box.style.left = left + 'px';
    }

    function closeFn() {
      if (!fnUI) { return; }
      if (fnUI.chip) {
        fnUI.chip.classList.remove(CHIP_EDITING);
        fnUI.chip = null;
      }
      fnUI.wrap.hidden = true;
      fnUI.isNew = false;
      fnUI.fallback = '';
      try { editor.getWin().removeEventListener('scroll', closeFn); } catch (e) { /* 忽略 */ }
      window.removeEventListener('resize', positionFnUI);
    }

    function removeChip(chip, restoreFallback) {
      if (!chip || !chip.parentNode) { return; }
      if (fnUI && fnUI.isNew && fnUI.fallback) {
        var textNode = document.createTextNode(fnUI.fallback);
        chip.parentNode.replaceChild(textNode, chip);
      } else if (restoreFallback && fnUI && fnUI.isNew && !fnUI.fallback) {
        chip.parentNode.removeChild(chip);
      } else {
        chip.parentNode.removeChild(chip);
      }
      decorateChips();
      try { editor.undoManager.add(); } catch (e) { /* 忽略 */ }
      editor.setDirty(true);
      editor.nodeChanged();
    }

    function openFootnoteEditor(chip, isNew, fallback) {
      if (!USE_FOOTNOTE_DIALOG || !chip) { return; }
      var ui = buildFnUI();

      // 已经开着另一条：先保存当前，避免切过去时丢掉编辑
      if (ui.chip && ui.chip !== chip && !ui.wrap.hidden) {
        saveFn(true);
      }

      ui.chip = chip;
      ui.isNew = !!isNew;
      ui.fallback = fallback || '';
      ui.edit.innerHTML = chip.innerHTML || '';
      // 新建且没有选中文字时，chip 里先放 PLACEHOLDER 以便被 TinyMCE 插入；
      // 浮层里显示为空（用 CSS 的 :empty 占位提示）。
      if (isNew && !fallback && (chip.textContent || '').trim() === PLACEHOLDER) {
        ui.edit.innerHTML = '';
      }

      var idx = chipNodes().indexOf(chip);
      ui.num.textContent = idx >= 0 ? ('#' + (idx + 1)) : '';
      ui.wrap.hidden = false;
      chip.classList.add(CHIP_EDITING);

      positionFnUI();
      setTimeout(function () { focusEnd(ui.edit); }, 30);

      try { editor.getWin().addEventListener('scroll', closeFn); } catch (e) { /* 忽略 */ }
      window.addEventListener('resize', positionFnUI);
    }

    function cancelFn() {
      if (!fnUI || !fnUI.chip) {
        closeFn();
        return;
      }
      // 新建的脚注取消时还原成原来的选中文字（或直接删掉）
      if (fnUI.isNew) {
        removeChip(fnUI.chip, true);
        closeFn();
        editor.focus();
        return;
      }
      closeFn();
      editor.focus();
    }

    function saveFn(keepOpenForNext) {
      if (!fnUI || !fnUI.chip) { return; }
      var chip = fnUI.chip;
      var html = sanitizeInline(fnUI.edit.innerHTML);

      if (inlineIsEmpty(html)) {
        removeChip(chip, true);
        closeFn();
        editor.focus();
        toast('空脚注已删除', 'ok');
        return;
      }

      chip.innerHTML = html;
      decorateChips();
      try { editor.undoManager.add(); } catch (e) { /* 忽略 */ }
      editor.setDirty(true);
      editor.nodeChanged();
      closeFn();

      try {
        var rng = editor.dom.createRng();
        rng.setStartAfter(chip);
        rng.collapse(true);
        editor.selection.setRng(rng);
        editor.focus();
      } catch (e) { /* 忽略 */ }

      if (!keepOpenForNext) {
        toast('脚注已保存', 'ok');
      }
    }

    /* ==================================================================
     * 脚注：点击 / 插入
     * ================================================================ */

    editor.on('click', function (e) {
      var chip = e.target ? editor.dom.getParent(e.target, 'span.' + CHIP) : null;
      if (!chip) { return; }

      if (USE_FOOTNOTE_DIALOG) {
        if (fnUI && fnUI.chip === chip && !fnUI.wrap.hidden) { return; }
        if (e.preventDefault) { e.preventDefault(); }
        openFootnoteEditor(chip, false, '');
        return;
      }

      // 前台保持原来的「点开就地编辑」：选中整条注释内容
      if (chipAtCaret() === chip) { return; }
      var rng2 = editor.dom.createRng();
      rng2.selectNodeContents(chip);
      editor.selection.setRng(rng2);
      editor.nodeChanged();
    });

    function currentChip() {
      var found = chipAtCaret();
      if (found) { return found; }
      var node2 = editor.selection.getNode();
      var found2 = node2 ? editor.dom.getParent(node2, 'span.' + CHIP) : null;
      if (found2) { return found2; }
      var all = chipNodes();
      return all.length ? all[all.length - 1] : null;
    }

    function insertFootnote() {
      var selected = '';
      try {
        selected = editor.selection.getContent({ format: 'text' }) || '';
      } catch (e) { selected = ''; }
      selected = selected.replace(/\s+/g, ' ').trim();

      // 空 inline 元素会被 TinyMCE 直接丢掉（实测），先用占位文字占住位置
      var html = '<span class="' + CHIP + '">' + (selected ? editor.dom.encode(selected) : PLACEHOLDER) + '</span>';
      editor.execCommand('mceInsertContent', false, html);

      var chip = currentChip();
      decorateChips();
      editor.setDirty(true);
      editor.nodeChanged();

      if (!chip) { return; }
      if (USE_FOOTNOTE_DIALOG) {
        openFootnoteEditor(chip, true, selected);
        return;
      }

      // 前台：选中注释文字，直接打字即可覆盖
      var rng = editor.dom.createRng();
      rng.selectNodeContents(chip);
      editor.selection.setRng(rng);
    }

    /* ==================================================================
     * 首行缩进：0 / 1 / 2 / 3 / 4 字
     * ================================================================ */

    function targetBlocks() {
      var out = [];
      var body = editor.getBody();
      var all = body.querySelectorAll(BLOCK_SEL);
      var rng;
      try { rng = editor.selection.getRng(); } catch (e) { rng = null; }
      if (rng) {
        for (var i = 0; i < all.length; i++) {
          try {
            if (rng.intersectsNode(all[i])) { out.push(all[i]); }
          } catch (e2) { /* 忽略 */ }
        }
      }
      if (!out.length) {
        var one = editor.dom.getParent(editor.selection.getStart(), BLOCK_SEL, body);
        if (one) { out.push(one); }
      }
      return out;
    }

    function applyIndent(level) {
      var blocks = targetBlocks();
      if (!blocks.length) {
        toast('先把光标放进正文段落里', 'info');
        return;
      }
      level = parseInt(level, 10) || 0;
      for (var i = 0; i < blocks.length; i++) {
        for (var c = 0; c < INDENT_CLASSES.length; c++) {
          editor.dom.removeClass(blocks[i], INDENT_CLASSES[c]);
        }
        if (level > 0) {
          editor.dom.addClass(blocks[i], 'ybh-indent-' + level);
        }
      }
      editor.setDirty(true);
      editor.nodeChanged();
      toast(level > 0
        ? ('已设置首行缩进 ' + level + ' 字（' + blocks.length + ' 段）')
        : ('已取消首行缩进（' + blocks.length + ' 段）'), 'ok');
    }

    function indentMenu() {
      var menu = [{ text: '取消首行缩进', onclick: function () { applyIndent(0); } }];
      for (var i = 0; i < INDENT_LEVELS.length; i++) {
        (function (n) {
          menu.push({
            text: '首行缩进 ' + n + ' 字',
            onclick: function () { applyIndent(n); }
          });
        })(INDENT_LEVELS[i]);
      }
      return menu;
    }

    /* ==================================================================
     * 查找 / 替换（转发到页面级面板）
     * ================================================================ */

    function openFindReplace(withReplace) {
      var h = host();
      if (h && h.openFindReplace) {
        h.openFindReplace(!!withReplace);
      } else {
        window.alert('查找/替换面板尚未加载完成，请刷新页面后再试。');
      }
    }

    /* ==================================================================
     * 上标 / 下标
     * ================================================================ */

    function toggleScript(which) {
      editor.execCommand(which === 'sub' ? 'subscript' : 'superscript');
      editor.nodeChanged();
    }

    function scriptState(which) {
      try {
        return !!editor.queryCommandState(which === 'sub' ? 'subscript' : 'superscript');
      } catch (e) {
        return false;
      }
    }

    /* ==================================================================
     * 按钮注册（TinyMCE 4 / 5 双兼容）
     * ================================================================ */

    function addBtn(name, cfg) {
      var icon = cfg.icon || '';
      var text = cfg.text || '';
      if (editor.ui && editor.ui.registry && editor.ui.registry.addButton) {
        if (cfg.state) {
          editor.ui.registry.addToggleButton(name, {
            text: text,
            icon: icon,
            tooltip: cfg.tooltip,
            onAction: cfg.action,
            onSetup: function (btn) {
              var handler = function () { btn.setActive(!!cfg.state()); };
              editor.on('nodeChange', handler);
              return function () { editor.off('nodeChange', handler); };
            }
          });
        } else {
          editor.ui.registry.addButton(name, {
            text: text,
            icon: icon,
            tooltip: cfg.tooltip,
            onAction: cfg.action
          });
        }
        return;
      }

      if (editor.addButton) {
        var btn = {
          icon: icon || undefined,
          text: text || undefined,
          tooltip: cfg.tooltip,
          onclick: cfg.action
        };
        if (cfg.state) {
          btn.onPostRender = function () {
            var self = this;
            editor.on('nodeChange', function () { self.active(!!cfg.state()); });
          };
        }
        editor.addButton(name, btn);
      }
    }

    function addMenuBtn(name, cfg) {
      if (editor.ui && editor.ui.registry && editor.ui.registry.addMenuButton) {
        editor.ui.registry.addMenuButton(name, {
          icon: cfg.icon,
          tooltip: cfg.tooltip,
          fetch: function (cb) {
            cb(cfg.menu.map(function (item) {
              return { type: 'menuitem', text: item.text, onAction: item.onclick };
            }));
          }
        });
        return;
      }
      if (editor.addButton) {
        editor.addButton(name, {
          type: 'menubutton',
          icon: cfg.icon,
          tooltip: cfg.tooltip,
          menu: cfg.menu
        });
      }
    }

    addBtn('ybh_sup', {
      icon: 'superscript',
      tooltip: '上标 / 角标（如 x²、注①）　Ctrl+Shift+=',
      action: function () { toggleScript('sup'); },
      state: function () { return scriptState('sup'); }
    });

    addBtn('ybh_sub', {
      icon: 'subscript',
      tooltip: '下标 / 角标（如 H₂O）　Ctrl+=',
      action: function () { toggleScript('sub'); },
      state: function () { return scriptState('sub'); }
    });

    addBtn('ybh_footnote', {
      icon: 'dashicon dashicons-format-aside',
      tooltip: USE_FOOTNOTE_DIALOG
        ? '插入 / 编辑脚注（点击正文里的编号可精确编辑）'
        : '插入脚注（正文处显示上标编号，文末自动生成注释列表）',
      action: insertFootnote
    });

    addMenuBtn('ybh_indent', {
      icon: 'dashicon dashicons-editor-indent',
      tooltip: '首行缩进：0 / 1 / 2 / 3 / 4 字',
      menu: indentMenu()
    });

    addBtn('ybh_findreplace', {
      icon: 'dashicon dashicons-search',
      tooltip: '查找 / 替换（Ctrl+F 查找，Ctrl+H 替换；回车连续下一处）',
      action: function () { openFindReplace(false); }
    });

    /* ==================================================================
     * 可视区快捷键
     * ================================================================ */
    editor.on('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey) || e.altKey) { return; }
      var key = (e.key || '').toLowerCase();
      var code = e.keyCode || e.which;

      if (key === 's' || code === 83) {
        e.preventDefault();
        e.stopPropagation();
        var hSave = host();
        if (hSave && hSave.save) { hSave.save(); }
        return;
      }

      var isF = (key === 'f' || code === 70);
      var isH = (key === 'h' || code === 72);
      if (isF || isH) {
        e.preventDefault();
        e.stopPropagation();
        openFindReplace(isH);
        return;
      }

      if (key === '=' || key === '+' || code === 187) {
        e.preventDefault();
        e.stopPropagation();
        toggleScript(e.shiftKey ? 'sup' : 'sub');
      }
    });
  });
})();
