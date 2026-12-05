<?php
/**
 * YBH · 投稿形式（文字 / 音乐 / 绘画）
 *
 * ===================================================================
 * 为什么不用 WordPress 的 post format
 * ===================================================================
 *   主题只声明了 aside/image/status 三种 post format，归档模板又按 format
 *   去取 content-{format}.php；新增 audio 会让部分列表模板找不到文件。
 *   这里改用**独立 post meta**（`_ybh_submission_format`）表达投稿形式，
 *   完全不动 post format 与模板层级；老文章不受影响。
 *
 *   数据约定：
 *     _ybh_submission_format  text | music | drawing
 *     _ybh_audio_id           音乐投稿的音频附件 ID
 *     _ybh_drawing_id         绘画投稿的图片附件 ID（同时作为特色图）
 *
 * ===================================================================
 * 显示
 * ===================================================================
 *   · 音乐：单篇正文前放一个原生 <audio controls> 播放器 + 下载链接；
 *   · 绘画：正文前放作品图（链接到原图），并自动设为特色图；
 *   · 文字：不输出任何媒体块。
 *
 *   只在 `is_singular('post')` 时加载前台样式；编辑器保存逻辑在
 *   inc/ybh/quick-save.php 里调用本文件的校验 / 落库函数。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

const YBH_SUB_FORMAT_META = '_ybh_submission_format';
const YBH_SUB_AUDIO_META  = '_ybh_audio_id';
const YBH_SUB_DRAW_META   = '_ybh_drawing_id';

/**
 * 支持的投稿形式。
 *
 * @return array<string,string>
 */
function ybh_submission_formats()
{
    return array(
        'text'    => '文字',
        'music'   => '音乐',
        'drawing' => '绘画',
    );
}

/** 当前文章的投稿形式（缺省为 text）。 */
function ybh_submission_format($post_id = 0)
{
    $post_id = (int) $post_id;
    if ($post_id <= 0) {
        return 'text';
    }
    $format = (string) get_post_meta($post_id, YBH_SUB_FORMAT_META, true);
    return array_key_exists($format, ybh_submission_formats()) ? $format : 'text';
}

function ybh_submission_audio_id($post_id = 0)
{
    return max(0, (int) get_post_meta((int) $post_id, YBH_SUB_AUDIO_META, true));
}

function ybh_submission_drawing_id($post_id = 0)
{
    return max(0, (int) get_post_meta((int) $post_id, YBH_SUB_DRAW_META, true));
}

/**
 * 校验一个附件是否可用于某种投稿形式。
 *
 * 权限沿用 WordPress 的 `edit_post`（自己的附件、管理员可用；别人的不行），
 * 再按 MIME 判断音频 / 图片。
 *
 * @param int    $id
 * @param string $kind audio|image
 * @return int|WP_Error
 */
function ybh_submission_check_media($id, $kind)
{
    $id = absint($id);
    $is_audio = ('audio' === $kind);

    if ($id <= 0) {
        return new WP_Error(
            'ybh_media_missing',
            $is_audio ? '请先选择音频文件。' : '请先选择绘画图片。'
        );
    }

    $att = get_post($id);
    if (!$att || 'attachment' !== $att->post_type) {
        return new WP_Error('ybh_media_invalid', '媒体文件不存在。');
    }
    if (!current_user_can('edit_post', $id)) {
        return new WP_Error('ybh_media_forbidden', '不能使用这个媒体文件。');
    }

    $mime = (string) get_post_mime_type($id);
    $need = $is_audio ? 'audio/' : 'image/';
    if (0 !== strpos($mime, $need)) {
        return new WP_Error(
            'ybh_media_type',
            $is_audio ? '请选择音频文件（mp3 / m4a / wav 等）。' : '请选择图片文件（JPG / PNG / WebP 等）。'
        );
    }

    return $id;
}

/**
 * 把投稿形式与附件写回文章。
 *
 * 由前台保存端点在校验通过后调用；不负责校验。
 *
 * @param int    $post_id
 * @param string $format    text|music|drawing
 * @param int    $audio_id
 * @param int    $drawing_id
 */
function ybh_submission_apply($post_id, $format, $audio_id = 0, $drawing_id = 0, $prev_drawing_id = null)
{
    $post_id = (int) $post_id;
    if ($post_id <= 0) {
        return;
    }
    if (!array_key_exists($format, ybh_submission_formats())) {
        $format = 'text';
    }

    /*
     * REST 路径的 meta 在钩子之前就已写入，当前 meta 已经是新值 ——
     * 上一张作品图 ID 由 rest_pre_insert_post 提前捕获后传进来。
     * 前台 quick-save 没有这个问题（调用时 meta 还是旧值），传 null 现读即可。
     */
    $old_draw = (null === $prev_drawing_id)
        ? (int) get_post_meta($post_id, YBH_SUB_DRAW_META, true)
        : (int) $prev_drawing_id;

    update_post_meta($post_id, YBH_SUB_FORMAT_META, $format);
    $media_id = 0;

    if ('music' === $format) {
        $media_id = max(0, (int) $audio_id);
        update_post_meta($post_id, YBH_SUB_AUDIO_META, $media_id);
        delete_post_meta($post_id, YBH_SUB_DRAW_META);
    } elseif ('drawing' === $format) {
        $media_id = max(0, (int) $drawing_id);
        update_post_meta($post_id, YBH_SUB_DRAW_META, $media_id);
        delete_post_meta($post_id, YBH_SUB_AUDIO_META);

        /*
         * 绘画作品就是文章的视觉主体：没有特色图，或当前特色图正是上一张
         * 绘画图时，把它设为特色图（不覆盖作者在后台另行设置的封面）。
         */
        $thumb = (int) get_post_thumbnail_id($post_id);
        if ($media_id > 0 && (0 === $thumb || $thumb === $old_draw)) {
            set_post_thumbnail($post_id, $media_id);
        }
    } else {
        delete_post_meta($post_id, YBH_SUB_AUDIO_META);
        delete_post_meta($post_id, YBH_SUB_DRAW_META);
    }

    /*
     * 离开绘画形式时，把「自动设上的作品图封面」撤掉 —— 否则文章改成文字 /
     * 音乐后，列表里还挂着那张画。作者自己设置的封面（不同于上一张作品图）
     * 一律不动。
     */
    if ('drawing' !== $format && $old_draw > 0
        && (int) get_post_thumbnail_id($post_id) === $old_draw) {
        delete_post_thumbnail($post_id);
    }

    // 把附件挂到文章上（只在新附件还没有父级时改，避免无谓的 wp_update_post）
    if ($media_id > 0) {
        $parent = (int) get_post_field('post_parent', $media_id);
        if ($parent !== $post_id) {
            wp_update_post(array(
                'ID'          => $media_id,
                'post_parent' => $post_id,
            ));
        }
    }
}

/**
 * 单篇正文上方的媒体块。
 *
 * @param int $post_id
 * @return string 安全 HTML；没有媒体时返回空串
 */
function ybh_submission_media_html($post_id = 0)
{
    $post_id = (int) $post_id;
    if ($post_id <= 0) {
        return '';
    }
    $format = ybh_submission_format($post_id);

    if ('music' === $format) {
        $audio_id = ybh_submission_audio_id($post_id);
        $url = $audio_id ? wp_get_attachment_url($audio_id) : '';
        if (!$url) {
            return '';
        }
        // 优先用附件标题（后台 / 媒体库里改过名就以那里为准），没有标题再退回文件名
        $name = trim((string) get_the_title($audio_id));
        if ('' === $name) {
            $name = basename((string) wp_parse_url($url, PHP_URL_PATH));
        }
        $html  = '<section class="ybh-sub-media ybh-sub-media--audio" aria-label="音乐投稿">';
        $html .= '<div class="ybh-sub-media__head">';
        $html .= '<span class="ybh-sub-media__icon" aria-hidden="true">🎵</span>';
        $html .= '<div class="ybh-sub-media__meta"><strong>音乐投稿</strong>';
        $html .= $name ? '<span class="ybh-sub-media__name">' . esc_html($name) . '</span>' : '';
        $html .= '</div></div>';
        $html .= '<audio class="ybh-sub-media__audio" controls preload="metadata" src="' . esc_url($url) . '"></audio>';
        $html .= '<a class="ybh-sub-media__link" href="' . esc_url($url) . '" download>下载音频</a>';
        $html .= '</section>';
        return $html;
    }

    if ('drawing' === $format) {
        $draw_id = ybh_submission_drawing_id($post_id);
        if (!$draw_id) {
            $draw_id = (int) get_post_thumbnail_id($post_id);
        }
        if (!$draw_id) {
            return '';
        }
        $img = wp_get_attachment_image(
            $draw_id,
            'large',
            false,
            array(
                'class'   => 'ybh-sub-media__img',
                'loading' => 'lazy',
                'alt'     => get_the_title($post_id),
            )
        );
        if (!$img) {
            return '';
        }
        $full = wp_get_attachment_image_url($draw_id, 'full');
        $html  = '<figure class="ybh-sub-media ybh-sub-media--drawing" aria-label="绘画投稿">';
        $html .= $full
            ? '<a class="ybh-sub-media__frame" href="' . esc_url($full) . '" target="_blank" rel="noopener">' . $img . '</a>'
            : $img;
        $html .= '<figcaption>🖼️ 绘画投稿</figcaption>';
        $html .= '</figure>';
        return $html;
    }

    return '';
}

/** 单篇样式只在需要的页面加载。 */
add_action('wp_enqueue_scripts', function () {
    if (!is_singular('post')) {
        return;
    }
    wp_enqueue_style(
        'ybh-submission',
        get_template_directory_uri() . '/css/ybh-submission.css',
        array(),
        function_exists('ybh_asset_ver') ? ybh_asset_ver('css/ybh-submission.css') : YBH_VERSION
    );
}, 20);

/** 给单篇 body 加形式类，方便主题或用户自定义样式。 */
add_filter('body_class', function ($classes) {
    if (is_singular('post')) {
        $format = ybh_submission_format(get_queried_object_id());
        if ('text' !== $format) {
            $classes[] = 'ybh-sub-format-' . $format;
        }
    }
    return $classes;
});

/**
 * 列表卡片上的投稿形式小标识（只有音乐 / 绘画才输出）。
 *
 * 卡片模板的 meta 行空间有限，这里用 emoji + 两字标签，颜色跟随主题。
 */
function ybh_submission_badge_html($post_id = 0)
{
    $format = ybh_submission_format($post_id);
    if ('music' === $format) {
        return '<span class="ybh-fmt-flag" title="音乐投稿" style="display:inline-flex;align-items:center;gap:3px;margin-right:6px;padding:0 8px;border-radius:999px;background:rgba(122,140,178,.14);font-size:12px;line-height:1.8;">🎵 音乐</span>';
    }
    if ('drawing' === $format) {
        return '<span class="ybh-fmt-flag" title="绘画投稿" style="display:inline-flex;align-items:center;gap:3px;margin-right:6px;padding:0 8px;border-radius:999px;background:rgba(122,140,178,.14);font-size:12px;line-height:1.8;">🎨 绘画</span>';
    }
    return '';
}

/* ---------------------------------------------------------------------------
 * REST API：让 App / 第三方客户端也能读写投稿形式
 *
 * 前台写作页走 quick-save，不经过 REST；但 App 是用 /wp-json/wp/v2/posts
 * 发稿的 —— 未注册的 meta 会被 REST 直接忽略。这里注册三张 meta，
 * 并在写入后统一走 ybh_submission_apply() 做配对清理与特色图处理。
 * ------------------------------------------------------------------------- */

add_action('init', function () {
    $auth = function ($allowed, $meta_key, $object_id) {
        return $object_id
            ? current_user_can('edit_post', $object_id)
            : current_user_can('edit_posts');
    };

    register_post_meta('post', YBH_SUB_FORMAT_META, array(
        'show_in_rest'  => true,
        'single'        => true,
        'type'          => 'string',
        'default'       => 'text',
        'auth_callback' => $auth,
    ));
    register_post_meta('post', YBH_SUB_AUDIO_META, array(
        'show_in_rest'  => true,
        'single'        => true,
        'type'          => 'integer',
        'auth_callback' => $auth,
    ));
    register_post_meta('post', YBH_SUB_DRAW_META, array(
        'show_in_rest'  => true,
        'single'        => true,
        'type'          => 'integer',
        'auth_callback' => $auth,
    ));
});

/**
 * 公开读取字段：列表 / 详情 / App 卡片用。
 *
 * 只读，且只在音乐 / 绘画文章上返回（文字投稿保持 null，不给全站列表增重）。
 * 音频与作品地址本来就是文章正文里公开的内容，不涉及额外隐私。
 */
add_action('rest_api_init', function () {
    register_rest_field('post', 'ybh_submission', array(
        'get_callback' => function ($post_arr) {
            $post_id = isset($post_arr['id']) ? (int) $post_arr['id'] : 0;
            $format  = ybh_submission_format($post_id);
            if ('text' === $format) {
                return null;
            }
            $audio_id = ybh_submission_audio_id($post_id);
            $draw_id  = ybh_submission_drawing_id($post_id);
            return array(
                'format'        => $format,
                'label'         => ('music' === $format) ? '音乐投稿' : '绘画投稿',
                'audio_id'      => $audio_id,
                'audio_url'     => $audio_id ? (string) wp_get_attachment_url($audio_id) : '',
                'audio_title'   => $audio_id ? (string) get_the_title($audio_id) : '',
                'drawing_id'    => $draw_id,
                'drawing_url'   => $draw_id ? (string) wp_get_attachment_image_url($draw_id, 'large') : '',
                'drawing_title' => $draw_id ? (string) get_the_title($draw_id) : '',
            );
        },
        'schema' => array(
            'description' => '投稿形式（音乐 / 绘画）',
            'type'        => 'object',
            'context'     => array('view', 'edit', 'embed'),
        ),
    ));
});

/**
 * REST 写入后的统一收尾。
 *
 * REST 的 meta 写入发生在文章创建 / 更新之后，此时再做一次配对清理：
 *   · 只保留当前形式对应的附件 meta；
 *   · 绘画自动补特色图、切换形式时撤掉旧作品图封面；
 *   · 附件挂到文章下。
 * 校验失败（不是自己的附件 / 类型不符）按「没选媒体」处理，不阻断保存。
 */
/**
 * REST 更新时，meta 在钩子里已经是新值；这里在写入前把「上一张作品图」
 * 记下来，供 rest_after_insert_post 判断是否需要撤掉自动封面。
 */
add_filter('rest_pre_insert_post', function ($prepared_post, $request) {
    if (!empty($prepared_post->ID)) {
        $GLOBALS['ybh_rest_prev_drawing'][(int) $prepared_post->ID] =
            (int) get_post_meta((int) $prepared_post->ID, YBH_SUB_DRAW_META, true);
    }
    return $prepared_post;
}, 10, 2);

add_action('rest_after_insert_post', function ($post, $request, $creating) {
    if (!$post instanceof WP_Post || 'post' !== $post->post_type) {
        return;
    }
    $meta = $request->get_param('meta');
    if (!is_array($meta)) {
        return;
    }
    $touched = isset($meta[YBH_SUB_FORMAT_META])
        || isset($meta[YBH_SUB_AUDIO_META])
        || isset($meta[YBH_SUB_DRAW_META]);
    if (!$touched) {
        return;
    }

    $format = ybh_submission_format($post->ID);
    $audio  = ybh_submission_audio_id($post->ID);
    $draw   = ybh_submission_drawing_id($post->ID);

    if ('music' === $format && $audio > 0) {
        if (is_wp_error(ybh_submission_check_media($audio, 'audio'))) {
            $audio = 0;
        }
    }
    if ('drawing' === $format && $draw > 0) {
        if (is_wp_error(ybh_submission_check_media($draw, 'image'))) {
            $draw = 0;
        }
    }

    $prev_draw = isset($GLOBALS['ybh_rest_prev_drawing'][(int) $post->ID])
        ? (int) $GLOBALS['ybh_rest_prev_drawing'][(int) $post->ID]
        : 0;
    unset($GLOBALS['ybh_rest_prev_drawing'][(int) $post->ID]);

    ybh_submission_apply($post->ID, $format, $audio, $draw, $prev_draw);
}, 20, 3);
