/* Read-only manuscript comparison. Never attach stored HTML to the document. */
(() => {
  'use strict';
  const make = (tag,cls,text) => {
    const node=document.createElement(tag);
    if (cls) node.className=cls;
    if (text!==undefined) node.textContent=text;
    return node;
  };
  function plain(html) {
    const template=document.createElement('template');
    template.innerHTML=html;
    const body=template.content;
    body.querySelectorAll('script,style,iframe,object,embed,svg,template,noscript').forEach(n=>n.remove());
    body.querySelectorAll('img').forEach(n=>n.replaceWith(document.createTextNode(n.alt || '▧')));
    body.querySelectorAll('br').forEach(n=>n.replaceWith(document.createTextNode('\n')));
    body.querySelectorAll('p,li,div,h1,h2,h3,h4,h5,h6,pre,blockquote,hr,tr').forEach(n=>n.after('\n'));
    return body.textContent.replace(/\n$/,'');
  }
  function open(opts) {
    if (document.querySelector('.studio-compare[open]')) return;
    const {t,mode,entries,onUse,onRemove,onExport}=opts;
    const conflict=mode==='conflict', history=mode==='history';
    const dlg=make('dialog','studio-compare');
    dlg.setAttribute('aria-labelledby','studio-compare-title');
    const head=make('div','sc-head');
    const heading=make('h2','',t(conflict?'稿件已在别处更新':history?'历史版本':'对照与恢复'));
    heading.id='studio-compare-title';
    const button=(text,fn,cls)=>{
      const b=make('button',cls,t(text));b.type='button';b.onclick=fn;
      return b;
    };
    const close=button('关闭',()=>dlg.close(),'sc-exit');
    close.setAttribute('aria-label',t('关闭'));close.textContent='×';
    head.append(heading,close);
    const picker=make('select');
    picker.setAttribute('aria-label',t('本地副本'));
    entries.forEach(({data:d},i)=>{
      const stamp=d.time ? new Date(d.time).toLocaleString() : '';
      picker.add(new Option(stamp+'　'+(d.title||t('无标题')),String(i)));
    });
    picker.hidden=entries.length<2;
    const hint=make('p','sc-hint');
    hint.id='studio-compare-hint';dlg.setAttribute('aria-describedby',hint.id);
    const deck=make('div','sc-deck');
    const controls=make('div','sc-controls');
    const footer=make('div','sc-footer');
    const status=make('span','sc-status');
    status.setAttribute('role','alert');
    const selected=()=>entries[picker.selectedIndex];
    function page(key,d,style) {
      const section=make('section',style);
      const text=plain(d.html);
      const label=make('div','sc-label');
      label.append(make('strong','',t(key)),make('small','',Array.from(text.replace(/\s/g,'')).length+' '+t('字')));
      const paper=make('div','sc-paper');
      paper.tabIndex=0;paper.setAttribute('role','region');paper.setAttribute('aria-label',t(key));
      paper.append(make('h3','',d.title||t('无标题')),make('p','',text||'—'));
      section.append(label,paper);
      return section;
    }
    const remove=button('删除副本',()=>{
      if (!confirm(t('确定删除所选本地副本？'))) return;
      if (!onRemove(selected())) {status.textContent=t('副本已变化，请重新打开核对。');return;}
      const index=picker.selectedIndex;
      entries.splice(index,1);picker.remove(index);
      if (!entries.length) {dlg.close();return;}
      picker.selectedIndex=Math.min(index,entries.length-1);
      picker.hidden=entries.length<2;
      render();
    },'sc-remove');
    remove.hidden=conflict||history;
    const apply=button('恢复本地副本',()=>{
      const error=onUse(selected());
      if (error) {status.textContent=t(error);return;}
      dlg.close();
    },'sc-use');
    controls.append(remove,button('导出文本',()=>onExport(selected().data,plain(selected().data.html))),apply);
    footer.append(status,controls);
    function render(){
      const {data,changed}=selected();
      hint.textContent=t(conflict?'请先保留当前稿。重新载入后可选择恢复，系统不会自动覆盖站点内容。':
        changed||history?'只载入标题和正文，保留当前文章选项。保存前可继续修改。':
        '预览仅显示文字。恢复会载入副本中的正文和文章选项。');
      apply.textContent=t(conflict?'备份并重新载入':changed||history?'载入标题和正文':'恢复本地副本');
      status.textContent='';
      deck.replaceChildren(page(conflict?'站点最新版':'当前稿件',opts.left,'sc-left'),
        page(conflict?'当前稿件':history?'历史版本':'本地副本',data,'sc-right'));
    }
    picker.onchange=render;
    dlg.append(head,picker,hint,deck,footer);
    dlg.addEventListener('close',()=>dlg.remove(),{once:true});
    dlg.addEventListener('keydown',e=>{if(e.key==='Escape')e.stopPropagation()});
    document.body.append(dlg);
    render();
    dlg.showModal();
    close.focus({preventScroll:true});
  }
  window.YBHDraftReview=Object.freeze({open});
})();
