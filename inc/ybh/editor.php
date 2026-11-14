<?php
/**
 * YBH · 经典编辑器（Classic Editor）体验配置
 *
 * 背景：区块编辑器对投稿者门槛过高。改用经典编辑器后，这里做四件事：
 *   1) 精简工具栏 —— 只留写作真正用得到的按钮，去掉作者用不上的东西；
 *   2) 规整「回车/粘贴/空行」的行为 —— 新规范：**1 个回车 = 分段、2 个回车 = 空行**，
 *      空行（`<p>&nbsp;</p>`）是要保留的内容，保存时**不再**被清掉；
 *   3) 编辑区样式与前台一致（css/editor-style.css）—— 做到真正的所见即所得；
 *   4) 脚注按钮（`ybh_footnote`）—— 按钮本体在 js/ybh-editor.js，
 *      渲染在 inc/ybh/footnotes.php，这里只负责「把按钮名写进工具栏数组」。
 *
 * 依赖：classic-editor 插件（已安装并激活，classic-editor-replace=classic）。
 * 注意：tinymce-advanced 插件**未激活**，因此这里的过滤器不会被它抢走。
 */

if (!defined('ABSPATH')) {
    exit;
}

/* ---------------------------------------------------------------------------
 * 1) 编辑区样式：与前台同一套字体与段落排版
 *    - 直接把前台那份 ybh.css 挂进编辑器（同一个 URL，含同样的 ?ver），
 *      字体与段落规则天然同源 —— 以后改字体不用再改第二处（v1.2.2 吃过这个亏）；
 *    - editor-style.css 只负责编辑区外壳（宽度、内边距等）。
 * ------------------------------------------------------------------------- */
add_action('after_setup_theme', function () {
    add_editor_style('css/editor-style.css');
    // T57：编辑区也要能渲染 emoji（Noto Color Emoji 切片面）。
    // Gutenberg 的编辑 iframe 不加载前台 ybh.css，故单独挂一份只含 @font-face 的小文件；
    // 经典编辑器同样受益（它已由 mce_css 挂了 ybh.css，重复声明无害）。
    add_editor_style('css/ybh-emoji.css');
});

add_filter('mce_css', function ($mce_css) {
    $url = add_query_arg(
        'ver',
        // 编辑器里挂的是前台同一份 ybh.css，用它的修改时间当版本号（见 ybh_asset_ver 注释）
        function_exists('ybh_asset_ver') ? ybh_asset_ver('css/ybh.css') : YBH_VERSION,
        get_template_directory_uri() . '/css/ybh.css'
    );
    return $mce_css ? $mce_css . ',' . $url : $url;
});

/* ---------------------------------------------------------------------------
 * 1.5) 脚注按钮：外部 TinyMCE 插件 + 编辑器内可视化
 *
 *   插件文件 js/ybh-editor.js 做三件事：
 *     · 注册工具栏按钮 `ybh_footnote`（按钮名由下面 prio 999 的数组放行）；
 *     · 载入时把 `[fn]…[/fn]` 换成可视的行内标记，保存时换回来
 *       —— 数据库里始终只存 `[fn]…[/fn]`；
 *     · 编号靠 css/editor-style.css 的 CSS 计数器自动生成。
 *
 *   ⚠️ 不要把本插件名加进 `tiny_mce_plugins`：
 *      WP 核心（class-wp-editor.php）会把「已在 plugins 列表里的名字」
 *      从 external_plugins 中剔掉，结果是插件既不加载、也静默不报错。
 *      TinyMCE 自己会把 external_plugins 的名字追加进 plugins 列表（已实测）。
 * ------------------------------------------------------------------------- */
add_filter('mce_external_plugins', function ($plugins) {
    $plugins['ybh_footnote'] = add_query_arg(
        'ver',
        // 跟文件修改时间走（见 ybh_asset_ver 注释），别再靠手动升版本号
        function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-editor.js') : YBH_VERSION,
        get_template_directory_uri() . '/js/ybh-editor.js'
    );

    /*
     * 段落规范化插件（T44 起；2026-09-22 按新规范重写）：
     *   · 取内容时把空段落规范成 `<p>&nbsp;</p>`（**保留，不删**）+ 去首尾空段落；
     *   · 粘贴：1 个回车 = 分段、2 个回车 = 空行（纯文本粘贴在捕获阶段整条接管）。
     * 详见 js/ybh-editor-para.js 顶部说明。
     */
    $plugins['ybh_para'] = add_query_arg(
        'ver',
        function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-editor-para.js') : YBH_VERSION,
        get_template_directory_uri() . '/js/ybh-editor-para.js'
    );

    /*
     * T89：公式 / 注音的浮层工具只进后台。
     * `mce_external_plugins` 前台也会跑；用 is_admin() 隔开，避免前台
     * 和 js/ybh-editor-mce-extra.js 的 ybh_math / ybh_ruby 重名。
     */
    if (is_admin()) {
        $plugins['ybh_admin_tools'] = add_query_arg(
            'ver',
            function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-editor-admin.js') : YBH_VERSION,
            get_template_directory_uri() . '/js/ybh-editor-admin.js'
        );
    }

    return $plugins;
});

/* ---------------------------------------------------------------------------
 * 1.55) 段落规范化的**服务端兜底**（2026-09-22 改：空行改为「保留」）
 *
 * ⚠️ 语义变更，与旧版**相反**：
 *      旧版（T44）在保存时把空段落**删掉** —— 因为当时空段落是"编辑器留下的脏数据"。
 *      现在用户明确要求「编辑器里敲的空行，发布后不该消失」，所以这里改成：
 *        ① **不再删空段落**，只把它规范成 `<p>&nbsp;</p>`
 *           （真正空的 `<p></p>` 在前台是**看不见**的：空块的自适应外边距会塌陷，
 *            必须留一个 `&nbsp;` 才占一行高）；
 *        ② 整篇是**纯文本**时（没有任何块级标签）按行拆段：
 *           1 个回车 = 一个 `<p>`（分段），空行 = 一个 `<p>&nbsp;</p>`（空行）。
 *
 *    这是新规范「**1 个回车 = 分段，2 个回车 = 空行**」在**所有写入路径**上的落点 ——
 *    XML-RPC / REST / App / 导入插件都不经过 TinyMCE，只靠前端脚本会漏。
 *
 *    想回到旧行为（保存时清掉空段落）就把 YBH_NORMALIZE_PARAS 定义为 false。
 * ------------------------------------------------------------------------- */
if (!defined('YBH_NORMALIZE_PARAS')) {
    define('YBH_NORMALIZE_PARAS', true);
}

/** 只有空白 / &nbsp; / <br> 的段落 —— 匹配「空行」
 *  ⚠️ 定界符**不能**用 `#`：模式里有 `&#160;` 这种实体，`#` 会提前结束模式
 *     （实测踩到：preg_replace 直接返回 null，保存时内容会被清空）。用 `~`。 */
define('YBH_EMPTY_P_RE', '~<p(?:\s[^>]*)?>(?:\s|&nbsp;|&#160;|&#xa0;|\x{00a0}|\x{200b}|\x{feff}|<br[^>]*>)*</p>~iu');
define('YBH_CANON_EMPTY_P', '<p>&nbsp;</p>');

add_filter('content_save_pre', 'ybh_normalize_paragraphs', 20);
function ybh_normalize_paragraphs($content)
{
    if (!YBH_NORMALIZE_PARAS || !is_string($content) || '' === trim($content)) {
        return $content;
    }

    $c = str_replace(array("\r\n", "\r"), "\n", $content);

    // ① 空段落规范化（反复替换到稳定：嵌套的空段落要跑多轮）
    $prev = null;
    $max = 6;
    while ($prev !== $c && $max-- > 0) {
        $prev = $c;
        $c = preg_replace(YBH_EMPTY_P_RE, YBH_CANON_EMPTY_P, $c);
    }

    // ② 纯文本（一个块级标签都没有）→ 按行拆段
    if (!preg_match('#<(?:p|div|h[1-6]|ul|ol|li|blockquote|pre|figure|table|hr|section|article|dl|form|address)\b#i', $c)) {
        $c = ybh_text_to_paragraphs($c);
    }

    return $c;
}

/**
 * 纯文本 → 段落。**按 WordPress 自己的段落模型**，不是"每行一段"：
 *
 *   · **空行（2 个及以上换行）= 段落边界**；
 *   · 段落**内部**的单个换行 = 行内 `<br>`（与 `wpautop()` 一致）；
 *   · 整块只有空白 / `&nbsp;` = 空行，保留成 `<p>&nbsp;</p>`；
 *   · 正文首尾的空段丢掉。
 *
 * ⚠️⚠️ 为什么**不能**写成"1 个回车 = 1 个段落"（这是 2026-09-25 修掉的一个真事故）：
 *
 *   本函数面对的是**编辑器自己序列化出来的文本**，而不是"人类手敲的纯文本"。
 *   TinyMCE 保存时，WordPress 核心会用 `wp.editor.removep()`
 *   （`wp-admin/js/editor.js`，由 `wp-includes/js/tinymce/plugins/wordpress/plugin.js`
 *   的 `SaveContent` 处理器调用）把编辑器内容写回 textarea —— 它**删掉所有 `<p>` 标签，
 *   并把每个 `</p>` 换成两个换行**。于是"段落"在文本里就是「空行分隔」的形态：
 *
 *       DOM  <p>甲</p><p>乙</p><p>丙</p>
 *       →    "甲\n\n乙\n\n丙"        ← removep() 的真实输出
 *
 *   这在 WordPress 的语义里是**无损**的：前台 `wpautop()` 会还原成一模一样的 3 段。
 *   但如果这里按"每行一段"去拆，`removep()` 留在**每个段落后面**的那个空行
 *   就被读成了"作者敲的空行"⇒ **每段后面被塞进一个 `<p>&nbsp;</p>`**，
 *   段数 N 变 2N−1，而且每保存一次就再翻一倍（3 → 5 → 9 → 17 → 33…）。
 *
 *   历史：T50（1.3.25）之前这里只**删**空段落，所以误读无害；T50 改成"保留 + 规范化"
 *   之后，误读就从"删掉"变成了"插入"，于是线上出现「发布后一个换行变两个」——
 *   141 篇里 29 篇被写脏、560 个多余空段。
 *
 *   判据：**只有"用户从别处粘进来的文档"才用「1 回车 = 分段」那套规则**
 *   （见 `js/ybh-editor-para.js` / `js/ybh-content.js::textToParagraphs` 的粘贴路径）。
 *   本函数在保存侧，必须服从 WordPress 的存储格式。两者**不要合并**。
 *
 * @param string $text 纯文本（已统一成 \n）
 * @return string
 */
function ybh_text_to_paragraphs($text)
{
    $blocks = preg_split('/\n{2,}/', $text);
    if (!is_array($blocks)) {
        return $text;   // 正则出问题时原样返回，宁可不动也不要弄坏
    }

    /** 这一块是不是"空行"（去掉空白与 &nbsp; 实体后什么都不剩） */
    $is_blank = function ($block) {
        $t = str_replace(array('&nbsp;', '&#160;', '&#xa0;'), '', $block);
        return '' === trim($t);
    };

    // 正文首尾的空段没有意义，丢掉
    while ($blocks && $is_blank($blocks[0])) {
        array_shift($blocks);
    }
    while ($blocks && $is_blank($blocks[count($blocks) - 1])) {
        array_pop($blocks);
    }

    $out = array();
    foreach ($blocks as $block) {
        if ($is_blank($block)) {
            $out[] = YBH_CANON_EMPTY_P;   // 作者敲的空行：保留
            continue;
        }
        // 块内单个换行 = 行内 <br>（removep 对 <br> 就是这么编码的）
        $lines = array_map('trim', explode("\n", $block));
        $out[] = '<p>' . implode('<br>', $lines) . '</p>';
    }

    return implode("\n", $out);
}

/* ---------------------------------------------------------------------------
 * 1.6) 编辑页外壳增强（T33）
 *
 *   · js/ybh-post-editor.js —— 「查找/替换」面板 + Ctrl+S 就地保存 + 保存提示。
 *     它是**页面级**脚本（不在 TinyMCE iframe 内），因为要同时服务可视化与文本两个标签页；
 *     可视化区里的按钮/快捷键由 js/ybh-editor.js 转发到它暴露的 window.YBH_Editor。
 *   · css/admin-editor.css —— 面板与提示的样式（只进后台，不污染前台）。
 *   · 左侧 WordPress 菜单：【T82-5 已回退】原先在文章/页面编辑页**自动折叠成
 *     图标条**（`folded` body class），站长拍板恢复默认 —— 菜单保持完整展开。
 * ------------------------------------------------------------------------- */
add_action('admin_enqueue_scripts', function ($hook) {
    if (!in_array($hook, array('post.php', 'post-new.php'), true)) {
        return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || 'post' !== $screen->base) {
        return;
    }

    wp_enqueue_style(
        'ybh-admin-editor',
        get_template_directory_uri() . '/css/admin-editor.css',
        array(),
        // 版本号取各自文件的修改时间：改样式只影响样式的缓存，改脚本只影响脚本
        function_exists('ybh_asset_ver') ? ybh_asset_ver('css/admin-editor.css') : YBH_VERSION
    );
    wp_enqueue_script(
        'ybh-post-editor',
        get_template_directory_uri() . '/js/ybh-post-editor.js',
        array('jquery'),
        function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-post-editor.js') : YBH_VERSION,
        true
    );
    wp_localize_script('ybh-post-editor', 'YBH_EditorData', array(
        'ajaxUrl'  => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('ybh_quick_save'),
        // 文章 ID：post.php 在 ?post= 里；post-new.php 的文章是刚建的 auto-draft，
        // 此时 $post 全局已就绪。取不到就交给 JS 读 #post_ID / URL —— 关键是
        // **不要下发一个 0**：JS 里 "0" 是真值，会把真正的 ID 挡掉（已踩过）。
        'postId'   => ybh_editor_current_post_id(),
        'showHint' => true,
        // 公式预览用主题本地打包的 MathJax（js/4247.js）与 TeX 字体
        'themeUri'    => get_template_directory_uri(),
        'mathChunk'   => add_query_arg(
            'ver',
            function_exists('ybh_asset_ver') ? ybh_asset_ver('js/4247.js') : YBH_VERSION,
            get_template_directory_uri() . '/js/4247.js'
        ),
        'mathFontURL' => get_template_directory_uri() . '/fonts/mathjax/woff-v2',
    ));
});

/**
 * 取当前编辑页的文章 ID（取不到返回 0，由前端兜底）。
 *
 * @return int
 */
function ybh_editor_current_post_id()
{
    if (isset($_GET['post'])) {
        return (int) $_GET['post'];
    }
    if (isset($_POST['post_ID'])) {
        return (int) $_POST['post_ID'];
    }
    global $post;
    if ($post instanceof WP_Post) {
        return (int) $post->ID;
    }
    return 0;
}

/* 【T82-5 已回退】曾在此给 post/page 编辑页强制加 body.folded（把左侧菜单
 * 折成图标条）——站长 2026-10-04 拍板恢复默认，过滤器已删除：编辑器页
 * 左侧菜单不再折叠。其余工具栏精简（下方）不受影响。 */

/* ---------------------------------------------------------------------------
 * 2) 精简工具栏（优先级 999 = 在本主题的过滤器里最后执行）
 *    第一行 = 常用写作按钮；第二行默认收起（点最右「工具栏切换」展开）。
 *    T89 起注音使用主题自己的 `ybh_ruby`；ruby-markup-converter 追加的
 *    `ruby` 按钮在 PHP_INT_MAX 的过滤器里摘掉（见下方）。
 * ------------------------------------------------------------------------- */
add_filter('mce_buttons', function ($buttons) {
    return array(
        'formatselect',   // 段落 / 各级标题 / 引用 / 代码
        'bold', 'italic', 'underline', 'strikethrough',
        'bullist', 'numlist', 'blockquote',
        // 角标、注音、脚注、首行缩进。按钮本体都在 js/ybh-editor.js：
        // 图标用 dashicons，与后台原生按钮同一套视觉。
        'ybh_sup', 'ybh_sub',
        'ybh_ruby',       // 注音（替代 ruby-markup-converter 的文字按钮）
        'ybh_footnote',   // 脚注（点开浮层精确编辑）
        'ybh_indent',     // 首行缩进菜单（0/1/2/3/4 字）
        'ybh_findreplace',// 查找 / 替换
        'ybh_math',       // 公式可视化编辑器
        'alignleft', 'aligncenter', 'alignright',
        'link', 'unlink',
        'wp_add_media',   // 插入图片/媒体
        'wp_more',        // 阅读更多标记
        'fullscreen',
        'wp_adv',         // 展开/收起第二行
    );
}, 999);

add_filter('mce_buttons_2', function ($buttons) {
    return array(
        'pastetext',      // 粘贴为纯文本（需要清格式时用）
        'removeformat',   // 清除格式
        // T44 曾有一键「清空段落」按钮 —— 2026-09-22 起空行是**要保留的内容**，按钮已撤掉
        'hr',
        'charmap',
        'forecolor',
        'outdent', 'indent',
        'undo', 'redo',
        'wp_help',
    );
}, 999);

// 第三、四行留空：按钮堆砌正是要避免的
add_filter('mce_buttons_3', function () {
    return array();
}, 999);
add_filter('mce_buttons_4', function () {
    return array();
}, 999);

/*
 * T89：去掉 ruby-markup-converter 自动追加的 `ruby` 按钮。
 *
 * 该插件的过滤器在 999 之后执行，会把 `ruby` 塞进工具栏；现在主题自己有
 * `ybh_ruby`（可编辑、逐字注音、实时预览），留着会出现两个注音按钮。
 * 用极大优先级跑在最后，只摘 `ruby`，不碰其它按钮。
 */
$ybh_drop_legacy_ruby = function ($buttons) {
    $buttons = (array) $buttons;
    // 只有主题自己的 ybh_ruby 在场时才摘除旧的 ruby 按钮；
    // 其它后台编辑器（如小工具）仍保留插件原本的按钮。
    if (in_array('ybh_ruby', $buttons, true)) {
        $buttons = array_diff($buttons, array('ruby'));
    }
    return array_values($buttons);
};
add_filter('mce_buttons', $ybh_drop_legacy_ruby, PHP_INT_MAX);
add_filter('mce_buttons_2', $ybh_drop_legacy_ruby, PHP_INT_MAX);
add_filter('mce_buttons_3', $ybh_drop_legacy_ruby, PHP_INT_MAX);
add_filter('mce_buttons_4', $ybh_drop_legacy_ruby, PHP_INT_MAX);

/* ---------------------------------------------------------------------------
 * 3) 编辑器行为：让「回车 / 粘贴换行 / 空行」符合中文写作直觉
 * ------------------------------------------------------------------------- */
add_filter('tiny_mce_before_init', function ($init) {
    // 回车生成真正的 <p> 段落（而不是 <br>），保存后由 wpautop 一致处理
    $init['forced_root_block'] = 'p';
    $init['wpautop'] = true;

    /*
     * T65：把文章语言作为 body class 带进编辑区。
     *
     * 为什么必须这么做：`css/editor-style.css` 里那条
     * `body#tinymce { font-family: 'Sarasa UI SC', … }` 带上 ID 后特指度是 (1,0,1)，
     * 会**压过**前台那组 `:lang(zh-Hant)` 规则（(0,8,0)）—— 也就是说编辑区字形被锁死在简体。
     * 这里把语言带成 class（`ybh-lang-hant` 等），editor-style.css 用
     * `body#tinymce.ybh-lang-hant`（(1,1,1)）再压回去，编辑区就与前台一致了。
     */
    if (function_exists('ybh_post_language') && function_exists('ybh_editor_current_post_id')) {
        $pid  = ybh_editor_current_post_id();
        $lang = $pid ? ybh_post_language($pid) : '';
        if ('' !== $lang) {
            $cls = 'ybh-lang-' . strtolower(str_replace('-', '', $lang));
            $init['body_class'] = trim((string) (isset($init['body_class']) ? $init['body_class'] : '') . ' ' . $cls);
        }
    }

    // ⚠️ 粘贴的换行→段落是在 js/ybh-editor-para.js 里做的，**不靠这个配置**：
    //    本机 TinyMCE 版本里 `paste_text_linebreaktype` 已不存在（源码里 0 命中），
    //    纯文本粘贴走的是内置 `Newlines.convert`（单个 \n → <br>、空行 → 新 <p>），
    //    正是**旧语义**，所以必须由 ybh_para 插件在 PastePreProcess/后处理里改写。
    // 粘贴时不带入来源文档的字体/颜色等内联样式，避免文章排版被污染
    $init['keep_styles'] = false;
    $init['paste_webkit_styles'] = 'none';
    $init['paste_merge_formats'] = true;

    // 保留行尾 <br>：作者手动敲的空行不会被编辑器吞掉
    $init['remove_trailing_brs'] = false;

    // 默认收起第二行工具栏，界面更清爽
    $init['wordpress_adv_hidden'] = true;

    // 格式下拉只留作者需要的，并去掉 H1（文章标题已是 H1，正文再用会破坏结构）
    $init['block_formats'] = '段落=p;标题=h2;小标题=h3;更小标题=h4;引用=blockquote;代码=pre';

    // T89：主题自己的注音按钮插入的是标准 <ruby><rt>，TinyMCE 默认 schema
    // 可能不认，显式放行；与其它插件已设置的 extended_valid_elements 合并。
    $extra_tags = 'ruby[class|style],rt[class|style],rp[class|style]';
    $existing_tags = isset($init['extended_valid_elements']) ? (string) $init['extended_valid_elements'] : '';
    $init['extended_valid_elements'] = trim($existing_tags . ',' . $extra_tags, ', ');

    return $init;
});

/* ---------------------------------------------------------------------------
 * 4) 投稿者也允许上传图片（否则「插入媒体」只能挑已有图，不能传自己的插图）
 *
 *    WordPress 的 contributor 角色**默认没有** upload_files 权限。对投稿体验来说
 *    这是硬伤：作者写文章想配图，却传不上去。这里只补这一项权限，不涉及
 *    发布文章、编辑他人文章等其它能力。
 *    想收回就把 YBH_ALLOW_CONTRIBUTOR_UPLOAD 定义为 false（或注释掉本段）。
 * ------------------------------------------------------------------------- */
if (!defined('YBH_ALLOW_CONTRIBUTOR_UPLOAD')) {
    define('YBH_ALLOW_CONTRIBUTOR_UPLOAD', true);
}
add_filter('user_has_cap', function ($allcaps, $caps, $args, $user = null) {
    if (!YBH_ALLOW_CONTRIBUTOR_UPLOAD) {
        return $allcaps;
    }
    if (!in_array('upload_files', (array) $caps, true)) {
        return $allcaps;
    }
    // 第 4 个参数才是 WP_User（$args[0] 是能力名，别拿它去 get_userdata）
    if ($user instanceof WP_User && in_array('contributor', (array) $user->roles, true)) {
        $allcaps['upload_files'] = true;
    }
    return $allcaps;
}, 10, 4);
