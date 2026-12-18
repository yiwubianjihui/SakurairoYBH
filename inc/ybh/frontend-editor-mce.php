<?php
/**
 * YBH · 前台编辑器 · TinyMCE 引擎（T89）
 *
 * ===================================================================
 * 为什么换回 TinyMCE
 * ===================================================================
 *   `/write/` 的第一版用的是 WangEditor 5。它上手轻，但功能面太窄：
 *   没有媒体库、没有完整的表格编辑、没有链接对话框、没有全屏、没有源码视图，
 *   粘贴 Word / 网页内容时的清理也不如 TinyMCE。投稿同学真正写长文时，
 *   这些缺口会一个接一个地撞上。
 *
 *   WordPress 内核本来就带一整套 TinyMCE 4（后台经典编辑器用的就是它），
 *   媒体库（wp.media）、链接对话框（wpLink）、表格、特殊字符、全屏、
 *   粘贴清理、撤销栈都是现成的。前台没有理由再造一套。
 *
 *   所以本模块做的是：**在写作页把内核 TinyMCE 按前台需要重新装配一遍**，
 *   并把主题已有的 TinyMCE 插件（脚注 / 上下标 / 首行缩进 / 查找）直接复用。
 *   后台的 WangEditor 面板保持不动，两套入口互不影响。
 *
 * ===================================================================
 * 编辑器 ID 与资源
 * ===================================================================
 *   · `wp_editor()` 的 textarea 是正文容器，ID 固定为 YBH_FE_EDITOR_ID；
 *   · 资源只在 `ybh_front_editor_is_active()` 为真时入队；
 *   · 内核 TinyMCE 的静态资源走 wp-includes，不再占用主题 vendor 目录。
 *
 * ===================================================================
 * 工具栏与插件
 * ===================================================================
 *   第一行：段落样式、加粗/斜体/删除线、行内代码、上下标、注音、颜色、
 *           列表、引用、对齐、链接、媒体库、表格、脚注、首行缩进、更多分隔符、全屏
 *   第二行：粘贴为纯文本、清除格式、查找替换、源码、公式、分隔线、特殊字符、
 *           缩进、撤销/重做
 *
 *   其中脚注 / 上下标 / 首行缩进 / 查找按钮来自 `js/ybh-editor.js`
 *   （后台同一个插件），注音 / 行内代码 / 公式 / 源码来自
 *   `js/ybh-editor-mce-extra.js`（只在前台写作页注册）。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

/** 正文 textarea / TinyMCE 实例 ID（只允许字母数字下划线） */
if (!defined('YBH_FE_EDITOR_ID')) {
    define('YBH_FE_EDITOR_ID', 'ybh_fe_body');
}

/**
 * 内核编辑器资源是否可用。
 *
 * `wp_editor()` / `wp_enqueue_editor()` 都是内核函数，正常情况一定存在；
 * 这里保留一个判断，是为了在极端裁剪环境里给页面一个明确的提示，
 * 而不是 fatal error。
 */
function ybh_fe_mce_ready()
{
    return function_exists('wp_editor') && function_exists('wp_enqueue_editor');
}

/** 是否当前这个编辑器实例（避免影响后台经典编辑器） */
function ybh_fe_mce_is_editor($editor_id)
{
    return (string) $editor_id === YBH_FE_EDITOR_ID;
}

/**
 * 入队前台编辑器资源。
 *
 * 同时挂在 `wp_enqueue_scripts` 和 `/write/` 路由里（路由会在 get_header()
 * 之前手动调一次），所以必须可重复执行 —— wp_enqueue_* 本身就是幂等的。
 */
function ybh_front_editor_enqueue()
{
    if (!ybh_fe_mce_ready() || !ybh_front_editor_is_active()) {
        return false;
    }

    /*
     * 内核编辑器脚本：
     *   · wp_enqueue_editor()   TinyMCE + QuickTags + wplink/wpdialogs + 编辑器样式；
     *   · wp_enqueue_media()    媒体库弹层（wp_add_media 按钮要用）。
     * 两者都只在写作页加载，访客不受影响。
     */
    if (!current_user_can('edit_posts')) return false;
    $uri=get_template_directory_uri();
    wp_enqueue_style('ybh-writing-room',$uri.'/css/ybh-writing-room.css',array(),ybh_asset_ver('css/ybh-writing-room.css'));
    if (isset($_GET['review'])) return true;
    wp_enqueue_style('ybh-studio-dialogs',$uri.'/css/studio-dialogs.css',array(),ybh_asset_ver('css/studio-dialogs.css'));
    wp_enqueue_editor();
    if (current_user_can('upload_files')) {
        wp_enqueue_media();
    }

    $theme_uri = get_template_directory_uri();

    // 内核按钮图标（wp_add_media / wp_more / wp_adv 用 dashicons）
    wp_enqueue_style('dashicons');

    /*
     * 内核的按钮样式不一定在 wp_enqueue_editor() 里全部注册成 handle，
     * 缺什么补什么；已经注册就直接入队，避免重复下载。
     */
    if (!wp_style_is('editor-buttons', 'enqueued')) {
        if (wp_style_is('editor-buttons', 'registered')) {
            wp_enqueue_style('editor-buttons');
        } else {
            wp_enqueue_style(
                'ybh-editor-buttons',
                includes_url('css/editor.min.css'),
                array('dashicons'),
                get_bloginfo('version')
            );
        }
    }
    if (!wp_style_is('buttons', 'enqueued') && wp_style_is('buttons', 'registered')) {
        wp_enqueue_style('buttons');
    }

    // 前台外壳（标题栏之外的那块「工具栏 + 编辑区」）
    wp_enqueue_style(
        'ybh-fe-tinymce',
        $theme_uri . '/css/ybh-fe-tinymce.css',
        array(),
        function_exists('ybh_asset_ver') ? ybh_asset_ver('css/ybh-fe-tinymce.css') : YBH_VERSION
    );

    wp_enqueue_script('ybh-manuscript',$theme_uri.'/js/ybh-manuscript.js',array(),ybh_asset_ver('js/ybh-manuscript.js'),true);
    wp_enqueue_script('ybh-draft-review',$theme_uri.'/js/ybh-draft-review.js',array('ybh-manuscript'),ybh_asset_ver('js/ybh-draft-review.js'),true);
    wp_enqueue_script(
        'ybh-frontend-editor-v2',
        $theme_uri . '/js/ybh-frontend-editor-v2.js',
        array('ybh-draft-review'),
        function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-frontend-editor-v2.js') : YBH_VERSION,
        true
    );

    wp_localize_script('ybh-frontend-editor-v2','YBH_EditorData',array(
        'mathChunk'=>$theme_uri.'/js/4247.js','mathFontURL'=>$theme_uri.'/fonts/mathjax/woff-v2',
    ));
    $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;

    wp_localize_script('ybh-frontend-editor-v2', 'YBH_FE', array(
        'labels'      => ybh_writing_labels(),
        'ajaxUrl'     => admin_url('admin-ajax.php'),
        'saveAction'  => 'ybh_front_save',
        'saveNonce'   => wp_create_nonce('ybh_front_save'),
        'editorId'    => YBH_FE_EDITOR_ID,
        'restTags'    => esc_url_raw(rest_url('wp/v2/tags')),
        'postId'      => $post_id,
        'userId'      => get_current_user_id(),
        'authorName'  => $post_id && current_user_can('edit_post',$post_id) ? get_the_author_meta('display_name', get_post_field('post_author',$post_id)) : wp_get_current_user()->display_name,
        'canUpload'   => current_user_can('upload_files'),
        // 没有编辑他人文章能力的账号，媒体库里只列自己的文件，避免选中后用不了
        'canEditOthersMedia' => current_user_can('edit_others_posts'),
        'canPublish'  => current_user_can('publish_posts'),
        'uploadAction' => 'ybh_wangeditor_upload',
        'uploadNonce'  => wp_create_nonce('ybh_wangeditor_upload'),
        'i18n'        => array(
            'placeholder' => '在这里写正文……',
            'ready'       => '已就绪',
        ),
    ));

    return true;
}
add_action('wp_enqueue_scripts', 'ybh_front_editor_enqueue', 20);

/* ---------------------------------------------------------------------------
 * 工具栏
 *
 * 优先级 1000：`inc/ybh/editor.php` 在 999 上写死了后台经典编辑器的工具栏，
 * 这里只对前台这个编辑器实例做整体替换。
 * `ybh_code` / `ybh_ruby` / `ybh_math` / `ybh_source` 是自定义按钮。
 * ------------------------------------------------------------------------- */
add_filter('mce_buttons', function ($buttons, $editor_id = '') {
    if (!ybh_fe_mce_is_editor($editor_id)) {
        return $buttons;
    }
    return array(
        'undo','redo','|','formatselect','bold','italic','underline','forecolor','|',
        'bullist','numlist','blockquote','link','wp_add_media',
    );
}, 1000, 2);

add_filter('mce_buttons_2', function ($buttons, $editor_id = '') {
    if (!ybh_fe_mce_is_editor($editor_id)) {
        return $buttons;
    }
    return array(
        'alignleft','aligncenter','alignright','alignjustify','ybh_indent','outdent','indent','|',
        'strikethrough','ybh_code','ybh_sup','ybh_sub',
    );
}, 1000, 2);

/* 第三、四组分开显示，窄屏可以横向滚动 */
add_filter('mce_buttons_3', function ($buttons, $editor_id = '') {
    return ybh_fe_mce_is_editor($editor_id) ? array('ybh_math','ybh_ruby','ybh_footnote','table','wp_add_media','link','unlink','hr','charmap','wp_more') : $buttons;
}, 1000, 2);
add_filter('mce_buttons_4', function ($buttons, $editor_id = '') {
    return ybh_fe_mce_is_editor($editor_id) ? array('pastetext','removeformat','ybh_findreplace','ybh_source','fullscreen') : $buttons;
}, 1000, 2);

/* ---------------------------------------------------------------------------
 * 插件与初始化参数
 * ------------------------------------------------------------------------- */

/**
 * 扩展插件。
 *
 * ⚠️ 表格插件**必须走 external_plugins**，不能加进 `tiny_mce_plugins`：
 *   WordPress 内核只打包了 TinyMCE 的一部分插件，`table` 不在其中
 *   （实测请求 wp-includes/.../table/plugin.min.js 返回 404）。
 *   主题在 `vendor/tinymce-table/` 里带了一份 TinyMCE 4.9.11 的官方 table 插件
 *   （MIT），这里以外部插件方式注册；同时 WP 核心会把「已在 tiny_mce_plugins
 *   列表里的名字」从 external_plugins 中剔除，所以千万不要再往
 *   tiny_mce_plugins 里加 `table`。
 */
add_filter('mce_external_plugins', function ($plugins, $editor_id = '') {
    if (!ybh_fe_mce_is_editor($editor_id)) {
        return $plugins;
    }

    $plugins['table'] = add_query_arg(
        'ver',
        function_exists('ybh_asset_ver') ? ybh_asset_ver('vendor/tinymce-table/plugin.min.js') : YBH_VERSION,
        get_template_directory_uri() . '/vendor/tinymce-table/plugin.min.js'
    );

    $plugins['ybh_admin_tools'] = get_template_directory_uri().'/js/ybh-editor-admin.js?ver='.ybh_asset_ver('js/ybh-editor-admin.js');
    $plugins['ybh_fe_extra'] = add_query_arg(
        'ver',
        function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-editor-mce-extra.js') : YBH_VERSION,
        get_template_directory_uri() . '/js/ybh-editor-mce-extra.js'
    );

    return $plugins;
}, 20, 2);

add_filter('tiny_mce_before_init', function ($init, $editor_id = '') {
    if (!ybh_fe_mce_is_editor($editor_id)) {
        return $init;
    }

    // 高度：先给一个稳定的写作高度，wpautoresize 再按内容长高
    $init['height']     = 480;
    $init['min_height'] = 420;
    $init['resize']     = true;

    // 第二行工具栏默认展开：前台没有后台那套「高级工具栏」概念，
    // 把功能直接摆出来比藏起来更容易被发现。
    $init['wordpress_adv_hidden'] = false;

    // 表格：选中表格时显示表格操作条
    $init['table_toolbar'] = 'tableprops tabledelete | tableinsertrowbefore tableinsertrowafter tabledeleterow | tableinsertcolbefore tableinsertcolafter tabledeletecol';
    $init['table_advtab']  = true;

    // 保留 ruby / rt 这类 TinyMCE 默认 schema 可能不认识的 HTML5 行内标签
    $extra_tags = 'ruby[class|style],rt[class|style],rp[class|style],mark[class|style]';
    $existing_tags = isset($init['extended_valid_elements']) ? (string) $init['extended_valid_elements'] : '';
    $init['extended_valid_elements'] = trim($existing_tags . ',' . $extra_tags, ', ');

    // 前台编辑器加一个标记类，方便 iframe 内样式定位（暗色/间距）
    $body_class = isset($init['body_class']) ? (string) $init['body_class'] : '';
    $init['body_class'] = trim($body_class . ' ybh-fe-mce');

    return $init;
}, 20, 2);

/**
 * iframe 内的样式：只在前台写作页追加。
 *
 * `css/editor-style.css` 已经由 add_editor_style() 进编辑器（脚注徽章、
 * 首行缩进、标题排版都在那里）；这里只补前台暗色与扩展元素。
 */
add_filter('mce_css', function ($mce_css) {
    if (!ybh_front_editor_is_active()) {
        return $mce_css;
    }
    $url = add_query_arg(
        'ver',
        function_exists('ybh_asset_ver') ? ybh_asset_ver('css/ybh-fe-mce.css') : YBH_VERSION,
        get_template_directory_uri() . '/css/ybh-fe-mce.css'
    );
    return $mce_css ? $mce_css . ',' . $url : $url;
}, 20);

/* ---------------------------------------------------------------------------
 * 链接对话框
 *
 * `wplink` 插件只负责调起 `wpLink`，对话框的 DOM 在后台由 admin 模板打印；
 * 前台没有那套模板，必须自己调一次 `_WP_Editors::wp_link_dialog()`。
 * 不打印的话，点「插入链接」会静默无反应 —— 这是前台 wp_editor 最常见的坑。
 * ------------------------------------------------------------------------- */
add_action('wp_footer', function () {
    if (!ybh_front_editor_is_active() || !class_exists('_WP_Editors')) {
        return;
    }
    if (method_exists('_WP_Editors', 'wp_link_dialog')) {
        _WP_Editors::wp_link_dialog();
    }
}, 5);

/* ---------------------------------------------------------------------------
 * 注音标签的 KSES 白名单
 *
 * 投稿者没有 `unfiltered_html`，正文保存时会走 `wp_kses_post()`。
 * WordPress 默认的 $allowedposttags 里没有 HTML5 的 `<ruby>/<rt>/<rp>`，
 * 于是「注音」按钮插入的内容会在保存时被静默剥掉（编辑器里看着有、前台没有）。
 * 这里只给 post 上下文补这三个纯排版标签，不放开任何属性以外的能力。
 * ------------------------------------------------------------------------- */
add_filter('wp_kses_allowed_html', function ($tags, $context) {
    if ('post' !== $context || !is_array($tags)) {
        return $tags;
    }
    foreach (array('ruby', 'rt', 'rp') as $tag) {
        if (!isset($tags[$tag])) {
            $tags[$tag] = array(
                'class' => true,
                'lang'  => true,
                'dir'   => true,
                'title' => true,
            );
        }
    }
    return $tags;
}, 10, 2);
