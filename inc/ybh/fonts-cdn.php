<?php
/**
 * YBH · CDN 字体层（T75-A：四组语义字体栈 + 非阻塞加载）
 *
 * ===================================================================
 * 为什么要有这一层
 * ===================================================================
 *   T75 之前全站字体是**自托管单字体**：更纱黑体（Sarasa UI SC）一份走天下。
 *   站长的诉求是把字体按「语义角色」拆开 —— 正文一套、斜体一套、标题一套、
 *   emoji 一套 —— 而中文全量字体动辄十几 MB，自托管意味着四套都要进
 *   wp-content/uploads，体积与带宽都不可接受。
 *
 *   于是改用 ZSFT（字上字 / zeoseven）的公共 CSS 端点：字体文件放在人家 CDN 上，
 *   我们只外链一份 @font-face CSS。价值在于：
 *     - 服务端零字体文件（不占 uploads、不进备份/搬迁清单）；
 *     - 免 subset：ZSFT 已把每个字体切成几百个 unicode-range 分片，浏览器
 *       **只下载当前页面真正用到的分片**（这也是下面"必须外链、不要内联"的根本原因）。
 *
 * ===================================================================
 * 端点与参数（全部实测，2026-10 复核，勿凭印象改）
 * ===================================================================
 *   CSS 端点：https://fontsapi.zeoseven.com/{itemId}/{path}/result.css
 *     其中 `path ∈ {main, gb-regular, tc-regular}`（T86 起可配，白名单见 YBH_ZSFT_PATHS）：
 *     **同一个 itemId 下还有按字形分支切好的 CSS** —— 292 就有 main / gb-regular / tc-regular
 *     三条，分别是霞鹜文楷 / 霞鹜文楷 GB（简体字形）/ 霞鹜文楷 TC（繁体字形）。
 *     「繁体页必须用 TC 字形」这件事只靠 `lang` + locl 做不到（ZSFT 的 CSS 没有 locl），
 *     只能靠**分族 + 分 path**，所以 path 从常量 `main` 变成了来源坐标的第二维。
 *
 *     | itemId | path       | CSS 内 font-family | @font-face | font-style | font-weight | CSS 体积 |
 *     |--------|------------|--------------------|-----------|------------|-------------|----------|
 *     | 150    | main       | Plangothic         | 276       | normal     | 400         | 100,739 B |
 *     | 69     | main       | Noto Sans CJK      | 482       | normal     | 250 900     | 251,727 B |
 *     | 292    | main       | LXGW WenKai        | 237       | normal     | 400         | 206,173 B |
 *     | 292    | gb-regular | LXGW WenKai GB     | 238       | normal     | 400         | 207,880 B |
 *     | 292    | tc-regular | LXGW WenKai TC     | 184       | normal     | 400         | 165,262 B |
 *     | 131    | main       | Klee One           | 77        | 无声明     | 无声明      |  73,694 B |
 *     | 285    | main       | Noto Serif CJK     | 672       | normal     | 200 900     | 289,053 B |
 *     | 619    | main       | Inter              | 19        | normal     | 100 900     |   8,946 B |
 *
 *     ⚠️ 131 那 77 面**两个描述符都没有**（`font-style`/`font-weight` 均缺省 = normal/400），
 *        所以 T86 注入 `font-style:italic` 时必须**补**而不是只做替换 —— 见 ybh_fonts_cdn_force_style()。
 *
 *   三个必须记住的坑：
 *     1) **item 38 不是 Inter**。ZSFT 上标题写着 Inter，CSS 里实际是 `YuFanXiLiu`
 *        （余繁细柳体）。真 Inter 是 **619**。
 *     2) **思源黑/宋的同类条目大批 404**（49/68/186/287/562…），实测 200 的只有
 *        黑体 **69** 与宋体 **285**。别看着标题像就换 id。
 *     3) **这 8 份 CSS 全是正体，没有任何斜体面**（`font-style` 取值只有 `normal` 或缺省，
 *        619 整个 CSS 里 "italic" 出现 **0** 次）。所以中/西文斜体**不可能**从 ZSFT
 *        拿到，西文 Inter 斜体必须另走 Google Fonts —— 见下面「Inter 的两条来源」。
 *        T86 的 WK 四族因此不是"引了斜体面"，而是**生成时强制写描述符** `font-style:italic`，
 *        让浏览器把直立楷体当成斜体面的提供者（细节见「T86」一节）。
 *
 *   CSS 内部字体文件 url 是**相对路径**（实测首条即 `./c0df7c7c7ff2a605.woff2`），
 *   基准为 `https://fontsapi.zeoseven.com/{itemId}/main/`。
 *   ⚠️ **不要把它改写成绝对路径**：482 面 × 绝对路径会让 CSS 体积显著膨胀，
 *      而相对路径的解析结果本来就是对的。直接用外链即可。
 *
 * ===================================================================
 * ⚠️ CORS：ZSFT **已确认返回 `ACAO: *`**，字体 preload **必须**带 crossorigin
 * ===================================================================
 *   【2026-10-05 复核，推翻本文件此前记录的结论 —— 旧结论作废】
 *   ⚠️ 本段旧写成「ZSFT 的 woff2 **没有 ACAO**，所以**绝不要**加 `crossorigin`」。
 *      复核发现该结论**已不成立**（下面有逐项实测）。**请勿再按旧注释办事**，
 *      否则会直接否决 E-10 的分片预载方案。
 *
 *   实测（同一批 itemId，跨域 `.woff2` 分片本体，非 CSS）：
 *     | 项 | 样本文件 | ACAO | Cache-Control |
 *     |----|---------|------|----------------|
 *     | 619 | `47799a7c781ef70e.woff2` | `*` | `public, immutable, max-age=31536000` |
 *     | 150 | `c0df7c7c7ff2a605.woff2` | `*` | 同上 |
 *     | 285 | `13e506ba05e58f25.woff2` | `*` | 同上 |
 *   CSS 端点（`result.css`）同样带 `ACAO: *`。
 *   （本环境有 HTTP 代理，上述结果经 **CONNECT 隧道**取得 ——
 *    TLS 端到端加密，代理**无法**注入或改写响应头，故可确信来自源站。）
 *
 *   而且这条结论本来就该存疑：**现代浏览器对 webfont 的请求恒为 CORS 模式**
 *   ——若 ZSFT 真的长期缺 ACAO，`@font-face` 本身就取不到字，全站会一直回退
 *   系统字体。既然线上字形一直正常渲染，ACAO 必然是存在的。旧注释把"CSS 好像能用"
 *   误读成了"字体不需要 CORS"。
 *
 *   ⇒ 现行准则：给 ZSFT 字体做 `<link rel="preload" as="font">` 时**必须**带
 *     `crossorigin`（规范要求 `as=font` 的 preload 为 CORS 匿名模式，且缺它
 *     预载与 `@font-face` 两次请求模式不匹配会导致重复下载）。
 *   ⇒ 纯 **外链 CSS**（`as=style`）那一处**仍然维持现状**：既有的
 *     `preload + onload 换 rel` 写法经长期实测运行正常，不为一致性去动它。
 *
 * ===================================================================
 * font-display：已实测 CDN 自带 swap，故不额外覆盖
 * ===================================================================
 *   6 个 item 逐面都带 `font-display: swap`，出现次数与 @font-face 面数**完全相等**：
 *   150→276/276、69→482/482、292→237/237、131→77/77、285→672/672、619→19/19，
 *   且取值只有 `swap` 一种。
 *
 *   **结论：本模块不需要补 font-display 覆盖声明**，也不要去补 ——
 *   多一份覆盖只是增加冗余规则，还会让人误以为"我们在兜底"。
 *   ⚠️ 但这一结论**只对上面 6 个 id 成立**。日后换 itemId 必须重新核对：
 *      一个带 `font-display: block` 的面就能把首屏文字锁死约 3 秒 ——
 *      正是本站 1.3.61 花大力气修掉的问题（见 changelog「字体不再阻塞首屏」）。
 *
 * ===================================================================
 * 缓存策略（别写"一年 immutable"）
 * ===================================================================
 *   实测 ZSFT CSS 响应头：`Cache-Control: public, max-age=600, stale-while-revalidate=604800`。
 *   **只有 10 分钟**，即每 10 分钟回源校验一次。这是 ZSFT 的设计（按需分发切片），
 *   可接受，但**不要**在注释或文档里声称它长缓存。
 *   另注：其 `Content-Type` 实测为 `text/css; charset=utf-8`（早期排查时曾观察到缺失，
 *   现已正常）；无论有无，外链 <link> 都能正确解析，不需要 `type` 兜底。
 *   woff2 分片本身由 ZSFT 侧长缓存，与 CSS 的 10 分钟无关。
 *
 * ===================================================================
 * 非阻塞加载：本站的硬性要求，也是这里唯一真正有技术含量的部分
 * ===================================================================
 *   1.3.61 的教训还热着：**字体没到位之前页面必须能看**。所以本模块**绝不用
 *   wp_enqueue_style / 裸 <link rel="stylesheet">** 挂这六份 CSS —— 那些都在
 *   渲染关键路径上，CDN 一慢全站白屏。
 *
 *   采用 preload + onload 换 rel：
 *     <link rel="preload" as="style" href="…" onload="this.onload=null;this.rel='stylesheet'">
 *   三个细节，每个都踩过：
 *     - `this.onload=null`：不清空的话，rel 换成 stylesheet 后会**再触发一次 load**，
 *       处理器重复执行，部分 WebView 上表现为反复赋值；
 *     - `<noscript>` 回退：JS 关闭时 preload 的 onload 永不触发，等于四组字体静默全失效。
 *       这不是白屏但属于"功能悄悄丢了"，必须给回退；
 *     - 不支持 preload 的老浏览器会把 `as=style` 忽略、立刻触发 onload → 退化为同步加载，
 *       属可接受退化。
 *
 *   ⚠️ 不用 `media="print" onload="this.media='all'"` 那条老路子：
 *      它在"打印 / 另存为 PDF"的渲染管线里会真的按 print 解析，且预加载优先级判定
 *      与新 preload 不同。preload+as=style 是现下唯一有规范背书、且能直接在
 *      wp_head 里打印的做法。
 *
 *   **白屏不可能发生**：字体全部 `swap`，且四组栈尾都有系统字体与天珩兜底；
 *   CSS 本身即使 404/超时，页面只是用系统字体渲染 —— 这正是本层要保证的下限。
 *
 * ===================================================================
 * 语义字体栈（T86 起 6 组：Sans / WK·简 / WK·繁 / WK·日 / WK·韩 / Serif + Emoji）
 * ===================================================================
 *     YBH Sans    正文/按钮/UI   'YBH Sans','Inter', …更纱/系统…,'TH-Tshyn'
 *     YBH WK      默认简体斜体   'YBH WK','YBH WK JP','YBH WK TC','YBH WK KR','Inter','YBH Kai', …
 *     YBH WK TC   繁体字形斜体   'YBH WK TC','YBH WK','Inter', …
 *     YBH WK JP   日文字形斜体   'YBH WK JP','YBH WK','Inter', …
 *     YBH WK KR   韩文字形斜体   'YBH WK KR','YBH WK','Inter', …
 *     YBH Serif   标题/强调      'YBH Serif','Noto Serif SC', …系统衬线…,'TH-Tshyn'
 *     YBH Emoji   全站 emoji     'YBH Emoji'(自托管切片), 'Noto Color Emoji'(Google) …
 *
 *   四个 WK 族**字形不同、语义相同**（都是"直立楷体当斜体用"），所以每个都覆盖
 *   CJK 基本区；区别只在地区字形（简/繁/日/韩）。谁排第一决定用哪套字形：
 *   默认简体 → `YBH WK`；`:lang(zh-Hant)/:lang(ja)/:lang(ko)` 由 css/ybh.css 的
 *   语言分层把对应族提到最前，其余情况自然回落到 `YBH WK`（跨区汉字兜底）。
 *   栈里 `Inter` 紧跟在 WK 诸族之后：WK 四族已裁掉拉丁区（见「T86」一节），
 *   西文由此落在 Google Inter 的**斜体**面上。
 *
 *   **TH-Tshyn（天珩字库）永远排在最后一位**：它是超大字库，用于前述字体都没有的
 *   生僻字，浏览器按 unicode-range 逐族回退。放前面会让常规汉字也走天珩
 *   （体积大、字形风格与全站不一致）。天珩的 @font-face 由 T75-C 在 css/ybh.css
 *   维护，本模块**只负责把族名写在栈尾**，不碰它的声明。
 *
 *   ⚠️ 栈里**只能出现"页面上真实存在的族名"**，详见 ybh_fonts_stacks() 的注释
 *      （改名后源族名消失，留在栈里就是死条目）。
 *
 * ===================================================================
 * 关键设计（架构 4）：抓取 ZSFT CSS → **换名**成语义族 → 落盘 → 非阻塞外链
 * ===================================================================
 *   实测：全站**没有任何一处 CSS 引用** `Plangothic` / `LXGW WenKai` / `Noto Serif CJK`
 *   这些 ZSFT 的原始族名；现有定义里只有 `Sarasa UI SC`（更纱全栈）与 `YBH Kai`
 *   （T71 的斜体独立族）。也就是说 ZSFT 那份 CSS 引进来，**若不映射就等于没生效**。
 *
 *   而"映射"这件事**绝不能靠 `src: local('源族名')` 做**（本任务最贵的坑，见
 *   ybh_fonts_cdn_remap() 里的实测证据：`local()` 只查本机已安装字体，
 *   不匹配页面 @font-face 提供的族 → 状态 error、宽度等于纯回退、静默失效）。
 *
 *   所以采取的做法是**把 CSS 抓下来、把源族名改写成语义族名**：
 *
 *     1. 抓 8 份 `result.css`（6 个 item，其中 292 走 main / gb-regular / tc-regular 三条 path；
 *        T75 基线 6 份 = 1763 面 / raw 987KB / gzip 278KB，T86 后约 1980 面，见下文「T86」一节）
 *     2. 换名：`Plangothic`/`Noto Sans CJK`/`Inter` → `YBH Sans`
 *              `LXGW WenKai GB` → `YBH WK`（292/gb-regular）
 *              `LXGW WenKai TC` → `YBH WK TC`（292/tc-regular）
 *              `Klee One` → `YBH WK JP`（131）
 *              `LXGW WenKai` → `YBH WK KR`（292/main，只留谚文区）
 *              `Noto Serif CJK` → `YBH Serif`
 *     3. url 绝对化：`url("./x.woff2")` → `url("https://fontsapi.zeoseven.com/{id}/{path}/x.woff2")`
 *     4. 合并成**一个**文件落盘到 `uploads/ybh-fonts-cdn/faces.css`，页面里**非阻塞外链**它
 *
 *   为什么是"落盘 + 外链"而不是"内联"（实测对比过）：
 *     - **内联**会把 987KB（gzip 279KB）塞进**每一页 HTML**，HTML 无法被单独缓存；
 *       实测内联版 HTML 就是 987KB，每页都要传这 279KB。
 *     - **落盘外链**：HTML 零膨胀、浏览器可缓存，且**缓存头由我们自己控制**
 *       （ZSFT 侧 CSS 实测只有 `max-age=600`，我们自己的文件可以给长缓存）。
 *   ✅ 实测确认：无论内联还是外链，**字体文件都是按 unicode-range 懒加载的**
 *      （注入 1763 面但没有命中页面文字的面一律 `unloaded`、不产生 woff2 请求），
 *      所以这一步不增加字体体积。
 *
 *   ⚠️ 关于"相对路径要不要改写"这两条**看似矛盾**的结论，判据是 **CSS 文件自己放在哪**：
 *     - 若**外链 ZSFT 原文件**（CSS 仍在 `fontsapi.zeoseven.com/{id}/main/`）：
 *       **不要**改写相对路径 —— 相对基准本来就是对的，改写只会让 482 面 × 绝对路径白增体积。
 *     - 若**把 CSS 搬到自己站上**（本方案落盘到 uploads）：**必须**改写成绝对路径 ——
 *       否则相对基准变成本站，1763 个字体地址会**全部 404**。
 *
 *   为什么用**独立语义族**而不是直接改 `body{font-family:...}` 写真实源族名：
 *     - 语义族让"中文=X / 西文=Y"在 CSS 侧只写一次，**字体来源换了（CDN→自托管）
 *       改 PHP 一处即可，CSS 一行都不用动**；
 *     - 与 T71 kai-italic.php 用独立族 `YBH Kai` 绕开"两条 @font-face 同族打架"是同一思路
 *       （那次踩的坑：同族、同字重、同 font-style、unicode-range 还完全相同，
 *        浏览器**不按文档顺序**选面，把 WK 移到更纱之后依然无效 —— 所以只能另起族名）。
 *     - 直接改全站选择器会牵动 178 处 `<i>` 与大量选择器，改动面无法收敛。
 *
 *   ⚠️ **'YBH Serif' / 'YBH WK' 此前在仓库里根本不存在**（grep 全站无任何定义），
 *      所以这不是"改个映射"而是**新增语义族**；落盘的 faces.css 是它们唯一的定义点。
 *      T86 又新增 'YBH WK TC' / 'YBH WK JP' / 'YBH WK KR' 三个地区字形族。
 *
 * ===================================================================
 * T86：WK 四族（地区字形）+ 强制 italic + 裁掉拉丁区
 * ===================================================================
 *   站长的诉求拆成四句，每句对应一处代码：
 *
 *   ① **繁体页要繁体字形，日/韩亦然。**
 *      ZSFT 的 292 一个 item 下就挂着三条 path —— main（LXGW WenKai，237 面）、
 *      gb-regular（LXGW WenKai GB，简体字形，238 面）、tc-regular（LXGW WenKai TC，
 *      繁体字形，184 面）。这些 CSS 里**没有 locl**（字形是切好的独立文件），
 *      所以 `lang` 属性救不了繁体页 ⇒ 只能把不同 path 抓成**不同语义族**，
 *      再由 css/ybh.css 的语言分层选族。
 *      韩文是例外：ZSFT 没有独立韩文字形分支，只有 292/main 的谚文分片。
 *      所以 `YBH WK KR` 用 292/main 但**只留谚文码位** —— 否则它会把常用汉字也按
 *      霞鹜文楷的简体字形接管，把"只用于韩文"悄悄扩散成全站。
 *
 *   ② **中文/日文/韩文字形必须直立，但元素声明的是 italic。**
 *      源 CSS 里这些面的 `font-style` 是 `normal`，131 Klee One 甚至没有这个描述符。
 *      若原样引入，元素声明 `font-style:italic` 时浏览器会**合成倾斜**。
 *      ⇒ 生成时把这些面的描述符**强制写成 `italic`**：声明 italic 时直接命中直立楷体，
 *      既不合成倾斜，也不必让 CSS 侧写 `font-style:normal`。
 *      （配套：使用 WK 的元素写 `font-synthesis: weight`，禁掉 style 合成。）
 *      ⚠️ 只改/补 `font-style` **一个描述符**，`font-display:swap`、`src`、`font-weight`
 *         原样保留 —— 这个是"改写既有 CSS 块"，任何描述符丢失都会变成非法或行为漂移。
 *
 *   ③ **西文必须落给 Inter 斜体，而不是楷体自带的拉丁字形。**
 *      ⇒ 把每个 WK 面的 unicode-range 裁掉拉丁区（ASCII / Latin-1 / Latin Ext-A /
 *      Latin Ext-B），裁完为空的面**整块丢弃**。这不是删能力：这些码位自然落到
 *      字体栈里的 `Inter`（Google 那份有真斜体面）。
 *      CJK 标点 / 全角 / 假名 / 谚文**保留** —— 它们属于"中文排版"，不该交给 Inter；
 *      判据只有一条：**裁完之后，页面上的拉丁字母不会落在楷体上**。
 *
 *   ④ **新增源抓挂了不能把整份字体带下水。**
 *      150/69/619/285 仍是**必需项**：失败 → 整块不输出（维持 T75 的"绝不出半份"）。
 *      WK 四族是**可选项**：抓取失败就跳过该源、记 error_log、并在 faces.css 头部
 *      注释里写明跳过项；其余源照常输出。
 *      唯一特例：292/gb-regular 失败时 `YBH WK`（默认简体，最常用）会没有面，
 *      于是显式回退到 292/main 的 `LXGW WenKai` + 同样裁拉丁，保证 `YBH WK` 永远有面。
 *      ⚠️ 回退态下 `YBH WK` 与 `YBH WK KR` 是**同一源的两份不同裁剪**（一个裁拉丁、
 *         一个只留谚文），语义仍正确；但**不许**被 T83 的字重归一化并桶 ——
 *         归一化按族名判断，`YBH WK` 前缀一律排除（见 ybh_fonts_cdn_build_css）。
 *
 *   面数对账（2026-10-23 实测抓取 + 按上面规则推得的**预期值**，服务器重建后应能对上）：
 *     YBH Sans    150/main 276 + 69/main 482 + 619/main 19      = 777
 *     YBH WK      292/gb-regular 238 → 裁拉丁丢 8               = 230
 *     YBH WK TC   292/tc-regular 184 → 裁拉丁丢 11              = 173
 *     YBH WK JP   131/main 77 → 裁拉丁丢 0（8 个面含拉丁段）     =  77
 *     YBH WK KR   292/main 237 → 只留谚文，剩 51 个面           =  51
 *     YBH Serif   285/main 672（不动）                          = 672
 *     合计 **1980 面**（T75 基线 1763；多出来的是 gb/tc 两条新分支，KR 由 237 缩到 51）。
 *     ⚠️ 落盘前还会过一遍 T82-3 的支配消除（历史上删掉个位数），
 *        所以 faces.css + faces-ext.css 的 @font-face 总数会比 1980 少几条，
 *        按族对账请用上面的分族数字。
 *
 * ===================================================================
 * Inter 的两条来源（为什么正体走 ZSFT、斜体走 Google Fonts）
 * ===================================================================
 *   实测 item 619 的 19 面**全是正体**，`font-style` 只有 `normal`，全 CSS
 *   "italic" 出现 0 次；且实测 ZSFT 全站 983 个 item 里**没有独立的 Inter 斜体**。
 *   所以"西文斜体 = Inter 斜体"这个诉求，ZSFT 侧**根本无解**。
 *
 *   实测可用的 Google Fonts 备选（国内镜像）：
 *     https://fonts.googleapis.cn/css2?family=Inter:ital,wght@0,100..900;1,100..900&display=swap
 *     → 200，18 个 @font-face（italic 9 + normal 9），font-weight 100..900，
 *       `ACAO: *`，字体文件落 `fonts.gstatic.cn`。
 *
 *   本模块的取舍：**正体用 ZSFT 619，斜体用 Google Fonts 那份**。
 *     - 619 是 unicode-range 分片，西文正文只下当前用到的分片，比 Google 那份整包便宜；
 *     - 两份都声明 `font-family: Inter`，靠 `font-style` 区分：
 *       正体命中 619 的 normal 面，斜体在 619 里找不到 italic 面 → 落到 Google 那份的 italic 面。
 *     - ⚠️ 顺序很重要：Google 那份（含 italic）**必须排在 619 之后**输出。
 *       反过来会变成"Google 的 normal 面把 619 的 normal 面盖掉"，白丢分片化的好处。
 *     - Google 那份**不要加 crossorigin**（它有 ACAO，加不加都行，统一不加，减少一处差异）。
 *
 *   💡 日后取舍说明：若想彻底去掉 Google 依赖，可把 619 一并换成 Google 那份
 *      （同一族名 Inter，斜正体都在一份 CSS 里，少一个来源）—— 代价是西文正文不再分片，
 *      首屏会多下几份 Inter 文件。当前选择以"少下字体"为优先，因为它直接关系首屏体积。
 *
 * ===================================================================
 * Google Fonts 备选清单（站长要求"CDN 可以再接入 Google Fonts 作备选"）
 * ===================================================================
 *   全部实测 200（2026-10）：
 *
 *     | 族 | 面数 | CSS 体积 | 本模块用途 |
 *     |----|------|----------|------------|
 *     | Inter（含真斜体 + 可变字重） | 18 |  4,131 B | **已启用**：西文斜体唯一来源 |
 *     | Noto Color Emoji            | 11 |  8,410 B | **已启用**：emoji CDN 兜底 |
 *     | Noto Sans SC                | 101 | 112.6 KB | 未启用（ZSFT 69 已覆盖思源黑） |
 *     | Noto Serif SC               | 101 | 113.0 KB | 未启用（ZSFT 285 已覆盖思源宋） |
 *     | Klee One                    | 248 | 225.1 KB | 未启用（ZSFT 131 的 77 面更省） |
 *     | Noto Emoji（黑白单色）       |  11 |   8.3 KB | 未启用（本站要彩色 emoji） |
 *
 *   ⚠️ **霞鹜文楷在 Google Fonts 上没有**（实测请求返回 400），所以
 *      「所有斜体的中文」**只能走 ZSFT 292，没有任何 Google 备选**。
 *      这意味着一旦 ZSFT 整体不可达，中文斜体会直接回退到系统字体/更纱斜体 ——
 *      `ybh_fonts_cdn` 开关关掉时就是这个状态（自托管更纱斜体 + 'YBH Kai' 仍然可用）。
 *
 *   为什么只启用上表里那两项：其余四族要么被 ZSFT 更省的分片方案覆盖，
 *   要么面数远多于 ZSFT（Klee One 248 面 vs ZSFT 77 面）。**同时挂两套来源
 *   会让同一族出现双份 @font-face**，命中不确定（T71 踩过同族竞争的坑），
 *   故只对"ZSFT 拿不到"的能力（斜体）和"需要兜底"的场景（emoji）启用 Google。
 *
 * ===================================================================
 * 回退开关
 * ===================================================================
 *   `ybh_fonts_cdn`（默认 true）：关掉后本模块**一行输出都不打印**，
 *     完全回到自托管路径（css/ybh.css 里原有的 @font-face 仍在，从未删过）。
 *     关掉不等于"字体消失"，而是"语义族名没有字体文件支撑、按栈回退到更纱"。
 *   ⚠️ 图标字体开关**不在本模块**：T86 起图标只保留 `ybh_local_fontawesome` 一个开关
 *     （选项层在 bootstrap.php 维护），本文件不读、不写、也不注入任何图标相关键。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

/** ZSFT CSS 端点基址。抽成常量是为了让"换 itemId 要重新核对"这件事只有一个落点。 */
define('YBH_ZSFT_API', 'https://fontsapi.zeoseven.com');

/**
 * T86：ZSFT path 白名单 —— 同一 itemId 下按字形分支提供的三条 CSS。
 *
 * 为什么需要它：`main` 之外还有 `gb-regular` / `tc-regular`，而**字形分支只能靠 path 表达**
 * （见文件头「T86」①）。path 是 URL 路径的一段，来源坐标从"itemId 一维"变成"itemId + path
 * 二维"，所以它必须与 itemId 一样被**白名单约束**：只认这三个字面量，任何其它值都回落到
 * `main`，绝不做字符串拼接（`292/../../x` 之类无从注入）。
 */
if (!defined('YBH_ZSFT_PATHS')) {
    define('YBH_ZSFT_PATHS', array('main', 'gb-regular', 'tc-regular'));
}

/**
 * T82-3：整源剔除名单（itemId），**默认剔除 292 = 霞鹜文楷 LXGW WenKai**。
 *
 * ⚠️ T86 起 292 对应**三条** remap 条目（gb-regular→YBH WK、tc-regular→YBH WK TC、
 *    main→YBH WK KR）。往这里塞 292 会**同时**打掉简体/繁体/韩文三族，
 *    只保留 YBH Sans 与 YBH Serif —— 那是"整块字体层退化"，不是"省一个源"。
 *
 * ## 为什么剔它（全部是真浏览器实测，不是推测）
 *
 *   1) **32 个真实页面、0 次下载。** 实测样本 = 首页 + all-articles + 24 篇文章 +
 *      6 篇文章复核，共 32 次页面加载。逐次记录 `fontsapi.zeoseven.com` 上的每一个
 *      woff2 请求：**item 292 的分片被请求了 0 次**（131 Klee One 每次固定 3 片，
 *      69 / 285 / 619 各有稳定命中）。即这 237 条面**每页都在解析、每页都进字体缓存、
 *      却一个字节都不会被下载**。
 *
 *   2) **'YBH WK' 只有一个入口，而且实测命中为空。** grep 全站：栈名 'YBH WK' 只出现在
 *      `css/ybh.css:3831` 的 `.ybh-kai-italic` 规则里（"唯一的使用入口"）。
 *      用 `getComputedStyle` 遍历首页 + 12 篇文章的全部文本节点，
 *      `fontStyle=italic` 且 font-family 含 'YBH WK' 的**字符数为 0**
 *      （唯一一页有 355 个斜体字符，但都不在这个栈上）。
 *
 *   3) **剔掉之后不会"换字族"。** `.ybh-kai-italic` 的下一层是 **`'YBH Kai'`**，
 *      而 `'YBH Kai'` 的 @font-face（ybh.css:3806-3821）指向
 *      `LXGWWenKai-Regular.subset.woff2` —— **就是同一款霞鹜文楷**的自托管切片，
 *      覆盖 U+4E00-9FFF + U+3400-4DBF。再下一层 `Sarasa UI SC` 的斜体面
 *      （ybh.css:3780）也覆盖 U+4E00-9FFF。所以中文斜体**仍然有字、仍是楷体观感**，
 *      只是少了生僻字的补充面。
 *
 * ## ⚠️ T82-3 决策反转：292 已恢复（站长 2026-10-05 指令）
 *
 * 本常量原本是 `array(292)`（剔除霞鹜文楷），依据是"32 个真实页面逐次记录
 * 每个 woff2 请求，292 下载 0 次；遍历首页 + 12 篇文章全部文本节点，
 * `font-style:italic` 且 font-family 含 YBH WK 的字符数 = 0"。
 *
 * **那条论证是错的**，错在覆盖面与失效路径两处：
 *   1. 只扫了首页 + 12 篇文章，**没有覆盖全站页面**（更新日志、专题页、
 *      特定排版段落等），而"某页命中过"就足以推翻"全站 0 次"；
 *   2. 更关键：剔除 292 后 `'YBH WK'` 的下一层是 `'YBH Kai'`
 *      （`LXGWWenKai-Regular.subset.woff2`），而按 T82 的设计**自托管切片
 *      只在字体 CDN 关闭时才加载**（见 inc/ybh/changelog.php T82 条）。
 *      ⇒ 字体 CDN 正常时，霞鹜文楷可能**整个从字体栈里消失**，
 *      而不是"回落到同一款字"。这是拿"回退链看起来还在"当成了"回退链真的在"。
 *
 * 站长反馈"霞鹜文楷仍在使用"后立即回退。**保持 `array()`（即不剔除任何源）。**
 * 其余优化（支配消除、按常用区拆主表/生僻尾表）与本常量正交，保留。
 */
if (!defined('YBH_FONT_DROP_ITEMS')) {
    define('YBH_FONT_DROP_ITEMS', array());
}

/**
 * Google Fonts 国内镜像（googleapis.cn）。
 *
 * 为什么不直接用 fonts.googleapis.com：本站访客以国内为主，该域在国内普遍不可达，
 * 链接会一直挂到超时（虽然非阻塞，但白占一个连接槽 + 控制台一片红）。
 * googleapis.cn 实测 200 且 `Access-Control-Allow-Origin: *`，是同一份 CSS 的国内镜像。
 * 字体文件域是 fonts.gstatic.cn（**不是** fonts.gstatic.com）。
 */
define('YBH_GFONTS_MIRROR', 'https://fonts.googleapis.cn');

/** Google Fonts 的字体文件域（preconnect 用；与 CSS 域不同，必须单独连） */
define('YBH_GFONTS_FILES', 'https://fonts.gstatic.cn');

/** Inter 可变字体（含真斜体）的 Google Fonts 地址 —— 见文件头「Inter 的两条来源」 */
define('YBH_GFONTS_INTER_URL', YBH_GFONTS_MIRROR . '/css2?family=Inter:ital,wght@0,100..900;1,100..900&display=swap');

/**
 * 语义字体栈 —— **全站唯一契约**（CSS 侧只引用这里定义的族名）。
 *
 * T86 起共 6 个语义族：`YBH Sans` / `YBH WK` / `YBH WK TC` / `YBH WK JP` / `YBH WK KR`
 * / `YBH Serif`（外加自托管的 `YBH Emoji`）。CSS 侧只认这些名字。
 *
 * 抽成函数而不是把字符串写死在 bootstrap.php：让"字体栈"只有一个定义点。
 * 反面教材是更纱栈的字符串曾在 bootstrap.php:382 与 theme-options.php:794/803
 * 各写一遍，三处不同步过一次（改动后个别位置字体没跟上）。
 *
 * ===================================================================
 * ⚠️ 栈里**只能出现"页面上真实存在的族名"**（这是架构 4 换名后的必然后果）
 * ===================================================================
 *   因为 build_css() 把 ZSFT 的源族名**改名**成了语义族名
 *   （`Plangothic`/`Noto Sans CJK`/`Inter` → `YBH Sans`；
 *     `LXGW WenKai GB` → `YBH WK`、`LXGW WenKai TC` → `YBH WK TC`、
 *     `Klee One` → `YBH WK JP`、`LXGW WenKai` → `YBH WK KR`；
 *     `Noto Serif CJK` → `YBH Serif`），**那些源族名在页面里就不再存在了**。
 *   留在栈里就是**死条目**：不会报错、也不会有任何作用，只是让后人误以为还有一层兜底。
 *
 *   所以这里做的是「**改名 + 清理栈**」（Lead 倾向的方案，我方评估后同意），理由：
 *     - 语义族名才是**全站契约**（CSS 侧只认这套名字），换字体来源时 CSS 一行都不用改；
 *     - 死条目会**掩盖真实的兜底链**，比少一层更危险（排查时以为有兜底、实际没有）。
 *   ⚠️ 反面做法"别名 + 保留源族"（同时声明 `YBH Sans` 与 `Plangothic`）
 *      会让 CSS 体积**几乎翻倍**（每个面各声明两遍），且两族指向同一批文件、
 *      徒增同族竞争风险（T71 的坑：同族重复面浏览器不按文档顺序选），得不偿失。
 *
 *   于是每个栈的构成收敛为：
 *     语义族（= CDN 提供）→ 真实存在的备选（更纱自托管 / Google 备选）→ 系统字体 → TH-Tshyn → 通用族
 *
 *   ⚠️ `'Noto Serif SC'`（Google 备选）**保留**：它来自 Google 那份 CSS，族名是真实存在的；
 *      而 `'Noto Serif CJK'` 已改名为 `YBH Serif`，故从栈中**删除**（原稿里那是个死条目）。
 *   ⚠️ `'Inter'`（西文）**保留**：Google 的 Inter 那份 CSS **没有改名**（理由见 ybh_fonts_cdn_links），
 *      所以 `'Inter'` 在页面上真实存在 —— 它同时承担 Sans 西文与 WK 西文斜体。
 *   ⚠️ `'YBH Kai'`（T71 的自托管楷体）保留在 WK 栈里：语义正确且是 ZSFT 不可达时的兜底。
 *
 * @return array
 */
function ybh_fonts_stacks()
{
    return array(
        // 正文/按钮/UI：语义族（遍黑+Inter 正体+思源黑）→ Inter（Google，真实存在）→ 更纱 → 系统 → 天珩兜底
        'sans'  => "'YBH Sans','Inter','PingFang SC','Microsoft YaHei','TH-Tshyn',sans-serif",
        // 所有斜体（默认简体）：四族 WK 字形不同、语义相同 —— 默认落在简体 gb 族，
        // 繁/日/韩由 css/ybh.css 的语言分层把对应族提到最前（:lang 选族），这里只是**兜底顺序**。
        // 四族都已裁掉拉丁区（见文件头「T86」③），所以 Inter 紧随其后即可接管西文斜体；
        // 再往后是 T71 自托管楷体 → 更纱斜体 → 系统 → 天珩兜底。
        'wk'    => "'YBH WK','YBH WK JP','YBH WK TC','YBH WK KR','Inter','YBH Kai','PingFang SC','Microsoft YaHei','TH-Tshyn',sans-serif",
        // 标题/强调：语义族（思源宋）→ Google 的 Noto Serif SC（真实备选）→ 各平台自带宋体 → 天珩兜底
        'serif' => "'YBH Serif','Noto Serif SC','Songti SC','SimSun','TH-Tshyn',serif",
        // 全站 emoji：**自托管切片在前、Google CDN 兜底在后**（顺序不可调换，见 ybh_fonts_cdn_links）
        // ⚠️ Noto Color Emoji 是 CBDT 彩色位图字体，**可变字重不适用**，只声明 400（Google 那份 CSS 亦如此）
        'emoji' => "'YBH Emoji','Noto Color Emoji','Apple Color Emoji','Segoe UI Emoji',sans-serif",
    );
}

/**
 * T86：把任意 path 收敛到白名单值（`main|gb-regular|tc-regular`），未知值回落 `main`。
 *
 * @param string $path
 * @return string
 */
function ybh_fonts_cdn_path($path)
{
    $path = (string) $path;
    return in_array($path, YBH_ZSFT_PATHS, true) ? $path : 'main';
}

/**
 * 拼 ZSFT 的 CSS **基址**（`https://fontsapi.zeoseven.com/{id}/{path}/`）。
 *
 * 单独抽出来是因为字体文件 url 的绝对化要用**同一个**基址：url 与 CSS 必须落在
 * 同一条 path 上，否则 gb-regular 的 CSS 会去 main 目录取文件（字形错、且可能 404）。
 *
 * 两道强制：itemId `(int)`，path 走白名单。两者都是 URL 路径的一段，未经约束就是注入缝。
 *
 * @param int    $item_id
 * @param string $path
 * @return string
 */
function ybh_fonts_cdn_base($item_id, $path = 'main')
{
    return YBH_ZSFT_API . '/' . (int) $item_id . '/' . ybh_fonts_cdn_path($path) . '/';
}

/**
 * 拼一份 ZSFT CSS 地址（`.../{id}/{path}/result.css`）。
 *
 * @param int    $item_id
 * @param string $path T86 起可指定字形分支，默认 `main`
 * @return string
 */
function ybh_fonts_cdn_url($item_id, $path = 'main')
{
    return ybh_fonts_cdn_base($item_id, $path) . 'result.css';
}

/**
 * T83 · 同一语义族多源合并时，统一 font-weight 描述符（包含不同的可变范围）。
 *
 * 为什么必须这么做（真浏览器实测，Edge/Chromium 均复现）：
 *   Blink 的字族匹配是**两段式** —— 先按 (family, style, weight-capability) 分桶，
 *   选中最接近的桶之后，才在**桶内**用 unicode-range 决定用哪张面。
 *   于是「同族不同字重声明」会退化成两个互不可见的桶：
 *
 *     YBH Sans 组（三源合并，线上 faces.css 实测）
 *       遍黑体   id=150  font-weight:400      208 面（单值）→ 桶 A
 *       思源黑体 id=69   font-weight:250 900  277 面（范围）→ 桶 B
 *       Inter    id=619  font-weight:100 900   11 面（范围）→ 桶 C
 *
 *   正文 `font-weight:400` 时 A/B/C 距离全是 0，Blink 选中 A（遍黑体）；
 *   遍黑体只覆盖扩展区生僻字，常用汉字不在其 unicode-range 内 ⇒ **直接跳过
 *   同族其余桶**、回落到系统 `Microsoft YaHei`，思源黑体 277 面形同摆设。
 *   实测：`document.fonts.load('400 30px "YBH Sans"','滞')` 返回 **0** 个面。
 *
 *   只修单值会留下 69 的 250–900 独立桶，导致西文与遍黑体不能命中。三源同桶后，实测 `.entry-content` 全部改由
 *   `Source Han Sans VF`（思源黑体 webfont，isCustomFont=true）渲染。
 *
 * 只作用于「多源族」：单源族（YBH Serif）保持原声明，避免无谓改动。
 *
 * ⚠️ **T86：WK 四族一律不归一化**，即使它们看起来"多源"。
 *    - 现在每个 WK 族只有一个源，本来就不会命中；但 292/gb-regular 抓取失败时会
 *      回退成 292/main，`YBH WK` 在 remap 表里就暂时是"两个条目 → 一个族"；
 *    - 楷体的字形就是 400 那一档，把它拓成 100 900 会让浏览器拿它去渲染 700/900，
 *      再靠 `font-synthesis:weight` 合成粗体 —— 那是**另一套**粗细语义，不该在这里改；
 *    - 所以判断条件写成「族名不以 `YBH WK` 开头 且 源数 ≥ 2」，见 ybh_fonts_cdn_build_css。
 *
 * @param string $css 单个源的 CSS
 * @return string
 */
function ybh_fonts_cdn_normalize_weight($css)
{
    return preg_replace(
        '/(font-weight\s*:\s*)(?!100\s+900\b)\d{3}(?:\s+\d{3})?(?=\s*[;}])/i',
        '$1 100 900',
        $css
    );
}

/**
 * 语义族换名表：ZSFT 的**源族名** → 本站对外的**语义族名**。
 *
 * 这个映射是整套方案的核心。为什么要换名而不是"引了就用"：
 *   实测全站**没有任何一处 CSS 引用** `Plangothic` / `LXGW WenKai` / `Noto Serif CJK`
 *   这些源族名，引进来若不换名就等于没生效；而语义族名（'YBH Sans' 等）让
 *   "中文=X / 西文=Y"这件事在 CSS 侧只写一次，且**换字体来源时 CSS 一行都不用改**。
 *
 * ⚠️⚠️ 必须用"换名重声明"，**绝不能用 `src: local('源族名')` 做别名**。
 *   这条是本任务最贵的一个坑，已用真浏览器（Chromium/Edge）实测证伪：
 *
 *     @font-face{font-family:"ALIAS_A";src:local('Plangothic')}
 *       → document.fonts 里状态 = **error**，check('ALIAS_A') = **false**，
 *         宽度 240.0 **与"不存在的族"和 sans-serif 逐位相同** = 纯回退，完全没生效
 *     对照：把 result.css 抓下来换名后声明
 *       → 状态 = **loaded**，check = true，宽度 236.4 = 与真实 Plangothic 逐位相同
 *
 *    根因：`local()` 的语义是**查本机已安装的系统字体**（注册表/字体目录），
 *    它**不会**匹配页面上由 `@font-face` 提供的族。访客机器上没人装遍黑体，
 *    所以整条 src 落空、face 建立不起来。
 *    这个坑之所以危险，是因为它对 `src:local('Arial'),url(...)` 这种
 *    "本地字体优先"的常见写法**是成立的** —— 看起来很像对，实际是静默空壳：
 *    不报错、不白屏、页面一切正常，只是**四组语义字体全是空的**。
 *
 * 因此本表每项是 (itemId, 源族名, 语义族名)，由 ybh_fonts_cdn_build_css() 抓取后换名。
 * T86 起每项还可以带四个可选键（缺省即 T75 的老行为）：
 *   - `path`     : ZSFT 的字形分支（默认 `main`），见 YBH_ZSFT_PATHS；
 *   - `style`    : 生成时强制写入的 `font-style`（WK 四族写 `italic`，见文件头「T86」②）；
 *   - `crop`     : unicode-range 裁剪模式 —— `latin`（裁掉拉丁区）或 `hangul`（只留谚文区）；
 *   - `fallback` : 抓取失败时的替代来源（`path` + `face`），只有 `YBH WK` 需要。
 *   这四个键都只被 build_css() 读，不影响"换名"这件事本身。
 */
function ybh_fonts_cdn_remap()
{
    return array(
        // 正文/按钮/UI：中文遍黑 → 其他地区字形思源黑 → 西文 Inter 正体（最后声明）
        // ⚠️ 顺序即胜负（T71 坑）：同族同字重的面「后声明者胜」。思源黑体的 cmap
        //    含拉丁字母且同为可变全字重 —— 它若声明在 Inter 之后，西文会被思源
        //    的拉丁字形接管（实测 2026-10-04：faces.css 内 Inter 首面 offset
        //    110426 < 思源 121870，用户可见"Inter 未生效"）。Inter 必须是本组
        //    **最后**声明的：拉丁 100-900 全字重归 Inter；汉字/假名/谚文 Inter
        //    没有 → 落回思源/遍黑；扩展区生僻字由遍黑承担，各得其所。
        array('id' => 150, 'face' => 'Plangothic',     'as' => 'YBH Sans'),
        array('id' => 69,  'face' => 'Noto Sans CJK',  'as' => 'YBH Sans'),
        array('id' => 619, 'face' => 'Inter',          'as' => 'YBH Sans'),
        // T86 · 所有斜体拆成四族：字形按地区分，全部强制 italic + 裁掉拉丁区。
        // ① 默认简体（最常用）：292 的 gb-regular 分支 —— 注意族名是 `LXGW WenKai GB`，
        //    不是 main 的 `LXGW WenKai`；换名正则按族名精确锚定，两者不会串。
        //    fallback 是硬要求：这一族一旦缺面，全站默认斜体就没字了（见文件头「T86」④）。
        array(
            'id' => 292, 'face' => 'LXGW WenKai GB', 'as' => 'YBH WK',
            'path' => 'gb-regular', 'style' => 'italic', 'crop' => 'latin',
            'fallback' => array('path' => 'main', 'face' => 'LXGW WenKai'),
        ),
        // ② 繁体字形：292 的 tc-regular 分支（184 面）。失败就跳过 —— 不拿简体字形
        //    冒充繁体（那比缺字形更难发现），zh-Hant 页会自动回落到 'YBH WK'。
        array(
            'id' => 292, 'face' => 'LXGW WenKai TC', 'as' => 'YBH WK TC',
            'path' => 'tc-regular', 'style' => 'italic', 'crop' => 'latin',
        ),
        // ③ 日文字形：Klee One（131，77 面）。源 CSS 里**没有** font-style/font-weight
        //    描述符，所以 style 注入走"补写"分支。
        array(
            'id' => 131, 'face' => 'Klee One', 'as' => 'YBH WK JP',
            'style' => 'italic', 'crop' => 'latin',
        ),
        // ④ 韩文字形：ZSFT 没有独立韩文字形分支，用 292/main 但只留谚文码位。
        //    不裁拉丁也不裁别的，而是**取交集** —— 保留谚文，其余一概不要。
        array(
            'id' => 292, 'face' => 'LXGW WenKai', 'as' => 'YBH WK KR',
            'style' => 'italic', 'crop' => 'hangul',
        ),
        // 标题/强调：思源宋（672 面，各地区变体已按 unicode-range 分好）
        array('id' => 285, 'face' => 'Noto Serif CJK', 'as' => 'YBH Serif'),
    );
}

/**
 * T86：抓一份 ZSFT CSS（含 ETag/Last-Modified 条件请求与 meta 落盘）。
 *
 * 抽成独立函数的原因很具体：T86 起**一个族可能有多个候选来源**（gb-regular 失败要回退
 * main），若把抓取 + 条件请求 + meta 落盘留在主循环里，回退就变成"复制一遍再改"，
 * 两处逻辑迟早不一致。
 *
 * ⚠️ transient key 必须带 path：292 现在有三条 path，ETag 是按 path 分别签发的 ——
 *    只用 itemId 当 key 的话，gb-regular 的 ETag 会被 tc-regular 拿去当条件，
 *    永远对不上，于是**每天全量重传 3 份 200KB** 且永远拿不到 304。
 *
 * @param int    $item_id
 * @param string $path        已过白名单的 path（调用方应传 ybh_fonts_cdn_path() 的结果）
 * @param bool   $conditional 是否带 If-None-Match / If-Modified-Since
 * @return array{code:int,body:string}|null code ∈ {200,304}；null = 失败（是否致命由调用方定）
 */
function ybh_fonts_cdn_fetch($item_id, $path, $conditional, &$pending = null)
{
    $path = ybh_fonts_cdn_path($path);
    $key  = 'ybh_fonts_cdn_meta_' . (int) $item_id . '_' . $path;
    $args = array(
        'timeout'     => 15,
        'redirection' => 2,
        'user-agent'  => 'SakurairoYBH-fonts/' . (defined('YBH_VERSION') ? YBH_VERSION : '1'),
    );
    // 条件请求：命中 304 就不用重传整份 CSS（ZSFT 会带 ETag/Last-Modified）
    if ($conditional) {
        $meta = get_transient($key);
        if (is_array($meta)) {
            if (!empty($meta['etag'])) {
                $args['headers']['If-None-Match'] = $meta['etag'];
            }
            if (!empty($meta['lm'])) {
                $args['headers']['If-Modified-Since'] = $meta['lm'];
            }
        }
    }

    $response = wp_remote_get(ybh_fonts_cdn_url($item_id, $path), $args);
    if (is_wp_error($response)) {
        return null;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if (304 === $code) {
        return array('code' => 304, 'body' => '');
    }
    if (200 !== $code) {
        return null;
    }

    // 记录 ETag / Last-Modified 供下次条件请求
    $pending[$key] = array(
        'etag' => (string) wp_remote_retrieve_header($response, 'etag'),
        'lm'   => (string) wp_remote_retrieve_header($response, 'last-modified'),
    );

    $body = (string) wp_remote_retrieve_body($response);
    if ($body === '' || false === strpos($body, '@font-face')) {
        return null;   // 拿到空体/非 CSS（例如限流页）也视为失败
    }
    return array('code' => 200, 'body' => $body);
}

/**
 * 生成"合并 + 换名 + url 绝对化"后的完整 CSS（架构 4 的核心）。
 *
 * 四步，缺一不可：
 *   1. **抓取** 8 份 result.css（走 wp_remote_get，PHP 8.5 下不要用 curl_*，
 *      实测 `curl_close()` 已 deprecated）；
 *   2. **换名** `font-family:"<源族名>"` → `font-family:"<语义族名>"`，
 *      用 preg_replace 精确锚定 `font-family` 描述符，避免误伤 url / 注释；
 *   3. **url 绝对化** `url("./xxx.woff2")` → `url("https://.../{id}/{path}/xxx.woff2")`。
 *      ⚠️ 这一步**只在"我们自己搬了位置"时才做**（本方案把 CSS 落盘到本站，
 *        相对路径会以本站为基准而 404）。若只是**外链 ZSFT 原文件**，
 *        则**不要**改相对路径 —— 那时相对基准本来就是对的，改写只会让
 *        482 面 × 绝对路径白白膨胀体积。这两个场景结论相反，别混。
 *   4. 逐源加工：T81 剔空白码位 →（T86）WK 族强制 italic + 裁 unicode-range →
 *      （T83）多源族统一字重桶。
 *
 * ⚠️ **T82-3 变更**：本函数**不再只抓一份**，而是跳过 `YBH_FONT_DROP_ITEMS` 里的源，
 *    并在末尾把结果交给 ybh_fonts_cdn_split_css() 拆成「常用主表 + 生僻尾表」两份。
 *
 * ⚠️ **T86 变更（失败策略，与 T75 不同，务必读）**：
 *    - **必需源** 150/69/619/285（即 remap 表里没有 `crop` 键的项）抓取失败 →
 *      仍返回 null，调用方**整块不输出**（维持"绝不出半份"的老规矩）；
 *    - **可选源**（WK 四族，`crop` 非空）失败 → **跳过该源继续**，记 error_log，
 *      并把降级说明钉进主表头注释。新增的 gb/tc 分支属于"锦上添花"，
 *      不该因为它们偶发 5xx 就把本来可用的 Sans/Serif 一起带下水。
 *      ⚠️ 例外：`YBH WK` 的条目带 `fallback`，主分支失败会先回退 main，
 *         只有回退也失败才跳过 —— 保证"默认简体斜体"这一族永远有面。
 *    - ⚠️ **304 的判据在 T87 改成了"一律重抓"**（T86 的"来源比对"是错的，见下）。
 *         304 只代表"**这个 URL** 的字节没变"，**它不提供 body**；而本函数要产出的是
 *         全部源的合并结果 —— 只要本次有任意一个源是 200（⇒ 必须写盘），其余源就必须
 *         重新拿到手，否则它们不会进 $out。T86 只对"来源与上一版不一致"的源重抓，
 *         其余 `continue` 掉，于是**每次"部分 304 + 部分 200"的重建都会写出残缺文件**。
 *         线上事故：2026-10-24 那次重建后 faces.css 丢掉 WK / WK JP / WK KR / Serif
 *         四族（405376 B vs 应有的 826301 B），WK 因此"没有正确启用"。
 *         T86 那份"上一版每族来源"的 transient 还有第二个致命缺陷：`YBH Sans` 有 3 个
 *         源，按**族名**记账会互相覆盖、只剩最后一个，导致 150/69 永远"来源不一致"、
 *         永远被强制重抓 ⇒ "全 304 就不写盘"的早退成了死代码、每天必然写盘一次。
 *         T87 起 `ybh_fonts_cdn_sources` 改为按**源坐标**（"id/path"）记账，仅供排障，
 *         不再参与判断；并在写盘前加"条目完整性断言"，防止残缺文件再次落盘。
 *
 * @param bool $conditional 是否带上 If-None-Match / If-Modified-Since（刷新时用）
 * @return array{0:string,1:string}|false|null [0]=主表 [1]=尾表；false=**304 未变动**；null=失败
 */
function ybh_fonts_cdn_build_css($conditional = false, &$pending = null)
{
    $out     = '';
    $all304  = $conditional;   // 只要有一项 200 就说明整体要重写
    $drop    = (array) YBH_FONT_DROP_ITEMS;
    $notes   = array();        // T86：本次重建的降级说明（跳过/回退），写进主表头 + error_log
    $fetched = array();        // T86：本次重建的抓取缓存（key = "id/path"），见下方"同一 URL 只抓一次"
    $saw304  = false;          // T87：本次是否出现过"单个源 304"（见函数末尾的残缺重建保护）
    $appended = array();       // T87：本次**真正追加进 $out 的条目**（key = "id→族名"），供末尾完整性断言
    // T86：记录本次每个**源**（"id/path"）落到哪个语义族，仅供排障。
    // T87：**key 必须是源坐标，不能是语义族名** —— 'YBH Sans' 有 3 个源（150/69/619），
    //     按族名记账会互相覆盖、只剩最后一个（线上实测记录就是 `"YBH Sans": "619/main"`）。
    //     旧代码正是拿这份记录去判断"上一版这个族用的来源"，于是 150/69 永远对不上、
    //     永远被强制重抓 —— 那正是「全 304 ⇒ 不写盘」变成死代码、每天必然写一次盘的原因。
    $used_src = array();

    // T83：统计每个语义族有多少个源；≥2 的族需要统一 weight 桶
    $multi_source = array();
    foreach (ybh_fonts_cdn_remap() as $__it) {
        $__as = $__it['as'];
        $multi_source[$__as] = ($multi_source[$__as] ?? 0) + 1;
    }
    foreach ($multi_source as $__as => $__n) {
        // T86：WK 族**一律**不归一化 —— 族名以 `YBH WK` 开头就直接排除。
        // 为什么按族名而不是按 `crop` 键判断：回退态下 'YBH WK' 会由两个条目指向
        // （gb-regular 失败 + main 回退），按条目判断仍会放行，按族名判断才稳。
        if ($__n < 2 || 0 === strpos($__as, 'YBH WK')) {
            unset($multi_source[$__as]);
        }
    }

    foreach (ybh_fonts_cdn_remap() as $item) {
        if (in_array((int) $item['id'], $drop, true)) {
            continue;   // T82-3：整源剔除（实测 0 命中），见 YBH_FONT_DROP_ITEMS
        }

        // T86：`crop` 非空 = 可选源（WK 四族）。失败只跳过，不整块作废。
        $optional = !empty($item['crop']);
        $tries    = array(array(
            'path' => isset($item['path']) ? $item['path'] : 'main',
            'face' => $item['face'],
        ));
        if (!empty($item['fallback'])) {
            $tries[] = array(
                'path' => isset($item['fallback']['path']) ? $item['fallback']['path'] : 'main',
                'face' => $item['fallback']['face'],
            );
        }

        // 逐候选来源抓：主分支失败试 fallback，全失败才判定该源不可用。
        // ⚠️ 同一次重建里**同一个 URL 只抓一次**：回退态下 `YBH WK`(fallback→292/main)
        //    与 `YBH WK KR`(292/main) 指向同一份 CSS。若各抓一次，第二次会带上第一次
        //    刚写入的新 ETag 而拿到 304 → 被当成"没变"跳过 → **KR 面在重建后凭空消失**，
        //    且此后每次都 304、永远补不回来。用本地缓存消掉这次重复请求，两种结果都对。
        $got  = null;
        $path = 'main';
        $face = $item['face'];
        foreach ($tries as $try) {
            $try_path = ybh_fonts_cdn_path($try['path']);
            $key      = (int) $item['id'] . '/' . $try_path;
            if (!array_key_exists($key, $fetched)) {
                $fetched[$key] = ybh_fonts_cdn_fetch($item['id'], $try_path, $conditional, $pending);
            }
            $got = $fetched[$key];
            // ⚠️⚠️ T87 根因修复：**304 一律无条件重抓**，绝不能"跳过这个源"。
            //
            // 304 的语义是"**这个 URL** 的字节没变"，它**不提供 body**。而本函数要产出的
            // 是"全部源的合并结果"——只要本次有任意一个源是 200（⇒ 必须写盘），
            // 其余源的 CSS 就必须**重新拿到手**，否则它们不会进 $out。
            //
            // 旧代码在这里只对"来源与上一版不一致"的源重抓，其余直接
            // `continue` 掉（见下方 T87 注释），于是**每一次"部分 304 + 部分 200"的重建
            // 都会写出一份只含那几族 200 的残缺文件**。
            // 线上事故：2026-10-24 15:19 那次重建后 faces.css 只剩
            // YBH Sans + YBH WK TC，丢掉 YBH WK / WK JP / WK KR / Serif 四族
            // （405376 B vs 应有的 826301 B），WK 正因此「没有正确启用」。
            //
            // 代价：每天最多多 8 次 GET（离线在 admin_init、一天一次），可忽略；
            // 收益：从结构上消灭"整个字体族静默消失"这一类故障。
            if (null !== $got && 304 === $got['code']) {
                $fetched[$key] = ybh_fonts_cdn_fetch($item['id'], $try_path, false, $pending);
                $got           = $fetched[$key];
            }
            if (null !== $got) {
                $path = $try_path;
                $face = $try['face'];
                $used_src[$key] = $item['as'];   // T87：按**源坐标**记账，不再按族名
                break;
            }
        }
        if (null === $got) {
            if (!$optional) {
                return null;   // 必需源缺失：见函数注释，宁可整块不输出
            }
            $bad_path = isset($item['path']) ? $item['path'] : 'main';
            $note = 'item ' . (int) $item['id'] . '/' . ybh_fonts_cdn_path($bad_path)
                . ' 抓取失败，跳过 → ' . $item['as'];
            $notes[] = $note;
            unset($used_src[$key]);   // 下一版必须重抓：磁盘上的版本已不含该族
            error_log('[YBH fonts] ' . $note);
            continue;
        }
        if (304 === $got['code']) {
            // T87：这里**不该**再出现 304 —— 上面已把 304 全部转成无条件重抓。
            // 保留一个防御分支：万一将来又有人加了"条件跳过"，至少不会静默丢族。
            $saw304 = true;
            $notes[] = 'item ' . (int) $item['id'] . '/' . $path
                . ' 返回 304 且未能重抓，本次跳过 → ' . $item['as'];
            unset($used_src[$key]);
            error_log('[YBH fonts] item ' . (int) $item['id'] . '/' . $path . ' unexpected 304');
            continue;
        }
        $all304 = false;
        $css    = $got['body'];

        // 换名用的是**实际采用的**源族名（回退态下是 LXGW WenKai，不是 LXGW WenKai GB）
        if ($face !== $item['face']) {
            $note = 'item ' . (int) $item['id'] . '/' . $path . ' 已回退到 ' . $path
                . '（源族名 ' . $face . '）→ ' . $item['as'];
            $notes[] = $note;
            error_log('[YBH fonts] ' . $note);
        }

        // 2) 换名：源族名 → 语义族名（精确锚定 font-family 描述符）
        $css = preg_replace(
            '/font-family\s*:\s*["\']?' . preg_quote($face, '/') . '["\']?/i',
            'font-family:"' . $item['as'] . '"',
            $css
        );
        // 3) url 绝对化（落盘后相对基准变成本站，不改会 404）。
        //    ⚠️ 基址必须带 path：gb-regular 分片的文件名只在它自己目录下有效，
        //       错写成 /main/ 会取到别的分片或 404，字形当场变形。
        $base = ybh_fonts_cdn_base($item['id'], $path);
        $css  = preg_replace('/url\(\s*["\']?\.\//', 'url("' . $base, $css);
        // 兜底：仍有不带 ./ 的裸文件名，一并绝对化
        $css  = preg_replace(
            '/url\(\s*["\']?([A-Za-z0-9_\-]+\.[A-Za-z0-9]+)["\']?\s*\)/',
            'url("' . $base . '$1")',
            $css
        );

        // 4) T81：剔除空白/不可见码位（遍黑体会把它们画成可见笔画，空行冒字符）
        $css = ybh_fonts_cdn_strip_blank_ranges($css);

        // 5) T86：WK 四族 —— 先强制 font-style（源里是 normal 或缺省），再裁 unicode-range。
        //    顺序刻意固定：裁 range 会丢面，先定样式可保证**留下来的面**描述符一定正确。
        //    而且必须在 split_css 之前做完 —— 拆分算法按 (族,样式,字重) 分组、
        //    按最终 range 判主表/尾表，没定型就拆会拆出错误的归属。
        if (!empty($item['style'])) {
            $css = ybh_fonts_cdn_force_style($css, $item['style']);
        }
        if (!empty($item['crop'])) {
            $css = ybh_fonts_cdn_crop_ranges($css, $item['crop']);
            if (strpos($css, '@font-face') === false) {
                // 裁完一个面都不剩 ⇒ 该族没有可用字形（KR 若某天源侧改版就可能发生）。
                // 不致命（字体栈会回退），但**绝不能静默**：这正是"悄悄缺一半字体"的入口。
                $note = 'item ' . (int) $item['id'] . '/' . $path
                    . ' 裁剪后 0 个面 → ' . $item['as'] . '（该族将按字体栈回退）';
                $notes[] = $note;
                unset($used_src[$key]);   // 下一版必须重抓，理由同上
                error_log('[YBH fonts] ' . $note);
                continue;
            }
        }

        // 6) T83：多源语义族统一字重桶（否则常用汉字落系统字体，见函数注释）
        if (isset($multi_source[$item['as']])) {
            $css = ybh_fonts_cdn_normalize_weight($css);
        }

        $out .= '/* ZSFT item ' . (int) $item['id'] . '/' . $path
            . ' → ' . $item['as'] . " */\n" . $css . "\n";
        $appended[(int) $item['id'] . '→' . $item['as']] = $path;
    }

    // 全部 304：告诉调用方"内容没变，只需续期"（避免白白重写整份文件）
    if ($all304 && $conditional) {
        return false;
    }
    if ($out === '') {
        return null;
    }

    // ⚠️⚠️ T87 · 残缺重建保护（最后一道闸，必须留）
    //
    // 走到这里意味着**要写盘了**。写之前必须确认：remap 表里每一个条目都把 CSS 交出来了。
    // 为什么需要这道闸 —— 上面那个 304 bug 能潜伏很久，正是因为它**产出的是合法 CSS**：
    // 少几个族、页面不报错、只是字体悄悄回退，谁都不会察觉；而一旦写盘，
    // 下一版又会因为 transient 变了而"看起来正常"，故障就此固化。
    //
    // 判据必须用 **$appended（条目记账）**，不能用 $used_src 的键数：
    // 回退态下 `YBH WK`(gb-regular 失败 → 292/main) 与 `YBH WK KR`(292/main)
    // 会落到**同一个源坐标**，按源去重会把 7 条数成 6 条、误判成"残缺"而永久拒绝写盘。
    // $appended 的 key 是 "id→族名"，7 个条目两两不同，既精确又不受回退影响。
    $expect = array();
    foreach (ybh_fonts_cdn_remap() as $__it) {
        if (in_array((int) $__it['id'], $drop, true)) {
            continue;
        }
        $expect[(int) $__it['id'] . '→' . $__it['as']] = true;
    }
    $missing = array_keys(array_diff_key($expect, $appended));
    if ($missing) {
        error_log('[YBH fonts] T87 残缺重建被拒: 期望 ' . count($expect) . ' 个条目，实得 '
            . count($appended) . '；缺: ' . implode(', ', $missing)
            . ($saw304 ? '（本次出现过 304）' : ''));
        return null;   // 保留磁盘上的旧文件（至少完整），下次再试
    }

    // T82-3：拆成「常用主表 / 生僻尾表」。拆不动就整份当主表（**绝不出半份**）。
    $split = ybh_fonts_cdn_split_css($out);
    if (!is_array($split)) {
        $split = array($out, '');
    }
    // T86：把降级说明钉进主表头注释 —— faces.css 才是排障第一现场，
    // 只写 error_log 的话日志一滚动就再也查不出"当初为什么缺这一族"。
    if ($notes) {
        $split[0] = '/* T86 · 本次重建的降级（这些族按字体栈回退，其余正常）: '
            . implode(' | ', $notes) . " */\n" . $split[0];
    }
    // 记下"落盘的这一版每个族用的是哪个来源"，供下次判断 304 是否可信（见 try 循环里那段）。
    // 只在**真的要写盘**的分支写：304 早退（文件未动）与失败（保留旧文件）都不更新，
    // 否则记录会与磁盘内容脱节，反而制造 304 误判。
    $pending['ybh_fonts_cdn_sources'] = $used_src;
    return $split;
}

/* ==========================================================================
 * T82-3 · 字体分片粗分片：把 faces.css 拆成「常用主表 + 生僻尾表」
 * ==========================================================================*/

/**
 * 「常用区」码位集合 —— 决定哪些 @font-face 进主表、哪些进尾表。
 *
 * ## 为什么需要它
 *
 * 线上 faces.css 实测 **964 KB / 1763 条 @font-face**，从 preload 转成 stylesheet 的
 * 那一瞬间触发 **1409 ms 渲染等待**（整篇文档样式重算）。LoAF 消融显示：掐掉
 * faces.css 后最长帧 2792.7 ms → 1959.2 ms、>100 ms 的帧 3 个 → 1 个。
 * **能消掉的那两帧，主要成本就是"解析并注册 1763 个面"**。
 *
 * ## 为什么不能靠"合并 unicode-range"来变粗
 *
 * 实测（6 份 result.css 逐条解析）：**每一条 @font-face 都指向一个独立的 woff2**
 * —— 150/69/619/292/131/285 的 distinct_url 分别 = 面数，`max_faces_per_url = 1`。
 * 也就是说 ZSFT 的分片是**严格的一文件一面**。把 N 条面的 unicode-range 并成一条、
 * 指向其中一个文件，那个文件里**没有**其余文件的字形 ⇒ 那些码位会掉进下一个字体栈
 * 或直接豆腐。**物理上做不到，只能"少申报"，不能"并申报"。**
 *
 * ## 这份集合是怎么定的（不是拍脑袋）
 *
 * 取 24 篇文章 + 首页/分类/6 篇文章共 32 个真实页面的全部可见文本（203,465 次字符
 * 出现、2,938 个去重码位），按 Unicode 大区统计出现频次（见执行报告表 1）：
 *   CJK 基本区 U+4E00-9FFF 占 63.5%、ASCII 占 23.5%、全角占 5.5%、
 *   CJK 标点 1.8%、通用标点 1.2%……
 *   **扩展A / 扩展B / 兼容汉字 / 谚文 / 假名（除语言切换器 62 次）/ 数学 / emoji
 *   这些区在 20 万次出现里合计不到 0.1%。**
 * 集合就是"站点一定会用到的区" ∪ "中文站排版常见的符号区"。
 * 每个区都在真实语料里被验证过至少命中一次（门控触发率实测 0/32，见 ybh_fonts_cdn_ext_gate）。
 *
 * @return array<int,array{0:int,1:int}> 升序、两两不相邻的 [起, 止] 码位对
 */
function ybh_fonts_cdn_keep_ranges()
{
    return array(
        array(0x0020, 0x007E),   // ASCII
        array(0x00A0, 0x024F),   // 拉丁补充 / 变音符号
        array(0x0310, 0x031F),   // 注音
        array(0x0370, 0x03FF),   // 希腊
        array(0x2000, 0x206F),   // 通用标点（— "" … 等）
        array(0x20A0, 0x20CF),   // 货币
        array(0x2100, 0x21FF),   // 带字母符号 / 箭头（↩ ← → 等）
        array(0x2200, 0x23FF),   // 数学 / 杂项技术
        array(0x2460, 0x24FF),   // 带圈数字 ①②③
        array(0x2500, 0x257F),   // 制表符 ─ │
        array(0x25A0, 0x27FF),   // 几何图形 ▂ ▼ ✓
        array(0x2E80, 0x2FDF),   // CJK 部首 / 部首扩展
        array(0x3000, 0x30FF),   // CJK 标点 + 假名（语言切换器用得到）
        array(0x3105, 0x312F),   // 注音补充
        array(0x3130, 0x33FF),   // 谚文兼容 / CJK 兼容字母
        array(0x4E00, 0x9FFF),   // ★ CJK 统一表意文字基本区（站点用字的全部所在）
        array(0xFF00, 0xFFEF),   // 全角
    );
}

/**
 * 解析一个 unicode-range 值 → 码位对数组（已排序、已合并相邻）。
 *
 * 接受 `U+4E00-9FFF,U+20`、`4E00-9FFF`、带空格的任意写法；忽略大小写与 `U+` 前缀。
 *
 * @param string $s
 * @return array<int,array{0:int,1:int}>
 */
function ybh_fonts_cdn_parse_ranges($s)
{
    $segs = array();
    foreach (preg_split('/\s*,\s*/', trim((string) $s)) as $part) {
        $part = strtoupper(str_replace(array('U+', ' '), '', trim($part)));
        if ($part === '') {
            continue;
        }
        if (false !== strpos($part, '-')) {
            list($a, $b) = explode('-', $part, 2);
            $a = hexdec($a);
            $b = hexdec($b);
        } else {
            $a = $b = hexdec($part);
        }
        if ($a > $b) {
            list($a, $b) = array($b, $a);
        }
        $segs[] = array((int) $a, (int) $b);
    }
    if (!$segs) {
        return array();
    }
    sort($segs);
    $out = array();
    foreach ($segs as $seg) {
        if ($out && $seg[0] <= $out[count($out) - 1][1] + 1) {
            $last = count($out) - 1;
            if ($seg[1] > $out[$last][1]) {
                $out[$last][1] = $seg[1];
            }
        } else {
            $out[] = $seg;
        }
    }
    return $out;
}

/**
 * 码位对数组 → unicode-range 文本。
 *
 * @param array<int,array{0:int,1:int}> $segs
 * @return string
 */
function ybh_fonts_cdn_format_ranges($segs)
{
    $out = array();
    foreach ($segs as $seg) {
        $out[] = ($seg[0] === $seg[1])
            ? sprintf('U+%X', $seg[0])
            : sprintf('U+%X-%X', $seg[0], $seg[1]);
    }
    return $out ? implode(',', $out) : 'U+0-0';
}

/** 两个区间集合是否相交。 */
function ybh_fonts_cdn_ranges_hit($segs, $keep)
{
    foreach ($segs as $s) {
        foreach ($keep as $k) {
            if ($s[0] <= $k[1] && $k[0] <= $s[1]) {
                return true;
            }
        }
    }
    return false;
}

/**
 * 把合并后的 faces.css 拆成「常用主表 / 生僻尾表」。
 *
 * ## 三步
 *
 * **① 支配消除**（零风险、零代价）
 *   同 `font-family + font-style + font-weight` 组内，若某面的**全部**码位都被
 *   **后声明**的面覆盖，那它**永远选不中**（CSS 面选择是"同族同权重取最后一个申报"），
 *   直接删掉。实测命中 5 条。
 *
 * **② 拆分的正确性判据（整个设计的核心，务必先读）**
 *
 *   拆成两张表后，**加载顺序变成「主表全部 → 尾表全部」**。对某个码位 c，设原文档里
 *   覆盖它的面依次是 `F1 < F2 < … < Fk`（Fk 赢，因为同族同权重"后声明者胜"）：
 *
 *     - `Fk ∈ 尾表` ⇒ 尾表整体排在主表之后，且**尾表内部相对顺序不变**
 *       ⇒ Fk 仍然是最靠后的 ⇒ **仍然赢**。✔
 *     - `Fk ∈ 主表` ⇒ 必须 `F1…Fk` **全在主表**；否则某个 `Fi ∈ 尾表` 会排到 Fk 之后，
 *       **把 Fk 反超**（实测：U+0128 会从 Inter 的分片掉到遍黑体的分片 —— 字形真的变了）。
 *       ✘
 *
 *   把两条合起来，得到一个既充分又必要的条件：
 *
 *   > **一个面可以进尾表 ⟺ 它对自己覆盖的每一个码位都是赢家**（没有任何更晚的面覆盖它的码位）。
 *
 *   证明：若 F 进尾表，则 ∀c∈F 有 `W(c)=F∈尾表`，于是"赢家在主表"那一条永远不触发；
 *   反过来若有 F∈尾表 而某个 c 上 `W(c)∈主表`，则 F 在 c 上被反超，与条件矛盾。∎
 *
 *   实现只要一遍：`$last[$cp] = 最后一个覆盖该码位的面序号`，然后逐面判断
 *   `∀c: $last[$c] === 自己`。
 *
 * **③ 留哪些面进主表**
 *   尾表只在"页面出现常用区以外的字符"时才挂载（见 ybh_fonts_cdn_ext_gate），
 *   所以**凡是与 `ybh_fonts_cdn_keep_ranges()` 有交集的面，一律留在主表** ——
 *   否则一个只被遍黑体覆盖的常用码位会在"门控没触发"时悄悄回退。
 *
 * ## 实测（穷举，不是抽样）
 *   对**每一个被原 CSS 覆盖的码位**（不是只查语料里出现过的）比对"原始赢家分片"
 *   与"主表+尾表赢家分片"：**差异 0 条**。主表 946 面 / 506 KB，尾表 575 面 / 205 KB。
 *
 * ## T86：本函数对"被裁剪过的 range"无需改一行
 *   WK 四族的面在进入本函数前已经被裁过：拉丁区被减掉（`latin`）、或只余谚文（`hangul`），
 *   空面也已被整块删除。裁剪只改 `unicode-range` 的**内容**、不改格式，所以本函数
 *   解析到的仍然是"非空、合法、升序合并过"的区间串 —— 支配消除与门控判据照旧成立。
 *   唯一要守的顺序：**裁剪必须在拆分之前**（build_css 已保证）。反过来会拿旧 range 分组，
 *   拆出"主表里有拉丁面的残影"这种歪结果。
 *
 * ## 失败安全
 *   任何解析异常都返回 null，调用方据此**把整份原样当主表**（尾表留空）。
 *   ⇒ 永远不存在"只有一半字体"的中间状态。
 *
 * @param string $css 已换名 / 已绝对化 / 已剔空白 /（T86）已裁 range 的合并 CSS
 * @return array{0:string,1:string}|null [0]=主表 [1]=尾表；null=拆不动（调用方整份当主表）
 */
function ybh_fonts_cdn_split_css($css)
{
    $css = (string) $css;
    // ⚠️ 捕获的是**整块**（含花括号）：输出时要原样拼回去。
    //    若只捕获 `{...}` 内部，implode 出来的 CSS 会丢掉每一个 `}` —— 整份作废。
    if ($css === '' || !preg_match_all('/@font-face\s*\{[^}]*\}/i', $css, $m)) {
        return null;
    }
    $blocks = $m[0];
    if (!$blocks) {
        return null;
    }

    // ---- 解析每个面：族名 / 样式 / 字重 / 码位 ----
    $n = count($blocks);
    $fam = array();
    $sty = array();
    $wgt = array();
    $rng = array();
    foreach ($blocks as $i => $b) {
        if (!preg_match('/font-family\s*:\s*["\']?([^"\';}]+)/i', $b, $mm)) {
            return null;
        }
        $fam[$i] = trim($mm[1]);
        $sty[$i] = preg_match('/font-style\s*:\s*([^;}]+)/i', $b, $mm) ? strtolower(trim($mm[1])) : 'normal';
        $wraw    = preg_match('/font-weight\s*:\s*([^;}]+)/i', $b, $mm) ? trim($mm[1]) : '400';
        preg_match_all('/\d+/', $wraw, $nums);
        $nums   = isset($nums[0]) && $nums[0] ? array_map('intval', $nums[0]) : array(400);
        $wgt[$i] = array($nums[0], isset($nums[1]) ? $nums[1] : $nums[0]);
        if (!preg_match('/unicode-range\s*:\s*([^;}]+)/i', $b, $mm)) {
            return null;   // 没有 unicode-range 的面无法参与裁剪 —— 保守起见整份不拆
        }
        $rng[$i] = ybh_fonts_cdn_parse_ranges($mm[1]);
        if (!$rng[$i]) {
            return null;
        }
    }

    // ---- ① 支配消除 ----
    $dead   = array();
    $groups = array();
    for ($i = 0; $i < $n; $i++) {
        $groups[$fam[$i] . '|' . $sty[$i] . '|' . $wgt[$i][0] . '-' . $wgt[$i][1]][] = $i;
    }
    foreach ($groups as $idxs) {
        // 从右往左扫一遍：$later 始终等于「本面右侧全部面」的码位并集。
        // ⚠️ 别写成「每个面都重扫右侧」—— 那是 O(n²)，思源宋 672 面时要跑几十秒，
        //    而这函数挂在 admin_init 的回源路径上，不能拖。
        $later = array();
        for ($p = count($idxs) - 1; $p >= 0; $p--) {
            $i = $idxs[$p];
            if ($later) {
                $covered = true;
                foreach ($rng[$i] as $seg) {
                    for ($c = $seg[0]; $c <= $seg[1]; $c++) {
                        if (!isset($later[$c])) {
                            $covered = false;
                            break 2;
                        }
                    }
                }
                if ($covered) {
                    $dead[$i] = true;   // 被后面的面完全覆盖 ⇒ 永远选不中
                }
            }
            foreach ($rng[$i] as $seg) {
                for ($c = $seg[0]; $c <= $seg[1]; $c++) {
                    $later[$c] = 1;
                }
            }
        }
    }

    // ---- ②③ 逐族决定谁进尾表 ----
    $keep  = ybh_fonts_cdn_keep_ranges();
    $isext = array();          // 默认都进主表，只有明确安全的才挪进尾表
    $byfam = array();
    for ($i = 0; $i < $n; $i++) {
        if (isset($dead[$i])) {
            continue;
        }
        $byfam[$fam[$i]][] = $i;
    }
    foreach ($byfam as $idxs) {
        // ② 该族每个码位的"最后一个覆盖者"（判据见函数注释）
        $last = array();
        foreach ($idxs as $i) {
            foreach ($rng[$i] as $seg) {
                for ($c = $seg[0]; $c <= $seg[1]; $c++) {
                    $last[$c] = $i;
                }
            }
        }
        foreach ($idxs as $i) {
            // ③ 与常用区相交 ⇒ 必须留主表（门控不触发时全靠它）
            if (ybh_fonts_cdn_ranges_hit($rng[$i], $keep)) {
                continue;
            }
            // ② 对自己每个码位都是赢家才允许进尾表
            $wins_all = true;
            foreach ($rng[$i] as $seg) {
                for ($c = $seg[0]; $c <= $seg[1]; $c++) {
                    if (!isset($last[$c]) || $last[$c] !== $i) {
                        $wins_all = false;
                        break 2;
                    }
                }
            }
            if ($wins_all) {
                $isext[$i] = true;
            }
        }
    }

    // ---- 输出：保留原始块文本；主表在前、尾表在后 ----
    $main = array();
    $ext  = array();
    foreach ($blocks as $i => $b) {
        if (isset($dead[$i])) {
            continue;
        }
        if (isset($isext[$i])) {
            $ext[] = $b;
        } else {
            $main[] = $b;
        }
    }
    if (!$main || !$ext) {
        return array($css, '');   // 没有可拆的余地：整份当主表（等价于没拆）
    }

    $hdr_main = "/* YBH · 字体主表（T82-3 粗分片）\n"
        . ' * 只含「常用区」的面：' . count($main) . " 条 / 常用汉字 + 拉丁 + 标点 + 符号。\n"
        . " * 生僻字区（扩展A/B、兼容汉字、谚文、emoji、数学……）在 faces-ext.css，\n"
        . " * 由页内码位门控按需挂载 —— 页面出现常用区以外的字符时自动补挂。\n"
        . " * ⚠️ 不要手工编辑：整份文件由 inc/ybh/fonts-cdn.php 重建，每天至多一次。 */\n";
    $hdr_ext  = "/* YBH · 字体尾表（T82-3 粗分片 · 生僻字区）\n"
        . ' * ' . count($ext) . " 条面，**只有页面真的出现常用区以外的字符时才会被挂载**。\n"
        . " * 与主表的相对顺序不可调换：拆分规则保证每个码位的赢家分片不变。\n"
        . " * ⚠️ 不要手工编辑：整份文件由 inc/ybh/fonts-cdn.php 重建，每天至多一次。 */\n";

    return array($hdr_main . implode('', $main) . "\n", $hdr_ext . implode('', $ext) . "\n");
}

/**
 * T81：把「空白 / 不可见码位」从所有 @font-face 的 unicode-range 里减掉。
 *
 * ## 起因（站长反馈：「空行显示出了一团字符」）
 *
 * 站长的文章用 `<p>&nbsp;</p>` 表示空行。实测发现 **遍黑体（ZSFT 150）的分片
 * 把这类空白码位画成了可见笔画**：
 *
 *   U+00A0 → 91 墨点   U+2002 → 153   U+2003 → 190   U+2007 → 125
 *   U+2000 → 141       U+202F → 81    U+205F → 192
 *
 * 每个空行因此冒出一团字符（`.entry-content` 内注入 `<p>&nbsp;</p>` 忠实复现，
 * 80 墨点；把该段 font-family 换成 serif 立刻归零 ⇒ 确认是字库字形而非内容）。
 *
 * ## 为什么同族的 Inter / 思源挡不住
 *
 * 同族同码位是**后声明者胜**（已用合成页面判定：遍黑体先/Inter 后 → Inter 渲染；
 * 反之遍黑体渲染）。但 Inter(619) 的 range 是 `U+A0-A1,U+A3-A7,…`、
 * 思源(69) 是 `U+A0-B1`——**都不含 U+2000-200A / U+202F / U+205F**，
 * 这些码位上遍黑体是唯一覆盖者，必然由它渲染；U+00A0 则因为遍黑体分片的
 * `U+80-FF` 实际生效而胜出。
 *
 * ## 做法与效果
 *
 * 把这些码位从**所有**面的 unicode-range 里减掉，浏览器随即回落到字体栈后面的
 * **Google Inter**（其 latin 子集覆盖 `U+2000-206F`，是真正的空白）或系统字体。
 * 其余字符的覆盖完全不受影响。
 *
 * @param string $css 单份（已换名、已绝对化）的 ZSFT CSS
 * @return string
 */
function ybh_fonts_cdn_strip_blank_ranges($css)
{
    static $strip = array(
        array(0x00A0, 0x00A0),   // NBSP —— 空行 `&nbsp;` 的主犯
        array(0x2000, 0x200A),   // EN QUAD … HAIR SPACE（各种空格）
        array(0x200B, 0x200F),   // 零宽 / 双向控制符
        array(0x202F, 0x202F),   // NARROW NO-BREAK SPACE
        array(0x205F, 0x205F),   // MEDIUM MATHEMATICAL SPACE
        array(0xFEFF, 0xFEFF),   // BOM / ZWNBSP
    );

    return preg_replace_callback(
        '/unicode-range\s*:\s*([^;}]+)/i',
        function ($m) use ($strip) {
            $out = array();
            foreach (preg_split('/\s*,\s*/', trim($m[1])) as $part) {
                $part = strtoupper(trim(str_replace('U+', '', $part)));
                if ($part === '') {
                    continue;
                }
                if (strpos($part, '-') !== false) {
                    list($a, $b) = explode('-', $part, 2);
                    $a = hexdec($a);
                    $b = hexdec($b);
                } else {
                    $a = $b = hexdec($part);
                }
                $segments = array(array($a, $b));
                foreach ($strip as $s) {
                    $kept = array();
                    foreach ($segments as $seg) {
                        if ($s[1] < $seg[0] || $s[0] > $seg[1]) {
                            $kept[] = $seg;      // 不相交，原样保留
                            continue;
                        }
                        if ($s[0] > $seg[0]) {
                            $kept[] = array($seg[0], $s[0] - 1);
                        }
                        if ($s[1] < $seg[1]) {
                            $kept[] = array($s[1] + 1, $seg[1]);
                        }
                    }
                    $segments = $kept;
                }
                foreach ($segments as $seg) {
                    $out[] = $seg[0] === $seg[1]
                        ? sprintf('U+%X', $seg[0])
                        : sprintf('U+%X-%X', $seg[0], $seg[1]);
                }
            }
            // 万一某个面被削成空集：给一个用不到的区间。**不能留空** ——
            // 描述符为空会被忽略，那等于宣称覆盖「全部码位」，反而更糟。
            return 'unicode-range:' . ($out ? implode(',', $out) : 'U+0-0');
        },
        $css
    );
}

/* ==========================================================================
 * T86 · WK 四族的字形加工：强制 font-style + 裁 unicode-range
 * ==========================================================================*/

/** WK 族要裁掉的拉丁区（裁掉后这些码位落到字体栈里的 Inter 斜体）。 */
function ybh_fonts_cdn_latin_ranges()
{
    return array(
        array(0x0020, 0x007E),   // ASCII：拉丁字母 + 数字 + 半角标点
        array(0x00A0, 0x00FF),   // Latin-1 补充
        array(0x0100, 0x024F),   // Latin Extended-A/B
        array(0x1E00, 0x1EFF),   // Latin Extended Additional
    );
}

/**
 * WK 韩族**只保留**的谚文区（谚文音节 + 字母 + 兼容字母 + 扩展 A/B）。
 *
 * 为什么是"只留"而不是"裁掉其它"：292/main 覆盖全 CJK，若对 KR 族只做"裁拉丁"，
 * 它会把常用汉字也按霞鹜文楷的简体字形接管 —— 于是"韩文专用族"实际变成"全站备用族"，
 * 与 `YBH WK` 在同一个元素上竞争，谁赢还取决于文档顺序（T71 那个同族竞争的坑）。
 */
function ybh_fonts_cdn_hangul_ranges()
{
    return array(
        array(0x1100, 0x11FF),   // 谚文字母（Hangul Jamo）
        array(0x3130, 0x318F),   // 谚文兼容字母（ㄱ…ㅎ）
        array(0xA960, 0xA97F),   // 谚文字母扩展 A
        array(0xAC00, 0xD7AF),   // ★ 谚文音节：现代韩文全部用字所在
        array(0xD7B0, 0xD7FF),   // 谚文字母扩展 B
    );
}

/**
 * 区间集合减法：`$segs - $cut`（两者都是升序 [起,止] 对，输出保持升序）。
 *
 * @param array<int,array{0:int,1:int}> $segs
 * @param array<int,array{0:int,1:int}> $cut
 * @return array<int,array{0:int,1:int}>
 */
function ybh_fonts_cdn_ranges_cut($segs, $cut)
{
    foreach ($cut as $c) {
        $kept = array();
        foreach ($segs as $s) {
            if ($c[1] < $s[0] || $c[0] > $s[1]) {
                $kept[] = $s;        // 不相交：原样保留
                continue;
            }
            if ($c[0] > $s[0]) {
                $kept[] = array($s[0], $c[0] - 1);   // 左残段
            }
            if ($c[1] < $s[1]) {
                $kept[] = array($c[1] + 1, $s[1]);   // 右残段
            }
        }
        $segs = $kept;
    }
    return $segs;
}

/**
 * 区间集合取交集：`$segs ∩ $keep`（输出升序；$segs 已被 ybh_fonts_cdn_parse_ranges 排好序）。
 *
 * @param array<int,array{0:int,1:int}> $segs
 * @param array<int,array{0:int,1:int}> $keep
 * @return array<int,array{0:int,1:int}>
 */
function ybh_fonts_cdn_ranges_keep($segs, $keep)
{
    $out = array();
    foreach ($segs as $s) {
        foreach ($keep as $k) {
            if ($s[0] > $k[1] || $k[0] > $s[1]) {
                continue;
            }
            $out[] = array(max($s[0], $k[0]), min($s[1], $k[1]));
        }
    }
    return $out;
}

/**
 * T86：把每个 @font-face 的 `font-style` 强制写成指定值（WK 四族用 `italic`）。
 *
 * ## 为什么是"改/补描述符"而不是"换个声明"
 *   实测这 8 份源 CSS 的 `font-style` 全是 `normal`，而 **131 Klee One 的 77 面连这个
 *   描述符都没有**（缺省 = normal）。所以要两种处理：有则改值、无则补写。
 *   只动 `font-style` 一个描述符，其余（`src` / `font-display:swap` / `font-weight` /
 *   `unicode-range`）原样保留 —— 本函数跑在**已经绝对化过 url 的 CSS 上**，
 *   任何描述符被吞掉都会直接变成非法 CSS 或行为漂移。
 *
 * ## 为什么必须这么做（而不是让 CSS 侧写 font-style:normal）
 *   元素声明 `font-style:italic` 时，若族里只有 normal 面，浏览器会**合成倾斜**
 *   （把直立字形切变几度）。中文/日文/韩文字形一旦被合成倾斜，横竖笔画会一起歪，
 *   观感明显劣化。把描述符写成 italic 后，声明 italic 就直接命中直立楷体，
 *   合成被根本避免 —— 这正是契约要的"楷体当斜体用"。
 *   ⚠️ 配套：使用 WK 的元素要写 `font-synthesis: weight`，禁掉 style 合成。
 *
 * @param string $css   单个源（已换名、已绝对化）的 CSS
 * @param string $style 目标 font-style 值（本模块只传 `italic`，不来自用户输入）
 * @return string
 */
function ybh_fonts_cdn_force_style($css, $style)
{
    return preg_replace_callback(
        '/@font-face\s*\{[^}]*\}/i',
        function ($m) use ($style) {
            $block = $m[0];
            if (preg_match('/font-style\s*:\s*[^;}]+/i', $block)) {
                return preg_replace('/font-style\s*:\s*[^;}]+/i', 'font-style:' . $style, $block, 1);
            }
            // 源里没有这个描述符（Klee One 就是）：补在块内末尾、`}` 之前
            $head = rtrim(substr($block, 0, -1));
            if (';' === substr($head, -1)) {
                $head = substr($head, 0, -1);
            }
            return $head . ';font-style:' . $style . '}';
        },
        $css
    );
}

/**
 * T86：按模式裁剪每个 @font-face 的 `unicode-range`，裁空的**整块丢弃**。
 *
 * 两种模式（都只碰 `unicode-range` 一个描述符）：
 *   - `latin`  ：减掉拉丁区（ybh_fonts_cdn_latin_ranges）—— 让西文落给 Inter 斜体；
 *   - `hangul` ：只留谚文区（ybh_fonts_cdn_hangul_ranges）—— KR 族专用。
 *
 * ## 为什么"裁空就丢面"而不是留个空 range
 *   `unicode-range` 为空/缺失的语义是"覆盖**全部**码位"，不是"什么都不覆盖"。
 *   留空等于把刚裁掉的拉丁区又全要回来（T81 的注释记着同一个坑）。
 *   所以只能整块删。
 *
 * ## 没有 unicode-range 的面
 *   源里不存在（8 份 CSS 实测 0 条），但万一出现，按"覆盖 0-10FFFF"的语义处理：
 *   同样走减法/交集，再把结果**补写**成 unicode-range。语义等价、拉丁区照样裁掉。
 *
 * @param string $css  单个源（已换名、已绝对化、已强制样式）的 CSS
 * @param string $mode `latin` | `hangul`
 * @return string
 */
function ybh_fonts_cdn_crop_ranges($css, $mode)
{
    $hangul = ('hangul' === $mode);
    $ranges = $hangul ? ybh_fonts_cdn_hangul_ranges() : ybh_fonts_cdn_latin_ranges();

    return preg_replace_callback(
        '/@font-face\s*\{[^}]*\}/i',
        function ($m) use ($hangul, $ranges) {
            $block = $m[0];
            $has   = preg_match('/unicode-range\s*:\s*([^;}]+)/i', $block, $rm);
            // 没有 unicode-range = 宣称覆盖全部码位（见函数注释）
            $segs  = $has ? ybh_fonts_cdn_parse_ranges($rm[1]) : array(array(0, 0x10FFFF));
            $segs  = $hangul
                ? ybh_fonts_cdn_ranges_keep($segs, $ranges)
                : ybh_fonts_cdn_ranges_cut($segs, $ranges);
            if (!$segs) {
                return '';   // 裁空 ⇒ 整块丢弃
            }
            $desc = 'unicode-range:' . ybh_fonts_cdn_format_ranges($segs);
            if ($has) {
                return preg_replace('/unicode-range\s*:\s*[^;}]+/i', $desc, $block, 1);
            }
            $head = rtrim(substr($block, 0, -1));
            if (';' === substr($head, -1)) {
                $head = substr($head, 0, -1);
            }
            return $head . ';' . $desc . '}';
        },
        $css
    );
}

/**
 * Published font tables are immutable and addressed by both digests. Old
 * fixed URLs are left alone for existing pages. Never combine legacy files.
 */
function ybh_fonts_pair_id($main_hash, $ext_hash)
{
    return hash('sha256', "faces.css:$main_hash\nfaces-ext.css:$ext_hash\n");
}

function ybh_fonts_pair_current($dir)
{
    $file = $dir . '/CURRENT';
    clearstatcache(true, $file);
    if (is_link($file)) {
        return false;
    }
    if (!file_exists($file)) {
        return '';
    }
    $value = is_file($file) ? @file_get_contents($file, false, null, 0, 66) : false;
    return is_string($value) && preg_match('/\A[a-f0-9]{64}\n\z/', $value) ? substr($value, 0, 64) : false;
}

/** Hash one already-open regular file; never skip a digest because a path looks immutable. */
function ybh_fonts_pair_digest($file)
{
    clearstatcache(true, $file);
    $seen = @lstat($file);
    if (!$seen || ($seen['mode'] & 0170000) !== 0100000 || $seen['nlink'] !== 1 || $seen['size'] < 1024) {
        return false;
    }
    $stream = @fopen($file, 'rb');
    if (!$stream) {
        return false;
    }
    try {
        $opened = fstat($stream);
        if (!$opened || $opened['dev'] !== $seen['dev'] || $opened['ino'] !== $seen['ino']) {
            return false;
        }
        $size = $opened['size'];
        $digest = false;
        if ($size <= 4194304 && function_exists('openssl_digest')) {
            $bytes = stream_get_contents($stream, $size + 1);
            if (!is_string($bytes) || strlen($bytes) !== $size) {
                return false;
            }
            $digest = @openssl_digest($bytes, 'sha256');
            if ($digest === false && !rewind($stream)) {
                return false;
            }
        }
        if ($digest === false) {
            $ctx = hash_init('sha256');
            if (hash_update_stream($ctx, $stream) !== $size) {
                return false;
            }
            $digest = hash_final($ctx);
        }
        clearstatcache(true, $file);
        $end = @lstat($file);
        foreach (array('dev', 'ino', 'mode', 'nlink', 'uid', 'size', 'mtime', 'ctime') as $key) {
            if (!$end || $seen[$key] !== $opened[$key] || $end[$key] !== $opened[$key]) {
                return false;
            }
        }
        return $digest;
    } finally {
        fclose($stream);
    }
}

function ybh_fonts_pair_verified($dir, $id)
{
    if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id) || is_link($dir . '/pairs')) {
        return '';
    }
    $base = $dir . '/pairs/' . $id;
    if (!is_dir($base) || is_link($base)) {
        return '';
    }
    $hashes = array();
    foreach (array('faces.css', 'faces-ext.css') as $name) {
        $file = $base . '/' . $name;
        if (is_link($file) || !is_file($file) || !is_readable($file) || @filesize($file) < 1024) {
            return '';
        }
        $hash = ybh_fonts_pair_digest($file);
        if ($hash === false) {
            return '';
        }
        $hashes[] = $hash;
    }
    return ybh_fonts_pair_id($hashes[0], $hashes[1]) === $id ? $base : '';
}

/** Freeze even a miss: the head, noscript and footer must agree for the entire request. */
function ybh_fonts_pair_snapshot()
{
    static $request = array();
    $dir = ybh_fonts_cdn_cache_dir();
    if ($dir === '') {
        return '';
    }
    if (!array_key_exists($dir, $request)) {
        $request[$dir] = ybh_fonts_pair_verified($dir, ybh_fonts_pair_current($dir));
    }
    return $request[$dir];
}

/**
 * 取落盘缓存文件的地址；**文件不存在时返回 ''（不做同步抓取）**。
 *
 * ⚠️ 为什么必须落盘而不是每页现抓：直接每页 `wp_remote_get` 6 个远程 URL 是**不可接受的**
 *    （6 次外部往返叠加在首屏上，且把页面可用性绑死在别人家的 CDN 上）。
 *
 * ⚠️ **本函数绝不在前台同步生成**：文件不存在就返回 ''，由调用方（ybh_fonts_cdn_links）
 *    把生成排到 shutdown 后台跑。这样**第一个访客也不会等 6 次远程请求**，
 *    他只是按字体栈回退（系统字体），下一个请求就有文件了。
 *    —— 这正是"字体不得阻塞页面"这条硬要求在**生成路径**上的落点：
 *       不只是 CSS 要非阻塞，**生成它这件事本身也不能阻塞**。
 *
 * 版本号沿用本项目既有范式 `filemtime()`（见 bootstrap.php 的 ybh_asset_ver()）——
 * 本项目**踩过"改了文件忘了升版本号、访客半天拿到旧文件"的坑**，所以一律以 mtime 为准。
 * 输出时自己带 `?ver=`，不依赖主题版本号。
 *
 * @param string $which 'main'（常用主表，默认）或 'ext'（生僻尾表）
 * @return string 可直接用于 <link href> 的绝对 URL；文件不可用时为 ''
 */
function ybh_fonts_cdn_cached_url($which = 'main')
{
    $dir = ybh_fonts_pair_snapshot();
    if ($dir === '') {
        return '';
    }
    $file = $dir . '/' . ('ext' === $which ? 'faces-ext.css' : 'faces.css');
    if (!is_readable($file) || filesize($file) < 1024) {
        return '';   // 见函数注释：不在前台同步生成
    }

    $uploads = wp_upload_dir();
    if (empty($uploads['basedir']) || empty($uploads['baseurl'])) {
        return '';
    }
    $rel = ltrim(str_replace($uploads['basedir'], '', $file), '/\\');
    return trailingslashit($uploads['baseurl']) . str_replace('\\', '/', $rel)
        . '?ver=' . (int) filemtime($file);
}

/**
 * 缓存目录（uploads/ybh-fonts-cdn），不存在则建。
 *
 * ⚠️ **不可写时返回 ''（空串）而不是路径**：uploads 目录在某些主机配置下不可写
 *    （`wp_upload_dir()` 会带 `error` 且 `basedir` 为空）。此时必须让上层**放弃整个字体层**，
 *    否则会算出一个畸形路径/地址、给页面挂上一条**必然 404 的字体 CSS** ——
 *    访客拿不到字体倒在其次，控制台的 404 和一整轮无谓的请求才是真损失。
 */
function ybh_fonts_cdn_cache_dir()
{
    $uploads = wp_upload_dir();
    if (empty($uploads['basedir'])) {
        return '';   // uploads 不可用：整个字体层放弃（页面按字体栈回退）
    }
    $dir = trailingslashit($uploads['basedir']) . 'ybh-fonts-cdn';
    if (!is_dir($dir) && !wp_mkdir_p($dir)) {
        return '';   // 建不出来也别硬用
    }
    return is_dir($dir) && !is_link($dir) ? $dir : '';
}

/** Create once, flush fully and check the exact bytes. Never open an existing CSS for writing. */
function ybh_fonts_pair_write_new($path, $body)
{
    $stream = @fopen($path, 'xb');
    if (!$stream) {
        return false;
    }
    $ready = false;
    try {
        $ready = @fwrite($stream, $body) === strlen($body) && @fflush($stream)
            && (!function_exists('fsync') || @fsync($stream))
            && @hash_file('sha256', $path) === hash('sha256', $body);
        return $ready;
    } finally {
        fclose($stream);
        if (!$ready) {
            @unlink($path);
        }
    }
}

/**
 * Daily and deferred refresh share one non-blocking writer lock. A maintenance
 * installer must take the same lock and compare the previous generation too.
 * First verify the new immutable pair; CURRENT is the only visible commit.
 * Failed or delayed requests never overwrite the old styles or their URLs.
 */
function ybh_fonts_cdn_rebuild($dir, $conditional = false)
{
    if ($dir === '' || $dir !== ybh_fonts_cdn_cache_dir() || is_link($dir) || is_link($dir . '/refresh.lock')) {
        return false;
    }
    $expected = ybh_fonts_pair_current($dir);
    if ($expected === false) {
        return false;
    }
    $lock = @fopen($dir . '/refresh.lock', 'c+b');
    if (!$lock) {
        return false;
    }
    $temp = '';
    $pointer = '';
    try {
        if (!@flock($lock, LOCK_EX | LOCK_NB) || ybh_fonts_pair_current($dir) !== $expected) {
            return false;
        }
        $exists = ybh_fonts_pair_verified($dir, $expected) !== '';
        $pending = array();
        $css = ybh_fonts_cdn_build_css($conditional && $exists, $pending);
        if ($css === false && $exists && ybh_fonts_pair_current($dir) === $expected) {
            set_transient('ybh_fonts_cdn_checked', time(), DAY_IN_SECONDS);
            return true;
        }
        // This site requires two tables. Refuse a partial or unexpectedly unsplit build.
        if (!is_array($css) || count($css) !== 2) {
            return false;
        }
        foreach ($css as $body) {
            if (!is_string($body) || strlen($body) < 1024 || strpos($body, '@font-face') === false) {
                return false;
            }
        }
        $id = ybh_fonts_pair_id(hash('sha256', $css[0]), hash('sha256', $css[1]));
        $pairs = $dir . '/pairs';
        if (is_link($pairs) || (!is_dir($pairs) && !@mkdir($pairs, 0755))) {
            return false;
        }
        $final = $pairs . '/' . $id;
        if (is_link($final)) {
            return false;
        }
        $suffix = bin2hex(random_bytes(12));
        if (!file_exists($final)) {
            $new = $pairs . '/pending-' . $suffix;
            if (!@mkdir($new, 0755)) {
                return false;
            }
            $temp = $new;
            if (!ybh_fonts_pair_write_new($temp . '/faces.css', $css[0])
                || !ybh_fonts_pair_write_new($temp . '/faces-ext.css', $css[1])
                || file_exists($final) || is_link($final) || !@rename($temp, $final)) {
                return false;
            }
            $temp = '';
        }
        if (ybh_fonts_pair_verified($dir, $id) === '') {
            return false;
        }
        if ($expected !== $id) {
            $next = $dir . '/next-' . $suffix;
            if (!ybh_fonts_pair_write_new($next, $id . "\n")) {
                return false;
            }
            $pointer = $next;
            if (ybh_fonts_pair_current($dir) !== $expected
                || !@rename($pointer, $dir . '/CURRENT')) {
                return false;
            }
            $pointer = '';
        } elseif (ybh_fonts_pair_current($dir) !== $expected) {
            return false;
        }
        foreach ($pending as $name => $value) {
            set_transient($name, $value, WEEK_IN_SECONDS);
        }
        set_transient('ybh_fonts_cdn_checked', time(), DAY_IN_SECONDS);
        return true;
    } finally {
        if ($pointer !== '' && is_file($pointer) && !is_link($pointer)) {
            @unlink($pointer);
        }
        if ($temp !== '' && !is_link($temp)) {
            @unlink($temp . '/faces.css');
            @unlink($temp . '/faces-ext.css');
            @rmdir($temp);
        }
        fclose($lock);
    }
}

/**
 * 低频回源：每天最多重建一次。
 *
 * 为什么是"每天一次"而不是跟随 ZSFT 的 `max-age=600`（实测 CSS 响应头只有 10 分钟缓存）：
 *   那 10 分钟是**给浏览器缓存 CSS 用的**，不是要求我们每 10 分钟重抓。
 *   我们落盘的是"换名后的结果"，源族名与 unicode-range 极少变动，
 *   每天核对一次足以跟上 ZSFT 侧的更新；每次回源都要抓 6 份（合计约 930KB 传输、
 *   解压后 987KB），过频只是白白拖慢后台。
 *
 * 挂在 admin_init 而非前台钩子：**回源是写操作，绝不能挂在前台请求上**
 * （前台并发高时会导致多进程同时重抓、放大外部依赖故障）。后台一天进一次足够。
 * 用 transient 当锁，避免多请求同时进 rebuild。
 */
add_action('admin_init', 'ybh_fonts_cdn_maybe_refresh');
function ybh_fonts_cdn_maybe_refresh()
{
    if (!ybh_fonts_cdn_enabled()) {
        return;
    }
    $dir = ybh_fonts_cdn_cache_dir();
    if ($dir === '') {
        return;   // uploads 不可写：整个字体层放弃（见 ybh_fonts_cdn_cache_dir 注释）
    }
    $lock = 'ybh_fonts_cdn_refreshing';
    if (get_transient($lock)) {
        return;
    }
    if (get_transient('ybh_fonts_cdn_checked') && ybh_fonts_pair_snapshot() !== '') {
        return;
    }
    set_transient($lock, 1, 5 * MINUTE_IN_SECONDS);
    try {
        if (!ybh_fonts_cdn_rebuild($dir, true)) {
            set_transient('ybh_fonts_cdn_checked', time(), 5 * MINUTE_IN_SECONDS);
        }
    } finally {
        delete_transient($lock);
    }
}

/**
 * 是否启用 CDN 字体层。
 *
 * ⚠️ 必须**从 $GLOBALS['iro_options'] 读**，不能用 iro_opt()。
 *    这与 bootstrap.php:409-411 记录的是同一个坑：`option_iro_options` filter
 *    执行的时刻，全局 $GLOBALS['iro_options'] 可能**尚未填充**，iro_opt() 此时
 *    会回落到 default —— 于是"关掉开关"这个动作在 filter 内部读不出来，
 *    开关看着存在却关不掉。读全局数组才能拿到 filter 这一层的真实值。
 *
 * @return bool
 */
function ybh_fonts_cdn_enabled()
{
    return (bool) ($GLOBALS['iro_options']['ybh_fonts_cdn'] ?? true);
}

/**
 * 打印一个**非阻塞**的样式链接（preload + onload 换 rel + noscript 回退）。
 *
 * 细节与坑见文件头「非阻塞加载」。刻意手写 printf 而不走 wp_enqueue_style：
 * 本层的全部意义就是**绕开** wp_head 的渲染阻塞样式表队列。
 *
 * @param string $href 未经转义的 URL
 * @param string $id   链接 id，便于前台排查/测试脚本定位
 * @param string $noscript_extra 仅在 <noscript> 里追加的第二条链接（T82-3 的生僻尾表）。
 *                                **前端不挂** —— 尾表要等门控判定，JS 关闭时门控也不会跑，
 *                                此时宁可直接给全量，也不要出现"主表在、尾表没了"的半份状态。
 */
function ybh_fonts_cdn_print_link($href, $id, $noscript_extra = '')
{
    // 注意：onload 里的属性值用单引号包裹 JS 字符串，避免与外层双引号冲突
    if (is_home() || is_front_page()) {
        // 保留原有 noscript 和生僻字门控。首页三份字体样式由下方脚本统一激活。
        printf('<link id="%s" data-ybh-font-src="%s">' . "\n", esc_attr($id), esc_url($href));
    } else {
        printf(
            '<link rel="preload" as="style" id="%s" href="%s" onload="this.onload=null;this.rel=\'stylesheet\'">' . "\n",
            esc_attr($id),
            esc_url($href)
        );
        // noscript 回退：JS 关闭时 preload 的 onload 永不触发，不补这条等于字体静默失效
    }
    printf(
        '<noscript><link rel="stylesheet" id="%s-noscript" href="%s">',
        esc_attr($id),
        esc_url($href)
    );
    if ($noscript_extra !== '') {
        printf(
            '<link rel="stylesheet" id="%s-noscript-ext" href="%s">',
            esc_attr($id),
            esc_url($noscript_extra)
        );
    }
    echo "</noscript>\n";
}

/**
 * preconnect / dns-prefetch —— 优先级 2，尽量排在其它资源标签之前。
 *
 * ⚠️ 这里的 preconnect **不加 crossorigin**，这是实测结论而非疏忽：
 *    fontsapi.zeoseven.com 的 woff2 **没有 ACAO 头**（实测 200 但 ACAO 缺失）。
 *    不加 crossorigin 的 preconnect 建立的是普通连接池，与该 CDN 上 CSS 和字体
 *    的实际请求模式一致；反而加了 crossorigin 会让浏览器按"CORS 连接池"预热，
 *    与真实请求对不上，等于白发一条还白占一个连接。
 *    （Google 那两个域有 `ACAO: *`，加不加都能对上；这里统一不加，减少一处差异。）
 *
 * dns-prefetch 保留是给**不支持 preconnect** 的老 WebView 兜底：只做一次 DNS 解析，
 * 成本远低于 preconnect 的连接与 TLS 开销，老浏览器上不会造成浪费。
 *
 * fonts.gstatic.cn 单独列出：Google 那份 CSS 里的字体文件在**另一个域**上，
 * 只连 googleapis.cn 是不够的。
 */
add_action('wp_head', 'ybh_fonts_cdn_resource_hints', 2);
function ybh_fonts_cdn_resource_hints()
{
    if (!ybh_fonts_cdn_enabled()) {
        return;
    }
    $origins = array(YBH_ZSFT_API, YBH_GFONTS_MIRROR, YBH_GFONTS_FILES);
    foreach ($origins as $origin) {
        printf('<link rel="preconnect" href="%s">' . "\n", esc_url($origin));
    }
    foreach ($origins as $origin) {
        printf('<link rel="dns-prefetch" href="%s">' . "\n", esc_url($origin));
    }
}

/**
 * 挂载落盘的字体 CSS + Inter 斜体 + emoji 兜底（全部非阻塞）。
 *
 * 优先级 3：排在 resource_hints(2) 之后、bootstrap.php 的 ybh.css(10) 之前 ——
 * 先让浏览器知道要连哪几台机器，再发 preload；字体 CSS 又必须早于 ybh.css 里
 * 自托管的 @font-face 声明，才能让 CDN 版在两者都可用时胜出（失败时自然回退自托管）。
 *
 * ⚠️ 输出顺序不能调换（"后声明者胜"）：
 *    Google 的 Inter（**保留原族名 `Inter`**，含真斜体）必须排在换名后的
 *    'YBH Sans'（内含 619 的 Inter 正体）**之后**，否则会把 619 的正体面盖掉、白丢分片化。
 *    ⚠️ Google 那份**不要**改名（改了斜体就进不了 WK 诸族的 Inter 斜体这一层，
 *       而且会让 'Inter' 这个族名在斜体场景下彻底消失）。
 */
add_action('wp_head', 'ybh_fonts_cdn_links', 3);
function ybh_fonts_cdn_links()
{
    if (!ybh_fonts_cdn_enabled()) {
        return;   // 关掉开关 = 完全回到自托管路径（css/ybh.css 里的 @font-face 一直都在）
    }

    // 1) 落盘的"换名合并版"CSS（T82-3 起为「常用主表」）—— 含 'YBH Sans' /
    //    'YBH WK'(+TC/JP/KR) / 'YBH Serif' 各族里**常用区**的全部 @font-face。
    //    ⚠️ 文件不存在时**不输出 link、本次访客按栈回退**，并把生成排到后台（见 ybh_fonts_cdn_defer_build）。
    //       绝不在 wp_head 里同步抓 8 次远程 —— 那会让第一个访客等 8 次外部往返。
    $cached = ybh_fonts_cdn_cached_url('main');
    if ($cached !== '') {
        // T82-3：尾表只进 <noscript>（JS 关掉时门控不会跑，直接给全量，别留半份）
        ybh_fonts_cdn_print_link($cached, 'ybh-fonts-local', ybh_fonts_cdn_cached_url('ext'));
    } else {
        ybh_fonts_cdn_defer_build();
    }

    // 2) Google Inter（含真斜体）—— ZSFT 无任何斜体面，这是西文斜体唯一来源。
    //    族名保持 `Inter`（不改名），必须排在 'YBH Sans'(内含 619 正体) 之后。
    ybh_fonts_cdn_print_link(YBH_GFONTS_INTER_URL, 'ybh-font-inter-gf');

    // 3) Google 的 Emoji（**只作 'Noto Color Emoji' 这个族名的兜底**，不做 'YBH Emoji' 别名）。
    //    ⚠️ 这份 CSS 里 11 面声明的是 'Noto Color Emoji'，与自托管的 'YBH Emoji' 是两个族，
    //    因此不会与 css/ybh.css 那 18 条切片打架；只有切片 unicode-range 覆盖不到的表情
    //    才会落到这里，平时不会请求那 709KB。
    ybh_fonts_cdn_print_link(
        YBH_GFONTS_MIRROR . '/css2?family=Noto+Color+Emoji&display=swap',
        'ybh-font-emoji-gf'
    );
    if (is_home() || is_front_page()) {
        ?>
        <script>
        (function () {
            var root = document.documentElement.classList;
            function load() {
                root.remove('ybh-local-type');
                document.querySelectorAll('link[data-ybh-font-src]').forEach(function (link) {
                    link.rel = 'preload';
                    link.as = 'style';
                    link.onload = function () { this.onload = null; this.rel = 'stylesheet'; };
                    link.href = link.getAttribute('data-ybh-font-src');
                    link.removeAttribute('data-ybh-font-src');
                });
            }
            if (!root.contains('ybh-full') && (root.contains('ybh-lite') ||
                window.matchMedia('(max-width: 1024px) and (pointer: coarse)').matches)) {
                root.add('ybh-local-type');
                document.addEventListener('pjax:complete', load, { once: true });
            } else {
                var hints = document.getElementById('ybh-home-font-hints');
                if (hints && hints.content) document.head.appendChild(hints.content);
                load();
            }
        })();
        </script>
        <?php
    }
}

/**
 * T82-3 · 生僻尾表门控：页面里**真的出现常用区以外的字符**时，才把 faces-ext.css 挂上。
 *
 * ## 为什么需要它
 *
 * 主表只申报「常用区」的面（实测 1763 → 946 条、964 KB → 506 KB）。生僻字区的面放在
 * 尾表里，**不是不投递，而是等真有这种字再说** —— 否则那 575 条面又会回到
 * "每页都解析、却几乎从不下载"的老问题上（item 292 就是这么白吃饭的）。
 * 门控让「生僻字」这件事变成**按页付费**，而不是全站付费。
 *
 * ## 为什么用 JS 而不是纯 CSS
 *
 * CSS 没有"看页面内容"的手段；`unicode-range` 只能决定**哪个面**负责哪个码位，
 * 决定不了**要不要把那张表挂上**。所以这一步只能由一支极小的脚本做。
 *
 * ## 扫描成本
 *
 * 用 TreeWalker 只取**文本节点**，逐字符 `charCodeAt`；CJK 基本区与 ASCII 两段
 * 直接短路（占真实文本 87%），其余才查区间表。实测首页/文章页约 13 万字符 ⇒ **1–3 ms**，
 * 挂在 `wp_footer`，远在首屏渲染之后，不与关键路径抢时间。
 *
 * ⚠️ **不用 `innerText`**：它会强制一次同步布局，正是本任务要消灭的那类长帧。
 *    代价是它自带可见性过滤，所以这里改用 TreeWalker 并**显式跳过
 *    script / style / noscript / template** 的子树（主题的内联脚本里全是中文注释，
 *    不跳过就会平白触发尾表）。
 *
 * ## 三条不触发的规则（否则门控会天天误触发，实测 32 页里 2 页因为 emoji）
 *
 *   1. `c < 0x20 || c === 0x7F` 控制符跳过 —— `textContent` 里的换行/制表符。
 *   2. 扩展 B 及以上汉字需要遍黑体 (150) 的尾表。不能一概跳过代理项；
 *      只有汉字补充区触发，emoji、变体选择符与键帽标记不触发。
 *   3. 区间表由 PHP 的 `ybh_fonts_cdn_keep_ranges()` **同源生成** —— 不存在"前端表和
 *      后端表对不上"这种最难查的漂移。
 *
 * ## pjax
 *
 * 本站开了 pjax（换页只替换 `#page`、不重跑 wp_footer 脚本）。因此除了首次执行，
 * 还在 `pjax:complete` / `pjax:success` / `popstate` 后重扫 —— 事件名与
 * `inc/ybh/reveal-guard.php` 用的是同一套，不另造约定。
 *
 * ## 失败安全
 *
 * 尾表 URL 打不出来（文件不存在 / uploads 不可写）⇒ **本函数一行都不输出**，
 * 页面照常用主表 + 字体栈回退跑；`noscript` 里同样没有尾表链接。
 */
add_action('wp_footer', 'ybh_fonts_cdn_ext_gate', 90);
function ybh_fonts_cdn_ext_gate()
{
    if (!ybh_fonts_cdn_enabled()) {
        return;
    }
    $ext = ybh_fonts_cdn_cached_url('ext');
    if ($ext === '') {
        return;   // 尾表不可用：什么都不输出（见函数注释）
    }

    $ranges = array();
    foreach (ybh_fonts_cdn_keep_ranges() as $r) {
        $ranges[] = ($r[0] === $r[1])
            ? sprintf('%X', $r[0])
            : sprintf('%X-%X', $r[0], $r[1]);
    }
    ?>
<script id="ybh-fonts-ext-gate">
/* T82-3 生僻尾表门控 —— 与 inc/ybh/fonts-cdn.php 的 ybh_fonts_cdn_ext_gate() 同源生成。
   页面里出现「常用区」以外的字符时，才挂载 faces-ext.css。 */
(function () {
  'use strict';
  var SRC = <?php echo wp_json_encode($ext); ?>,
      RS  = <?php echo wp_json_encode($ranges); ?>,
      A = [], i, p;
  if (window.__ybhExtDone) { return; }
  for (i = 0; i < RS.length; i++) {
    p = RS[i].split('-');
    A.push([parseInt(p[0], 16), parseInt(p.length > 1 ? p[1] : p[0], 16)]);
  }
  function load() {
    if (window.__ybhExtDone) { return; }
    window.__ybhExtDone = true;          /* 先置位：pjax 反复触发时只挂一次 */
    var l = document.createElement('link');
    l.rel = 'stylesheet'; l.href = SRC;
    document.head.appendChild(l);
  }
  var SKIP = { SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEMPLATE: 1 };
  function scan() {
    if (window.__ybhExtDone || !document.body) { return; }
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
        acceptNode: function (node) {
          var owner = node.parentNode;
          return (owner && SKIP[owner.nodeName]) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
        }
      }),
      node, text, x, code, at;
    while ((node = walker.nextNode())) {
      text = node.nodeValue;
      for (x = 0; x < text.length; x++) {
        code = text.charCodeAt(x);
        if (code < 0x20 || code === 0x7F) { continue; }                     /* 控制符 */
        if (code >= 0xD800 && code <= 0xDFFF) {
          var low = text.charCodeAt(x + 1);
          if (code <= 0xDBFF && low >= 0xDC00 && low <= 0xDFFF) {
            var cp = 0x10000 + (code - 0xD800) * 1024 + low - 0xDC00;
            if ((cp >= 0x20000 && cp <= 0x2EE5F) || (cp >= 0x2F800 && cp <= 0x2FA1F)
                || (cp >= 0x30000 && cp <= 0x3347F)) { load(); return; }
            x++;
          }
          continue;
        }
        if (code === 0xFE0E || code === 0xFE0F || code === 0x20E3) { continue; }
        if ((code >= 0x4E00 && code <= 0x9FFF) || (code >= 0x20 && code <= 0x7E)) { continue; } /* 最高频两段 */
        for (at = 0; at < A.length; at++) { if (code >= A[at][0] && code <= A[at][1]) { break; } }
        if (at === A.length) { load(); return; }                           /* 常用区之外 ⇒ 补挂尾表 */
      }
    }
  }
  scan();
  ['pjax:complete', 'pjax:success', 'popstate'].forEach(function (ev) {
    document.addEventListener(ev, scan);
  });
})();
</script>
    <?php
}

/**
 * 把"首次生成"排到后台（shutdown hook），**当前请求不等待**。
 *
 * 为什么用 shutdown 而不是 wp_schedule_single_event：
 *   - shutdown 在**响应已发给访客之后**执行，访客完全无感；
 *   - 不依赖 WP-Cron（本站禁用/低流量站点的 WP-Cron 常常不触发，会导致缓存永远建不起来）；
 *   - 不需要额外的定时任务运维。
 *   ⚠️ 代价是这次请求的 PHP 进程会多活几秒（抓 6 份 CSS）。用 transient 当锁，
 *      保证**同一时间只有一个进程在抓**，不会在高并发时放大成风暴。
 *   ⚠️ 若主机禁止 shutdown 阶段的外网请求（部分 disable_functions 配置），
 *      生成会失败 —— 下一节 ybh_fonts_cdn_maybe_refresh()（admin_init）会补上，
 *      后台进一次即可建成。两条路互为兜底。
 */
function ybh_fonts_cdn_defer_build()
{
    static $scheduled = false;
    if ($scheduled) {
        return;
    }
    $scheduled = true;
    add_action('shutdown', function () {
        $dir = ybh_fonts_cdn_cache_dir();
        if ($dir === '') {
            return;   // uploads 不可写：放弃（见 ybh_fonts_cdn_cache_dir 注释）
        }
        if (get_transient('ybh_fonts_cdn_refreshing')) {
            return;
        }
        set_transient('ybh_fonts_cdn_refreshing', 1, 5 * MINUTE_IN_SECONDS);
        try {
            if (ybh_fonts_pair_verified($dir, ybh_fonts_pair_current($dir)) === '') {
                ybh_fonts_cdn_rebuild($dir);
            }
        } finally {
            delete_transient('ybh_fonts_cdn_refreshing');
        }
    });
}

/**
 * 把仍然出现在资源清单里的 Google Fonts 地址换成国内镜像（**不阻塞加载**）。
 *
 * 现状：主题上游在 header 里硬编码了 googleapis.com 的引用（由 ybh_trim_gfonts
 * 开关裁剪，见 theme-options.php:4087）。这里只是把开关打开时仍残留的
 * googleapis.com 地址换成镜像，避免留下一个必然超时的外链。
 *
 * 刻意**不**用 wp_enqueue_style：那会进渲染阻塞队列，与本模块宗旨相反。
 * 优先级 30：晚于 bootstrap.php 的 ybh_asset_version_filter(20)，保证 `?ver=`
 * 已追加完毕后再改域，避免与之互相干扰。
 */
add_filter('style_loader_src', 'ybh_fonts_cdn_src_filter', 30, 2);
function ybh_fonts_cdn_src_filter($src, $handle)
{
    if (!is_string($src) || $src === '' || !ybh_fonts_cdn_enabled()) {
        return $src;
    }
    // 只在确实指向 Google Fonts 样式表时替换，避免误伤站内同名路径
    if (strpos($src, 'fonts.googleapis.com') !== false) {
        return str_replace('https://fonts.googleapis.com', YBH_GFONTS_MIRROR, $src);
    }
    return $src;
}

/**
 * 把字体开关**透传**进 iro_options。
 *
 * 为什么需要：`ybh_fonts_cdn` 是本层**新增**的选项键，而
 * `option_iro_options` filter 的返回值会被 WordPress 直接拿去覆盖
 * `$GLOBALS['iro_options']`（与 bootstrap.php:376 同一手法）。若键压根不在数组里，
 * "默认 true" 就只活在代码的 `?? true` 里；一旦哪天默认值改成 false，
 * 所有存量站点会因为"数组里没这个键"而静默跟随新默认 —— 显式落一个值下去更稳。
 *
 * ⚠️ T86：本模块**只管字体**。图标开关（`ybh_local_fontawesome`）由选项层维护，
 *    这里不注入任何图标相关的键 —— 两处都写会让"哪个开关说了算"变成一道需要考古的题。
 *
 * 优先级 11：**必须排在 bootstrap.php 的 ybh_font_option_defaults(10) 之后**，
 * 让它读到的 $value 里已有这个键的确凿值。
 */
add_filter('option_iro_options', 'ybh_fonts_cdn_option_defaults', 11);
function ybh_fonts_cdn_option_defaults($value)
{
    if (!is_array($value)) {
        return $value;
    }
    if (!array_key_exists('ybh_fonts_cdn', $value)) {
        $value['ybh_fonts_cdn'] = true;
    }
    return $value;
}

/* ==========================================================================
 * E-10 · 首屏字形分片预载（T82-3）
 * ==========================================================================*/

/**
 * 需要预载的分片数上限。
 *
 * 取值来自实拍的「覆盖率 / 体积」曲线（取首页可见文本、按 CSS 面选择规则
 * 模拟出真实 demand 后计算）：
 *
 *     N=10 → 65.5%   0.38 MB     N=20 → 85.4%   0.77 MB
 *     N=30 → 94.1%   1.15 MB     N=40 → 97.3%   1.54 MB
 *     N=73 → 100%    2.81 MB（全量，即首页全部命中片）
 *
 * ⚠️ 关键认知：这些字节**本来就会被下载**（首页实测拉 102–160 片 / 4.2–6.2 MB），
 *    预载并不新增总流量，只是把「最常命中的那几十片」**提前**发起，让换字与随之
 *    而来的重排在首帧之前集中发生完，而不是散落在用户滚动的过程中。
 *    所以代价不是「多下 1 MB」，而是「这 1 MB 与首屏 CSS/图片抢带宽」。
 *
 * 30 是这个权衡上的保守档位（约 1.15 MB / 覆盖 94% 的字符出现次数）。
 * 想调：在 wp-config.php 里 define 同名常量覆盖即可。
 */
if (!defined('YBH_FONT_PRELOAD_MAX')) {
    define('YBH_FONT_PRELOAD_MAX', 30);
}

/**
 * 首屏字符集（**按出现频次降序**，前段即最高频者）。
 *
 * 来源：取线上首页 HTML → 去 script/style/注释/标签 → 得到的全部非空白字符
 * （实测 899 个：810 个汉字 + 77 个拉丁/数字/标点）。
 * 日后站点内容变化较大时应重跑该取样脚本重新生成这份清单。
 *
 * ⚠️ 别往里塞 emoji：那些走 'YBH Emoji' 自托管切片，不在 ZSFT 的 faces.css 里，
 *    加进来只会白白占掉预载额度。
 *
 * @return string UTF-8 字符串（不含单引号与反斜杠，可安全放进单引号字面量）
 */
function ybh_font_preload_chars()
{
    // phpcs:ignore -- 纯数据表，单行便于重跑生成与 diff
    return '文e，作2oai的1/u。（）BHl一这Y要r们前我说s人天字n小日k6论：…摘者言诗C了古生章0389于代是歌7d中你品本随g·到子第4hp上不之后在大学工现用记语里页!Pbmt与会关加师换机活游秋艺西？5EF三个乐他同家德志整旧时更月来构然相真知站笔给编花议首.yс—、下东为事二使光入创口回国夜就已常广录得必成手接放斯无易术根氏火点爱登目统虚计运部长间集飞-GMSf主云仍以件但何做全内冷助卷友发叙可命和唐地多奇她定客展山年序张很态情感戏户推摇政星有未模次注照熙王琴由社空笑策篇紧经自菲蓝蛇行设评试请诺读赛路跳身载辑过连述通道钱问隙雨雪音题风*,ANOTvz|çñРийку《》万业丝丽么义书争仿体信偏写几切利力千半历去受句台史名向君咕哀哦喜嘎器处太头好姐存孤官室容封尔尚层希平并幸建开式弗影心思性把投拉择按振插摆播攘收教新曲朋李林柴楼正民水永江没法流海深渡澜灯片物狼猎玩着睡碎示神票离稿立端简索繁红线网翻老聚能色节苍苏若药莲营蚊被见视角解語认识词译话谁贝起辞返进选郁释量钢链隐静面项食餐饭體高鱼鲤鸽麦齐；()DIJLRWcj~“”✓七世丙丰乃久九也乡五些交产京亮亲什仄仅从令仪企休传位住余佴便保俱倚偶储催傲允充八其册再冰决凄准凑出凿分刊刘刚别割动勒北匿十华协南危原又双反取另只叫召右号叹吃合吗否吧听吴呆告员呢周哥哪哲唧啾喵嘛囊四因园土块垂城基塔塞填墙声复奏奖女奸如始姬姮娜娥孔它安宗宜实宣宪宵宿寄富寥寻寿将少尾届屎屹巧己布帝帮庆应度康廷弦强形征徙忘念恋息悦想愁意戈战才打批找拾持指挑挡挺捣掉掐探提搅搜搞摄摔撑支故救散数敲断施旗旦明映春显普景暗暮曷曼曾替朗朝期木末朵村松柏查栗桁桂桌梗梦梨棍森橘橙檐欢欣欲款止此殇殉每汇沁沧沫河泪泽洋测浏润涸淌清湖湿源滚满漆濡灾炙炜烛烧烯煦熠熬燃燕燮特状独狸环珊球理琦田电畏百皆省看眠短石确碾祖祝福私秒秘稍究窗竞等箱类粉纪纬织终绕继续维绽罪置考耗耳肖背胶脍膜至致舍船艾芋芥芬范茉草荐莉萌萤萨蒂蒙蒲蓄蕊薠蛙蛟蛭蛮蟾街补览让许访诞询详误谐谢谱谷责走足踏车转辙辟迁迎追逃避那邦邬邮郭都配酥野钮铁银销锅门阉阔队阿附限难雀雏需霄青非韬韵领馈驶驾骐骥魄鲋鲛鸣鸯鸳鹅黄龍！💎';
}

/**
 * 从 faces.css 里挑出「首屏字符集真正会命中的那批 woff2」。
 *
 * ## 为什么必须自己算，不能按 unicode-range 顺序直接取前 N 片
 *
 * faces.css 有 1763 个 @font-face，且**多个源（Plangothic / 思源黑 / Inter）
 * 被重写成了同一个族名 'YBH Sans'**。CSS 的面选择规则是：
 *   同 font-family + 同 font-style + font-weight 区间命中 ⇒ **后声明者胜**。
 * 也就是说浏览器真正会去下载的是「每个码位上最后申报的那个面」，
 * 而**不是** CSS 里排在前面的那些。直接取前 N 片，大概率取到已被盖掉的面
 * （预载了也没人用，纯浪费，还会误导后续排障）。
 *
 * ## 算法：与浏览器对齐，同时避开 O(面数 × 字符数) 的朴素二重循环
 *
 * 朴素写法「每个字符 × 遍历 1763 个面的全部 72896 个区间」在 PHP 里是千万级运算，
 * 单次 HTTP 请求扛不住。这里反过来做 —— **以区间为主序**：
 *   ① 字符集先转成排序后的 codepoint 数组（二分查找的前提）；
 *   ② 按 CSS 文档顺序遍历每个面的每个区间 [a,b]，用**二分查找**定位落在该区间内的
 *      字符集下标起点，把这些码位的结果**覆盖**写成当前面；
 *   ③ 因为是正序推进、「后写覆盖先写」，遍历完每个码位上留下的自然就是最后申报的面
 *      —— 正是浏览器会去下载的那个。
 * 复杂度降到 O(区间数 × log 字符数)。
 *
 * ## 缓存
 *
 * 结果按 faces.css 的 (mtime, size) 进 transient：
 *   - faces.css 由 admin_init 低频回源重建，重建后数据量会变；用 mtime+size 做 key
 *     可在内容变化时自动失效，不需要额外清缓存；
 *   - 正常期直接读 transient，单次页面请求零解析开销。
 *
 * @return array<string> woff2 绝对 URL（按命中的字符数降序，最多 YBH_FONT_PRELOAD_MAX 个）
 */
function ybh_font_preload_urls()
{
    if (!ybh_fonts_cdn_enabled()) {
        return array();
    }
    $dir = ybh_fonts_pair_snapshot();
    if ($dir === '') {
        return array();
    }
    $file = $dir . '/faces.css';
    if (!is_readable($file) || filesize($file) < 1024) {
        return array();   // 缓存尚未建起来：本轮什么都不输出，页面按现状走
    }

    $sig    = md5(basename($dir) . '|' . (string) filemtime($file) . '|' . (string) filesize($file) . '|' . (string) YBH_FONT_PRELOAD_MAX);
    $key    = 'ybh_font_preload_' . $sig;
    $cached = get_transient($key);
    if (is_array($cached)) {
        return $cached;
    }

    $css = (string) file_get_contents($file);   // phpcs:ignore
    if ($css === '') {
        return array();
    }

    // ---- 字符集 → 排序后的 codepoint 数组 ----
    $chars = array();
    $raw   = ybh_font_preload_chars();
    $len   = strlen($raw);
    for ($i = 0; $i < $len;) {
        if (function_exists('mb_substr') && function_exists('mb_ord')) {
            $ch  = mb_substr($raw, $i, 1, 'UTF-8');
            $cp  = (is_string($ch) && $ch !== '') ? mb_ord($ch, 'UTF-8') : 0;
            $adv = strlen($ch);
        } else {
            // 极老的没有 mbstring 的环境：退化为逐字节（等价于 Latin-1，只影响少数字符）
            $cp  = ord($raw[$i]);
            $adv = 1;
        }
        if ($cp > 0 && $cp < 0x10FFFF) {
            $chars[] = $cp;
        }
        $i += max(1, $adv);
    }
    $chars = array_values(array_unique($chars));
    sort($chars);
    $n = count($chars);
    if (0 === $n) {
        return array();
    }

    /** 第一个 >= $v 的下标（二分查找） */
    $lower = function ($arr, $v) {
        $lo = 0;
        $hi = count($arr);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($arr[$mid] < $v) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return $lo;
    };

    // ---- 解析 @font-face 块（顺序即文档顺序，决定「后声明者胜」） ----
    if (!preg_match_all('/@font-face\s*\{([^}]*)\}/i', $css, $m)) {
        return array();
    }

    $win   = array();   // codepoint => face 序号（后写覆盖先写）
    $byWin = array();   // face 序号 => array('url'=>, 'count'=>)
    $idx   = 0;
    $minCp = $chars[0];
    $maxCp = $chars[$n - 1];

    foreach ($m[1] as $blockCss) {
        // 本次只覆盖正文族 'YBH Sans'；标题族与斜体族见 ybh_fonts_cdn_preload 的说明
        if (!preg_match('/font-family\s*:\s*["\']?YBH Sans["\']?/i', $blockCss)) {
            continue;
        }
        if (preg_match('/font-style\s*:\s*([^;]+)/i', $blockCss, $sm)
            && 'normal' !== strtolower(trim($sm[1]))) {
            continue;
        }
        // font-weight 区间必须包含 400（正文常规字重）
        if (preg_match('/font-weight\s*:\s*([^;]+)/i', $blockCss, $wm)
            && preg_match_all('/\d+/', $wm[1], $nums) && $nums[0]) {
            $nums = array_map('intval', $nums[0]);
            $lo   = $nums[0];
            $hi   = isset($nums[1]) ? $nums[1] : $nums[0];
            if ($lo > 400 || $hi < 400) {
                continue;
            }
        }
        if (!preg_match('/url\(\s*["\']?([^)"\']+)/i', $blockCss, $um)) {
            continue;
        }
        $url = trim($um[1]);
        // 白名单：只允许 ZSFT CDN。faces.css 若被污染，也不至于把访客请求带到别处
        if (0 !== strpos($url, YBH_ZSFT_API . '/')) {
            continue;
        }
        if (!preg_match('/unicode-range\s*:\s*([^;]+)/i', $blockCss, $rm)) {
            continue;
        }

        $fid = null;
        foreach (preg_split('/\s*,\s*/', trim($rm[1])) as $part) {
            $part = strtoupper(str_replace(array('U+', ' '), '', trim($part)));
            if ($part === '') {
                continue;
            }
            if (false !== strpos($part, '-')) {
                list($a, $b) = explode('-', $part, 2);
                $a = hexdec($a);
                $b = hexdec($b);
            } else {
                $a = $b = hexdec($part);
            }
            if ($b < $minCp || $a > $maxCp) {
                continue;   // 与本字符集完全无交集
            }
            for ($p = $lower($chars, $a); $p < $n && $chars[$p] <= $b; $p++) {
                if (null === $fid) {
                    $fid = $idx;
                    $byWin[$fid] = array('url' => $url, 'count' => 0);
                }
                $win[$chars[$p]] = $fid;
            }
        }
        if (null !== $fid) {
            $idx++;
        }
    }

    if (!$win) {
        set_transient($key, array(), DAY_IN_SECONDS);
        return array();
    }

    // ---- 按「承担的字符数」降序，取前 N 片 ----
    foreach ($win as $fid) {
        if (isset($byWin[$fid])) {
            $byWin[$fid]['count']++;
        }
    }
    usort($byWin, function ($x, $y) {
        return $y['count'] - $x['count'];
    });

    $urls = array();
    foreach ($byWin as $row) {
        if (count($urls) >= (int) YBH_FONT_PRELOAD_MAX) {
            break;
        }
        $urls[] = $row['url'];
    }

    set_transient($key, $urls, DAY_IN_SECONDS);
    return $urls;
}

/**
 * 输出 `<link rel="preload" as="font" crossorigin>` —— E-10 的落地处。
 *
 * ## 为什么只做首页
 *
 * 实测基线的**自然对照**已经说明这不是全站问题：post 文章页滚动期字体请求
 * **0 个**、最大单帧 430 ms；四个子站 longtask 全为 0（它们只用 5 个整站全量字体）。
 * 秒级冻结发生在**首页**：首页同屏可见文本量大、用字散 → 命中的分片最多。
 * 给用不上的页面预载，等于花同样的带宽却没有收益，还可能拖慢真正的首屏资源。
 *
 * ## 关于 crossorigin
 *
 * **必须带**：规范要求 `as=font` 的 preload 走 CORS 匿名模式；不带还会导致预载与
 * `@font-face` 两次请求的模式不一致，字体被下两遍。
 * ZSFT 已实测返回 `ACAO: *`，详见本文件顶部「CORS」一节
 * （该节同时记录了旧注释把这条结论写反的过程，改动前请先读它）。
 *
 * ## 为什么这次只动正文族，不同时处理 'YBH Serif' / 'YBH WK'
 *
 * 首屏字符集里 810 个汉字的绝大多数由 'YBH Sans' 承担。先把主因这一支稳住，
 * 再用**同一个探针**量「还剩多少秒级冻结」，有残差再决定是否纳入另外两族。
 * 一次改太多会让测量**失去归因能力**（说不清收益来自哪一支）。
 */
add_action('wp_head', 'ybh_fonts_cdn_preload', 2);
function ybh_fonts_cdn_preload()
{
    if (!is_home() && !is_front_page()) {
        return;
    }
    $urls = ybh_font_preload_urls();
    if (!$urls) {
        return;
    }
    // HTML 预扫描不执行轻量偏好判断。先放入惰性模板，仅在完整首页激活。
    echo '<template id="ybh-home-font-hints">';
    foreach ($urls as $url) {
        printf(
            '<link rel="preload" as="font" type="font/woff2" crossorigin href="%s">' . "\n",
            esc_url($url)
        );
    }
    echo '</template>';
}
