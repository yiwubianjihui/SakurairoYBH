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
  const filters = {all:'全部',unread:'未读',discussion:'评论与回复',review:'稿件审核',feedback:'反馈回复'};
  let filter='all', queued=false, serial=0, lastCheck=0, channel;
  // Share an invalidation signal only. Every tab reads with its own session and nonce.
  try {
    channel=new BroadcastChannel('ybh-inbox');
    channel.onmessage=()=>{lastCheck=0; refresh();};
  } catch { /* Focus and the manual refresh button still work. */ }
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
    if (data?.scopeUnread && data.through!=='0') {
      const label=['all','unread'].includes(filter)?'全部标为已读':'本类标为已读';
      top.append(button(label,()=>load('all',data.through,1)));
    }
    const tabs=make('div','yi-filters');
    if (!mini) {
      const reload=button('刷新消息',()=>load('list',0,page));
      reload.setAttribute('aria-label',t('刷新消息'));
      reload.title=t('刷新消息');
      reload.classList.add('yi-reload');
      reload.textContent='↻';
      top.append(reload);
      tabs.setAttribute('role','group');
      tabs.setAttribute('aria-label',t('站内消息'));
      for (const [key,label] of Object.entries(filters)) {
        const b=button(label,()=>load('list',0,1,key));
        b.dataset.filter=key;
        b.setAttribute('aria-pressed',String(filter===key));
        if (key==='unread' && data?.unread) b.append(make('span',null,model.badgeText(data.unread)));
        tabs.append(b);
      }
    }
    if (mini) {
      const x = button('关闭',()=>close(true));
      x.className='yi-x'; x.textContent='×'; x.setAttribute('aria-label',t('关闭'));top.append(x);
    }
    const list = make('div','yi-list');
    const msg = make('p','yi-status');
    msg.setAttribute('role','status');
    if (!data || !data.items.length) msg.textContent=t(!data?'载入中…':filter==='unread'?'暂无未读消息':'暂无消息');
    const items = mini ? model.menuItems(data || null) : (data?.items || []);
    const headings={today:'今天',yesterday:'昨天',earlier:'更早'};
    const byId=new Map(items.map(item=>[item.id,item]));
    const zone=window.Intl?.DateTimeFormat?.().resolvedOptions().timeZone;
    const groups=mini?[]:model.groupItems?.(items,new Date().toISOString(),zone);
    const entries=[];
    if (groups?.length) {
      for (const group of groups) {
        entries.push(make('h3','yi-day',t(headings[group.key])));
        for (const id of group.ids) entries.push(byId.get(id));
      }
    } else entries.push(...items);
    for (const item of entries) {
      if (item instanceof HTMLElement) {list.append(item);continue;}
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
      if (mini) {
        list.append(a);
      } else {
        const entry=make('div','yi-entry');
        entry.dataset.kind=item.kind;
        entry.dataset.id=item.id;
        const group=filters[item.kind] || filters.discussion;
        if (['all','unread'].includes(filter)) body.prepend(make('small',null,t(group)));
        entry.append(a);
        if (!item.read) {
          const markOne=button('标为已读',()=>load('read',item.id,page));
          markOne.classList.add('yi-read');
          markOne.setAttribute('aria-label',t('标为已读')+' · '+item.title+' '+item.excerpt);
          markOne.title=t('标为已读');
          markOne.textContent='✓';
          entry.append(markOne);
        }
        list.append(entry);
      }
    }
    const foot = make('div','yi-footer');
    if (mini) {
      const link = make('a',null,t('查看全部消息')+' →');
      link.href=cfg.all; link.setAttribute('data-no-pjax',''); foot.append(link);
    } else {
      if(page>1) foot.append(button('上一页',()=>load('list',0,page-1)));
      if (data?.more) foot.append(button('下一页',()=>load('list',0,page+1)));
    }
    panel.replaceChildren(top,...(mini?[]:[tabs]),list,msg,foot);
  }
  async function request(op,id=0,wanted=1,scope='all') {
    const r=await fetch(cfg.url,{method:'POST',credentials:'same-origin',cache:'no-store',
      body:new URLSearchParams({action:'ybh_inbox',nonce:cfg.nonce,op,id,page:wanted,filter:scope,schema:'2'}),
      signal:window.AbortSignal?.timeout?.(12000)});
    const res=await r.json();
    if (!r.ok || !res.success || !Number.isSafeInteger(res.data?.unread) || res.data.unread<0) throw Error();
    return res.data;
  }
  async function count() {
    const current=++serial;
    try {
      const data=await request('count');
      if (serial===current) badge(data.unread);
    } catch { /* Never clear a known count on transient failures. */ }
  }
  function refresh() {
    if (document.hidden || Date.now()-lastCheck<30000) return;
    if (busy) {queued=true; return;}
    lastCheck=Date.now();
    if (full() || !popup.hidden) load('list',0,page);
    else count();
  }
  async function load(op='list',id=0,wanted=1,scope=filter) {
    if (busy) return false;
    busy=true;
    serial++;
    const requestGeneration=generation;
    const current=full()||popup;
    current.setAttribute('aria-busy','true');
    try {
      const data=await request(op,id,wanted,scope);
      if (op!=='list') channel?.postMessage('changed');
      if (requestGeneration!==generation) return false;
      const next=model.applySnapshot(snapshot,data);
      if (!next || next===snapshot || data.filter!==scope || (data.page!==wanted && data.page!==1)
          || !Number.isSafeInteger(data.scopeUnread) || data.scopeUnread<0 || data.scopeUnread>next.unread
          || typeof data.through!=='string' || !/^\d+$/.test(data.through)) throw Error();
      snapshot=next;
      page=data.page;
      filter=scope;
      lastCheck=Date.now();
      badge(snapshot.unread);
      const active=document.activeElement;
      const focus=current.contains(active) && !current.hidden;
      const row=active.closest('.yi-entry');
      const pos=row ? Array.prototype.indexOf.call(row.parentNode.querySelectorAll('.yi-entry'),row) : -1;
      render(current,{...snapshot,more:data.more===true,through:data.through,scopeUnread:data.scopeUnread});
      if (focus) {
        let target;
        if (row) {
          const rows=current.querySelectorAll('.yi-entry');
          const replacement=rows[Math.min(pos,rows.length-1)];
          target=replacement?.querySelector(active.matches('button')?'.yi-read':'.yi-row') || replacement?.querySelector('.yi-row');
        } else if (active.classList.contains('yi-reload')) target=current.querySelector('.yi-reload');
        target ||= current.querySelector('[aria-pressed="true"],.yi-x');
        target?.focus({preventScroll:true});
      }
      return true;
    } catch {
      if (requestGeneration!==generation) return false;
      const msg=current.querySelector('.yi-status');
      if(msg) msg.replaceChildren(t(op==='list'?'消息加载失败，请重试。':'标记失败，请重试。'),
        button('重试',()=>load('list',0,wanted,scope)));
      return false;
    } finally {
      busy=false;
      current.removeAttribute('aria-busy');
      if (queued) {queued=false; lastCheck=0; refresh();}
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
      render(popup,null);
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
    serial++;
    snapshot=null;
    filter='all';
    render(full()||popup,null);
    lastCheck=0;
    refresh();
  }
  document.addEventListener('visibilitychange',refresh);
  window.addEventListener('focus',refresh);
  document.addEventListener('pjax:complete',init);
  window.addEventListener('pageshow',e=>{if(e.persisted)init()});
  init();
})();
