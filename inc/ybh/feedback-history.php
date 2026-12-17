<?php
/** Private status for signed-in submissions. Never match a visitor by contact, IP or email. */
defined('ABSPATH') || exit;

add_filter('ybh_profile_tabs',function($tabs) {
    $tabs['feedback']=array('label'=>ybh_t('我的反馈'),'icon'=>'fa-solid fa-comment-dots');
    return $tabs;
});

add_action('add_meta_boxes_ybh_feedback', function($post){
    if (!current_user_can('edit_others_posts') || !(int)get_post_meta($post->ID,'_ybh_fb_owner',true)) return;
    add_meta_box('ybh-fb-progress','向提交者显示的回复',function($post){
        wp_nonce_field('ybh-fb-answer-'.$post->ID,'ybh_fb_answer_nonce');
        echo '<p>以下文字仅显示在提交者的「我的反馈」。请勿填写内部备注或个人信息。设为私密后显示为已处理。</p>';
        echo '<textarea name="ybh_fb_answer" class="large-text" rows="4" maxlength="1000">'.
            esc_textarea(get_post_meta($post->ID,'_ybh_fb_answer',true)).'</textarea>';
    },'ybh_feedback','normal','high');
});
add_action('save_post_ybh_feedback',function($id){
    if (!isset($_POST['ybh_fb_answer_nonce'],$_POST['ybh_fb_answer']) || wp_is_post_autosave($id)
        || !current_user_can('edit_others_posts') || !current_user_can('edit_post',$id)
        || !wp_verify_nonce($_POST['ybh_fb_answer_nonce'],'ybh-fb-answer-'.$id)) return;
    $reply=sanitize_textarea_field(wp_unslash((string)$_POST['ybh_fb_answer']));
    if (update_post_meta($id,'_ybh_fb_answer',wp_slash(mb_substr($reply,0,1000)))) {
        ybh_inbox_feedback_reply($id);
    }
});

function ybh_feedback_history(){
    $uid=get_current_user_id();
    if (!$uid) return;
    $page=max(1,min(100000,(int)($_GET['fb_page']??1)));
    $detail=isset($_GET['fb_item']);
    $ticket=$detail && is_string($_GET['fb_item']) && ctype_digit($_GET['fb_item']) ? (int)$_GET['fb_item'] : 0;
    $args=array('post_type'=>'ybh_feedback','post_status'=>array('pending','private','publish','draft'),
        'author'=>$uid,'meta_key'=>'_ybh_fb_owner','meta_value'=>(string)$uid,
        'numberposts'=>11,'offset'=>($page-1)*10,'orderby'=>'ID','order'=>'DESC');
    if ($detail) {
        $args['post__in']=array($ticket);
        $args['numberposts']=1;
        $args['offset']=0;
    }
    $items=$detail && $ticket<1 ? array() : get_posts($args);
    $items=array_values(array_filter($items,function($item)use($uid,$detail,$ticket){
        return ybh_feedback_visible_to($item,$uid) && (!$detail || (int)$item->ID===$ticket);
    }));
    $url=ybh_profile_tab_url('feedback');
    ?>
    <section class="ybh-inbox ybh-inbox-page">
        <header class="yi-header"><h2><?php ybh_e('我的反馈'); ?></h2>
            <a class="yi-write" data-no-pjax href="<?php echo esc_url(ybh_feedback_url()); ?>"><?php ybh_e('提交反馈'); ?> →</a>
        </header>
        <p class="yi-status"><?php ybh_e('仅显示登录后提交并关联到当前账号的反馈。'); ?></p>
        <?php if (!$items): ?><p class="yi-status" role="status"><?php ybh_e($detail?'内容已不可用':'暂无反馈记录。'); ?></p><?php endif; ?>
        <?php foreach (array_slice($items,0,10) as $item):
            $answer=get_post_meta($item->ID,'_ybh_fb_answer',true);
            $status=in_array($item->post_status,array('private','publish'),true)?'已处理':($answer!==''?'已回复':'待处理');
            $kind=get_post_meta($item->ID,'_ybh_fb_kind',true);
            ?>
            <article class="yi-feedback" id="ybh-feedback-<?php echo (int)$item->ID; ?>">
                <small><?php echo esc_html('#'.$item->ID.' · '.get_the_date('Y-m-d',$item).' · '.ybh_t(ybh_feedback_kinds()[$kind]??'其它')); ?></small>
                <strong><?php echo esc_html(ybh_t($status)); ?></strong>
                <p><?php echo esc_html(get_post_meta($item->ID,'_ybh_fb_summary',true)); ?></p>
                <?php if ($answer!==''): ?><div><?php echo nl2br(esc_html($answer)); ?></div><?php endif; ?>
            </article>
        <?php endforeach; ?>
        <div class="yi-footer">
          <?php if ($detail): ?><a data-no-pjax href="<?php echo esc_url($url); ?>">← <?php ybh_e('全部反馈'); ?></a><?php endif; ?>
          <?php if (!$detail && $page>1): ?><a href="<?php echo esc_url(add_query_arg('fb_page',$page-1,$url)); ?>"><?php ybh_e('上一页'); ?></a><?php endif; ?>
          <?php if (!$detail && count($items)>10): ?><a href="<?php echo esc_url(add_query_arg('fb_page',$page+1,$url)); ?>"><?php ybh_e('下一页'); ?></a><?php endif; ?>
        </div>
    </section>
    <?php
}
