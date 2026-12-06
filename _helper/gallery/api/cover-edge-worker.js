/**
 * YBH 封面边缘重定向（Cloudflare Worker）
 *
 * 路由：api.yibianhui.cn/legacy/rand-cover*
 *
 * 与 origin 的 /legacy/rand-cover.php 语义完全对齐：
 *   · img=w|l|any（默认 any）、orientation=wide|long、category=中文分类
 *   · size=big|card（card 用 -card.webp 变体）
 *   · n>=2  → {"urls":[…]}，Cache-Control: no-store
 *   · n<=1  → 302 到单张，Cache-Control: public, max-age=60
 *
 * 索引来自 /v1/index.json，Worker 内缓存 5 分钟（带 stale-on-error）。
 * 部署：见 _helper/gallery/api/DEPLOY.md 或会话记录。
 */

const INDEX_URL = 'https://api.yibianhui.cn/v1/index.json';
const OSS_BASE = 'https://yibianhui-images.oss-cn-beijing.aliyuncs.com';
const TTL = 300;

let memo = { at: 0, wide: [], long: [] };

async function loadIndex() {
    const now = Date.now() / 1000;
    if (memo.at && now - memo.at < TTL) return memo;
    try {
        const r = await fetch(INDEX_URL, { cf: { cacheTtl: TTL, cacheEverything: true } });
        if (!r.ok) throw new Error('index status ' + r.status);
        const d = await r.json();
        memo = {
            at: now,
            wide: Array.isArray(d.wide) ? d.wide : [],
            long: Array.isArray(d.long) ? d.long : [],
        };
    } catch (e) {
        if (!memo.at) throw e;
    }
    return memo;
}

function encodePath(p) {
    return p.split('/').map(encodeURIComponent).join('/');
}

function pickDistinct(arr, n) {
    const copy = arr.slice();
    const out = [];
    const k = Math.min(n, copy.length);
    for (let i = 0; i < k; i++) {
        out.push(copy.splice(Math.floor(Math.random() * copy.length), 1)[0]);
    }
    return out;
}

export default {
    async fetch(request) {
        const q = new URL(request.url).searchParams;

        const size = (q.get('size') || '').toLowerCase() === 'card' ? 'card' : 'big';
        const img = (q.get('img') || 'any').toLowerCase();
        const ori = (q.get('orientation') || '').toLowerCase();
        const n = Math.max(0, Math.min(parseInt(q.get('n') || '0', 10) || 0, 60));
        const cat = q.get('category') || '';

        let idx;
        try {
            idx = await loadIndex();
        } catch (e) {
            return new Response('index unavailable', { status: 503, headers: { 'cache-control': 'no-store' } });
        }

        let pool;
        if (img === 'w' || ori === 'wide') pool = idx.wide;
        else if (img === 'l' || ori === 'long') pool = idx.long;
        else pool = idx.wide.concat(idx.long);

        if (cat) pool = pool.filter(function (p) { return p.indexOf('/' + cat + '/') >= 0; });
        if (!pool.length) {
            return new Response('no match', { status: 404, headers: { 'cache-control': 'no-store' } });
        }

        const urlOf = function (p) {
            const path = size === 'card' ? p.replace(/\.webp$/, '-card.webp') : p;
            return OSS_BASE + encodePath(path);
        };

        if (n >= 2) {
            return new Response(JSON.stringify({ urls: pickDistinct(pool, n).map(urlOf) }), {
                headers: {
                    'content-type': 'application/json; charset=utf-8',
                    'cache-control': 'no-store',
                    'access-control-allow-origin': '*',
                },
            });
        }

        const one = pool[Math.floor(Math.random() * pool.length)];
        return new Response(null, {
            status: 302,
            headers: {
                location: urlOf(one),
                'cache-control': 'public, max-age=60',
                'access-control-allow-origin': '*',
                vary: 'Accept-Encoding',
            },
        });
    },
};
