<?php
/** Private per-recipient notifications. Keep IDs only, resolve current titles and access on read. */
defined('ABSPATH') || exit;

function ybh_inbox_table() {
    global $wpdb;
    return $wpdb->prefix.'ybh_notices';
}

function ybh_inbox_ready() {
    global $wpdb;
    static $checked = array();
    $table = ybh_inbox_table();
    if (isset($checked[$table])) return $checked[$table];
    if ('1' === get_option('ybh_inbox_schema')) return $checked[$table] = true;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE $table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        recipient bigint(20) unsigned NOT NULL,
        event_key char(64) NOT NULL,
        kind varchar(24) NOT NULL,
        post_id bigint(20) unsigned NOT NULL,
        comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
        seen tinyint(1) NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY recipient_event (recipient,event_key),
        KEY recipient_page (recipient,id),
        KEY recipient_seen (recipient,seen),
        KEY by_comment (comment_id),
        KEY by_post (post_id)
    ) ".$wpdb->get_charset_collate().";");
    $ok = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    if ($ok) update_option('ybh_inbox_schema','1',true);
    return $checked[$table] = $ok;
}

function ybh_inbox_emit($uid, $kind, $post, $event, $comment_id = 0) {
    global $wpdb;
    $uid = (int)$uid;
    if (!$uid || !$post || !get_userdata($uid) || !ybh_inbox_ready()) return false;
    $table = ybh_inbox_table();
    $key = hash('sha256',$post->ID.'|'.$event);
    if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE recipient=%d AND event_key=%s",$uid,$key))) return false;
    // Concurrent deliveries are also covered by the unique key.
    $ok = $wpdb->insert($table,array('recipient'=>$uid, 'event_key'=>$key, 'kind'=>$kind,
        'post_id'=>$post->ID, 'comment_id'=>$comment_id, 'created_at'=>current_time('mysql',true)));
    if ($ok && in_array($kind,array('return','approve','scheduled','proof_returned','proof_approved'),true)) {
        do_action('ybh_review_delivery',$uid,$kind,$post);
    }
    return (bool)$ok;
}

// Feedback messages contain only a ticket number. Load replies exclusively on the owner's page.
function ybh_feedback_visible_to($post,$uid) {
    return $uid>0 && $post instanceof WP_Post && $post->post_type==='ybh_feedback'
        && in_array($post->post_status,array('pending','draft','private','publish'),true)
        && (int)$post->post_author===$uid && (int)get_post_meta($post->ID,'_ybh_fb_owner',true)===$uid;
}
function ybh_inbox_feedback_reply($id) {
    global $wpdb;
    $post=get_post($id);
    $uid=(int)get_post_meta($id,'_ybh_fb_owner',true);
    $reply=(string)get_post_meta($id,'_ybh_fb_answer',true);
    if (!ybh_feedback_visible_to($post,$uid) || $reply==='') {
        ybh_inbox_remove('post_id',$id);
        return;
    }
    if ($uid===get_current_user_id()) return;
    if (ybh_inbox_emit($uid,'feedback',$post,'feedback:'.hash('sha256',$reply))) {
        // Keep only the newest alert. The id bound protects a later concurrent reply.
        $last=(int)$wpdb->insert_id;
        $table=ybh_inbox_table();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE post_id=%d AND kind='feedback' AND id<%d",$id,$last));
    }
}
add_action('trashed_post',function($id){
    if (get_post_type($id)==='ybh_feedback') ybh_inbox_remove('post_id',$id);
});
add_action('deleted_post_meta',function($meta_ids,$id,$key){
    if (in_array($key,array('_ybh_fb_owner','_ybh_fb_answer'),true) && get_post_type($id)==='ybh_feedback') {
        ybh_inbox_remove('post_id',$id);
    }
},10,3);

function ybh_inbox_comment($id,$comment=null) {
    $c = get_comment($id);
    if (!$c || '1' !== (string)$c->comment_approved || !in_array($c->comment_type,array('','comment'),true)) return;
    if (isset($_POST['is-private']) || get_comment_meta($id,'_private',true)) return;
    $post = get_post($c->comment_post_ID);
    if (!$post || $post->post_type !== 'post' || !is_post_publicly_viewable($post) || $post->post_password) return;
    $parent = $c->comment_parent ? get_comment($c->comment_parent) : null;
    if ($parent && get_comment_meta($parent->comment_ID,'_private',true)) return;
    $to = array((int)$post->post_author=>'comment');
    if ($parent && $parent->comment_post_ID == $post->ID && $parent->user_id && '1' === (string)$parent->comment_approved) {
        $to[(int)$parent->user_id] = 'reply';
    }
    unset($to[0],$to[(int)$c->user_id]);
    foreach ($to as $uid=>$kind) ybh_inbox_emit($uid,$kind,$post,'comment:'.$id,$id);
}

function ybh_inbox_remove($column,$id) {
    global $wpdb;
    if (get_option('ybh_inbox_schema') === '1' && in_array($column,array('post_id','recipient','comment_id'),true)) {
        $wpdb->delete(ybh_inbox_table(),array($column=>(int)$id));
    }
}
add_action('wp_insert_comment','ybh_inbox_comment',20,2);
add_action('transition_comment_status',function($to,$from,$c) {
    if ($to === 'approved') ybh_inbox_comment($c->comment_ID);
    else ybh_inbox_remove('comment_id',$c->comment_ID);
},20,3);
function ybh_inbox_hide_private($meta_id,$id,$key,$value) {
    if ($key==='_private' && $value) ybh_inbox_remove('comment_id',$id);
}
add_action('added_comment_meta','ybh_inbox_hide_private',10,4);
add_action('updated_comment_meta','ybh_inbox_hide_private',10,4);
add_action('deleted_comment',function($id){ybh_inbox_remove('comment_id',$id);});
add_action('deleted_user',function($id){ybh_inbox_remove('recipient',$id);});
add_action('deleted_post',function($id){ybh_inbox_remove('post_id',$id);});

add_action('transition_post_status',function($to,$from,$post) {
    if ($post->post_type !== 'post' || $to === $from || wp_is_post_revision($post->ID)) return;
    if ($to==='pending') {
        update_post_meta($post->ID,'_ybh_pending_round',wp_generate_uuid4());
    } elseif ($from==='pending' && in_array($to,array('draft','publish','future'),true)) {
        // A contributor resaving a draft is not an editorial decision.
        if (get_current_user_id()==(int)$post->post_author || !ybh_review_allowed($post->ID)) return;
        $round=get_post_meta($post->ID,'_ybh_pending_round',true) ?: 'initial';
        ybh_inbox_emit($post->post_author,$to==='draft'?'return':($to==='future'?'scheduled':'approve'),$post,'post:'.$round);
    } elseif ($to==='trash') {
        ybh_inbox_remove('post_id',$post->ID);
    }
},20,3);
add_action('ybh_proof_decided',function($post,$proof){
    if ((int)$post->post_author!==(int)$proof['author']) return;
    ybh_inbox_emit($proof['author'],'proof_'.$proof['state'],$post,'proof:'.$proof['token']);
},10,2);

function ybh_inbox_text($kind) {
    return array('comment'=>'有人评论了你的文章。','reply'=>'有人回复了你的评论。',
        'approve'=>'你的投稿已通过审核。','return'=>'你的投稿已退回，请查看原因。',
        'scheduled'=>'已安排定时发布','proof_approved'=>'改稿已通过审核，原文已更新。',
        'proof_returned'=>'改稿已退回，原文仍在线。')[$kind] ?? '稿件状态已更新';
}

function ybh_inbox_item($row,$uid) {
    $post = get_post((int)$row->post_id);
    if ($row->kind==='feedback') {
        $ok=ybh_feedback_visible_to($post,$uid) && (string)get_post_meta($post->ID,'_ybh_fb_answer',true)!=='';
        $url=ybh_profile_tab_url('feedback');
        if ($ok) $url=add_query_arg('fb_item',$post->ID,$url).'#ybh-feedback-'.$post->ID;
        return array('id'=>(string)$row->id,'kind'=>'feedback','title'=>ybh_t('你的反馈有了新回复。'),
            'excerpt'=>$ok ? ybh_t('我的反馈').' #'.$post->ID : ybh_t('内容已不可用'),
            'href'=>wp_make_link_relative($url),'read'=>(bool)$row->seen,
            'createdAt'=>mysql2date('c',$row->created_at.' UTC',false));
    }
    $url = ybh_profile_tab_url('posts');
    $available = $post && $post->post_type==='post' && $post->post_status!=='trash';
    if ($row->comment_id) {
        $c = get_comment((int)$row->comment_id);
        $available = $available && $c && $c->comment_post_ID==$post->ID && '1'===(string)$c->comment_approved
            && is_post_publicly_viewable($post) && !$post->post_password;
        if ($available) $url=get_comment_link($c);
    } else {
        $available = $available && (int)$post->post_author===$uid;
        if ($available && in_array($row->kind,array('proof_returned','return'),true)) $url=ybh_front_editor_url($post->ID);
        elseif ($available && is_post_publicly_viewable($post)) $url=get_permalink($post);
    }
    $href=wp_make_link_relative($url);
    if (substr($href,0,1)!=='/' || substr($href,0,2)==='//' || strpos($href,'\\')!==false) $href='/';
    return array('id'=>(string)$row->id,'kind'=>$row->comment_id?$row->kind:'review',
        'title'=>ybh_t(ybh_inbox_text($row->kind)),
        'excerpt'=>$available ? wp_html_excerpt(wp_strip_all_tags($post->post_title),100,'…') : ybh_t('内容已不可用'),
        'href'=>$href,'read'=>(bool)$row->seen,'createdAt'=>mysql2date('c',$row->created_at.' UTC',false));
}

// Clauses are constants. The recipient predicate is mandatory for every read and update.
function ybh_inbox_filter($filter) {
    switch ($filter) {
        case 'all': return '1=1';
        case 'unread': return 'seen=0';
        case 'discussion': return "kind IN ('comment','reply')";
        case 'review': return "kind IN ('return','approve','scheduled','proof_returned','proof_approved')";
        case 'feedback': return "kind='feedback'";
        default: return null;
    }
}

function ybh_inbox_snapshot($uid,$page=1,$size=10,$filter='all') {
    global $wpdb;
    $where=ybh_inbox_filter($filter);
    if (!$uid || $uid!==get_current_user_id() || !$where || !ybh_inbox_ready()) return null;
    $table=ybh_inbox_table();
    $size=max(1,min(50,(int)$size));
    $page=min(100000,max(1,(int)$page));
    // Keep the global bell count separate from the chosen tab's unread count.
    $counts=$wpdb->get_row($wpdb->prepare(
        "SELECT COUNT(*) AS total, SUM(CASE WHEN $where THEN 1 ELSE 0 END) AS matching,
                (SELECT MAX(id) FROM $table WHERE recipient=%d) AS newest
         FROM $table WHERE recipient=%d AND seen=0",$uid,$uid));
    if (!$counts) return null;
    $read_page=function($n)use($wpdb,$table,$uid,$counts,$size,$where){
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE recipient=%d AND id<=%d AND $where ORDER BY id DESC LIMIT %d OFFSET %d",
            $uid,(int)$counts->newest,$size+1,($n-1)*$size));
    };
    $rows=$read_page($page);
    if ($rows===array() && $page>1) {
        // The last item of the last page can disappear when marked as read.
        $page=1;
        $rows=$read_page($page);
    }
    if (!is_array($rows)) return null;
    return array('revision'=>(int)floor(microtime(true)*1000000),'unread'=>(int)$counts->total,
        'scopeUnread'=>(int)$counts->matching,'filter'=>$filter,'through'=>(string)($counts->newest??0),
        'more'=>count($rows)>$size,'page'=>$page,
        'items'=>array_map(function($row)use($uid){return ybh_inbox_item($row,$uid);},array_slice($rows,0,$size)));
}

function ybh_inbox_mark($uid,$id,$all=false,$filter='all') {
    global $wpdb;
    $where=ybh_inbox_filter($filter);
    if (!$uid || $uid!==get_current_user_id() || !$where || !ybh_inbox_ready() || $id<1) return false;
    $table=ybh_inbox_table();
    $cmp=$all?'<=':'=';
    return $wpdb->query($wpdb->prepare(
        "UPDATE $table SET seen=1 WHERE recipient=%d AND id $cmp %d AND seen=0 AND $where",$uid,$id))!==false;
}

add_action('wp_ajax_ybh_inbox',function(){
    global $wpdb;
    $uid=get_current_user_id();
    if (!$uid || $_SERVER['REQUEST_METHOD']!=='POST' || !check_ajax_referer('ybh_inbox','nonce',false)) wp_send_json_error(null,403);
    $op=$_POST['op']??'list';
    $filter=$_POST['filter']??'all';
    $page=min(100000,max(1,(int)($_POST['page']??1)));
    if (!is_string($filter) || !ybh_inbox_filter($filter) || !in_array($op,array('list','read','all','count'),true)) wp_send_json_error(null,400);
    nocache_headers();
    if ($op==='count') {
        if(!ybh_inbox_ready()) wp_send_json_error(null,503);
        $count=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.ybh_inbox_table().' WHERE recipient=%d AND seen=0',$uid));
        if($count===null) wp_send_json_error(null,503);
        wp_send_json_success(array('unread'=>(int)$count));
    }
    if ($op!=='list') {
        $id=$_POST['id']??'';
        if (!is_string($id) || !ctype_digit($id) || (string)(int)$id!==$id || !ybh_inbox_mark($uid,(int)$id,$op==='all',$filter)) wp_send_json_error(null,400);
    }
    $state=ybh_inbox_snapshot($uid,$page,10,$filter);
    if (!$state) wp_send_json_error(null,503);
    // Pages still running the 1.4.2 validator accept three envelope types only.
    if (($_POST['schema']??'')!=='2') {
        foreach ($state['items'] as &$item) {
            if ($item['kind']==='feedback') $item['kind']='review';
        }
        unset($item);
    }
    wp_send_json_success($state);
});

add_filter('ybh_profile_tabs',function($tabs){
    $tabs['inbox']=array('label'=>ybh_t('站内消息'),'icon'=>'fa-solid fa-bell');
    return $tabs;
});
function ybh_inbox_trigger($mobile=false) {
    if (!is_user_logged_in()) return '';
    $label=esc_html(ybh_t('站内消息'));
    return '<a data-no-pjax data-inbox-toggle class="ybh-bell '.($mobile?'ybh-bell-mobile':'ybh-topbtn').'" href="'.
        esc_url(ybh_profile_tab_url('inbox')).'" aria-label="'.$label.'" aria-expanded="false">'.
        '<svg width="21" height="21" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-width="1.8" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 6-2.5 6-2.5 8h17C20.5 15 18 15 18 9ZM10 20q2 3 4 0" stroke-linecap="round" stroke-linejoin="round"/></svg>'.
        ($mobile?$label:'').'<b hidden></b></a>';
}
add_action('wp_enqueue_scripts',function(){
    if (!is_user_logged_in()) return;
    wp_enqueue_style('ybh-inbox',get_template_directory_uri().'/css/ybh-inbox.css',array(),ybh_asset_ver('css/ybh-inbox.css'));
    wp_enqueue_script('ybh-inbox-model',get_template_directory_uri().'/js/ybh-inbox-model.js',array(),ybh_asset_ver('js/ybh-inbox-model.js'),true);
    wp_enqueue_script('ybh-inbox',get_template_directory_uri().'/js/ybh-inbox.js',array('ybh-inbox-model'),ybh_asset_ver('js/ybh-inbox.js'),true);
    $labels=array();
    foreach (array('站内消息','全部标为已读','暂无消息','查看全部消息','消息加载失败，请重试。','标记失败，请重试。',
        '全部','评论与回复','稿件审核','反馈回复','标为已读','本类标为已读','暂无未读消息','刷新消息',
        '今天','昨天','更早','未读','已读','重试','关闭','上一页','下一页','载入中…','未读消息数：%d') as $key) $labels[$key]=ybh_t($key);
    wp_localize_script('ybh-inbox','YBH_Inbox',array('url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('ybh_inbox'),
        'all'=>ybh_profile_tab_url('inbox'),'labels'=>$labels));
},26);
