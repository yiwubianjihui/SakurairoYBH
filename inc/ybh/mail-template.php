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

// Build the alternative part from the same raw fields, never by stripping rendered HTML.
function ybh_mail_text($args) {
    if (!is_array($args)) return null;
    $required=array('brand','headline','intro','actionLabel','actionUrl');
    $values=array();
    foreach (array_merge($required,array('firstLabel','first','secondLabel','second','footer')) as $key) {
        if (array_key_exists($key,$args) && !is_string($args[$key])) return null;
        $v=str_replace(array("\r\n","\r"),"\n",$args[$key]??'');
        $v=preg_replace('/^[\p{Z}\x09-\x0D\x{FEFF}]+|[\p{Z}\x09-\x0D\x{FEFF}]+$/u','',$v);
        if ($v===null || ($v==='' && in_array($key,$required,true))) return null;
        $values[$key]=$v;
    }
    $url=$values['actionUrl'];
    if (strpos($url,'https://www.yibianhui.cn/')!==0 || strpos($url,'\\')!==false ||
        preg_match('/[\s\x00-\x1f\x7f-\x{009F}\x{FEFF}]/u',$url)) return null;
    $parts=array($values['brand'].' / '.$values['headline'],$values['intro']);
    foreach (array('first','second') as $key) {
        $label=$values[$key.'Label'];
        if ($values[$key]!=='') $parts[]=($label===''?'':$label."\n").$values[$key];
    }
    $parts[]=$values['actionLabel']."\n".$url;
    if ($values['footer']!=='') $parts[]=$values['footer'];
    return implode("\n\n",$parts)."\n";
}

function ybh_send_notice($to,$args,$headers=array('Content-Type: text/html; charset=UTF-8')) {
    $args+=array('brand'=>wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES));
    $html=ybh_mail_html($args);
    $plain=ybh_mail_text($args);
    $subject=$args['subject'];
    if ($plain===null) return wp_mail($to,$subject,$html,$headers);
    // wp_mail reuses a mailer, and other plugins can send a nested message during delivery.
    $attach=static function($mailer)use($to,$html,$plain,$subject){
        $recipients=$mailer->getToAddresses();
        if (count($recipients)===1 && strcasecmp($recipients[0][0],$to)===0 &&
            $mailer->Body===$html && $mailer->Subject===$subject) $mailer->AltBody=$plain;
    };
    add_action('phpmailer_init',$attach,5);
    try {
        return wp_mail($to,$subject,$html,$headers);
    } finally {
        remove_action('phpmailer_init',$attach,5);
    }
}

// Translate a whole message for its recipient. Never use the reviewing editor's session language.
// A partial translation must not produce mixed-language instructions or mismatched placeholders.
function ybh_mail_copy($locale,$fields,$fallback=array()) {
    $locale=str_replace('_','-',(string)$locale);
    $code=strtolower(explode('-',$locale)[0]);
    if ($code==='zh') $code=preg_match('/^zh-(TW|HK|MO|Hant)\\b/i',$locale)?'zh-Hant':'zh-Hans';
    $fields['footer']='此邮件由系统自动发送，请勿直接回复。';
    if ($code!=='zh-Hans' && in_array($code,array('zh-Hant','en','ja','fr','ru','es'),true)) {
        // Do not ship the mail catalog to the browser as writing-room labels.
        static $catalog;
        if (!isset($catalog)) {
            $file=__DIR__.'/mail-strings.json';
            $mail=is_readable($file) ? json_decode(file_get_contents($file),true) : null;
            $catalog=(is_array($mail)?$mail:array())+ybh_writing_strings();
        }
        $translated=array();
        foreach ($fields as $key=>$source) {
            $text=$catalog[$source][$code]??'';
            if (!is_string($text) || trim($text)==='' || substr_count($text,'%s')!==substr_count($source,'%s')
                || preg_match('/[\\r\\n%]/',str_replace('%s','',$text))) {
                $translated=$fallback[$code]??array();
                break;
            }
            $translated[$key]=$text;
        }
        if ($translated && !array_diff_key($fields,$translated)) {
            $translated['lang']=preg_match('/^[a-z]{2}(?:-[a-z]{2,4}){0,2}$/iD',$locale)?$locale:$code;
            return $translated;
        }
    }
    $fields['lang']=$locale==='zh-CN'?'zh-CN':'zh-Hans';
    return $fields;
}

function ybh_review_mail_args($kind,$post,$locale='zh-Hans') {
    $returned=in_array($kind,array('return','proof_returned'),true);
    $proof=strpos($kind,'proof_')===0;
    $args=ybh_mail_copy($locale,array('headline'=>$proof?'改稿审核结果':'投稿审核结果',
        'intro'=>ybh_inbox_text($kind),'firstLabel'=>'作品标题',
        'secondLabel'=>'下一步','second'=>$returned?'登录后查看稿件，修改后可以再次提交。':
            ($kind==='scheduled'?'作品会在预定时间公开。':'作品已公开，可前往文章页阅读。'),
        'actionLabel'=>$returned?'查看稿件':'我的文章'));
    $args['subject']='['.wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES).'] '.$args['headline'];
    $args['first']=$post->post_title;
    $args['actionUrl']=$returned?ybh_front_editor_url($post->ID):ybh_profile_tab_url('posts');
    return $args;
}

function ybh_email_change_mail_args($locale,$name,$link) {
    $args=ybh_mail_copy($locale,array('headline'=>'确认更换邮箱',
        'intro'=>'你好，%s。我们收到了更换账号邮箱的请求。',
        'firstLabel'=>'确认后','first'=>'登录与通知邮件都会使用新邮箱。请在 24 小时内确认。',
        'secondLabel'=>'如果不是你本人操作','second'=>'请忽略这封邮件，邮箱不会改变。建议检查账号安全。',
        'actionLabel'=>'确认更换邮箱'));
    $args['subject']='【'.wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES).'】'.$args['headline'];
    $args['intro']=sprintf($args['intro'],$name);
    $args['actionUrl']=$link;
    return $args;
}

function ybh_comment_mail_args($locale,$parent,$reply,$title,$link) {
    // Keep the existing comment translations available independently of the full mail catalog.
    $legacy=array(
        'zh-Hant'=>array('subject'=>'你在 [%s] 的留言有了回應','headline'=>'評論回覆通知',
            'intro'=>'親愛的 %s，您有一條來自 %s 的回覆。','firstLabel'=>'您在文章《%s》上發表的評論：',
            'secondLabel'=>'%s 給您的回覆：','actionLabel'=>'查看完整對話','footer'=>'此郵件由系統自動發送，請勿直接回覆。'),
        'en'=>array('subject'=>'New reply to your comment on [%s]','headline'=>'Comment reply notification',
            'intro'=>'Dear %s, you have a new reply from %s.','firstLabel'=>'Your comment on “%s”',
            'secondLabel'=>'Reply from %s','actionLabel'=>'View conversation','footer'=>'This is an automated email. Please do not reply.'),
        'ja'=>array('subject'=>'[%s] のコメントに返信がありました','headline'=>'コメント返信通知',
            'intro'=>'%s さん、%s でコメントに返信がありました。','firstLabel'=>'記事「%s」へのあなたのコメント',
            'secondLabel'=>'%s さんからの返信','actionLabel'=>'会話を見る','footer'=>'このメールは自動送信されています。直接返信しないでください。'));
    $args=ybh_mail_copy($locale,array('subject'=>'你在 [%s] 的留言有了回应','headline'=>'评论回复通知',
        'intro'=>'尊敬的 %s，您有一条来自 %s 的回复。','firstLabel'=>'您在文章《%s》上发表的评论：',
        'secondLabel'=>'%s 给您的回复：','actionLabel'=>'查看完整对话'),$legacy);
    $brand=wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES);
    $args['subject']=sprintf($args['subject'],$brand);
    $args['intro']=sprintf($args['intro'],trim($parent->comment_author),$brand);
    $args['firstLabel']=sprintf($args['firstLabel'],$title);
    $args['secondLabel']=sprintf($args['secondLabel'],trim($reply->comment_author));
    $args['first']=trim($parent->comment_content);
    $args['second']=trim($reply->comment_content);
    $args['actionUrl']=$link;
    $args['comment']=true;
    return $args;
}

add_action('ybh_review_delivery',function($uid,$kind,$post){
    $user=get_userdata($uid);
    if (!$user || !is_email($user->user_email) || !apply_filters('ybh_review_mail_enabled',true,$uid,$post)) return;
    $args=ybh_review_mail_args($kind,$post,get_user_locale($user));
    ybh_send_notice($user->user_email,$args);
},10,3);

// Keep the examples on the same render path as real notifications. Never create a confirmation token.
function ybh_mail_examples($locale) {
    $link=home_url('/#mail-preview');
    $example=(object)array('ID'=>0,'post_title'=>'写给海边的一封信');
    $cases=array();
    foreach (array('approve','return','scheduled','proof_approved','proof_returned') as $kind) {
        $args=ybh_review_mail_args($kind,$example,$locale);
        $args['actionUrl']=$link;
        $cases[$kind]=$args;
    }
    $cases['email_change']=ybh_email_change_mail_args($locale,'读者甲',$link);
    $cases['comment_reply']=ybh_comment_mail_args($locale,
        (object)array('comment_author'=>'读者甲','comment_content'=>'风吹过海面，灯塔亮了。'),
        (object)array('comment_author'=>'编辑乙','comment_content'=>'谢谢你的来信。'),$example->post_title,$link);
    return $cases;
}

function ybh_mail_preview_page() {
    if (!current_user_can('manage_options')) return;
    $lang=isset($_GET['sample_lang']) && is_string($_GET['sample_lang']) && ybh_language_valid($_GET['sample_lang'])
        ? $_GET['sample_lang'] : 'zh-Hans';
    $cases=ybh_mail_examples($lang);
    $sample=isset($_GET['sample']) && is_string($_GET['sample']) && isset($cases[$_GET['sample']])
        ? $_GET['sample'] : 'approve';
    $labels=array('approve'=>'投稿通过','return'=>'投稿退回','scheduled'=>'定时发布','proof_approved'=>'改稿通过',
        'proof_returned'=>'改稿退回','email_change'=>'更换邮箱','comment_reply'=>'评论回复');
    $data=$cases[$sample];
    echo '<div class="wrap"><h1>通知邮件预览</h1><p>仅使用演示内容，不发送邮件，不生成确认凭据。</p>';
    echo '<form method="get"><input type="hidden" name="page" value="ybh-mail-preview">';
    echo '<label>通知类型 <select name="sample">';
    foreach ($labels as $key=>$title) {
        echo '<option value="'.esc_attr($key).'" '.selected($sample,$key,false).'>'.esc_html($title).'</option>';
    }
    echo '</select></label> <label>收件语言 <select name="sample_lang">';
    foreach (ybh_languages() as $key=>$language) {
        echo '<option value="'.esc_attr($key).'" '.selected($lang,$key,false).'>'.esc_html($language['native']).'</option>';
    }
    echo '</select></label> <button class="button button-primary">查看预览</button></form>';
    if ($data['lang']!==$lang) echo '<p>所选语言的译文尚不完整，本封邮件使用简体中文。</p>';
    echo '<h2>'.esc_html($data['subject']).'</h2>';
    $plain=ybh_mail_text($data+array('brand'=>get_bloginfo('name')));
    if ($plain!==null) {
        echo '<details><summary>查看纯文本正文</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">'.esc_html($plain).'</pre></details>';
    }
    echo '<iframe sandbox title="'.esc_attr($labels[$sample]).'" style="border:0;width:100%;max-width:720px;height:660px;display:block;margin:18px 0" srcdoc="'.htmlspecialchars(ybh_mail_html($data),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"></iframe></div>';
}
add_action('admin_menu',function(){
    add_management_page('邮件预览','邮件预览','manage_options','ybh-mail-preview','ybh_mail_preview_page');
});
