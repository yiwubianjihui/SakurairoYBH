'use strict';

const control = (tag, names) => names.split(' ').map(id => '<' + tag + ' id="' + id + '"></' + tag + '>').join('');
const markup = '<!doctype html><meta name="viewport" content="width=device-width">' +
  '<main class="ybh-fe" data-state="draft" data-version="v1">' +
  '<div id="ybh-fe-editor" data-post="19" contenteditable></div>' +
  '<div class="studio-restore"><span></span><button></button><button></button></div>' +
  '<div id="studio-receipt"><strong></strong><span></span></div>' +
  '<input id="ybh-fe-title" value="合成稿件"><input id="ybh-fe-lang" value="zh"><input id="ybh-fe-tags">' +
  '<select id="studio-outline"></select><div id="studio-reader" hidden></div><div id="ybh-fe-side"></div>' +
  control('span', 'studio-live studio-local studio-selection ybh-fe-count ybh-fe-status') +
  control('button', 'studio-preview studio-focus studio-copies studio-export ybh-fe-save-draft ybh-fe-submit ybh-fe-side-toggle') +
  '</main>';

function setup() {
  const body = document.querySelector('[contenteditable]');
  body.innerHTML = ('<p>' + '文'.repeat(100) + '</p>').repeat(500);
  const listeners = new Map();
  const requests = [], queue = [], counters = {html: 0};
  const fire = type => (listeners.get(type.toLowerCase()) || []).forEach(fn => fn({type}));
  // Match TinyMCE's event sequence without requiring WordPress or a working server.
  const editor = {
    initialized: true,
    getBody: () => body,
    getDoc: () => document,
    selection: {getRng: () => ({collapsed: true})},
    on(names, fn) {
      for (const type of names.toLowerCase().split(' ')) {
        if (!listeners.has(type)) listeners.set(type, []);
        listeners.get(type).push(fn);
      }
    },
    getContent(options) {
      if (options?.format === 'text') return body.textContent;
      counters.html++;
      return body.innerHTML;
    },
    setContent(html) {
      body.innerHTML = html;
      fire('setcontent');
      fire('change');
    },
  };
  window.tinymce = {get: () => editor};
  window.YBH_FE = {ajaxUrl: '/save', saveAction: 'fixture', userId: 11};
  window.fetch = (url, opts) => new Promise((resolve, reject) => {
    if (url !== '/save') throw Error('Unexpected request');
    requests.push(opts.body.get('post_content'));
    queue.push({resolve, reject});
  });
  window.fixture = {editor, body, requests, queue, fire, counters};
}

async function safety() {
  const {editor, body, requests, queue, fire, counters} = window.fixture;
  const results = [];
  function check(condition, label) {
    results.push([Boolean(condition), label]);
  }
  const element = id => document.getElementById(id);
  const status = () => element('ybh-fe-status').dataset.kind;
  const save = () => element('ybh-fe-save-draft').click();
  const drafts = () => Object.keys(localStorage).filter(k => k.startsWith('ybh:studio:'))
    .map(k => JSON.parse(localStorage.getItem(k)).html);
  const append = char => {body.lastChild.firstChild.appendData(char); fire('input');};
  const hide = () => window.dispatchEvent(new Event('pagehide'));
  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
  async function settled() {
    for (let i = 0; i < 200 && status() === 'busy'; i++) await wait(10);
    if (status() === 'busy') throw Error('EDIT45: receipt timeout');
  }
  async function ok(extra = {}) {
    const data = {id: 19, version: 'v' + (1 + requests.length), status: 'draft', ...extra};
    queue.shift().resolve(new Response(JSON.stringify({success: true, data})));
    await settled();
  }

  counters.html = 0;
  for (let i = 0; i < 60; i++) append('甲');
  check(counters.html === 0 && requests.length === 0, 'typing does not serialize the full manuscript');
  hide();
  check(drafts().includes(body.innerHTML), 'pagehide preserves live editor content');

  counters.html = 0;
  save();
  check(counters.html === 1 && requests[0] === body.innerHTML, 'single HTML read for save and local copy');
  body.lastChild.firstChild.appendData('乙');
  await ok();
  check(status() === 'warn' && drafts().includes(body.innerHTML), 'receipt preserves unannounced changes');

  const previous = drafts()[0], original = editor.getContent;
  editor.getContent = () => {throw Error('fixture read blocked');};
  hide();
  save();
  check(drafts().includes(previous) && queue.length === 0 && status() === 'err', 'failed read preserves last draft and blocks send');
  editor.getContent = original;
  save(); save(); save();
  await ok();
  check(queue.length === 0 && requests.length === 2 && status() === 'ok' && drafts().length === 0,
    'duplicate saves create only one active request');

  append('丙');
  save();
  await ok({html: '<p>清理后的正文</p>', cleaned: 1});
  hide();
  check(status() === 'ok' && body.textContent === '清理后的正文' && drafts().length === 0, 'programmatic cleanup stays clean');

  body.innerHTML = '<p>撤销后的正文</p>';
  fire('setcontent'); fire('undo'); hide();
  await wait(490);
  check(status() === 'warn' && drafts().includes(body.innerHTML), 'undo during cleanup survives suppression');
  save();
  await ok();
  body.innerHTML = '<p>重做后的正文</p>';
  fire('setcontent'); fire('redo'); hide();
  check(status() === 'warn' && drafts().includes(body.innerHTML), 'redo without change starts a new draft');

  const other = 'ybh:studio:11:19:copy:other';
  const otherData = JSON.stringify({
    title:'另一个标签', html:'<p>不同内容</p>', time:Date.now(), cats:[], fields:{}, media:{}, version:'v4',
  });
  localStorage.setItem(other, otherData);
  save();
  await ok();
  check(localStorage.getItem(other) === otherData && !element('studio-copies').hidden, 'another tab remains discoverable');

  append('原');
  save();
  body.lastChild.firstChild.appendData('改');
  fire('undo'); hide();
  await ok();
  check(status() === 'warn' && drafts().includes(body.innerHTML) && drafts().length === 2,
    'old receipt cannot clear newer undo draft');

  save();
  queue.shift().reject(new TypeError('fixture offline'));
  await settled();
  check(status() === 'err' && drafts().includes(body.innerHTML), 'failed request keeps the local copy');
  return results;
}

module.exports = async function testEditor({read, pageFor, check}) {
  await pageFor(markup, async page => {
    await page.evaluate(setup);
    await page.addScriptTag({content: read('js/ybh-manuscript.js')});
    await page.addScriptTag({content: read('js/ybh-frontend-editor-v2.js')});
    await page.waitForFunction(() => window.YBH_Editor?.save);
    await page.waitForTimeout(520); // Editor initialization suppresses change for 450 ms.
    const results = await page.evaluate(safety);
    for (const [condition, label] of results) check(condition, label);
  });
};
