<?php
/** Published works open in the author proof flow. Block direct writes from legacy editors. */
if (!defined('ABSPATH')) {
    exit;
}

/* ---------------------------------------------------------------------------
 * 开关
 * ------------------------------------------------------------------------- */
if (!defined('YBH_ALLOW_CONTRIBUTOR_EDIT_PUBLISHED')) {
    define('YBH_ALLOW_CONTRIBUTOR_EDIT_PUBLISHED', true);
}

/** 当前用户是不是「投稿者」（只看角色，不看能力 —— 编辑/管理员另有角色） */
function ybh_is_contributor($user = null)
{
    if (!$user instanceof WP_User) {
        $user = wp_get_current_user();
    }
    if (!$user || !$user->exists()) {
        return false;
    }
    return in_array('contributor', (array) $user->roles, true);
}

/* ---------------------------------------------------------------------------
 * 1) 补 edit_published_posts
 * ------------------------------------------------------------------------- */
add_filter('user_has_cap', function ($allcaps, $caps, $args, $user = null) {
    if (!YBH_ALLOW_CONTRIBUTOR_EDIT_PUBLISHED) {
        return $allcaps;
    }
    if (!in_array('edit_published_posts', (array) $caps, true)) {
        return $allcaps;
    }
    // 第 4 个参数才是 WP_User（$args[0] 是能力名，别拿它去 get_userdata）
    if (ybh_is_contributor($user)) {
        $allcaps['edit_published_posts'] = true;
    }
    return $allcaps;
}, 10, 4);


add_filter('wp_insert_post_empty_content',function($empty,$data){
    if(!empty($data['ID']) && ybh_proof_author(get_post((int)$data['ID']))) return true;
    return $empty;
},10,2);
