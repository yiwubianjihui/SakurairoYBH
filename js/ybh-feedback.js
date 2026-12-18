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
      busy=submit.disabled=true;
      submit.textContent=f.dataset.sending;
      HTMLFormElement.prototype.submit.call(f);
    },true);
  }
  function init() {document.querySelectorAll('.ybh-fb__form').forEach(bind);}
  document.addEventListener('pjax:complete',init);
  init();
})();
