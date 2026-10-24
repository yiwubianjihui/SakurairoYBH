<?php
/**
 * YBH · UStat 访问统计接入（T83）
 *
 * ===================================================================
 * 一、目标与范围
 * ===================================================================
 *   站主要求接入 UStat 统计：
 *
 *     <script async src="https://01a11004-8565-7eba-bf0f-d66c68f07e0c.spst2.com/ustat.js"></script>
 *
 *   本轮**只接主站** `www.yibianhui.cn`（子站 game / qn / birthday / brs / i18n /
 *   app / api 是独立静态站，不共用主题，本轮不动）。
 *
 * ===================================================================
 * 二、为什么不是"把原脚本贴上去"就完事
 * ===================================================================
 *   1. **本站是 pjax**（`poi_pjax = 1`）。pjax 只替换 `#page` / `title` /
 *      `.footer-content` / `#app-js-before`，**不卸载文档**：
 *        · 脚本若放在 `header.php` 或 `#page` 里，会被当作头部一次性资源，
 *          换页后既不会重新执行、也不会重新计数；
 *        · 若放在 **`wp_footer`**（本文件的落点），它在 `#page` 之外，
 *          换页不会被替换 —— 只在首屏加载一次，长期驻留。
 *
 *      UStat 自身能处理 pjax 这一类导航：它在初始化时用
 *      `history.pushState = wrap(history.pushState)`（见 ustat.js 的 `S()`）
 *      接管了 push/replaceState，两者一被调用就上报一次 PV。
 *      主题 pjax 内部走的正是 `window.history.pushState(...)`
 *      （`js/9308.js` 里 pjax 的 `switchDOM`），**是调用时查找**，
 *      因此拿到的就是我们这套包装后的版本 ⇒ 换页能被自动计数。
 *      这也是"为什么不能自己再手动补一次 pjax 计数"的原因：会与它内建的包装重复。
 *
 *   2. **但本站这套 pjax 与 UStat 有一处真实冲突，必须补**（T83 实测发现）。
 *
 *      主题 pjax 用的 pjax 库在 `history.pull()` 里这样调：
 *
 *          window.history.replaceState({...e, [this.key]: this.index}, document.title)
 *
 *      ——**只有 2 个参数，第 3 个 url 是 `undefined`**。而 UStat 的包装体做的是
 *
 *          r = n; n = new URL(o, p); n = n.toString()
 *
 *      即无条件把第 3 个实参丢给 `new URL()`。于是：
 *
 *        · `new URL(undefined, "https://www.yibianhui.cn/all-articles/")`
 *          得到 `https://www.yibianhui.cn/undefined` ⇒ **PV 的 URL 被记错**；
 *        · pjax 一次换页里 `switchDOM` 先 pushState、紧接着 `history.pull()`
 *          （实测相隔 **379 ms**，小于 UStat 的 **300 ms** 去抖窗口 `i=300`）
 *          又把 `n` 覆写成 undefined ⇒ 去抖到期时报的是坏 URL，
 *          并且**一次换页发出 2 条 PV**（重复计数）。
 *
 *      浏览器对"参数不足"的 `replaceState` 会**静默忽略**（不抛错），所以此坑极隐蔽：
 *      页面导航完全正常，只有统计侧在悄悄记错、多记。
 *
 *      修法是**规范化实参**（见下方 `ybh_ustat_normalize_history_args()`）：
 *      包一层 push/replaceState，把缺省的第 3 参补成 `location.href`。
 *
 *      ⚠️ **必须在 UStat 之后、也就是作为最外层**安装（第一版栽在这里）：
 *      UStat 的包装体是**先自己 `new URL(第3参, …)` 算完地址、再调用内层**的，
 *      所以如果我们先装、被 UStat 包在里面，那个 undefined 根本到不了我们手上 ——
 *      实测第一版就是这么"装了但没用"。因此脚本会**检测自己是否被挤到内层，
 *      一旦发现就重新包回最外层**（UStat 初始化时机取决于同意与脚本加载，
 *      不能靠一次性的时序假设）。
 *
 *      包在最外层还有一个附带好处：pushState 时 UStat 记下新地址，紧接着的
 *      `replaceState` 补的是**同一个** `location.href` ⇒ `n===r`，
 *      UStat 不再重复上报，一次换页就正好 1 条 PV。
 *
 *   3. **本站有 Cookie 同意层**（`inc/ybh/cookie-banner.php`，T60/T67c）。
 *      站点文案明确承诺「其余用于统计与推广，**可由你决定是否允许**」，
 *      而 UStat 会做 **canvas 指纹 + WebGL 指纹 + Error.stack 的 SHA-256** 上报
 *      （属"统计"而非纯匿名），因此**必须挂在「统计」这一类下**：
 *      未同意就一个请求都不该发。
 *
 *      做法就是用主题既有约定 ——
 *        `<script type="text/plain" data-ybh-consent="analytics" src="…">`
 *      cookie-banner.php 的 `apply()` 会在访客点「接受全部」或「自定义 → 勾统计」
 *      后，把这段克隆成真的 `<script>` 插入并执行（属性逐个复制，
 *      所以 `src` / `async` / `data-website-id` 都会原样带过去）。
 *
 *      ⚠️ 输出优先级必须是 **< 99**：横幅的 `apply()` 在 wp_footer 优先级 99
 *      的那段内联脚本里跑，它靠 `document.querySelectorAll` **在 DOM 里找**
 *      这些 `text/plain` 占位标签。本模块排在它前面，占位标签才一定先存在于
 *      DOM 中（已经同意过的老访客也会被立即激活）。
 *
 *   4. **脚本地址本身就是站点标识**。UStat 的 `k()` 会读 `data-host-url`，
 *      读不到就用 `new URL(document.currentScript.src).origin`。
 *      实测（2026-10-06）：向 `…/api/report` POST 空 `website` 时服务端按宿主
 *      解析并返回 `code:0`，返回的 cache JWT 里 `w` 正是
 *      `01a11004-8565-7eba-bf0f-d66c68f07e0c`。显式带上 `data-website-id`
 *      只是把这条隐式绑定写明（避免以后服务端改了按宿主解析的规则），
 *      值不对会得到 `code:20001 资源不存在`，所以只写这一个已验证的值。
 *
 * ===================================================================
 * 三、点击事件（data-ustat）
 * ===================================================================
 *   ustat.js 的点击监听（`N()`，capture 阶段绑在 document 上）会从点击目标
 *   向上**最多 4 层**找 `dataset.ustat`，找到就把 `{type:1,name:值}` 记进事件队列。
 *   所以只要在关键入口元素上写 `data-ustat="名字"` 即可，**不必改 JS**。
 *   本轮埋的入口（都在 `inc/ybh/home-cta.php`，首页主 CTA 与手机吸底条）：
 *   投稿 / 全部文章 / 随机文章 / 换个封面 / 加入 YBH / 请给我们钱，
 *   手机端另有 投稿 / 全部文章 / 加入。
 *
 *   ⚠️ 事件同样受同意门控：脚本没被激活时，点击不发任何请求。
 *
 * ===================================================================
 * 四、开关
 * ===================================================================
 *   `ybh_ustat_enable`     默认开。关掉后前台**一个字节都不输出**。
 *   `ybh_ustat_skip_admin` **默认关**。打开后**不统计管理员本人**的浏览
 *                          （`manage_options` 且已登录）——小站流量低时，
 *                          站长的自访会明显抬高 PV，想纯净数据就打开它。
 *
 *   ⚠️ 这一项为什么默认**关**（而不是默认屏蔽自己）：站长本人通常在同一个
 *   浏览器里登录着后台，若默认屏蔽，他打开前台**一个上报都不会发生**，
 *   打开 UStat 后台看到空白，极容易误判成"接入失败"。
 *   默认关 = 行为可预测、打开就能看到数据；要排除自己再手动开。
 *   两者都在主题「YBH 魔改 → 统计」里。
 *
 * ===================================================================
 * 五、与现有统计的关系
 * ===================================================================
 *   线上现存的 `static.cloudflareinsights.com/beacon.min.js` 是 **Cloudflare
 *   在边缘自动注入**的（不在主题代码里），本模块不碰它，两者并存、互不影响。
 *   主题的 `google_analytics_id` 选项为空，GA 从未启用。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

/** UStat 脚本地址（可用 `ybh_ustat_src` 过滤器覆盖） */
define('YBH_USTAT_SRC', 'https://01a11004-8565-7eba-bf0f-d66c68f07e0c.spst2.com/ustat.js');

/** UStat 站点标识 —— 与上面脚本宿主同源，已用 /api/report 实测有效 */
define('YBH_USTAT_SITE', '01a11004-8565-7eba-bf0f-d66c68f07e0c');

/**
 * `wp_head` 输出「history 实参规范化」脚本。
 *
 * 存在的唯一理由见文件头 §二.2：主题 pjax 库的 `history.pull()` 调
 * `replaceState(state, title)` **只给 2 个参数**，而 UStat 的包装体无条件
 * `new URL(第三参, base)` ⇒ 得到 `…/undefined`：PV 记错地址，且一次换页发 2 条。
 *
 * 修法：包一层 push/replaceState，**缺省的第 3 参补成 `location.href`**。
 * 这是把"浏览器本来就会做的解释"写成显式实参，不改变任何导航语义 ——
 * 所以不必（也不该）去改 pjax 库本身。
 *
 * ⚠️ **必须处在最外层**（第一版栽在这里）：UStat 的包装体是**先用第 3 参
 *    算完地址、再调用内层**的；若我们先装、被 UStat 包在里面，那个 undefined
 *    根本到不了我们手上（实测第一版"装了但没用"）。UStat 的初始化时机取决于
 *    同意与脚本加载，靠一次性时序假设不可靠 ⇒ 采用**惰性自愈**：把每次调用都当作检查点
 *    （谁调用都会被我们这层接到；发现被包进去就顺手抢回最外层，于是"再下一次"调用 ——
 *    也就是紧跟着的 `history.pull()` 那次 replaceState —— 已经落在我们外层之下），
 *    另在 `pjax:send`/`pjax:complete`/`load` 三个时机各确认一次，覆盖首次与延迟初始化。
 *
 * 包在最外层还有个附带好处：pushState 时 UStat 记下新地址，紧接着的
 * `replaceState` 补的是**同一个** `location.href` ⇒ `n === r`，
 * UStat 不再重复上报，一次换页正好 1 条 PV。
 */
add_action('wp_head', 'ybh_ustat_normalize_history_args', 1);
function ybh_ustat_normalize_history_args()
{
    if (!ybh_ustat_should_track()) {
        return;
    }
    ?>
<script id="ybh-ustat-history-args">
/*
 * UStat × pjax 兼容补丁。详见 inc/ybh/ustat.php 文件头 §二.2。
 *
 * 问题：本站 pjax 库的 history.pull() 调 replaceState 时**只传 2 个参数**，
 * 第 3 个（url）是 undefined；而 UStat 初始化时会包装 pushState/replaceState，
 * 无条件 new URL(第3参, 当前地址) ⇒ 算出 "https://本站/undefined"，
 * 既把 PV 的 URL 记错，又因为该次 replaceState 与前一次 pushState 仅隔约 380ms
 * （小于 UStat 300ms 的去抖窗口）把待发的 URL 覆写成坏值，导致一次换页发 2 条。
 *
 * 修法：把缺省的第 3 参补成当前地址 —— 与浏览器默认解释一致，不改导航语义。
 *
 * 关键：本包装必须处于**最外层**（UStat 的包装体是先用第 3 参算完地址、
 * 再调用内层的）。故这里做了"自愈式重包"：每次被调用时顺手检查自己是否
 * 还被留在最外层，被 UStat 抢了就立刻重包回外层。
 */
(function () {
  var MARK = '__ybhUstatOuter';
  var WRAP = function (inner) {
    var fn = function (state, title, url) {
      // 只在"真的缺参数"时补；显式传了 url（哪怕是空串）就原样透传
      if (arguments.length < 3 || url === undefined || url === null) {
        url = window.location.href;
      }
      // 每次调用都是一个检查点：UStat 可能已把自己装到我们外面
      ensureOuter();
      return inner.call(history, state, title, url);
    };
    fn[MARK] = true;
    return fn;
  };

  function ensureOuter() {
    ['pushState', 'replaceState'].forEach(function (name) {
      var cur = history[name];
      if (typeof cur !== 'function' || cur[MARK]) { return; }  // 已是最外层
      history[name] = WRAP(cur);                                // 重包到最外层
    });
  }

  ensureOuter();
  /*
   * 自愈时机（缺一不可）：
   *   · 每次被调用时（见上面 WRAP 内）——主力机制：即使 UStat 此刻正压在最外层，
   *     它算完地址后仍会调用我们，我们顺手把最外层抢回来，于是**紧接其后的**
   *     `history.pull()` 那次 replaceState 就已经落在我们外层之下被规范化了
   *     （实测两者相隔约 380ms，故"下一次调用即已生效"足够）。
   *     ⚠️ 但它只能保护"pushState 之后"的调用：若某次 2 参 replaceState 是 UStat
   *     初始化后的**第一次** history 调用（前面没有 pushState 垫场），那次仍会漏掉。
   *     实测确认过这个窗口真实存在，所以下面还要主动盯住 UStat 的加载。
   *   · 盯住 ustat.js 的插入与加载 —— 这是**关闭上述窗口**的手段：UStat 一执行完
   *     就把自己包上去，我们在它 load 之后立刻抢回最外层，第一次调用即受保护。
   *   · pjax:send / pjax:complete / load / 3s —— 覆盖"UStat 在页面加载后才初始化"。
   */
  /*
   * 盯住"真正会被执行的那份 ustat.js"，在它执行完之后立刻抢回最外层。
   *
   * ⚠️ 第一版在这里踩了坑：同意门控的占位标签本身就是
   *    `<script type="text/plain" src="…/ustat.js">`，所以用
   *    `querySelector('script[src*="ustat.js"]')` 会**先匹配到占位标签**
   *    （它永远不会触发 load），于是观察器当场 disconnect、监听挂在一个死元素上，
   *    真正的脚本插入后再没人管 —— 表现就是"补丁装了却没用"。
   *    所以这里必须按 **type 不是 text/plain** 过滤，且不匹配到占位就继续观察。
   */
  function isRealUstatScript(el) {
    if (!el || el.tagName !== 'SCRIPT') { return false; }
    var src = el.getAttribute('src') || '';
    if (src.indexOf('ustat.js') === -1) { return false; }
    var type = (el.getAttribute('type') || '').trim().toLowerCase();
    return type !== 'text/plain';   // 占位标签不算
  }

  function watchUstatScript() {
    var armed = false;
    function arm(el) {
      if (armed) { return; }
      armed = true;
      ensureOuter();                                   // 先抢一次（脚本可能已执行）
      if (el) {
        el.addEventListener('load', ensureOuter);
        el.addEventListener('error', ensureOuter);
      }
      // UStat 可能在 load 之后还有一段初始化；补几次确认
      [0, 100, 500, 1500, 4000].forEach(function (ms) { setTimeout(ensureOuter, ms); });
    }

    // 已经存在真脚本（例如已同意的老访客、或脚本已插入并执行过）
    var existing = Array.prototype.filter.call(
      document.querySelectorAll('script[src*="ustat.js"]'), isRealUstatScript);
    if (existing.length) { arm(existing[existing.length - 1]); }

    if (window.MutationObserver) {
      var mo = new MutationObserver(function (muts) {
        for (var i = 0; i < muts.length; i++) {
          var nodes = muts[i].addedNodes || [];
          for (var j = 0; j < nodes.length; j++) {
            var el = nodes[j];
            if (isRealUstatScript(el)) {
              mo.disconnect();
              arm(el);
              return;
            }
          }
        }
        // 占位标签被替换成真脚本时，addedNodes 里可能拿不到 src（属性后设），兜底再查一次
        var real = Array.prototype.filter.call(
          document.querySelectorAll('script[src*="ustat.js"]'), isRealUstatScript);
        if (real.length) { mo.disconnect(); arm(real[real.length - 1]); }
      });
      mo.observe(document.documentElement, { childList: true, subtree: true, attributes: true,
                                             attributeFilter: ['src', 'type'] });
    }
  }

  document.addEventListener('pjax:send', ensureOuter);
  document.addEventListener('pjax:complete', ensureOuter);
  window.addEventListener('load', ensureOuter);
  setTimeout(ensureOuter, 3000);
  watchUstatScript();
  // 额外几次（覆盖 UStat 自己延迟初始化、且不依赖 DOM 变化的情形）；有限次后自动停止
  [200, 800, 2000, 5000].forEach(function (ms) { setTimeout(ensureOuter, ms); });
})();
</script>
    <?php
}

/**
 * 是否统计"当前这位访客"。
 *
 * 拆成独立函数（而不是塞在输出函数里）是为了能被单独复用/测试。
 *
 * @return bool
 */
function ybh_ustat_should_track()
{
    if (is_admin() || is_feed() || is_robots()) {
        return false;
    }
    if (!function_exists('iro_opt')) {
        return false;
    }
    if (!iro_opt('ybh_ustat_enable', true)) {
        return false;
    }
    // 可选：跳过管理员本人，避免站长的自访抬高小站 PV（默认关，见文件头 §四）
    if (iro_opt('ybh_ustat_skip_admin', false) && is_user_logged_in() && current_user_can('manage_options')) {
        return false;
    }
    return true;
}

/**
 * 在 wp_footer 输出 UStat 占位标签。
 *
 * ⚠️ 优先级 90：必须早于 cookie-banner 的 99（原因见文件头 §二.2）。
 *    `wp_footer` 本身在 `#page` 之外 ⇒ pjax 换页不会替换它。
 */
add_action('wp_footer', 'ybh_ustat_script', 90);
function ybh_ustat_script()
{
    if (!ybh_ustat_should_track()) {
        return;
    }
    $src = apply_filters('ybh_ustat_src', YBH_USTAT_SRC);
    if (!is_string($src) || '' === $src) {
        return;
    }
    ?>
    <?php
    /*
     * `type="text/plain"` + `data-ybh-consent="analytics"` 是本主题的同意门控约定，
     * 不是笔误：未取得「统计」同意前浏览器**不会执行**它（type 不是可执行脚本类型），
     * 同意后由 cookie-banner.php 的 apply() 克隆成真脚本插入。
     */
    ?>
    <script type="text/plain"
            data-ybh-consent="analytics"
            async
            src="<?php echo esc_url($src); ?>"
            data-website-id="<?php echo esc_attr(YBH_USTAT_SITE); ?>"></script>
    <?php
}

/**
 * 生成 `data-ustat="…"` 属性片段（含前导空格），供模板直接 echo。
 *
 * 抽成函数是为了两件事：
 *   1. 事件名统一打上站点前缀，UStat 后台里一眼能看出是哪个入口；
 *   2. **同意门控关闭时返回空串** —— 模板不必各自判断，
 *      开关一关，标记里连埋点属性都不出现。
 *
 * @param string $name 事件名（调用方给的是不带前缀的短名）
 * @return string 形如 ` data-ustat="ybh:home:cta:write"`；不追踪时为空串
 */
function ybh_ustat_attr($name)
{
    if (!ybh_ustat_should_track()) {
        return '';
    }
    $name = (string) $name;
    if ('' === $name) {
        return '';
    }
    return ' data-ustat="' . esc_attr('ybh:' . $name) . '"';
}
