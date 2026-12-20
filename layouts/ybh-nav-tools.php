<?php
/** Both header styles share one group. The cover controls live with the cover. */
if (!defined('ABSPATH')) { exit; }
$tools = ybh_inbox_trigger();
if (function_exists('ybh_lang_pill_button')) { $tools .= ybh_lang_pill_button(); }
if (function_exists('ybh_feedback_icon_button')) { $tools .= ybh_feedback_icon_button(); }
$random = iro_opt('ybh_random_post_btn', true);
if (empty($args['search']) && !$random && $tools === '') { return; }
?>
<div class="nav-search-divider" aria-hidden="true"></div>
<div class="ybh-topbar-tools">
    <?php if (!empty($args['search'])) : ?>
        <button type="button" class="searchbox js-toggle-search" aria-label="<?php echo esc_attr(ybh_t('搜索')); ?>">
            <?php echo ybh_journal_icon('search'); ?>
        </button>
    <?php endif; ?>
    <?php if ($random) : ?>
        <a class="bg-switch" id="ybh-random-post"<?php echo function_exists('ybh_ustat_attr') ? ybh_ustat_attr('home:cta:random') : ''; ?>
           href="<?php echo esc_url(add_query_arg('random_post', '1', home_url('/'))); ?>"
           title="<?php echo esc_attr(ybh_t('随机文章')); ?>">
            <?php echo ybh_journal_icon('random'); ?>
            <span class="screen-reader-text"><?php ybh_e('随机文章'); ?></span>
        </a>
    <?php endif; ?>
    <?php echo $tools; // Rendered by the inbox, language and feedback components. ?>
</div>
