<?php
/** Account shortcut shared by both desktop and mobile headers. */
if (!defined('ABSPATH')) { exit; }
$member = is_user_logged_in();
if (!iro_opt('nav_user_menu', true) || (!$member && iro_opt('hide_login_portal', false))) { return; }
$profile = function_exists('ybh_profile_url') ? ybh_profile_url() : home_url('/profile/');
$target = $member ? $profile : wp_login_url(iro_opt('login_urlskip') ? '' : $profile);
$label = $member ? __('Profile', 'sakurairo') : __('Log in', 'sakurairo');
$avatar = $member ? get_avatar_url(get_current_user_id(), array('size' => 72)) : '';
?>
<a class="ybh-account-link" href="<?php echo esc_url($target); ?>" data-no-pjax
   aria-label="<?php echo esc_attr($label); ?>" title="<?php echo esc_attr($label); ?>">
    <svg width="25" height="25" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8">
        <circle cx="12" cy="12" r="10"/><circle cx="12" cy="9" r="3.2"/><path d="M5 19a7.6 6 0 0 1 14 0"/>
    </svg>
    <?php if ($avatar) : ?>
        <img width="32" height="32" src="<?php echo esc_url($avatar); ?>" alt="" onerror="this.remove()">
    <?php endif; ?>
</a>
