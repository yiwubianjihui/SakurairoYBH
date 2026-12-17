(() => {
  'use strict';
  const btn = document.querySelector('.ybh-captcha [data-refresh]');
  if (!btn || !window.YBH_Code) return;
  const box = btn.closest('.ybh-captcha'), input = box.querySelector('#yzm');
  const message = box.querySelector('[role=status]');
  let timer;
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(() => { message.textContent = YBH_Code.expired; }, 300000);
  }
  schedule();
  btn.addEventListener('click', async () => {
    if (btn.disabled) return;
    btn.disabled = true;
    const abort = new AbortController();
    const timeout = setTimeout(() => abort.abort(), 12000);
    try {
      const res = await fetch(btn.dataset.refresh, {
        method: 'POST', cache: 'no-store', credentials: 'same-origin', signal: abort.signal,
        body: new URLSearchParams({action:'ybh_refresh_captcha',nonce:btn.dataset.nonce,mode:btn.dataset.mode})
      });
      const {success,data} = await res.json();
      if (!res.ok || !success || !data.id || !data.time || !data.data.startsWith('data:image/jpeg;base64,')) throw Error();
      box.querySelector('#captchaimg').src = data.data;
      box.querySelector('[name=timestamp]').value = data.time;
      box.querySelector('[name=id]').value = data.id;
      input.value = '';
      input.focus();
      message.textContent = YBH_Code.valid;
      schedule();
    } catch { message.textContent = YBH_Code.failed; }
    finally { clearTimeout(timeout);btn.disabled=false; }
  });
})();
