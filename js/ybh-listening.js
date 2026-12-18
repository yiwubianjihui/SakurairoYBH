(() => {
  'use strict';
  const cfg = window.YBH_Listening;
  if (!cfg?.tracks?.length || document.getElementById('ybh-player')) return;
  const tracks = cfg.tracks;
  const label = s => cfg.labels[s] || s;
  const key = 'ybh:listen:v1';
  let saved;
  try { saved = JSON.parse(sessionStorage.getItem(key)); } catch {}
  const queue=window.YBHQueueModel;
  if (!queue) return;
  const initial=queue.start(tracks,saved || {mode:cfg.mode});
  let index=tracks.findIndex(item=>item.id===initial.id);
  if (index<0) return;
  let position=initial.seconds;
  let random=initial.mode==='random';
  const state=()=>({id:tracks[index].id,seconds:position,mode:random?'random':'list'});
  const audio = new Audio();
  audio.preload='none';
  const panel = document.createElement('aside');
  panel.id='ybh-player';
  panel.setAttribute('aria-label',label('站内音乐'));
  panel.innerHTML='<button class="yp-disc" aria-expanded="false" aria-controls="yp-body">♫</button>'+
    '<div id="yp-body" hidden><div class="yp-top"><strong></strong><button data-fold>×</button></div>'+
    '<select></select><div class="yp-timeline"><time></time><input type="range" min="0" max="1" value="0" step="0.1" disabled><time></time></div>'+
    '<div class="yp-keys"><button data-prev>◀◀</button><button data-play></button><button data-next>▶▶</button><button data-order></button></div>'+
    '<div class="yp-sound"><button type="button" data-mute></button><input type="range" min="0" max="100" value="100" step="1"><output></output></div>'+
    '<small role="status"></small></div>';
  document.body.append(panel);
  const q = s => panel.querySelector(s);
  const disc=q('.yp-disc'), body=q('#yp-body'), select=q('select'), scrub=q('.yp-timeline input');
  const prev=q('[data-prev]'), next=q('[data-next]'), play=q('[data-play]'), order=q('[data-order]');
  const times=panel.querySelectorAll('time');
  const name=(node,s)=>{node.title=label(s);node.setAttribute('aria-label',label(s));};
  [[disc,'站内音乐'],[q('[data-fold]'),'折叠'],[prev,'上一首'],[next,'下一首'],[select,'歌单'],[scrub,'播放进度']].forEach(([n,s])=>name(n,s));
  q('strong').textContent=label('站内音乐');
  tracks.forEach((t,i)=>select.add(new Option(t.title+(t.artist?' · '+t.artist:''),String(i))));
  // Sound settings belong to this tab. Changing them must not load a track or start playback.
  const soundKey='ybh:listen:sound:v1';
  const volume=q('.yp-sound input'), level=q('.yp-sound output'), mute=q('[data-mute]');
  name(volume,'音量');
  mute.textContent=label('静音');
  let sound;
  try {sound=JSON.parse(sessionStorage.getItem(soundKey));} catch {}
  const stored=sound?.level;
  let audible=Number.isInteger(stored) && stored>0 && stored<=100 ? stored : 100;
  // Some platforms allow mute but reserve output volume for hardware controls.
  try {
    audio.volume=0.5;
    if(audio.volume!==0.5) throw Error();
    audio.volume=audible/100;
  } catch {volume.hidden=level.hidden=true;}
  audio.muted=sound?.muted===true;
  function paintSound() {
    const percent=audio.muted ? 0 : Math.round(audio.volume*100);
    mute.setAttribute('aria-pressed',String(audio.muted));
    volume.value=String(percent);
    volume.setAttribute('aria-valuetext',percent+'%');
    level.value=percent+'%';
  }
  function setSound(n) {
    if (n>0 && !volume.hidden) {
      audible=n;
      audio.volume=n/100;
    }
    audio.muted=n===0;
    paintSound();
    try {sessionStorage.setItem(soundKey,JSON.stringify({level:audible,muted:audio.muted}));} catch {}
  }
  volume.oninput=()=>setSound(Number(volume.value));
  mute.onclick=()=>setSound(audio.muted?audible:0);
  paintSound();
  const clock = seconds => Math.floor(seconds/60)+':'+String(Math.floor(seconds%60)).padStart(2,'0');
  function persist(){
    try {sessionStorage.setItem(key,JSON.stringify(queue.checkpoint(tracks,state(),position)))} catch {}
  }
  function paint(){
    select.value=String(index);
    disc.title=tracks[index].title;
    const active=!audio.paused;
    panel.classList.toggle('yp-playing',active);
    play.textContent=label(active?'暂停':'播放');
    order.textContent=label(random?'随机播放':'顺序播放');
    order.setAttribute('aria-pressed',String(random));
    times[0].textContent=clock(position);
    times[1].textContent=Number.isFinite(audio.duration)?clock(audio.duration):'--:--';
    scrub.disabled=!Number.isFinite(audio.duration);
    scrub.max=audio.duration||1;
    scrub.value=position;
    scrub.setAttribute('aria-valuetext',clock(position));
  }
  function expand(on){
    body.hidden=!on;
    disc.hidden=on;
    disc.setAttribute('aria-expanded',String(on));
    (on?play:disc).focus({preventScroll:true});
  }
  disc.onclick=()=>expand(true);
  q('[data-fold]').onclick=()=>expand(false);
  panel.onkeydown=e=>{if(e.key==='Escape'&&!body.hidden){e.stopPropagation();expand(false);}};
  let operation=0;
  async function resume(){
    const current=++operation;
    q('small').textContent='';
    if(!audio.src || audio.error) audio.src=tracks[index].src;
    try {await audio.play()}
    catch (e) {if(current===operation && e.name!=='AbortError')q('small').textContent=label('暂时无法播放，请重试或切换曲目。')}
    paint();
  }
  play.onclick=()=>{if(audio.paused)resume();else audio.pause()};
  function choose(i,run){
    operation++;
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    position=0;index=i;
    q('small').textContent='';
    persist();paint();
    if(run)resume();
  }
  const advance=(forward,run)=>{
    const target=queue.step(tracks,state(),forward?'next':'previous',Math.random());
    choose(tracks.findIndex(t=>t.id===target.id),run);
  };
  prev.onclick=()=>advance(false,!audio.paused);
  next.onclick=()=>advance(true,!audio.paused);
  order.onclick=()=>{random=!random;persist();paint()};
  select.onchange=()=>choose(Number(select.value),!audio.paused);
  audio.onloadedmetadata=()=>{
    if(Number.isFinite(audio.duration)) {
      tracks[index].duration=audio.duration;
      audio.currentTime=position=queue.checkpoint(tracks,state(),position).seconds;
    }
    paint();
  };
  scrub.oninput=()=>{audio.currentTime=position=Number(scrub.value);persist();paint()};
  audio.ontimeupdate=()=>{
    if(!audio.src || audio.readyState<1)return;
    position=audio.currentTime;paint();
  };
  audio.onpause=()=>{paint();persist()};
  audio.onplay=paint;
  audio.onended=()=>advance(true,true);
  window.addEventListener('pagehide',persist);
  document.addEventListener('visibilitychange',()=>{if(document.hidden)persist()});
  // Another recording on the page takes precedence over the background track.
  document.addEventListener('play',e=>{if(e.target instanceof HTMLMediaElement && e.target!==audio)audio.pause()},true);
  paint();
})();
