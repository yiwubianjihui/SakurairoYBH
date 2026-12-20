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

  // D22: count the actual argument index, type and multiplicity, including reordering.
  function placeholderList(text) {
    var result = [], auto = 1;
    var pattern = /%%|%(?:([0-9]{1,21})\$)?([sd])/g;
    var token;
    while ((token = pattern.exec(text))) {
      if (token[0] === '%%') continue;
      var index = token[1] ? Number(token[1]) : auto++;
      if (Number.isSafeInteger(index) && index > 0) result.push(index + ':' + token[2]);
    }
    return result.sort().join(',');
  }

  function checkProposal(form) {
    var field = form.elements.namedItem('proposal');
    var original = form.elements.namedItem('msgid');
    var kind = form.elements.namedItem('obj_type');
    if (!field || !original || !kind) return true;
    var message = '';
    if (!field.value.trim()) message = '请输入译文。';
    else if (Array.from(field.value).length > 20000 || Array.from(original.value).length > 20000) {
      message = '原文和译文各自不得超过 20000 个字符。';
    } else if (kind.value === 'string' && placeholderList(original.value) !== placeholderList(field.value)) {
      message = '请保留原文占位符的编号、类型和次数。';
    }
    if (!message) return true;
    field.setCustomValidity(message);
    field.reportValidity();
    field.setCustomValidity('');
    return false;
  }

  function onSubmit(e) {
    var form = e.target;
    if (!form || form.tagName !== 'FORM') { return; }
    if (!form.closest || !form.closest('.ybh-st')) { return; }
    // 让主题/插件的提交拦截收不到这个事件
    e.stopImmediatePropagation();
    e.preventDefault();
    if (!checkProposal(form)) return;
    form.dispatchEvent(new Event('ybh:studio-leave', { bubbles: true }));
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
    const studio = document.getElementById('ybh-st');
    if (!studio || studio.dataset.initialized) return;
    studio.dataset.initialized = '1';
    const drafts = studio.dataset.scope ? bindDrafts(studio) : null;
    bindPaneNav(drafts, studio.dataset.scope);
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

  // One revision per language, source and signed-in session, local to this tab.
  // A failed POST must never consume a draft, even after several redirects.
  function bindDrafts(studio) {
    const prefix = 'ybh.studio.v1.';
    const namespace = prefix + studio.dataset.scope + '.';
    const records = new Map();
    const memoryOnly = new Set();
    const waiting = new Set();
    const selector = 'textarea[name=proposal][data-draft]';
    const timers = new WeakMap();
    // Keep the last confirmed value available to existing debounce/flush timers
    // while the IME is displaying a provisional spelling in the textarea.
    const composing = new WeakMap();
    const controls = new WeakMap();
    const maxAge = 24 * 60 * 60 * 1000;
    const labels = studio.dataset;
    let store = null;
    const url = new URL(location.href);
    const ack = url.searchParams.get('ybh_msg') === 'proposed' && url.searchParams.get('draft_ack');
    // With no space for the new text, the server can still acknowledge the
    // exact prior revision. A fresh persisted edit always gets a random id.
    function nextRevision(id) {
      return id.slice(0, 31) + ((parseInt(id[31], 16) + 1) % 16).toString(16);
    }
    function read() {
      try {
        store = window.sessionStorage;
        for (let i = store.length - 1; i >= 0; i--) {
          const name = store.key(i);
          if (!name || !name.startsWith(prefix)) continue;
          let record;
          try { record = JSON.parse(store.getItem(name)); } catch (_) { /* malformed entry */ }
          if (!record || typeof record.text !== 'string' || !Number.isFinite(record.at) ||
              Date.now() - record.at > maxAge || !/^[a-f0-9]{32}$/.test(record.rev)) {
            store.removeItem(name);
            continue;
          }
          if (!name.startsWith(namespace)) continue;
          if (ack && record.rev === ack) store.removeItem(name);
          else if (ack && nextRevision(record.rev) === ack) store.removeItem(name);
          else if (!memoryOnly.has(name.slice(namespace.length))) {
            records.set(name.slice(namespace.length), record);
          }
        }
      } catch (_) { store = null; }
    }
    read();
    if (url.searchParams.has('draft_ack')) {
      url.searchParams.delete('draft_ack');
      history.replaceState(history.state, '', url);
    }
    function revision() {
      return Array.from(crypto.getRandomValues(new Uint8Array(16)),
        byte => byte.toString(16).padStart(2, '0')).join('');
    }
    function indicator(field, message) {
      const panel = controls.get(field);
      if (!panel) return;
      panel.hidden = !message;
      panel.querySelector('[data-copy]').hidden = !memoryOnly.has(field.dataset.draft);
      studio.dispatchEvent(new Event('ybh:drafts-changed'));
      if (panel.firstChild.textContent !== message) panel.firstChild.textContent = message;
      panel.classList.toggle('is-warning', memoryOnly.has(field.dataset.draft));
    }
    function save(field) {
      clearTimeout(timers.get(field));
      waiting.delete(field);
      const key = field.dataset.draft;
      const text = composing.get(field) ?? field.value;
      const old = records.get(key);
      if (text === field.defaultValue) {
        records.delete(key);
        memoryOnly.delete(key);
        try { store?.removeItem(namespace + key); } catch (_) { /* storage disabled */ }
        indicator(field, '');
        return;
      }
      if (old && old.text === text && !memoryOnly.has(key)) return;
      const record = { text, at: Date.now(), rev: revision() };
      records.set(key, record);
      memoryOnly.add(key);
      if (store) {
        try {
          // Refuse a new slot rather than silently dropping an unrelated translation.
          if (records.size <= 80 || store.getItem(namespace + key) !== null) {
            store.setItem(namespace + key, JSON.stringify(record));
            memoryOnly.delete(key);
          }
        } catch (_) { /* quota or browser privacy settings */ }
      }
      indicator(field, memoryOnly.has(key) ? labels.unsaved : labels.saved);
    }
    function flush() { Array.from(waiting).forEach(save); }
    function restore(container) {
      container.querySelectorAll(selector).forEach(field => {
        const key = field.dataset.draft;
        if (!controls.has(field)) {
          const bar = document.createElement('div');
          const status = document.createElement('span');
          const discard = document.createElement('button');
          status.setAttribute('role', 'status');
          bar.className = 'ybh-st__draft';
          discard.type = 'button';
          discard.textContent = labels.discard;
          discard.addEventListener('click', () => {
            if (!window.confirm(labels.confirm)) return;
            composing.delete(field);
            field.value = field.defaultValue;
            save(field);
            field.focus();
          });
          const copy = document.createElement('button');
          copy.type = 'button';
          copy.dataset.copy = '';
          copy.textContent = labels.copy;
          copy.addEventListener('click', async () => {
            try {
              await navigator.clipboard.writeText(field.value);
              status.textContent = labels.copied;
            } catch (_) {
              field.focus();
              field.select();
              status.textContent = labels.manualCopy;
            }
          });
          bar.append(status, discard, copy);
          controls.set(field, bar);
          field.after(bar);
        }
        const record = records.get(key);
        field.value = record ? record.text : field.defaultValue;
        indicator(field, record ? (memoryOnly.has(key) ? labels.unsaved : labels.restored) : '');
      });
    }
    function schedule(field) {
      waiting.add(field);
      clearTimeout(timers.get(field));
      timers.set(field, setTimeout(() => save(field), 350));
    }
    studio.addEventListener('compositionstart', event => {
      const field = event.target;
      if (field.matches(selector)) composing.set(field, field.value);
    });
    studio.addEventListener('input', event => {
      const field = event.target;
      if (!field.matches(selector) || event.isComposing || composing.has(field)) return;
      schedule(field);
    });
    studio.addEventListener('compositionend', event => {
      // Commit and cancellation can both finish without a trailing input event.
      // If a final input follows, it simply resets the same field's timer.
      const field = event.target;
      if (composing.delete(field)) schedule(field);
    });
    studio.addEventListener('focusout', event => {
      if (waiting.has(event.target)) save(event.target);
    });
    studio.addEventListener('ybh:studio-leave', event => {
      flush();
      const form = event.target;
      const field = form.querySelector(selector);
      if (!field) return;
      save(field);
      form.querySelector('input[name=draft_revision]')?.remove();
      const record = records.get(field.dataset.draft);
      if (!record) return;
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'draft_revision';
      input.value = record.rev;
      if (memoryOnly.has(field.dataset.draft) && store) {
        try {
          const previous = JSON.parse(store.getItem(namespace + field.dataset.draft));
          if (/^[a-f0-9]{32}$/.test(previous?.rev)) input.value = nextRevision(previous.rev);
        } catch (_) { /* Do not consume an unrelated draft on a read error. */ }
      }
      form.append(input);
    });
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) flush();
    });
    window.addEventListener('beforeunload', event => {
      if (!studio.isConnected) return;
      flush();
      if (memoryOnly.size) {
        event.preventDefault();
        event.returnValue = '';
      }
    });
    window.addEventListener('pagehide', flush);
    window.addEventListener('pageshow', event => {
      if (!event.persisted || !studio.isConnected) return;
      for (const key of records.keys()) if (!memoryOnly.has(key)) records.delete(key);
      read();
      restore(studio);
    });
    restore(studio);
    return { flush, restore, has: key => records.has(key) };
  }

  // Keep partial navigation scoped to one server-rendered list and one language.
  function bindPaneNav(drafts, scope) {
    const pane = document.querySelector('.ybh-st__pane-right');
    if (!pane || pane.dataset.bound) return;
    const body = pane.querySelector('.ybh-st__pane-body');
    const steps = pane.querySelector('.ybh-st__steps');
    const links = Array.from(document.querySelectorAll('.ybh-st__slist a[href]'));
    if (!body || !steps || !links.length) return;
    const key = a => new URL(a.href).searchParams.get('unit');
    const current = () => body.querySelector('.ybh-st__detail')?.dataset.unit;
    const first = current();
    const initial = location.href;
    const locationUnit = () => location.href === initial ? first : new URL(location.href).searchParams.get('unit');
    let selected = links.findIndex(link => key(link) === first);
    if (selected < 0) return;
    pane.dataset.bound = '1';
    steps.hidden = false;
    const status = steps.querySelector('[role=status]');
    let pending = null;

    window.addEventListener('pageshow', event => {
      if (event.persisted && pane.isConnected) refresh();
    });
    pane.closest('.ybh-st')?.addEventListener('ybh:drafts-changed', refresh);
    function refresh() {
      links.forEach((link, index) => {
        link.parentElement.classList.toggle('is-sel', index === selected);
        if (index === selected) link.setAttribute('aria-current', 'true');
        else link.removeAttribute('aria-current');
        link.parentElement.classList.toggle('has-draft', !!drafts?.has(key(link)));
      });
      steps.querySelector('[data-step="-1"]').disabled = selected === 0;
      steps.querySelector('[data-step="1"]').disabled = selected === links.length - 1;
      status.textContent = (selected + 1) + ' / ' + links.length;
      const insert = body.querySelector('[data-insert-source]');
      if (insert) insert.hidden = false;
    }
    function stop() {
      if (pending) pending.abort();
      pending = null;
      pane.setAttribute('aria-busy', 'false');
    }
    async function load(index, fromHistory) {
      // popstate 已切换地址，但旧面板仍在显示。此时重选旧词条也是一次
      // 主动导航；保留后退目标，避免地址指向 A 而表单仍在编辑 B。
      const reselect = pending && !fromHistory && selected === index && locationUnit() !== current();
      stop();
      const link = links[index];
      if (reselect) history.pushState({ ybhUnit: key(link) }, '', link.href);
      if (!link || selected === index) { refresh(); return; }
      const task = pending = new AbortController();
      const url = new URL(link.href);
      url.searchParams.set('partial', 'pane');
      status.textContent = status.dataset.loading;
      pane.setAttribute('aria-busy', 'true');
      const timeout = setTimeout(() => task.abort(), 15000);
      try {
        const response = await fetch(url, { credentials: 'same-origin', signal: task.signal });
        if (!response.ok || response.redirected) throw new Error('Unexpected response');
        const html = await response.text();
        if (pending !== task) return;
        const fragment = document.createElement('template');
        fragment.innerHTML = html;
        const detail = fragment.content.firstElementChild;
        function completeForm() {
          if (!body.querySelector('textarea[name=proposal]')) return true;
          const editor = fragment.content.querySelector('textarea[name=proposal]');
          const form = editor?.closest('form');
          return form && editor.dataset.draft === key(link) && form.querySelector('input[name=msgid]') &&
            form.querySelector('input[name=ybh_act][value=propose]') && form.querySelector('button[type=submit]');
        }
        if (!detail?.matches('.ybh-st__detail') || detail.dataset.unit !== key(link) ||
            detail.dataset.scope !== scope || !completeForm()) {
          throw new Error('Wrong translation unit');
        }
        drafts?.flush();
        if (!fromHistory) history.pushState({ ybhUnit: key(link) }, '', link.href);
        body.replaceChildren(fragment.content);
        selected = index;
        drafts?.restore(body);
        body.querySelectorAll('form').forEach(form => {
          form.dataset.noPjax = '';
          form.dataset.noAjax = '';
        });
        refresh();
        if (!fromHistory) pane.scrollIntoView({ block: 'nearest' });
      } catch (err) {
        if (pending !== task) return;
        if (fromHistory || locationUnit() !== current()) history.replaceState({}, '', links[selected].href);
        status.textContent = status.dataset.failed;
      } finally {
        clearTimeout(timeout);
        if (pending === task) stop();
      }
    }
    links.forEach((link, i) => link.addEventListener('click', event => {
      if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      load(i, false);
    }));
    steps.addEventListener('click', event => {
      const button = event.target.closest('[data-step]');
      if (button) load(selected + Number(button.dataset.step), false);
    });
    body.addEventListener('click', event => {
      const insert = event.target.closest('[data-insert-source]');
      if (!insert) return;
      const field = insert.form.elements.namedItem('proposal');
      field.setRangeText(insert.form.elements.namedItem('msgid').value,
        field.selectionStart, field.selectionEnd, 'end');
      field.focus();
      field.dispatchEvent(new Event('input', { bubbles: true }));
    });
    body.addEventListener('input', () => {
      if (!pending) return;
      stop();
      if (location.href !== initial || key(links[selected]) !== first) {
        history.replaceState({}, '', links[selected].href);
      }
      refresh();
    });
    window.addEventListener('popstate', () => {
      if (!pane.isConnected) return;
      const unit = locationUnit();
      const index = links.findIndex(link => key(link) === unit);
      if (index !== -1) load(index, true);
    });
    refresh();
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
        ta.dispatchEvent(new Event('input', { bubbles: true }));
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
