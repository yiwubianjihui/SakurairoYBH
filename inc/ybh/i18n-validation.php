<?php
/** Shared by admin-post and REST. Keep the grammar in sync with D22. */
defined('ABSPATH') || exit;

function ybh_studio_placeholders($source) {
    $auto = 1;
    $tokens = array();
    preg_match_all('/%%|%(?:([0-9]{1,21})\$)?([sd])/', $source, $parts, PREG_SET_ORDER);
    foreach ($parts as $part) {
        if ($part[0] === '%%') { continue; }
        if ($part[1] === '') {
            $index = $auto++;
        } else {
            $digits = ltrim($part[1], '0');
            if ($digits === '' || strlen($digits) > 16 || (int) $digits > 9007199254740991) { continue; }
            $index = (int) $digits;
        }
        $tokens[] = $index . ':' . $part[2];
    }
    sort($tokens, SORT_STRING);
    return $tokens;
}

function ybh_studio_proposal_messages() {
    return array(
        'err-input' => '原文、目标语言或译文无效，请检查后重试。',
        'err-length' => '原文和译文各自不得超过 20000 个字符。',
        'err-format' => '请保留原文占位符的编号、类型和次数。',
        'err-forbidden' => '当前账号无权提交此提案。',
        'err-stale' => '原文已更新或不再可用，请保留草稿并刷新。',
    );
}

function ybh_studio_proposal_error($code, $status = 400) {
    return new WP_Error($code, ybh_studio_proposal_messages()[$code], array('status' => $status));
}

/** Input must be unslashed. Always resolve the original on the server. */
function ybh_studio_validate_proposal($data) {
    if (!is_user_logged_in() || !current_user_can('edit_posts')) {
        return ybh_studio_proposal_error('err-forbidden', is_user_logged_in() ? 403 : 401);
    }
    foreach (array('msgid','proposal','lang','obj_type','field','source_revision') as $key) {
        if (array_key_exists($key, $data) && !is_string($data[$key])) {
            return ybh_studio_proposal_error('err-input');
        }
    }
    $mid = $data['msgid'] ?? '';
    $raw = $data['proposal'] ?? '';
    $lang = $data['lang'] ?? '';
    $kind = $data['obj_type'] ?? 'string';
    if (mb_strlen($mid) > 20000 || mb_strlen($raw) > 20000) {
        return ybh_studio_proposal_error('err-length');
    }
    $text = trim(wp_kses_post($raw));
    if (trim($mid) === '' || $text === '' || !ybh_language_valid($lang) ||
        !in_array($kind, array('string', 'post'), true)) {
        return ybh_studio_proposal_error('err-input');
    }
    if ($kind === 'string') {
        if (!empty($data['obj_id']) || !empty($data['field'])) {
            return ybh_studio_proposal_error('err-input');
        }
        if (!in_array($mid, array_column(ybh_studio_string_entries(), 'msgid'), true)) {
            return ybh_studio_proposal_error('err-stale', 409);
        }
        if (ybh_studio_placeholders($mid) !== ybh_studio_placeholders($text)) {
            return ybh_studio_proposal_error('err-format');
        }
    } else {
        $field = $data['field'] ?? '';
        $id = filter_var($data['obj_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        $post = $id ? get_post($id) : null;
        if (!$post || !in_array($post->post_type, array('page', 'post'), true) ||
            $post->post_status !== 'publish' || $post->post_password !== '' || !current_user_can('read_post', $id)) {
            return ybh_studio_proposal_error('err-forbidden', 403);
        }
        if (!ybh_i18n_field_valid($field)) { return ybh_studio_proposal_error('err-input'); }
        $source = $post->post_content;
        if ($field === 'title') {
            $source = $post->post_title;
            $label = get_the_title($post);
        } elseif ($field === 'content') {
            $label = mb_substr(trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($source)))), 0, 200);
        } else {
            $segments = ybh_i18n_split_paragraphs($source);
            $index = (int) substr($field, 5);
            if (!isset($segments[$index])) { return ybh_studio_proposal_error('err-stale', 409); }
            $source = $segments[$index];
            $label = trim(mb_substr(preg_replace('/\s+/u', ' ', wp_strip_all_tags($source)), 0, 160));
        }
        // A shortened excerpt cannot identify edits outside its visible range.
        $revision = $data['source_revision'] ?? '';
        if (($mid !== $label && $mid !== $source) ||
            ($revision !== '' && $revision !== ybh_studio_article_draft_key($post, $field, $source)) ||
            ($revision === '' && $mid !== $source && $field !== 'title')) {
            return ybh_studio_proposal_error('err-stale', 409);
        }
    }
    return true;
}

// Cookie authentication and REST nonce validation still run in WordPress core.
add_filter('rest_request_before_callbacks', function ($response, $handler, $request) {
    if ($response !== null || ($handler['callback'] ?? null) !== 'ybh_i18n_rest_create') {
        return $response;
    }
    $valid = ybh_studio_validate_proposal($request->get_params());
    return is_wp_error($valid) ? $valid : $response;
}, 10, 3);
