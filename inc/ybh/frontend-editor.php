<?php
/**
 * YBH · 前台编辑器（T64）
 *
 * ===================================================================
 * 为什么把编辑器搬到前台
 * ===================================================================
 *   本站 `default_role = contributor`，绝大多数用户是投稿同学。原来的"我要投稿"
 *   虽然已经一键直达 `wp-admin/post-new.php`，但**后台终究是后台**：菜单、工具栏、
 *   各种提示都是给站点管理员设计的，投稿同学容易被吓到或误点。
 *   现在 `/write/` 就是一个干净的写作页：标题、正文、摘要、两个按钮。
 *
 * ===================================================================
 * 入口是怎么来的（没有建页面、没有改 rewrite 规则）
 * ===================================================================
 *   `/write/` 在 WordPress 里本来是个 404。这里在 `template_redirect`（优先级 0）
 *   接住它：路径等于 `write` 就自己渲染编辑器页并 `exit`。
 *   好处是**不写数据库**（不建页面、不需要 flush_rewrite_rules），删掉本文件即恢复 404。
 *   同时保留短代码 `[ybh_editor]` —— 哪天想把它挂到某个真正的页面上，
 *   建个页面写短代码即可，两条路都能用。
 *
 * ===================================================================
 * 谁会看到什么
 * ===================================================================
 *   · 未登录 → 登录提示（登录后回到 `/write/`）；
 *   · 登录但无 `edit_posts`（例如订阅者）→ 说明 + 去 `/submit/` 看投稿说明；
 *   · 有 `edit_posts` → 编辑器。**没有 `publish_posts` 的账号**（投稿者）按钮是
 *     「保存草稿 / 提交审核」；有发布权的账号是「保存草稿 / 发布」。
 *   权限的最终裁决在服务端（`ybh_front_save` 端点），前端按钮只是提示。
 *
 * ===================================================================
 * 缓存与资源
 * ===================================================================
 *   · 这是"登录用户专属 + 带 nonce"的页面：`DONOTCACHEPAGE` + `nocache_headers()`，
 *     否则 Cache Enabler 会把某个人的 nonce 发给别人；
 *   · 编辑器资源（内核 TinyMCE + 媒体库）**只在真的要显示编辑器时入队**，
 *     访客 / 未登录用户一个字节都不下。
 *
 * 关闭方式：把 YBH_FRONT_EDITOR 定义为 false。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('YBH_FRONT_EDITOR')) {
    define('YBH_FRONT_EDITOR', true);
}

/** 路由别名：`/write/` */
if (!defined('YBH_FRONT_EDITOR_SLUG')) {
    define('YBH_FRONT_EDITOR_SLUG', 'write');
}

/**
 * 前台编辑器地址。
 *
 * @param int $post_id 0 = 新建；>0 = 编辑该篇。
 * @return string
 */
function ybh_front_editor_url($post_id = 0)
{
    $url = home_url('/' . YBH_FRONT_EDITOR_SLUG . '/');
    $post_id = (int) $post_id;
    return $post_id > 0 ? add_query_arg('post', $post_id, $url) : $url;
}

/** 当前请求路径（去首尾斜杠、去掉查询串） */
function ybh_front_editor_request_path()
{
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
    $path = (string) wp_parse_url($uri, PHP_URL_PATH);
    return trim($path, '/');
}

/**
 * 当前请求是否要显示前台编辑器。
 *
 * 它决定「要不要加载编辑器资源」以及「要不要禁缓存」，
 * 所以判定必须与真正渲染的条件一致。
 */
function ybh_front_editor_is_active()
{
    if (!YBH_FRONT_EDITOR || is_admin() || is_feed() || is_robots()) {
        return false;
    }
    if (ybh_front_editor_request_path() === YBH_FRONT_EDITOR_SLUG) {
        return true;
    }
    // 挂在普通页面上的短代码形式
    $obj = get_queried_object();
    return ($obj instanceof WP_Post) && has_shortcode((string) $obj->post_content, 'ybh_editor');
}

/*
 * 编辑器资源入队搬到了 `inc/ybh/frontend-editor-mce.php`（T89）：
 * 前台改用内核 TinyMCE，不再加载 WangEditor 的 1.3 MB 产物。
 * `ybh_front_editor_enqueue()` 仍由那边的模块定义，路由会照常调用。
 */

/**
 * 全站加载的一小支：把「去写作页」的链接标成 `data-no-pjax`。
 *
 * 为什么不在写作页里做：**恰恰要在别的页面**（首页/资料页）上生效 ——
 * pjax 换页进写作页时，我们的控制器不会重跑，编辑器就会是空的（实测现象）。
 * 让进入编辑器的链接走整页加载即可，见 js/ybh-no-pjax-editor.js 的说明。
 */
add_action('wp_enqueue_scripts', function () {
    wp_enqueue_script(
        'ybh-no-pjax-editor',
        get_template_directory_uri() . '/js/ybh-no-pjax-editor.js',
        array(),
        function_exists('ybh_asset_ver') ? ybh_asset_ver('js/ybh-no-pjax-editor.js') : YBH_VERSION,
        true
    );
}, 21);

/* ---------------------------------------------------------------------------
 * 短代码 [ybh_editor] —— 编辑器界面本体
 * ------------------------------------------------------------------------- */
add_shortcode('ybh_editor', 'ybh_front_editor_shortcode');
function ybh_front_editor_shortcode($atts = array())
{
    if (!YBH_FRONT_EDITOR) {
        return '';
    }

    if (!is_user_logged_in()) {
        $here = ybh_front_editor_url();
        return '<div class="ybh-fe-gate">'
            . '<h2>登录后开始写作</h2>'
            . '<p>这个页面用来投稿与写文章，需要先登录。</p>'
            . '<p><a class="ybh-fe__btn primary" href="' . esc_url(wp_login_url($here)) . '">去登录</a> '
            . '<a class="ybh-fe__btn ghost" href="' . esc_url(home_url('/')) . '">回首页</a></p>'
            . '</div>';
    }

    if (!current_user_can('edit_posts')) {
        return '<div class="ybh-fe-gate">'
            . '<h2>当前账号还不能发表文章</h2>'
            . '<p>你的账号没有写作权限。如果想投稿，先看看投稿说明。</p>'
            . '<p><a class="ybh-fe__btn primary" href="' . esc_url(home_url('/submit/')) . '">看看怎么投稿</a></p>'
            . '</div>';
    }

    if (!function_exists('ybh_fe_mce_ready') || !ybh_fe_mce_ready()) {
        return '<div class="ybh-fe-gate"><h2>编辑器暂时不可用</h2>'
            . '<p>WordPress 的编辑器组件没有就绪，请稍后再试，或改用后台编辑器。</p></div>';
    }

    $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
    $post    = null;
    $notice  = '';

    if ($post_id > 0) {
        $post = get_post($post_id);
        if (!$post || 'post' !== $post->post_type || !current_user_can('edit_post', $post_id) || 'trash' === $post->post_status) {
            return '<div class="ybh-fe-gate"><h2>打不开这篇文章</h2>'
                . '<p>它可能已被删除，或者不属于你。可以回「我的文章」看看，或者新建一篇。</p>'
                . '<p><a class="ybh-fe__btn primary" href="' . esc_url(ybh_front_editor_url()) . '">写新文章</a> '
                . '<a class="ybh-fe__btn ghost" href="' . esc_url(ybh_profile_tab_url('posts')) . '">' . esc_html(ybh_t('我的文章')) . '</a></p></div>';
        }
        if (ybh_proof_live($post)) {
            $notice = ybh_t(ybh_proof_author($post) ? '审核通过前，读者仍可阅读原文。' : '这篇文章已发布。保存修改会立即更新原文。');
        }
    }
    $reason=ybh_submission_reason($post);
    if ($reason!=='') $notice=ybh_t('退回原因').' · '.$reason;
    $proof = ybh_proof_author($post) ? ybh_proof_read($post_id) : array();
    if ($proof && ($proof['author']!==get_current_user_id() || $proof['state']==='approved')) $proof=array();
    if ($proof && 'returned' === $proof['state']) $notice .= ' '.ybh_t('退回原因').' · '.($proof['reason']??'');
    $can_publish = current_user_can('publish_posts');
    $title = $proof['title'] ?? ($post ? $post->post_title : '');
    $content = $proof['content'] ?? ($post ? $post->post_content : '');
    $excerpt = $post ? $post->post_excerpt : '';

    // 投稿形式：文字 / 音乐 / 绘画（自定义 meta，不用 WP post format）
    $ybh_post_id_for_media = $post ? (int) $post->ID : 0;
    $ybh_sub_format = function_exists('ybh_submission_format')
        ? ybh_submission_format($ybh_post_id_for_media)
        : 'text';
    $ybh_sub_formats = function_exists('ybh_submission_formats')
        ? ybh_submission_formats()
        : array('text' => '文字', 'music' => '音乐', 'drawing' => '绘画');
    $ybh_audio_id = function_exists('ybh_submission_audio_id')
        ? ybh_submission_audio_id($ybh_post_id_for_media)
        : 0;
    $ybh_drawing_id = function_exists('ybh_submission_drawing_id')
        ? ybh_submission_drawing_id($ybh_post_id_for_media)
        : 0;
    if ($proof) {
        $ybh_sub_format=$proof['format']; $ybh_audio_id=$proof['audio']; $ybh_drawing_id=$proof['drawing'];
    }
    $ybh_audio_url = $ybh_audio_id ? (string) wp_get_attachment_url($ybh_audio_id) : '';
    $ybh_drawing_url = $ybh_drawing_id ? (string) wp_get_attachment_image_url($ybh_drawing_id, 'large') : '';
    $ybh_audio_name = $ybh_audio_id ? trim((string) get_the_title($ybh_audio_id)) : '';
    if ('' === $ybh_audio_name && $ybh_audio_url) {
        $ybh_audio_name = basename((string) wp_parse_url($ybh_audio_url, PHP_URL_PATH));
    }
    $ybh_drawing_name = $ybh_drawing_id ? trim((string) get_the_title($ybh_drawing_id)) : '';
    if ('' === $ybh_drawing_name && $ybh_drawing_url) {
        $ybh_drawing_name = basename((string) wp_parse_url($ybh_drawing_url, PHP_URL_PATH));
    }
    $ybh_can_media = current_user_can('upload_files');

    ob_start();
    ?>
    <div class="ybh-fe star-studio" data-version="<?php echo esc_attr(ybh_proof_version($post)); ?>" data-state="<?php echo esc_attr($post?$post->post_status:'draft'); ?>" data-proof="<?php echo esc_attr($proof['state']??''); ?>" data-post="<?php echo (int) ($post ? $post->ID : 0); ?>">

      <header class="ybh-fe__bar">
        <h1 class="ybh-fe__heading"><i class="fa-solid fa-feather-pointed" aria-hidden="true"></i><?php echo esc_html(ybh_t($post ? '编辑文章' : '写文章')); ?></h1>
        <span class="ybh-fe__status" id="ybh-fe-status" role="status" aria-live="polite">载入编辑器……</span>
        <div class="ybh-fe__acts">
          <button type="button" class="ybh-fe__btn ghost" id="studio-focus" aria-pressed="false">专注</button>
          <button type="button" class="ybh-fe__btn ghost" id="studio-preview" aria-pressed="false"><?php ybh_e('预览'); ?></button>
          <a class="ybh-fe__btn ghost" id="ybh-fe-view" <?php echo ($post && 'publish' === $post->post_status) ? 'href="' . esc_url(get_permalink($post)) . '"' : 'href="#" hidden'; ?> target="_blank" rel="noopener"><?php ybh_e('看看这篇'); ?></a>
          <a class="ybh-fe__btn ghost" href="<?php echo esc_url(ybh_profile_tab_url('posts')); ?>"><?php ybh_e('我的文章'); ?></a>
          <button type="button" class="ybh-fe__side-toggle" id="ybh-fe-side-toggle" aria-expanded="true" aria-controls="ybh-fe-side"><?php echo esc_html(ybh_t('收起选项栏')); ?></button>
          <button type="button" class="ybh-fe__btn" id="ybh-fe-save-draft"><?php ybh_e('保存草稿'); ?></button>
          <button type="button" class="ybh-fe__btn primary" id="ybh-fe-submit"
                  data-status="<?php echo $can_publish ? 'publish' : 'pending'; ?>">
            <?php echo esc_html(ybh_t($can_publish ? '发布' : '提交审核')); ?>
          </button>
        </div>
      </header>

      <section id="studio-receipt" hidden>
        <strong></strong><span></span>
        <a href="<?php echo esc_url(ybh_profile_tab_url('posts')); ?>"><?php ybh_e('我的文章'); ?> ↗</a>
      </section>
      <p id="studio-live" class="ybh-fe__notice" <?php if (!$notice) echo 'hidden'; ?>><?php echo esc_html($notice); ?></p>

      <?php
      /*
       * 多余空行提示（保存时检查）：默认隐藏，保存后若服务端回报 `blank_count > 0`
       * 才显示，并给一个「一键清理」按钮 —— 站长的要求是**提醒 + 一键清理**，不自动改。
       */
      ?>
      <div class="ybh-fe__notice ybh-fe__notice--blank" id="ybh-fe-blank" hidden>
        <span id="ybh-fe-blank-text"></span>
        <button type="button" class="ybh-fe__btn" id="ybh-fe-blank-clean">一键清理这些空行</button>
      </div>

      <?php
      /*
       * T68：布局改成「主区 + 右侧栏」（参考后台经典编辑器——标题在上、
       * 语言/标签/分类等元信息在右侧；顶栏按钮可收起，状态记在 localStorage，
       * 窄屏自动落到正文下方）。
       *
       * 标签：可搜索、可选已存在标签（/wp-json/wp/v2/tags 公开数据）、也可新建，
       *   输入框的值仍是逗号分隔文本（id 不变），保存端点无需改动；
       * 分类：**单选**（radio，含"不设分类"项）——服务端只取第一个值兜底。
       */
      $ybh_lang = function_exists('ybh_post_language') ? ybh_post_language($post ? $post->ID : 0) : '';
      $ybh_can_cats = current_user_can('manage_categories');
      $ybh_cats_now = $post ? wp_get_post_categories($post->ID) : array();
      $ybh_cats_now = $ybh_cats_now ? (int) reset($ybh_cats_now) : 0;   // 只取一个（历史数据可能多个，取第一个）
      $ybh_tags_now = $post ? wp_get_post_tags($post->ID, array('fields' => 'names')) : array();
      $ybh_admin_link = current_user_can('edit_others_posts')
          ? ($post ? admin_url('post.php?post=' . (int) $post->ID . '&action=edit') : admin_url('post-new.php'))
          : '';
      ?>
      <?php if ($proof && isset($proof['tags'])) $ybh_tags_now=$proof['tags']; if(isset($proof['lang'])) $ybh_lang=$proof['lang']; ?>
      <div class="studio-restore" hidden>
        <span></span>
        <button type="button" data-review><?php ybh_e('对照与恢复'); ?></button>
        <button type="button" data-later><?php ybh_e('稍后处理'); ?></button>
      </div>
      <section id="studio-reader" hidden><nav><button type="button" aria-pressed="true"><?php ybh_e('电脑预览'); ?></button><button type="button" aria-pressed="false"><?php ybh_e('手机预览'); ?></button></nav><article><img alt="" hidden><h1></h1><small></small><div class="studio-media"></div><div class="entry-content" aria-live="polite"></div></article></section>
      <div class="ybh-fe__cols" id="ybh-fe-cols">
        <div class="ybh-fe__main">

          <div class="ybh-fe__field">
            <label for="ybh-fe-title"><?php ybh_e('标题'); ?></label>
            <input type="text" id="ybh-fe-title" class="ybh-fe__title" maxlength="200"
                   placeholder="给文章起个标题" value="<?php echo esc_attr($title); ?>" />
          </div>

          <div class="ybh-fe__field">
            <label for="<?php echo esc_attr(YBH_FE_EDITOR_ID); ?>"><?php ybh_e('正文'); ?></label>
            <?php
            /*
             * T89：正文交给内核 TinyMCE。
             *
             * 这里用 `wp_editor()` 而不是自己拼 iframe，是因为它会把
             * 媒体库、链接对话框、粘贴清理、撤销栈、表格插件一次性接好；
             * 工具栏由 `inc/ybh/frontend-editor-mce.php` 的过滤器重新装配。
             *
             * `quicktags => false`：不显示「可视化 / 文本」两个后台标签，
             * 源码视图由工具栏上的「源码」按钮提供（前台自己的弹窗，
             * 样式与站内一致，也不要求用户理解后台的标签页概念）。
             */
            $ybh_editor_settings = array(
                'textarea_name' => 'post_content',
                'textarea_rows' => 20,
                'editor_height' => 480,
                'media_buttons' => false,
                'quicktags'     => false,
                'tinymce'       => array(
                    'height'     => 480,
                    'min_height' => 420,
                ),
            );
            ?>
            <div class="ybh-fe__editor" id="ybh-fe-editor"
                 data-post="<?php echo (int) ($post ? $post->ID : 0); ?>"
                 data-lang="<?php echo esc_attr($ybh_lang); ?>">
              <div class="studio-manuscript">
                <select id="studio-outline" aria-label="<?php echo esc_attr(ybh_t('章节导航')); ?>" disabled>
                  <option><?php ybh_e('章节导航'); ?></option>
                </select>
                <span class="studio-stats">
                  <span class="ybh-fe__hint ybh-fe__count" id="ybh-fe-count"></span>
                  <span id="studio-selection" hidden></span>
                </span>
                <button type="button" id="studio-export"><?php ybh_e('导出文本'); ?> ↓</button>
              </div>
              <?php wp_editor($content, YBH_FE_EDITOR_ID, $ybh_editor_settings); ?>
            </div>
            <div class="studio-backups">
              <button type="button" class="ybh-fe__btn ghost" id="studio-copies" hidden><?php ybh_e('本地副本'); ?></button>
              <small id="studio-local" hidden></small>
            </div>
          </div>

        </div>

        <aside class="ybh-fe__side" id="ybh-fe-side" aria-label="<?php echo esc_attr(ybh_t('文章选项')); ?>">
          <h3><?php echo esc_html(ybh_t('文章选项')); ?></h3>

          <div class="ybh-fe__field ybh-fe__field--format">
            <label><?php ybh_e('投稿形式'); ?></label>
            <div class="ybh-fe__formats" id="ybh-fe-formats" role="radiogroup" aria-label="<?php echo esc_attr(ybh_t('投稿形式')); ?>">
              <?php foreach ($ybh_sub_formats as $ybh_fkey => $ybh_flabel) : ?>
                <label class="ybh-fe__format">
                  <input type="radio" name="ybh_format" value="<?php echo esc_attr($ybh_fkey); ?>"
                    <?php checked($ybh_sub_format, $ybh_fkey); ?> />
                  <span><?php echo esc_html(('text' === $ybh_fkey ? '📝 ' : ('music' === $ybh_fkey ? '🎵 ' : '🎨 ')) . ybh_t($ybh_flabel)); ?></span>
                </label>
              <?php endforeach; ?>
            </div>

            <div class="ybh-fe__media" id="ybh-fe-media-music"
                 data-url="<?php echo esc_url($ybh_audio_url); ?>"
                 <?php echo 'music' === $ybh_sub_format ? '' : 'hidden'; ?>>
              <input type="hidden" id="ybh-fe-audio-id" value="<?php echo (int) $ybh_audio_id; ?>" />
              <div class="ybh-fe__media-head">
                <span class="ybh-fe__media-icon" aria-hidden="true">🎵</span>
                <div>
                  <strong><?php ybh_e('音乐投稿'); ?></strong>
                  <span class="ybh-fe__media-name" id="ybh-fe-audio-name"><?php echo esc_html($ybh_audio_name); ?></span>
                </div>
              </div>
              <audio id="ybh-fe-audio-preview" controls preload="metadata"
                     <?php echo $ybh_audio_url ? 'src="' . esc_url($ybh_audio_url) . '"' : 'hidden'; ?>></audio>
              <div class="ybh-fe__media-acts">
                <button type="button" class="ybh-fe__btn" id="ybh-fe-pick-audio" <?php echo $ybh_can_media ? '' : 'disabled'; ?>>选择 / 上传音频</button>
                <button type="button" class="ybh-fe__btn ghost" id="ybh-fe-clear-audio" <?php echo $ybh_audio_url ? '' : 'hidden'; ?>>移除</button>
              </div>
              <p class="ybh-fe__hint">支持 mp3 / m4a / wav 等；音乐会显示在正文开头。</p>
            </div>

            <div class="ybh-fe__media" id="ybh-fe-media-drawing"
                 data-url="<?php echo esc_url($ybh_drawing_url); ?>"
                 <?php echo 'drawing' === $ybh_sub_format ? '' : 'hidden'; ?>>
              <input type="hidden" id="ybh-fe-drawing-id" value="<?php echo (int) $ybh_drawing_id; ?>" />
              <div class="ybh-fe__media-head">
                <span class="ybh-fe__media-icon" aria-hidden="true">🎨</span>
                <div>
                  <strong><?php ybh_e('绘画投稿'); ?></strong>
                  <span class="ybh-fe__media-name" id="ybh-fe-drawing-name"><?php echo esc_html($ybh_drawing_name); ?></span>
                </div>
              </div>
              <img id="ybh-fe-drawing-preview" class="ybh-fe__drawing-preview"
                   <?php echo $ybh_drawing_url ? 'src="' . esc_url($ybh_drawing_url) . '"' : 'hidden'; ?>
                   alt="<?php echo esc_attr(ybh_t('绘画作品预览')); ?>" />
              <div class="ybh-fe__media-acts">
                <button type="button" class="ybh-fe__btn" id="ybh-fe-pick-drawing" <?php echo $ybh_can_media ? '' : 'disabled'; ?>>选择 / 上传作品图</button>
                <button type="button" class="ybh-fe__btn ghost" id="ybh-fe-clear-drawing" <?php echo $ybh_drawing_url ? '' : 'hidden'; ?>>移除</button>
              </div>
              <p class="ybh-fe__hint">上传 JPG / PNG / WebP 作品图；保存后会同时作为文章特色图。</p>
            </div>

            <?php if (!$ybh_can_media) : ?>
              <p class="ybh-fe__hint">当前账号没有上传权限，暂时只能用文字投稿。</p>
            <?php endif; ?>
          </div>

          <?php if (function_exists('ybh_post_language_options')) : ?>
          <div class="ybh-fe__field ybh-fe__field--lang">
            <label for="ybh-fe-lang"><?php ybh_e('源语言'); ?></label>
            <select id="ybh-fe-lang" class="ybh-fe__select">
              <?php foreach (ybh_post_language_options() as $ybh_lval => $ybh_llabel) : ?>
                <option value="<?php echo esc_attr($ybh_lval); ?>" <?php selected($ybh_lang, $ybh_lval); ?>>
                  <?php echo esc_html($ybh_llabel); ?>
                </option>
              <?php endforeach; ?>
            </select>
            <p class="ybh-fe__hint"><?php echo esc_html(ybh_t('这篇文章原文的语言；也决定正文的地区字形')); ?></p>
          </div>
          <?php endif; ?>

          <div class="ybh-fe__field ybh-fe__field--tax">
            <label for="ybh-fe-tag-input"><?php ybh_e('标签'); ?></label>
            <?php /* #ybh-fe-tags = 已选标签（逗号分隔，保存就发它）；可见框只负责搜索与新建（T68） */ ?>
            <input type="hidden" id="ybh-fe-tags" maxlength="300"
                   value="<?php echo esc_attr(implode('，', (array) $ybh_tags_now)); ?>" />
            <div class="ybh-fe__tags" id="ybh-fe-tags-box">
              <input type="text" id="ybh-fe-tag-input" class="ybh-fe__tag-input"
                     placeholder="<?php echo esc_attr(ybh_t('输入以搜索或新建标签，回车添加')); ?>" />
              <ul class="ybh-fe__tag-list" id="ybh-fe-tag-list" hidden></ul>
            </div>
            <p class="ybh-fe__hint"><?php ybh_e('可选已有标签，也可以输入新标签（保存时自动创建）'); ?></p>
          </div>

          <?php if ($ybh_can_cats) : ?>
          <div class="ybh-fe__field">
            <label><?php ybh_e('分类'); ?><span class="ybh-fe__hint">（<?php echo esc_html(ybh_t('单选')); ?>）</span></label>
            <div class="ybh-fe__cats" id="ybh-fe-cats">
              <label class="ybh-fe__cat">
                <input type="radio" name="ybh_cats" value="" <?php checked($ybh_cats_now, 0); ?> />
                <span><?php echo esc_html(ybh_t('不设分类')); ?></span>
              </label>
              <?php foreach (get_categories(array('hide_empty' => false, 'number' => 60)) as $ybh_cat) : ?>
                <label class="ybh-fe__cat">
                  <input type="radio" name="ybh_cats" value="<?php echo (int) $ybh_cat->term_id; ?>"
                    <?php checked($ybh_cats_now, (int) $ybh_cat->term_id); ?> />
                  <span><?php echo esc_html($ybh_cat->name); ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>
          <?php else : ?>
          <p class="ybh-fe__hint"><?php ybh_e('分类由编辑在审核时指定；你可以先用标签标注主题。'); ?></p>
          <?php endif; ?>

          <?php ybh_studio_fields($post,$proof); ?>
          <?php if ('' !== $ybh_admin_link) : ?>
          <div class="ybh-fe__field ybh-fe__field--admin">
            <label><?php echo esc_html(ybh_t('更多（后台）')); ?></label>
            <p class="ybh-fe__hint"><?php echo esc_html(ybh_t('更多站点管理功能可在后台使用。')); ?></p>
            <a class="ybh-fe__btn ghost" data-no-pjax href="<?php echo esc_url($ybh_admin_link); ?>">
              <?php echo esc_html(ybh_t('切换到后台编辑器（TinyMCE）')); ?>
            </a>
          </div>
          <?php endif; ?>
        </aside>
      </div>

      <?php
      /*
       * T66：**移除摘要输入框**。
       * 站长明确「摘要已弃用」——前台写作页不再显示它。
       * 保存端点仍接受 `post_excerpt`（老表单/其它调用路径不会因此报错），只是这里不再收集。
       * 模板里仍读 `$excerpt`，用于保留"编辑既有文章时不丢字段"的语义安全性（不写回而已）。
       */
      ?>

      <noscript>
        <p class="ybh-fe__notice">这个编辑器需要 JavaScript。你也可以
          <a href="<?php echo esc_url(admin_url('post-new.php')); ?>">改用后台编辑器</a>。</p>
      </noscript>

    </div>
    <?php
    return (string) ob_get_clean();
}

/* ---------------------------------------------------------------------------
 * `/write/` 路由：WordPress 会把它判成 404，这里接管
 * ------------------------------------------------------------------------- */
add_action('template_redirect', 'ybh_front_editor_route', 0);
function ybh_front_editor_route()
{
    if (!YBH_FRONT_EDITOR || is_admin() || is_feed() || is_robots()) {
        return;
    }
    if (ybh_front_editor_request_path() !== YBH_FRONT_EDITOR_SLUG) {
        return;
    }

    global $wp_query;
    if ($wp_query) {
        $wp_query->is_404 = false;          // 让主题按正常页面渲染（否则 body 带 error404）
    }
    status_header(200);
    ybh_front_editor_nocache();

    // 早于 get_header()，样式会正常进 <head>。
    // 加 function_exists 兜底：部署时若旧 bootstrap 还没加载新模块，
    // 首页与其它页面不受影响，/write/ 只会短暂提示“编辑器不可用”，不会白屏。
    if (function_exists('ybh_front_editor_enqueue')) {
        ybh_front_editor_enqueue();
    }

    get_header();
    $panel = isset($_GET['review']) ? ybh_review_panel() : do_shortcode('[ybh_editor]');
    echo '<main id="main" class="site-main ybh-fe-main" role="main">'
        . $panel
        . '</main>';
    get_footer();
    exit;
}

/** 登录用户专属页面：禁用页面缓存，并把 nonce 相关的响应头设对 */
function ybh_front_editor_nocache()
{
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);    // Cache Enabler 认这个常量
    }
    if (!defined('DONOTCACHEOBJECT')) {
        define('DONOTCACHEOBJECT', true);
    }
    nocache_headers();
}

// 短代码形式的页面同样不能缓存（内容里有 nonce）
add_action('template_redirect', function () {
    if (ybh_front_editor_is_active()) {
        ybh_front_editor_nocache();
    }
}, 1);

/** 前台编辑器页的 body class：去掉 error404，加上自己的标记（便于写样式与排查） */
add_filter('body_class', function ($classes) {
    if (!ybh_front_editor_is_active()) {
        return $classes;
    }
    $classes = array_diff($classes, array('error404', 'not-found'));
    $classes[] = 'ybh-fe-page';
    return array_values($classes);
});

/** 页面标题（浏览器标签页） */
add_filter('document_title_parts', function ($parts) {
    if (ybh_front_editor_is_active() && ybh_front_editor_request_path() === YBH_FRONT_EDITOR_SLUG) {
        $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        $parts['title'] = $post_id > 0 ? '编辑文章' : '写文章';
    }
    return $parts;
});
