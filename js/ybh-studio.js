/**
 * YBH · 翻译工作室的表单兜底（T66j）
 *
 * ===================================================================
 * 为什么需要这一段
 * ===================================================================
 *   实测：工作室里点「提交提案」，浏览器跳到了
 *   `/i18n/[object%20HTMLInputElement]`（404）—— 是**主题的 pjax 劫持了表单提交**，
 *   拼出来的地址是坏的（pjax 的 exclude 只认 `a[data-no-pjax]`，不认表单）。
 *   表现就是"点了提交没反应/页面 404、提案没提交"。
 *
 *   修法：在**捕获阶段**拦下 submit（`stopImmediatePropagation` 让主题的处理器收不到），
 *   然后用 `HTMLFormElement.prototype.submit.call(form)` 走浏览器的**原生提交** ——
 *   原生提交不触发 submit 事件，所以不会再被任何脚本二次拦截。
 *
 *   只处理 `.ybh-st` 里的表单，站点别的表单（搜索、评论）不受影响。
 */
(function () {
  'use strict';

  function nativeSubmit(form, submitter) {
    var action;
    if (submitter && submitter.form === form && submitter.name && !submitter.disabled) {
      // Native submit() omits the clicked button from the form data.
      action = document.createElement('input');
      action.type = 'hidden';
      action.name = submitter.name;
      action.value = submitter.value;
      form.appendChild(action);
    }
    try { HTMLFormElement.prototype.submit.call(form); }
    finally { if (action) { action.remove(); } }
  }

  function onSubmit(e) {
    var form = e.target;
    if (!form || form.tagName !== 'FORM') { return; }
    if (!form.closest || !form.closest('.ybh-st')) { return; }
    // 让主题/插件的提交拦截收不到这个事件
    e.stopImmediatePropagation();
    e.preventDefault();
    nativeSubmit(form, e.submitter);
  }

  // 捕获阶段（第三个参数 true）：比主题绑在冒泡阶段的处理器更早拿到事件
  document.addEventListener('submit', onSubmit, true);

  // 给工作室里的表单加上标记（万一以后主题改成认这个属性，也能直接生效）
  function mark() {
    var forms = document.querySelectorAll('.ybh-st form');
    for (var i = 0; i < forms.length; i++) {
      forms[i].setAttribute('data-no-pjax', '');
      forms[i].setAttribute('data-no-ajax', '');
    }
    bindReviewSelection();
    bindFmtButtons();
    bindPaneNav();
  }

  function bindReviewSelection() {
    var form = document.getElementById('ybh-st-bulk');
    if (!form || form.dataset.selectionBound) { return; }
    form.dataset.selectionBound = '1';
    var fields = Array.from(form.elements);
    var boxes = fields.filter(function (input) { return input.type === 'checkbox' && input.name === 'ids[]'; });
    var actions = fields.filter(function (button) { return button.type === 'submit'; });
    var selectAll = document.getElementById('ybh-st-selall');
    var clear = document.getElementById('ybh-st-clear');
    var status = document.getElementById('ybh-st-selection');
    function refresh() {
      var count = boxes.filter(function (box) { return box.checked; }).length;
      status.textContent = status.dataset.format.replace('%d', String(count));
      selectAll.disabled = count === boxes.length;
      clear.disabled = !count;
      actions.forEach(function (button) { button.disabled = !count; });
    }
    selectAll.addEventListener('click', function () {
      boxes.forEach(function (box) { box.checked = true; });
      refresh();
    });
    clear.addEventListener('click', function () {
      boxes.forEach(function (box) { box.checked = false; });
      refresh();
    });
    boxes.forEach(function (box) { box.addEventListener('change', refresh); });
    selectAll.hidden = clear.hidden = status.hidden = !boxes.length;
    refresh();
  }

  /*
   * T68b · 词条切换不刷页：拦截左栏词条链接，fetch `?partial=pane` 片段
   * 就地替换右栏，URL 照旧 pushState（刷新/分享语义不变）。
   * 翻页/筛选/搜索仍走整页加载（它们会改左栏本身）。
   */
  function bindPaneNav() {
    var links = document.querySelectorAll('.ybh-st__slist a[href]');
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      if (a.getAttribute('data-pane-bound') === '1') { continue; }
      a.setAttribute('data-pane-bound', '1');
      a.addEventListener('click', function (e) {
        var a = e.currentTarget;
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        e.preventDefault();
        var pane = document.querySelector('.ybh-st__pane-right');
        if (!pane) { location.href = a.href; return; }
        var url;
        try { url = new URL(a.href, location.href); } catch (err) { location.href = a.href; return; }
        url.searchParams.set('partial', 'pane');
        pane.classList.add('is-loading');
        fetch(url.toString(), { credentials: 'same-origin' })
          .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error(String(r.status))); })
          .then(function (html) {
            try {
              history.pushState({}, '', a.pathname + a.search + (a.hash || ''));
            } catch (e2) {}
            pane.innerHTML = html;
            pane.classList.remove('is-loading');
            if (pane.scrollIntoView) { pane.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
            mark();                       // 新右栏里的表单标记/格式按钮重绑
          })
          .catch(function () {
            pane.classList.remove('is-loading');
            location.href = a.href;       // 片段失败就整页走
          });
      });
    }
  }

  /*
   * T68 · 分段翻译的格式按钮：把选中文本用 HTML 标记包起来。
   * `data-fmt` 的值形如 `<b>|</b>`，`|` 是选中内容的位置；没有选中时插到光标处。
   * 纯 DOM 操作（selectionStart/End + setRangeText），不依赖任何编辑器。
   */
  function bindFmtButtons() {
    var btns = document.querySelectorAll('.ybh-st__fmt');
    for (var i = 0; i < btns.length; i++) {
      if (btns[i].getAttribute('data-fmt-bound') === '1') { continue; }
      btns[i].setAttribute('data-fmt-bound', '1');
      btns[i].addEventListener('click', function () {
        var tpl = this.getAttribute('data-fmt') || '|';
        var bar = this.closest ? this.closest('.ybh-st__fmt-row') : null;
        var wrap = bar ? bar.parentElement : null;
        var ta = wrap ? wrap.querySelector('textarea[name="proposal"]') : null;
        if (!ta) { return; }
        var at = tpl.indexOf('|');
        var pre = at >= 0 ? tpl.slice(0, at) : tpl;
        var post = at >= 0 ? tpl.slice(at + 1) : '';
        var s = ta.selectionStart, e = ta.selectionEnd;
        var sel = ta.value.slice(s, e);
        ta.setRangeText(pre + sel + post, s, e, 'end');
        ta.focus();
        // 把光标/选区放回包好的内容上
        if (sel !== '') {
          ta.setSelectionRange(s + pre.length, s + pre.length + sel.length);
        } else {
          ta.setSelectionRange(s + pre.length, s + pre.length);
        }
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mark);
  } else {
    mark();
  }
  // pjax 换页回来（工作室页面本身不被 pjax 替换，但保险起见重绑一次）
  document.addEventListener('pjax:complete', mark);
  document.addEventListener('pjax:end', mark);
})();
