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
  const playback=window.YBHPlaybackModel;
  if (!queue || !playback) return;
  const initial=queue.start(tracks,saved || {mode:cfg.mode});
  let index=tracks.findIndex(item=>item.id===initial.id);
  if (index<0) return;
  let position=initial.seconds;
  let random=initial.mode==='random';
  const state=()=>({id:tracks[index].id,seconds:position,mode:random?'random':'list'});
  let session=playback.initial(initial.id);
  let audio = new Audio();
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
  const status=q('small');
  const reasons={
    blocked:'浏览器阻止了播放，请允许后重试。',
    network:'网络中断，请检查连接后重试。',
    decode:'音频解码失败，请重试或换一首。',
    unsupported:'音源不可用或格式不受支持，请换一首。',
    unknown:'暂时无法播放，请重试或切换曲目。'
  };
  panel.querySelectorAll('button').forEach(button=>{button.type='button';});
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
    const {phase,reason}=session;
    panel.classList.toggle('yp-playing',phase==='playing');
    play.textContent=label(phase==='playing'?'暂停':phase==='failed'?'重试':phase==='pending'?'载入中…':'播放');
    play.setAttribute('aria-busy',String(phase==='pending'));
    play.setAttribute('aria-disabled',String(phase==='pending'));
    const message=phase==='failed'?label(reasons[reason]):'';
    if (status.textContent!==message) status.textContent=message;
    order.textContent=label(random?'随机播放':'顺序播放');
    order.setAttribute('aria-pressed',String(random));
    times[0].textContent=clock(position);
    times[1].textContent=Number.isFinite(audio.duration)?clock(audio.duration):'--:--';
    scrub.disabled=phase==='failed' || !Number.isFinite(audio.duration) || audio.duration<=0;
    scrub.max=scrub.disabled?Math.max(position,1):audio.duration;
    scrub.value=position;
    scrub.setAttribute('aria-valuetext',clock(position));
  }
  function expand(on){
    body.hidden=!on;
    disc.hidden=on;
    disc.setAttribute('aria-expanded',String(on));
    (on?play:disc).focus({preventScroll:true});
    if(on) play.scrollIntoView({block:'nearest',inline:'nearest'});
  }
  disc.onclick=()=>expand(true);
  q('[data-fold]').onclick=()=>expand(false);
  panel.onkeydown=e=>{if(e.key==='Escape'&&!body.hidden){e.stopPropagation();expand(false);}};
  let deadline;
  const running=()=>session.phase==='pending' || session.phase==='playing';

  // Never bind a new source to a player that can still deliver events for an old one.
  function resetAudio() {
    const previous=audio;
    audio=new Audio();
    audio.preload='none';
    if(!volume.hidden) audio.volume=audible/100;
    audio.muted=previous.muted;
    previous.onerror=previous.onloadedmetadata=previous.ontimeupdate=previous.onpause=previous.onended=null;
    previous.pause();
    if(previous.hasAttribute('src')){
      previous.removeAttribute('src');
      previous.load();
    }
  }
  function update(event) {
    const next=playback.transition(session,event);
    if(next===session)return false;
    clearTimeout(deadline);
    session=next;
    return true;
  }
  function pause(type='pause'){
    const loading=session.phase==='pending';
    if (!update({type})) return;
    if(loading) resetAudio();
    else {
      if(audio.readyState>=1)position=audio.currentTime;
      audio.pause();
    }
    paint();persist();
  }
  async function start(){
    const player=audio;
    const {id,op}=session;
    const current=()=>player===audio && session.op===op && session.id===id;
    const complete=event=>{
      if(!current() || !update({...event,id,op})) return;
      if(!running()) {
        // Stop loading after a failure. Only the retry button may restart this track.
        resetAudio();
        persist();
      }
      paint();
    };
    player.onloadedmetadata=()=>{
      if(!current() || !Number.isFinite(player.duration))return;
      tracks[index].duration=player.duration;
      player.currentTime=position=queue.checkpoint(tracks,state(),position).seconds;
      paint();
    };
    player.ontimeupdate=()=>{
      if(!current() || !player.src || player.readyState<1)return;
      position=player.currentTime;paint();
    };
    player.onerror=()=>complete({type:'error',code:player.error?.code});
    player.onpause=()=>{
      if(current() && player.paused && !player.ended && !player.error) pause();
    };
    player.onended=()=>{
      if(current() && player.ended && session.phase==='playing') advance(true,true);
    };
    paint();
    // A stalled first load may produce neither a media error nor a rejected play promise.
    deadline=setTimeout(()=>complete({type:'error',code:2}),30000);
    try {
      if(!player.src)player.src=tracks[index].src;
      await player.play();
      complete({type:'started'});
    } catch (e) {
      complete({type:'rejected',name:e?.name});
    }
  }
  play.onclick=()=>{
    if(session.phase==='playing') return pause();
    if(!update({type:'play'}))return;
    if(audio.error) resetAudio();
    start();
  };
  function choose(i,run){
    if(!update({type:'select',id:tracks[i]?.id,run}))return;
    resetAudio();
    position=0;index=i;
    persist();
    if(run)start();
    else paint();
  }
  const advance=(forward,run)=>{
    const target=queue.step(tracks,state(),forward?'next':'previous',Math.random());
    choose(tracks.findIndex(t=>t.id===target.id),run);
  };
  prev.onclick=()=>advance(false,running());
  next.onclick=()=>advance(true,running());
  order.onclick=()=>{random=!random;persist();paint()};
  select.onchange=()=>choose(Number(select.value),running());
  scrub.oninput=()=>{audio.currentTime=position=Number(scrub.value);persist();paint()};
  window.addEventListener('pagehide',()=>{pause();persist()});
  document.addEventListener('visibilitychange',()=>{if(document.hidden)persist()});
  // Another recording on the page takes precedence over the background track.
  document.addEventListener('play',e=>{if(e.target instanceof HTMLMediaElement && e.target!==audio)pause('otherPlay')},true);
  paint();
})();
