(() => {
  'use strict';
  const cfg = window.YBH_Inbox;
  const model = window.YBHInboxModel;
  if (!model) return;
  if (!cfg || document.querySelector('#ybh-inbox-popup')) return;
  const t = key => cfg.labels[key] || key;
  const make = (tag, cls, text) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    return node;
  };
  const button = (name, action) => {
    const b = make('button', 'yi-action', t(name));
    b.type = 'button';
    b.onclick = action;
    return b;
  };
  const full = () => document.querySelector('[data-inbox-page]');
  const popup = make('section', 'ybh-inbox ybh-inbox-popup');
  popup.id = 'ybh-inbox-popup';
  popup.hidden = true;
  popup.setAttribute('aria-label', t('站内消息'));
  document.body.append(popup);
  let trigger, busy = false, page = 1, snapshot = null, generation = 0;
  let pendingInit = false;
  function close(back) {
    popup.hidden = true;
    if (trigger) {
      trigger.setAttribute('aria-expanded','false');
      if (back) trigger.focus();
    }
    trigger = null;
  }
  function badge(n) {
    document.querySelectorAll('[data-inbox-toggle]').forEach(node => {
      const counter = node.querySelector('b');
      counter.textContent = model.badgeText(n);
      counter.hidden = n < 1;
      node.setAttribute('aria-label', t('站内消息') + (n ? ' · '+t('未读消息数：%d').replace('%d',n) : ''));
    });
  }
  function render(panel,data) {
    const mini = panel === popup;
    const top = make('header','yi-header');
    top.append(make('h2',null,t('站内消息')));
    if (data?.unread && data.through) {
      top.append(button('全部标为已读',()=>load('all',data.through,1)));
    }
    if (mini) {
      const x = button('关闭',()=>close(true));
      x.className='yi-x'; x.textContent='×'; x.setAttribute('aria-label',t('关闭'));top.append(x);
    }
    const list = make('div','yi-list');
    const msg = make('p','yi-status');
    msg.setAttribute('role','status');
    if (!data || !data.items.length) msg.textContent=t(data?'暂无消息':'载入中…');
    const items = mini ? model.menuItems(data || null) : (data?.items || []);
    for (const item of items) {
      const a = make('a','yi-row'+(item.read?'':' yi-new'));
      const href = new URL(item.href,location.origin);
      a.href = href.origin===location.origin ? href.href : cfg.all;
      a.setAttribute('data-no-pjax','');
      const mark = make('span','yi-mark');
      mark.setAttribute('aria-label',t(item.read?'已读':'未读'));
      mark.setAttribute('role','img');
      const body=make('span','yi-body');
      body.append(make('strong',null,item.title),make('span',null,item.excerpt));
      const date=new Date(item.createdAt);
      const time=make('time',null,Number.isFinite(+date)?date.toLocaleString(document.documentElement.lang || undefined,
        {month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'}):'');
      time.dateTime=item.createdAt;
      a.append(mark,body,time);
      a.addEventListener('click',async e=>{
        if(item.read || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        if(!busy && await load('read',item.id,page)) location.assign(a.href);
      });
      list.append(a);
    }
    const foot = make('div','yi-footer');
    if (mini) {
      const link = make('a',null,t('查看全部消息')+' →');
      link.href=cfg.all; link.setAttribute('data-no-pjax',''); foot.append(link);
    } else {
      if(page>1) foot.append(button('上一页',()=>load('list',0,page-1)));
      if (data?.more) foot.append(button('下一页',()=>load('list',0,page+1)));
    }
    panel.replaceChildren(top,list,msg,foot);
  }
  async function load(op='list',id=0,wanted=1) {
    if (busy) return false;
    busy=true;
    const requestGeneration=generation;
    const current=full()||popup;
    current.setAttribute('aria-busy','true');
    const hadFocus=current.contains(document.activeElement);
    try {
      const r=await fetch(cfg.url,{method:'POST',credentials:'same-origin',cache:'no-store',
        body:new URLSearchParams({action:'ybh_inbox',nonce:cfg.nonce,op,id,page:wanted}),
        signal:window.AbortSignal?.timeout?.(12000)});
      const res=await r.json();
      if (!r.ok || !res.success || !Array.isArray(res.data.items)) throw Error();
      if (requestGeneration!==generation) return false;
      const next=model.applySnapshot(snapshot,res.data);
      if (!next || next===snapshot || res.data.page!==wanted || !/^\d+$/.test(res.data.through)) throw Error();
      snapshot=next;
      page=wanted;
      badge(snapshot.unread);
      render(current,{...snapshot,more:res.data.more===true,through:res.data.through});
      if (hadFocus && !current.hidden) current.querySelector('button,a')?.focus({preventScroll:true});
      return true;
    } catch {
      const msg=current.querySelector('.yi-status');
      if(msg) msg.replaceChildren(t(op==='list'?'消息加载失败，请重试。':'标记失败，请重试。'),
        button('重试',()=>load('list',0,page)));
      return false;
    } finally {
      busy=false;
      current.removeAttribute('aria-busy');
      if (pendingInit) {pendingInit=false;load();}
    }
  }
  document.addEventListener('click',e=>{
    const bell=e.target.closest('[data-inbox-toggle]');
    if (bell && !bell.classList.contains('ybh-bell-mobile') && !full() && !e.ctrlKey && !e.metaKey) {
      e.preventDefault();
      if (!popup.hidden) {close(true);return;}
      trigger=bell;
      bell.setAttribute('aria-expanded','true');
      bell.setAttribute('aria-controls',popup.id);
      popup.hidden=false;
      const rect=bell.getBoundingClientRect();
      popup.style.right=Math.max(12,Math.min(innerWidth-popup.offsetWidth-12,innerWidth-rect.right-34))+'px';
      popup.style.top=Math.max(10,rect.bottom+14)+'px';
      popup.querySelector('button,a')?.focus({preventScroll:true});
      load();
    } else if (!popup.contains(e.target)) close(false);
  });
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!popup.hidden)close(true)});
  document.addEventListener('focusin',e=>{if(trigger && !trigger.contains(e.target) && !popup.contains(e.target))close(false)});
  function init(){
    close(false);
    page=1;
    generation++;
    snapshot=null;
    const panel=full()||popup;
    render(panel,null);
    if(busy) pendingInit=true;
    else load();
  }
  document.addEventListener('pjax:complete',init);
  window.addEventListener('pageshow',e=>{if(e.persisted)init()});
  init();
})();
