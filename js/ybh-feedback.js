/* Count Unicode code points like PHP mb_strlen, including during IME composition. */
(() => {
  'use strict';
  const length = text => {
    let n=0;
    for (const _ of text.replace(/\r\n?/g,'\n')) n++;
    return n;
  };
  function inspectFeedback(input) {
    const invalid={bodyCount:0,contactCount:0,remaining:5000,canSubmit:false,code:'invalid'};
    if (!input || typeof input!=='object' || Array.isArray(input)) return invalid;
    const {body,contact='',busy=false,composing=false}=input;
    if (typeof body!=='string' || typeof contact!=='string' ||
        typeof busy!=='boolean' || typeof composing!=='boolean') return invalid;
    const bodyCount=length(body), contactCount=length(contact), remaining=5000-bodyCount;
    const code=busy?'busy':composing?'composing':!body.trim()?'empty':
      remaining<0?'body-limit':contactCount>120?'contact-limit':'ok';
    return {bodyCount,contactCount,remaining,canSubmit:code==='ok',code};
  }
  function bind(f) {
    if (f.dataset.measured) return;
    const body=f.elements.ybh_fb_body, contact=f.elements.ybh_fb_contact;
    const count=f.querySelector('#ybh-fb-length'), extra=f.querySelector('#ybh-fb-contact-length');
    const submit=f.querySelector('button[type=submit]'), warning=f.querySelector('.ybh-fb-warning');
    if (!body || !contact || !count || !extra || !submit || !warning) return;
    f.dataset.measured='1';
    const original=submit.textContent;
    const keep=f.querySelector('[data-keep]');
    const discard=f.querySelector('[data-discard]');
    const kind=f.elements.ybh_fb_kind;
    const prefix='ybh.fb.v1.';
    // A browser-session id limits recovery to this session and this account.
    let key;
    function sessionKey() {
      const cookie='ybh_fb_session=';
      let id=document.cookie.split('; ').find(v=>v.startsWith(cookie))?.slice(cookie.length);
      if (!/^[a-f0-9-]{36}$/.test(id || '')) {
        id=crypto.randomUUID();
        document.cookie=cookie+id+'; Path=/; SameSite=Strict'+(location.protocol==='https:'?'; Secure':'');
        if (!document.cookie.split('; ').includes(cookie+id)) throw new Error('Disabled');
      }
      return prefix+f.dataset.owner+'.'+id;
    }
    const ttl=600000;
    const now=Date.now();
    let storage, current;
    function remove(id) {
      try {
        const item=JSON.parse(storage.getItem(key));
        if (item && item.id===id) storage.removeItem(key);
      } catch (_) { /* Storage may be disabled. */ }
    }
    function cleanup() {
      for (let i=storage.length-1;i>=0;i--) {
        const k=storage.key(i);
        if (!k?.startsWith(prefix)) continue;
        let d;
        try { d=JSON.parse(storage.getItem(k)); } catch (_) {}
        if (!d || !(d.until>now && d.until<=now+ttl)) storage.removeItem(k);
      }
    }
    function recover() {
      key=sessionKey();
      storage=window.localStorage;
      cleanup();
      const d=JSON.parse(storage.getItem(key));
      if (!d || typeof d.body!=='string' || d.body.length>10000) return;
      if (f.closest('.ybh-fb')?.querySelector('.ybh-fb__msg.ok')) {
        if (sessionStorage.getItem(key)===d.id) remove(d.id);
        sessionStorage.removeItem(key);
        return;
      }
      if (body.value || (f.elements.ybh_fb_page && d.page && f.elements.ybh_fb_page.value!==d.page)) return;
      if (f.elements.ybh_fb_page && !d.page) f.elements.ybh_fb_page.checked=false;
      current=d.id;
      body.value=d.body;
      if (kind && Array.from(kind.options).some(o=>o.value===d.kind)) kind.value=d.kind;
      if (d.page && !f.elements.ybh_fb_page) {
        const url=new URL(d.page);
        if (url.protocol==='https:' && /(^|\.)yibianhui\.cn$/.test(url.hostname) &&
            !url.search && !url.hash && !url.username && !url.password && !url.port) {
          const label=document.createElement('label');
          label.className='ybh-fb__source';
          const input=document.createElement('input');
          input.type='checkbox';
          input.name='ybh_fb_page';
          input.value=url.href;
          input.checked=true;
          label.append(input,document.createTextNode(f.dataset.source+' '+url.href));
          submit.before(label);
        }
      }
      discard.hidden=false;
      setTimeout(()=>remove(d.id),d.until-now);
    }
    try { recover(); } catch (_) { /* Keep native submission available. */ }
    discard.addEventListener('click',()=>{
      remove(current);
      body.value='';
      discard.hidden=true;
      if (f.elements.ybh_fb_page) f.elements.ybh_fb_page.checked=false;
      measure();
      body.focus();
    });
    keep.addEventListener('change',()=>{ if(!keep.checked && current) remove(current); });
    function remember() {
      if (!keep.checked) return true;
      try {
        if (!storage || !key) throw new Error();
        const id=crypto.randomUUID();
        const page=f.elements.ybh_fb_page;
        const data={id,body:body.value,kind:kind?.value,page:page?.checked?page.value:'',until:Date.now()+ttl};
        sessionStorage.setItem(key,id);
        storage.setItem(key,JSON.stringify(data));
        current=id;
        setTimeout(()=>remove(id),ttl);
        return true;
      } catch (_) { return window.confirm(f.dataset.noStore); }
    }
    let busy=false, composing=false;
    function measure(attempt=false) {
      const result=inspectFeedback({body:body.value,contact:contact.value,busy,composing});
      for (const [field,output,n,max] of [[body,count,result.bodyCount,5000],[contact,extra,result.contactCount,120]]) {
        output.hidden=false;
        output.textContent=n+' / '+max;
        output.classList.toggle('is-over',!composing && n>max);
        field.setAttribute('aria-invalid',String(!composing && n>max));
      }
      const keys={'body-limit':'long','contact-limit':'contact',empty:attempt?'empty':null};
      const notice=f.dataset[keys[result.code]] || '';
      if (warning.textContent!==notice) warning.textContent=notice;
      return result;
    }
    for(const field of [body,contact]) {
      field.addEventListener('compositionstart',()=>{composing=true;measure();});
      field.addEventListener('compositionend',()=>{composing=false;measure();});
      field.addEventListener('input',()=>measure());
    }
    function restore() {
      busy=composing=false;
      submit.disabled=false;
      submit.textContent=original;
      measure();
    }
    window.addEventListener('pageshow',restore);
    restore();
    // Keep the native form action. PJAX misinterprets the input named "action".
    f.addEventListener('submit',e=>{
      e.stopImmediatePropagation();
      e.preventDefault();
      const result=measure(true);
      if (!result.canSubmit) {
        if (!busy && !composing) (result.code==='contact-limit'?contact:body).focus();
        return;
      }
      if (!remember()) return;
      busy=submit.disabled=true;
      submit.textContent=f.dataset.sending;
      HTMLFormElement.prototype.submit.call(f);
    },true);
  }
  function init() {document.querySelectorAll('.ybh-fb__form').forEach(bind);}
  document.addEventListener('pjax:complete',init);
  init();
})();
