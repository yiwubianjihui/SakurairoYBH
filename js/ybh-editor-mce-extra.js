/**
 * YBH · 前台 TinyMCE 扩展按钮（T89）
 *
 * 补四个内核没有、但写作时很常用的按钮：
 *
 *   ybh_ruby    注音（<ruby>汉字<rt>读音</rt></ruby>）
 *   ybh_code    行内代码（<code>…</code>）
 *   ybh_math    行内公式定界符 \( \)，光标落在中间
 *   ybh_source  源码视图（弹层由页面控制器提供）
 *
 * 脚注 / 上下标 / 首行缩进 / 查找替换不在这里 —— 它们由后台同一个
 * `js/ybh-editor.js` 插件注册，前台写作页会原样加载。
 *
 * 本文件只通过 frontend-editor-mce.php 的 mce_external_plugins 进入
 * 前台写作页，后台经典编辑器不会加载它。
 */
(function () {
  'use strict';

  if (typeof tinymce === 'undefined' || !tinymce.PluginManager) {
    return;
  }

  /** 页面控制器暴露的宿主对象（源码弹层等） */
  function host() {
    try {
      return window.parent && window.parent.YBH_Editor
        ? window.parent.YBH_Editor
        : (window.YBH_Editor || null);
    } catch (e) {
      return null;
    }
  }

  /** 选中文本（纯文本），没有选中就返回空串 */
  function selectedText(editor) {
    try {
      return String(editor.selection.getContent({ format: 'text' }) || '').trim();
    } catch (e) {
      return '';
    }
  }

  /** TinyMCE 4 / 5 双兼容的按钮注册（与 js/ybh-editor.js 同一套写法） */
  function addButton(editor, name, cfg) {
    if (editor.ui && editor.ui.registry && editor.ui.registry.addButton) {
      if (cfg.state) {
        editor.ui.registry.addToggleButton(name, {
          text: cfg.text,
          icon: cfg.icon,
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
          text: cfg.text,
          icon: cfg.icon,
          tooltip: cfg.tooltip,
          onAction: cfg.action
        });
      }
      return;
    }

    if (editor.addButton) {
      editor.addButton(name, {
        text: cfg.text,
        icon: cfg.icon,
        tooltip: cfg.tooltip,
        onclick: cfg.action,
        onPostRender: cfg.state ? function () {
          var btn = this;
          editor.on('nodeChange', function () {
            btn.active(!!cfg.state());
          });
        } : undefined
      });
    }
  }

  function openRubyDialog(editor) {
    var base = selectedText(editor);

    function insert(baseText, rtText) {
      baseText = String(baseText || '').trim();
      rtText = String(rtText || '').trim();
      if (!baseText || !rtText) {
        window.alert('汉字和读音都要填。');
        return;
      }
      editor.insertContent(
        '<ruby>' + editor.dom.encode(baseText) +
        '<rt>' + editor.dom.encode(rtText) + '</rt></ruby>'
      );
      editor.nodeChanged();
    }

    // TinyMCE 5+
    if (editor.ui && editor.ui.registry && editor.windowManager && tinymce.majorVersion >= 5) {
      editor.windowManager.open({
        title: '注音',
        body: {
          type: 'panel',
          items: [
            { type: 'input', name: 'base', label: '汉字', value: base },
            { type: 'input', name: 'rt', label: '读音（假名 / 拼音）' }
          ]
        },
        buttons: [
          { type: 'cancel', text: '取消' },
          { type: 'submit', text: '插入', primary: true }
        ],
        onSubmit: function (api) {
          var data = api.getData();
          insert(data.base, data.rt);
          api.close();
        }
      });
      return;
    }

    // TinyMCE 4（WordPress 当前内核）
    if (editor.windowManager) {
      editor.windowManager.open({
        title: '注音',
        body: [
          { type: 'textbox', name: 'base', label: '汉字', value: base },
          { type: 'textbox', name: 'rt', label: '读音（假名 / 拼音）' }
        ],
        onsubmit: function (e) {
          insert(e.data.base, e.data.rt);
        }
      });
      return;
    }

    // 最后兜底：原生 prompt
    var b = window.prompt('要注音的汉字：', base);
    if (b === null) { return; }
    var r = window.prompt('读音（假名 / 拼音）：', '');
    if (r === null) { return; }
    insert(b, r);
  }

  /** 插入 \( \) 并把光标放到两个定界符中间 */
  function insertMath(editor) {
    var win = editor.getWin();
    editor.insertContent('&#92;(&#92;)');

    try {
      var sel = win.getSelection ? win.getSelection() : null;
      if (sel && typeof sel.modify === 'function') {
        sel.modify('move', 'backward', 'character');
        sel.modify('move', 'backward', 'character');
      } else {
        // 兜底：把选区收到插入点前两个字符
        var rng = editor.selection.getRng();
        if (rng.startContainer && rng.startContainer.nodeType === 3) {
          var off = Math.max(0, rng.startOffset - 2);
          rng.setStart(rng.startContainer, off);
          rng.collapse(true);
          editor.selection.setRng(rng);
        }
      }
    } catch (e) { /* 光标位置只是便利，插不进去也不影响内容 */ }

    editor.nodeChanged();
  }

  tinymce.PluginManager.add('ybh_fe_extra', function (editor) {
    /* TinyMCE 4 在插件加载阶段还没有 editor.formatter（实测 v4.9.11：
       `editor.formatter` 为 undefined），所以格式化器要等 init 再注册。 */
    editor.on('init', function () {
      try {
        editor.formatter.register('ybh_inline_code', { inline: 'code' });
      } catch (e) { /* 注册失败时按钮仍可插入 <code> 包裹（见 action 的兜底） */ }
      setTimeout(syncEmptyClass, 0);
    });

    /* 空正文占位符：TinyMCE 本身没有 placeholder，用 body class + CSS 实现。
       图片 / 表格 / 分隔线也算内容，避免有图时占位文字还压在上面。 */
    function syncEmptyClass() {
      var body;
      try { body = editor.getBody(); } catch (e) { return; }
      if (!body) { return; }
      var text = String(body.textContent || '')
        .replace(/[\s\u00a0\u200b\ufeff]/g, '');
      var hasBlock = !!body.querySelector('img,hr,table,iframe,video,audio,pre,blockquote,figure');
      body.classList.toggle('ybh-fe-empty', text === '' && !hasBlock);
    }
    editor.on('change SetContent keyup undo redo', function () {
      setTimeout(syncEmptyClass, 0);
    });

    addButton(editor, 'ybh_code', {
      text: '代码',
      tooltip: '行内代码（等宽字体，适合命令、变量名、短代码）',
      action: function () {
        try {
          editor.formatter.toggle('ybh_inline_code');
        } catch (e) {
          // 格式化器不可用时的兜底：把选中文字包进 <code>
          var sel = selectedText(editor);
          if (sel) {
            editor.insertContent('<code>' + editor.dom.encode(sel) + '</code>');
          }
        }
        editor.nodeChanged();
      },
      state: function () {
        try { return !!editor.formatter.match('ybh_inline_code'); } catch (e) { return false; }
      }
    });

    addButton(editor, 'ybh_ruby', {
      text: '注音',
      tooltip: '给选中的汉字加读音（<ruby>）',
      action: function () { openRubyDialog(editor); }
    });

    addButton(editor, 'ybh_math', {
      text: '公式',
      tooltip: '插入行内公式定界符 \\( \\)，在中间写 LaTeX',
      action: function () { insertMath(editor); }
    });

    addButton(editor, 'ybh_source', {
      text: '源码',
      tooltip: '查看 / 编辑 HTML 源码',
      action: function () {
        var h = host();
        if (h && typeof h.openSource === 'function') {
          h.openSource();
        } else {
          window.alert('源码面板还没准备好，请刷新页面后再试。');
        }
      }
    });
  });
})();
