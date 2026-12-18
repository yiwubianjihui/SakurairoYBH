/* YBH inbox · D08. The caller owns account resets and pagination metadata. */
(() => {
  'use strict';
  const safeCount = n => Number.isSafeInteger(n) && n >= 0;
  const validObject = obj => obj !== null && typeof obj === 'object' && !Array.isArray(obj);
  const iso = /^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/;
  function validTime(text) {
    const m = typeof text === 'string' && iso.exec(text);
    if (!m) return false;
    const year = Number(m[1]), month = Number(m[2]), day = Number(m[3]);
    const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
    const days = [0,31,leap ? 29 : 28,31,30,31,30,31,31,30,31,30,31];
    return day >= 1 && day <= days[month];
  }
  function copyItem(raw) {
    if (!validObject(raw)) return null;
    const {id,kind,title,excerpt,href,read,createdAt} = raw;
    if (typeof id !== 'string' || !id || !['comment','reply','review','feedback'].includes(kind) ||
        typeof title !== 'string' || !title || typeof excerpt !== 'string' ||
        typeof href !== 'string' || !/^\/(?!\/)/.test(href) || /[\\\x00-\x1f\x7f-\x9f]/.test(href) ||
        typeof read !== 'boolean' || !validTime(createdAt)) return null;
    return {id,kind,title,excerpt,href,read,createdAt};
  }
  function applySnapshot(current, incoming) {
    const stale = current ?? null;
    if (!validObject(incoming)) return stale;
    const {revision,unread,items} = incoming;
    if (!safeCount(revision) || !safeCount(unread) || !Array.isArray(items) || items.length > 50 ||
        (stale !== null && (!safeCount(stale.revision) || revision <= stale.revision))) return stale;
    const seen = new Set(), result = [];
    for (const raw of items) {
      const item = copyItem(raw);
      if (!item || seen.has(item.id)) return stale;
      seen.add(item.id);
      result.push(item);
    }
    return {revision:revision || 0,unread:unread || 0,items:result};
  }
  function menuItems(current) {
    if (!Array.isArray(current?.items)) return [];
    const result = [];
    for (const raw of current.items.slice(0,10)) {
      const item = copyItem(raw);
      if (!item) return [];
      result.push(item);
    }
    return result;
  }
  function badgeText(n) {
    if (!safeCount(n) || !n) return '';
    return n > 99 ? '99+' : String(n);
  }
  // Group by local calendar day. A pair of local midnights can be 23 or 25 hours apart.
  function groupItems(items, nowIso, timeZone) {
    if (!Array.isArray(items) || !items.length || typeof nowIso!=='string' || !Number.isFinite(Date.parse(nowIso)) ||
        typeof timeZone!=='string' || !timeZone.trim()) return [];
    try {
      const fmt=new Intl.DateTimeFormat('en-US',{timeZone,calendar:'gregory',numberingSystem:'latn',
        year:'numeric',month:'2-digit',day:'2-digit'});
      function day(iso) {
        const parts={};
        for(const part of fmt.formatToParts(new Date(iso))) parts[part.type]=Number(part.value);
        const date=new Date(0);
        date.setUTCFullYear(parts.year,parts.month-1,parts.day);
        return date.getTime()/86400000;
      }
      const today=day(nowIso);
      const buckets={today:[],yesterday:[],earlier:[]};
      for(const item of items) {
        const delta=today-day(item.createdAt);
        buckets[delta<=0?'today':delta===1?'yesterday':'earlier'].push(item.id);
      }
      return Object.entries(buckets).filter(([,ids])=>ids.length).map(([key,ids])=>({key,ids}));
    } catch { return []; } // The caller retains the original item order on older browsers.
  }
  window.YBHInboxModel = Object.freeze({applySnapshot,menuItems,badgeText,groupItems});
})();
