<?php
/** Shared renderer for transactional mail. Template text is trusted theme data only. */
defined('ABSPATH') || exit;

function ybh_mail_fragment($raw) {
    $text=wp_strip_all_tags((string)$raw);
    $text=str_replace('{UPLOAD}', 'https://i.loli.net/', $text);
    $parts=preg_split('~(\{\{[a-zA-Z0-9_-]{1,60}\}\}|\[img\]https://[^\s<>"\[\]]+\[/img\])~u',$text,-1,PREG_SPLIT_DELIM_CAPTURE);
    $html='';
    foreach ($parts ?: array($text) as $part) {
        if (preg_match('/^\{\{([a-zA-Z0-9_-]{1,60})\}\}$/D',$part,$m)) {
            $base=rtrim(iro_opt('vision_resource_basepath','https://s.nmxc.ltd/sakurairo_vision/@3.0/'),'/');
            $src=esc_url($base.'/smilies/bilipng/emoji_'.$m[1].'.png',array('https'));
            $html.='<img src="'.$src.'" alt="'.esc_attr($part).'" width="24" height="24" style="vertical-align:middle">';
        } elseif (preg_match('~^\[img\](https://[^\s<>"\[\]]+)\[/img\]$~uD',$part,$m)) {
            $url=esc_url($m[1],array('https'));
            if ($url) $html.='<img src="'.$url.'" style="max-width:100%;height:auto;display:block" alt="图片">';
        } else {
            $html.=nl2br(convert_smilies(esc_html($part)));
        }
    }
    return wp_kses($html,array('br'=>array(),'img'=>array('src'=>1,'width'=>1,'height'=>1,'alt'=>1,'class'=>1,'style'=>1)),array('https'));
}

function ybh_mail_html($args) {
    $template=file_get_contents(__DIR__.'/transactional.html');
    $args=wp_parse_args($args,array('lang'=>get_locale(),'brand'=>get_bloginfo('name'),'headline'=>'','intro'=>'',
        'firstLabel'=>'','first'=>'','secondLabel'=>'','second'=>'','actionLabel'=>'','actionUrl'=>home_url('/'),
        'footer'=>'此邮件由系统自动发送，请勿直接回复。'));
    $values=array();
    foreach (array('brand','headline','intro','firstLabel','secondLabel','actionLabel','footer') as $key) {
        $values['[['.$key.']]']=esc_html($args[$key]);
    }
    $values['[[lang]]']=esc_attr(str_replace('_','-',$args['lang']));
    $values['[[actionUrl]]']=esc_url($args['actionUrl'],array('https','http'));
    foreach (array('first','second') as $key) {
        $values['[['.$key.'Html]]']=!empty($args['comment']) ? ybh_mail_fragment($args[$key]) : nl2br(esc_html($args[$key]));
    }
    return strtr($template,$values);
}

function ybh_review_mail_args($kind,$post) {
    $returned=in_array($kind,array('return','proof_returned'),true);
    $proof=strpos($kind,'proof_')===0;
    $message=ybh_inbox_text($kind);
    return array('lang'=>'zh-Hans','headline'=>$proof?'改稿审核结果':'投稿审核结果',
        'intro'=>$message,'firstLabel'=>'作品','first'=>$post->post_title,
        'secondLabel'=>'下一步','second'=>$returned?'登录后查看稿件，修改后可以再次提交。':
            ($kind==='scheduled'?'作品会在预定时间公开。':'作品已公开，可前往文章页阅读。'),
        'actionLabel'=>$returned?'查看稿件':'我的文章',
        'actionUrl'=>$returned?ybh_front_editor_url($post->ID):ybh_profile_tab_url('posts'));
}

add_action('ybh_review_delivery',function($uid,$kind,$post){
    $user=get_userdata($uid);
    if (!$user || !is_email($user->user_email) || !apply_filters('ybh_review_mail_enabled',true,$uid,$post)) return;
    $args=ybh_review_mail_args($kind,$post);
    wp_mail($user->user_email, '['.wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES).'] '.$args['headline'],
        ybh_mail_html($args),array('Content-Type: text/html; charset=UTF-8'));
},10,3);

// Admin-only preview with no personal data or outgoing mail.
add_action('admin_menu',function(){
    add_management_page('邮件预览','邮件预览','manage_options','ybh-mail-preview',function(){
        if (!current_user_can('manage_options')) return;
        echo '<div class="wrap"><h1>通知邮件预览</h1><p>仅使用演示内容，不发送邮件。</p>';
        $example=(object)array('ID'=>0,'post_title'=>'写给海边的一封信');
        $cases=array(array('headline'=>'评论回复通知','intro'=>'有人回复了你的评论。','firstLabel'=>'原评论',
            'first'=>'风吹过海面，灯塔亮了。','secondLabel'=>'回复','second'=>'谢谢你的来信。','actionLabel'=>'查看完整对话'));
        foreach (array('approve','proof_returned') as $kind) $cases[]=ybh_review_mail_args($kind,$example);
        foreach ($cases as $data) {
            echo '<iframe sandbox title="'.esc_attr($data['headline']).'" style="border:0;width:100%;max-width:720px;height:590px;display:block;margin:18px 0" srcdoc="'.esc_attr(ybh_mail_html($data)).'"></iframe>';
        }
        echo '</div>';
    });
});
