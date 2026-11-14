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
function ybh_submission_apply($post_id, $format, $audio_id = 0, $drawing_id = 0)
{
    $post_id = (int) $post_id;
    if ($post_id <= 0) {
        return;
    }
    if (!array_key_exists($format, ybh_submission_formats())) {
        $format = 'text';
    }

    update_post_meta($post_id, YBH_SUB_FORMAT_META, $format);
    $old_draw = (int) get_post_meta($post_id, YBH_SUB_DRAW_META, true);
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
        $name = basename((string) wp_parse_url($url, PHP_URL_PATH));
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
