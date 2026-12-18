<?php
defined('ABSPATH') || exit;

function ybh_writing_strings() {
    static $items;
    if (!isset($items)) {
        $items = array();
        foreach (array('writing-strings.json','community-strings.json') as $file) {
            $path = __DIR__.'/'.$file;
            if (!is_readable($path)) continue;
            $entries = json_decode(file_get_contents($path), true);
            if (is_array($entries)) $items += $entries;
        }
    }
    return $items;
}
add_filter('ybh_i18n_strings', function ($strings) {
    foreach (ybh_writing_strings() as $source => $variants) {
        foreach ($variants as $lang=>$translation) {
            if (!isset($strings[$lang][$source])) $strings[$lang][$source]=$translation;
        }
    }
    return $strings;
}, 5);
function ybh_writing_labels() {
    if (ybh_current_language()==='zh-Hans') return array();
    $labels=array();
    foreach (array_keys(ybh_writing_strings()) as $key) $labels[$key]=ybh_t($key);
    return $labels;
}

/** Render only known editorial markup. No arbitrary shortcodes, embeds or writes. */
function ybh_studio_render_article($content) {
    $content=wp_kses_post($content);
    $content=ybh_fn_protect_code(ybh_fn_reset($content));
    $content=preg_replace_callback('~\[fn\](.*?)\[/fn\]~s',function($m){return ybh_fn_render_ref($m[1]);},$content);
    return wp_kses_post(ybh_fn_restore_code(ybh_fn_append(ybh_fn_rescue_chips(wpautop($content)))));
}

add_action('wp_ajax_ybh_studio',function(){
    check_ajax_referer('ybh_front_save','nonce');
    $id=absint($_POST['post_id']??0);
    if(!current_user_can('edit_posts') || ($id && (!current_user_can('edit_post',$id) || 'post'!==get_post_type($id))))
        wp_send_json_error(array('message'=>'无权访问这篇文章。'),403);
    if(isset($_POST['history'])) {
        if(!$id || !ybh_review_allowed($id)) wp_send_json_error(array('message'=>'无权查看版本。'),403);
        $rows=array();
        foreach(wp_get_post_revisions($id,array('posts_per_page'=>25)) as $rev){
            if(wp_is_post_autosave($rev)) continue;
            $rows[]=array('time'=>$rev->post_date,'title'=>$rev->post_title,'content'=>wp_kses_post($rev->post_content));
        }
        wp_send_json_success($rows);
    }
    wp_send_json_success(array('html'=>ybh_studio_render_article(wp_unslash($_POST['content']??''))));
});

function ybh_studio_set_cover($id,$cover) {
    if ($cover) set_post_thumbnail($id,$cover);
    else delete_post_thumbnail($id);
}

function ybh_studio_save_fields($post, &$data, &$want) {
    $id=$post ? $post->ID : 0;
    if($post && ('post'!==$post->post_type || !current_user_can('edit_post',$id) || 'trash'===$post->post_status))
        wp_send_json_error(array('message'=>'没有编辑权限。'),403);
    if ($post && isset($_POST['version']) && ybh_proof_version($post)!==$_POST['version']) {
        // Match the version this user would see after reopening the writing room.
        // Do not disclose another contributor's private proof or supply a replacement save token.
        $proof=ybh_proof_author($post) ? ybh_proof_read($id) : array();
        if ((int)($proof['author']??0)!==get_current_user_id() || ($proof['state']??'')==='approved') $proof=array();
        wp_send_json_error(array('code'=>'version_conflict',
            'message'=>ybh_t('文章已在别处更新，请先备份当前内容，再重新载入核对。'),
            'current'=>array('title'=>$proof['title']??$post->post_title,
                'html'=>wp_kses_post($proof['content']??$post->post_content))),409);
    }
    if(isset($_POST['cover']) && ($cover=absint($_POST['cover']))) {
        $check=ybh_submission_check_media($cover,'image');
        if(!current_user_can('upload_files') || is_wp_error($check))
            wp_send_json_error(array('message'=>'无法使用该封面。'),400);
    }
    if(ybh_proof_author($post)){
        $fields=array('post_title'=>'title','post_content'=>'content','ybh_lang'=>'lang','ybh_tags'=>'tags','ybh_format'=>'format',
            'ybh_audio_id'=>'audio','ybh_drawing_id'=>'drawing','version'=>'version','cover'=>'cover','rebase'=>'rebase');
        $input=array();
        foreach($fields as $from=>$to) if(isset($_POST[$from])) $input[$to]=wp_unslash($_POST[$from]);
        $clean=array('removed'=>0);
        if(!empty($_POST['ybh_clean']) && isset($input['content'])){
            $clean=ybh_blank_clean($input['content']); $input['content']=$clean['html'];
        }
        $item=ybh_proof_save($post,$input,$want);
        if(is_wp_error($item))wp_send_json_error(array('message'=>$item->get_error_message()),409);
        wp_send_json_success(array('id'=>$id,'status'=>'publish','proof'=>$item['state'],'version'=>ybh_proof_version($post),
            'message'=>ybh_t(ybh_proof_label($item['state'])).' · '.ybh_t('原文仍在线'),'viewUrl'=>get_permalink($post),
            'cleaned'=>$clean['removed'],'html'=>$clean['removed']?$item['content']:'','blank_count'=>ybh_blank_scan($item['content'])['count']));
    }
    if($post && in_array($post->post_status,array('publish','future','private'),true) && !current_user_can('publish_posts'))
        wp_send_json_error(array('message'=>'不能更改此文章的发布状态。'),403);
    if($post && (($_POST['intent']??'')==='save' || 'publish'===$post->post_status)) $want=$post->post_status;
    if(!ybh_review_allowed($id))return;
    if(!empty($_POST['author_id'])){
        $author=absint($_POST['author_id']);
        if(!user_can($author,'edit_posts'))wp_send_json_error(array('message'=>'请选择有写作权限的作者。'),400);
        $data['post_author']=$author;
    }
    foreach(array('comment_status','ping_status') as $field){
        if(isset($_POST[$field]))$data[$field]='open'===$_POST[$field]?'open':'closed';
    }
    if(!empty($_POST['publish_at'])){
        $raw=sanitize_text_field(wp_unslash($_POST['publish_at']));
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,wp_timezone());
        if(!$date || $date->format('Y-m-d\TH:i')!==$raw) wp_send_json_error(array('message'=>'请检查发布时间。'),400);
        $future=$date->getTimestamp()>time()+59;
        if($post && $post->post_status==='publish' && $future)
            wp_send_json_error(array('message'=>'不能通过修改时间让原文下线。'),400);
        $data['post_date']=$date->format('Y-m-d H:i:s');
        $data['post_date_gmt']=get_gmt_from_date($data['post_date']);
        $data['edit_date']=true;
        if(in_array($want,array('publish','future'),true)) $want=$future?'future':'publish';
    }
}

function ybh_studio_fields($post,$proof){
    $id=$post?$post->ID:0;
    $cover=$proof['cover']??($post?get_post_thumbnail_id($id):0);
    if(current_user_can('upload_files')): ?>
    <section class="ybh-fe__field studio-cover"><label><?php ybh_e('文章封面'); ?></label>
    <img id="studio-cover-preview" alt="" <?php if($cover) echo 'src="'.esc_url(wp_get_attachment_image_url($cover,'large')).'"';else echo 'hidden'; ?>>
    <input id="studio-cover" type="hidden" value="<?php echo (int)$cover; ?>">
    <button type="button" id="studio-pick" class="ybh-fe__btn"><?php ybh_e('选择封面'); ?></button>
    <button type="button" id="studio-remove" class="ybh-fe__btn ghost" <?php if(!$cover) echo 'hidden'; ?>><?php ybh_e('移除封面'); ?></button></section>
    <?php endif;
    if(isset($proof['base']) && ybh_article_version($post)!==$proof['base']): ?>
    <label class="ybh-fe__notice"><input type="checkbox" id="studio-rebase"> 我已查看更新后的原文，并完成合并</label>
    <?php endif;
    if(!ybh_review_allowed($id))return; ?>
    <details class="studio-more"><summary><?php ybh_e('作者与发布设置'); ?></summary>
    <label><?php ybh_e('作者'); ?><select id="studio-author"><?php
        $current=$post?(int)$post->post_author:get_current_user_id();
        foreach(get_users(array('capability'=>'edit_posts','orderby'=>'display_name','fields'=>array('ID','display_name'))) as $u) {
            echo '<option value="'.(int)$u->ID.'" '.selected($current,$u->ID,false).'>'.esc_html($u->display_name).'</option>';
        } ?></select></label>
    <label> <?php ybh_e('发布时间'); ?> · <?php echo esc_html(wp_timezone_string()); ?><input type="datetime-local" id="studio-date" value="<?php echo $post && $post->post_date_gmt!=='0000-00-00 00:00:00' ? esc_attr(str_replace(' ','T',substr($post->post_date,0,16))) : ''; ?>"></label>
    <label><input type="checkbox" id="studio-comments" <?php checked('open',$post?$post->comment_status:get_default_comment_status('post')); ?>> <?php ybh_e('允许评论'); ?></label>
    <label><input type="checkbox" id="studio-pings" <?php checked('open',$post?$post->ping_status:get_default_comment_status('post','pingback')); ?>> <?php ybh_e('允许引用通告'); ?></label>
    </details><details class="studio-more" id="studio-history" <?php if(!$id)echo 'hidden'; ?>><summary><?php ybh_e('版本历史'); ?></summary>
    <p>可载入最近 25 个版本的标题和正文，手动保存后生效。</p><div></div></details>
    <?php
}
