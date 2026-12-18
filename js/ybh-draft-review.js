/* Read-only manuscript comparison. Never attach stored HTML to the document. */
(() => {
  'use strict';
  const make = (tag,cls,text) => {
    const node=document.createElement(tag);
    if (cls) node.className=cls;
    if (text!==undefined) node.textContent=text;
    return node;
  };
  // Parse in an inert template. Keep explicit line breaks inside a paragraph and
  // ignore indentation between block elements, not the spacing in the author's text.
  function manuscript(data) {
    const template=document.createElement('template');
    template.innerHTML=data.html;
    const body=template.content;
    body.querySelectorAll('script,style,iframe,object,embed,svg,template,noscript').forEach(n=>n.remove());
    const blocks='p,li,div,h1,h2,h3,h4,h5,h6,pre,blockquote,hr,tr,ul,ol,table,figure,figcaption,section,article';
    const paragraphs=[];
    let line='';
    function flush() {
      paragraphs.push(line);
      line='';
    }
    function walk(parent) {
      for (const node of parent.childNodes) {
        if (node.nodeType===3) {
          if (/^\s+$/.test(node.data) && (node.previousSibling?.matches?.(blocks) || node.nextSibling?.matches?.(blocks))) continue;
          line+=node.data;
        } else if (node.nodeType===1) {
          if (node.matches('br')) line+='\n';
          else if (node.matches('img')) line+=node.alt||'▧';
          else if (node.matches(blocks)) {
            if (line) flush();
            const start=paragraphs.length;
            walk(node);
            if (line || paragraphs.length===start) flush();
          } else {
            if (node.matches('td,th') && node.previousElementSibling) line+='\t';
            walk(node);
          }
        }
      }
    }
    walk(body);
    if (line) flush();
    const text=paragraphs.join('\n');
    return {title:data.title,paragraphs,text,chars:window.YBHManuscript?.writingStats(text).full.chars};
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
    const left=manuscript(opts.left);
    const summary=make('div','sc-summary');
    const changes=button('仅看差异',()=>{
      const on=deck.classList.toggle('sc-only');
      changes.setAttribute('aria-pressed',String(on));
      deck.querySelectorAll('.sc-paper').forEach(p=>{p.scrollTop=0;});
    },'sc-changes');
    const count=(key,n)=>t(key).replace('%d',String(n));
    function page(key,d,style,comparison,side) {
      const section=make('section',style);
      const label=make('div','sc-label');
      const size=count('%d 段',d.paragraphs.length);
      label.append(make('strong','',t(key)),make('small','',d.chars==null?size:size+' · '+d.chars+' '+t('字')));
      const paper=make('div','sc-paper');
      paper.tabIndex=0;paper.setAttribute('role','region');paper.setAttribute('aria-label',t(key));
      paper.append(make('h3',comparison.titleChanged?'sc-title-change':'',d.title||t('无标题')));
      if (comparison.mode==='summary' || !d.paragraphs.length) {
        paper.append(make('p','',d.text||'—'));
      } else {
        for (const row of comparison.rows) {
          const index=row[side];
          if(index===null)continue;
          const para=make('p','sc-diff-'+row[0],d.paragraphs[index]);
          paper.append(para);
        }
      }
      section.append(label,paper);
      return section;
    }
    function compare(right) {
      const result=window.YBHManuscript?.compareDrafts(left,right) || {mode:'summary',titleChanged:left.title!==right.title};
      summary.replaceChildren();
      deck.classList.remove('sc-only');
      changes.setAttribute('aria-pressed','false');
      if (result.titleChanged) summary.append(make('span','sc-title-note',t('标题有变化')));
      if (result.mode==='summary') {
        summary.append(make('span','',t('篇幅较长，已省略逐段对比。')));
      } else {
        const added=result.rows.filter(row=>row[0]==='add').length;
        const removed=result.rows.filter(row=>row[0]==='remove').length;
        if (!added && !removed) summary.append(make('span','',t('正文文字相同')));
        else {
          summary.append(make('span','sc-remove-note',count('移除 %d 段',removed)),
            make('span','sc-add-note',count('新增 %d 段',added)));
          if (result.rows.some(row=>row[0]==='same')) summary.append(changes);
        }
      }
      deck.replaceChildren(page(conflict?'站点最新版':'当前稿件',left,'sc-left',result,1),
        page(conflict?'当前稿件':history?'历史版本':'本地副本',right,'sc-right',result,2));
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
    controls.append(remove,button('导出文本',()=>onExport(selected().data,manuscript(selected().data).text)),apply);
    footer.append(status,controls);
    function render(){
      const {data,changed}=selected();
      hint.textContent=t(conflict?'请先保留当前稿。重新载入后可选择恢复，系统不会自动覆盖站点内容。':
        changed||history?'只载入标题和正文，保留当前文章选项。保存前可继续修改。':
        '预览仅显示文字。恢复会载入副本中的正文和文章选项。');
      apply.textContent=t(conflict?'备份并重新载入':changed||history?'载入标题和正文':'恢复本地副本');
      status.textContent='';
      compare(manuscript(data));
    }
    picker.onchange=render;
    dlg.append(head,picker,hint,summary,deck,footer);
    dlg.addEventListener('close',()=>dlg.remove(),{once:true});
    dlg.addEventListener('keydown',e=>{if(e.key==='Escape')e.stopPropagation()});
    document.body.append(dlg);
    render();
    dlg.showModal();
    close.focus({preventScroll:true});
  }
  window.YBHDraftReview=Object.freeze({open});
})();
