/* YBH listening · D09. No media, DOM, randomness or storage side effects. */
(() => {
  'use strict';
  function normalize(tracks) {
    const unique = new Map();
    if (Array.isArray(tracks)) {
      for (const track of tracks) {
        const id = track?.id;
        if (typeof id === 'string' && id && !unique.has(id)) unique.set(id,track);
      }
    }
    return Array.from(unique.values());
  }
  function resolve(list, state, seconds) {
    if (!list.length) return {id:null,seconds:0,mode:'list'};
    const mode = state?.mode === 'random' ? 'random' : 'list';
    const track = list.find(t => t.id === state?.id);
    if (!track) return {id:list[0].id,seconds:0,mode};
    const time = Number.isFinite(seconds) && seconds > 0 ? seconds : 0;
    const length = track.duration;
    return {id:track.id,seconds:Number.isFinite(length) && length > 0 ? Math.min(time,length) : time,mode};
  }
  function start(tracks, saved) {
    return resolve(normalize(tracks),saved,saved?.seconds);
  }
  function checkpoint(tracks, state, seconds) {
    return resolve(normalize(tracks),state,seconds);
  }
  function step(tracks, state, direction, randomValue) {
    const list = normalize(tracks);
    const current = resolve(list,state,state?.seconds);
    const n = list.length;
    if (!n || (direction !== 'next' && direction !== 'previous')) return current;
    const index = list.findIndex(t => t.id === current.id);
    let next;
    if (direction === 'previous') {
      next = (index+n-1) % n;
    } else if (current.mode === 'random' && n > 1) {
      // Pick from the other n-1 tracks in playlist order, skipping the current index.
      const sample = Number.isFinite(randomValue) && randomValue >= 0 && randomValue < 1 ? randomValue : 0;
      const pick = Math.min(n-2,Math.floor(sample*(n-1)));
      next = pick < index ? pick : pick+1;
    } else {
      next = (index+1) % n;
    }
    return {id:list[next].id,seconds:0,mode:current.mode};
  }
  window.YBHQueueModel = Object.freeze({start,step,checkpoint});
})();
