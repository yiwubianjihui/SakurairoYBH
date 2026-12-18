<?php
/** A private working copy of an author's live article. Never expose it in public post data. */
defined('ABSPATH') || exit;

const YBH_PROOF_KEY = '_ybh_proof_v1';

function ybh_proof_live($post) {
    return $post instanceof WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status;
}

function ybh_proof_author($post) {
    return ybh_proof_live($post) && (int) $post->post_author === get_current_user_id()
        && !current_user_can('publish_posts') && current_user_can('edit_post', $post->ID);
}

function ybh_review_allowed($id = 0) {
    return current_user_can('publish_posts') && current_user_can('edit_others_posts')
        && (!$id || current_user_can('edit_post', $id));
}

function ybh_proof_read($id) {
    $item = get_post_meta($id, YBH_PROOF_KEY, true);
    return is_array($item) ? $item : array();
}

function ybh_article_version($post) {
    if (!$post) return '';
    $id = $post->ID;
    return hash('sha256', serialize(array(
        $post->post_author, $post->post_date_gmt, $post->post_status, $post->post_modified_gmt,
        $post->post_title, $post->post_content, $post->comment_status, $post->ping_status,
        wp_get_post_categories($id), wp_get_post_tags($id, array('fields'=>'ids')),
        get_post_thumbnail_id($id), ybh_submission_format($id), ybh_submission_audio_id($id),
        ybh_submission_drawing_id($id), ybh_post_language($id),
    )));
}

function ybh_proof_version($post) {
    if (!$post) return '';
    $p = ybh_proof_author($post) ? ybh_proof_read($post->ID) : array();
    return ybh_article_version($post) . '.' . ($p['token'] ?? '');
}

function ybh_proof_error($message, $status = 409) {
    return new WP_Error('ybh_proof_error', ybh_t($message), array('status'=>$status));
}

function ybh_proof_label($state) {
    return array('draft'=>'改稿草稿', 'pending'=>'改稿待审', 'returned'=>'改稿已退回',
        'approved'=>'改稿已通过', 'reviewing'=>'正在审核')[$state] ?? '';
}

/** Input is unslashed. Retain submitted fields that old clients do not know about. */
function ybh_proof_save($post, $input, $state) {
    if (!ybh_proof_author($post)) return ybh_proof_error('没有改稿权限。', 403);
    $id = $post->ID;
    $old = ybh_proof_read($id);
    $base = ybh_article_version($post);
    if (isset($input['version']) && $input['version'] !== ybh_proof_version($post)) {
        return ybh_proof_error('稿件已发生变化，请保留当前内容并重新载入。');
    }
    if ($old && ((int)$old['author'] !== get_current_user_id() || 'reviewing' === $old['state'])) {
        return ybh_proof_error('改稿正在处理，暂时不能覆盖。');
    }
    $before = ($old['state'] ?? '') === 'approved' ? array() : $old;
    if ($before && $before['base'] !== $base && empty($input['rebase'])) {
        return ybh_proof_error('原文已更新，请对照当前原文后确认合并。');
    }
    $p = array_merge(array('title'=>$post->post_title, 'content'=>$post->post_content,
        'format'=>ybh_submission_format($id), 'audio'=>ybh_submission_audio_id($id),
        'drawing'=>ybh_submission_drawing_id($id)), $before);
    if (isset($input['title'])) $p['title'] = sanitize_text_field($input['title']);
    if (isset($input['content'])) $p['content'] = wp_kses_post($input['content']);
    if (isset($input['tags']) && current_user_can(get_taxonomy('post_tag')->cap->assign_terms)) {
        $p['tags'] = array_values(array_filter(array_map('sanitize_text_field',
            preg_split('~[,，、;；]+~u', (string)$input['tags']))));
    }
    if (isset($input['lang'])) $p['lang'] = sanitize_text_field($input['lang']);
    if (isset($input['format'])) {
        $p['format'] = sanitize_key($input['format']);
        if (!in_array($p['format'], array('text','music','drawing'), true)) return ybh_proof_error('投稿形式无效。', 400);
    }
    foreach (array('audio'=>'music','drawing'=>'drawing','cover'=>'cover') as $field=>$format) {
        if ('cover' !== $field && $p['format'] !== $format) {
            $p[$field] = 0;
            continue;
        }
        if ('cover' === $field && !isset($input['cover'])) continue;
        $media = absint($input[$field] ?? $p[$field] ?? 0);
        if ('cover' !== $field || $media) {
            $valid = ybh_submission_check_media($media, 'audio' === $field ? 'audio' : 'image');
            if (is_wp_error($valid)) return $valid;
        }
        $p[$field] = $media;
    }
    if ('' === trim($p['title'].$p['content']) && 'text' === $p['format']) return ybh_proof_error('稿件不能为空。', 400);
    $p['state'] = 'draft' === $state ? 'draft' : 'pending';
    $p['author'] = get_current_user_id();
    $p['reason'] = '';
    $p['base'] = $base;
    $p['token'] = wp_generate_uuid4();
    $p['updated'] = current_time('mysql');
    $ok = $old ? update_post_meta($id, YBH_PROOF_KEY, wp_slash($p), $old)
               : add_post_meta($id, YBH_PROOF_KEY, wp_slash($p), true);
    if (!$ok) return ybh_proof_error('另一个窗口已保存此稿，请重新核对。');
    return $p;
}

function ybh_proof_review($id, $token, $decision, $reason) {
    $post = get_post($id);
    if (!ybh_proof_live($post) || !ybh_review_allowed($id)) return ybh_proof_error('无法审核这篇文章。',403);
    $p = ybh_proof_read($id);
    if (!$p || $p['state'] !== 'pending' || !hash_equals($p['token'], $token)) return ybh_proof_error('改稿已更新或处理过，请刷新。');
    $next = $p;
    $next['token'] = wp_generate_uuid4();
    $next['updated'] = current_time('mysql');
    $next['reviewer'] = get_current_user_id();
    if ((int)$p['author'] === get_current_user_id()) return ybh_proof_error('不能审核自己的改稿。',403);
    if ('return' === $decision) {
        $reason = mb_substr(sanitize_textarea_field($reason),0,1000);
        if (trim($reason) === '') return ybh_proof_error('请填写退回原因。',400);
        $next['state'] = 'returned';
        $next['reason'] = $reason;
        if (!update_post_meta($id,YBH_PROOF_KEY,wp_slash($next),$p)) return ybh_proof_error('稿件已更改。');
        do_action('ybh_proof_decided',$post,$next);
        return true;
    }
    if ('approve' !== $decision || $p['base'] !== ybh_article_version($post) || (int)$post->post_author !== $p['author']) {
        return ybh_proof_error('原文有变化，请退回作者核对后再提交。');
    }
    foreach (array('audio','drawing','cover') as $field) {
        if (empty($p[$field])) continue;
        $media = ybh_submission_check_media($p[$field], 'audio' === $field ? 'audio' : 'image');
        if (is_wp_error($media)) return $media;
    }
    $next['state'] = 'reviewing';
    if (!update_post_meta($id, YBH_PROOF_KEY, wp_slash($next), $p)) return ybh_proof_error('已有其他人处理此稿。');
    $result = wp_update_post(wp_slash(array('ID'=>$id,'post_title'=>$p['title'],'post_content'=>$p['content'])), true);
    if (is_wp_error($result)) {
        update_post_meta($id, YBH_PROOF_KEY, wp_slash($p), $next);
        return $result;
    }
    if (isset($p['tags'])) wp_set_post_tags($id, $p['tags']);
    if (isset($p['lang'])) ybh_post_language_save($id,$p['lang']);
    ybh_submission_apply($id,$p['format'],$p['audio'],$p['drawing']);
    if (isset($p['cover'])) ybh_studio_set_cover($id,$p['cover']);
    $receipt = array_intersect_key($next, array_flip(array('updated','token','reviewer','author')));
    $receipt['state'] = 'approved';
    if (!update_post_meta($id, YBH_PROOF_KEY, $receipt, $next)) return ybh_proof_error('原文已更新，请刷新后核对审核记录。');
    do_action('ybh_proof_decided',get_post($id),$receipt);
    do_action('ybh_front_saved',$id,get_post($id),false);
    return true;
}

/** Old Android builds update /wp/v2/posts/:id, including the pending status.
 * Stop before the core controller writes the title, terms, attachment or meta. */
add_filter('rest_dispatch_request', function($response,$request,$route) {
    if (null !== $response || !in_array($request->get_method(),array('POST','PUT','PATCH'),true)
        || !preg_match('~^/wp/v2/posts/(\d+)/?$~D',$request->get_route(),$m)) return $response;
    $post = get_post((int)$m[1]);
    if (!ybh_proof_author($post)) return $response;
    $in = array();
    foreach (array('title','content') as $key) {
        $v = $request->get_param($key);
        if (is_array($v)) $v=$v['raw'] ?? null;
        if (is_string($v)) $in[$key]=$v;
    }
    $meta = (array)$request->get_param('meta');
    foreach (array(YBH_SUB_FORMAT_META=>'format',YBH_SUB_AUDIO_META=>'audio',YBH_SUB_DRAW_META=>'drawing') as $key=>$to) {
        if (isset($meta[$key])) $in[$to]=$meta[$key];
    }
    if (isset($request['featured_media'])) $in['cover']=$request['featured_media'];
    if (isset($request['ybh_version'])) $in['version']=(string)$request['ybh_version'];
    if (!empty($request['ybh_rebase']) && isset($in['version'])) $in['rebase']=true;
    $item=ybh_proof_save($post,$in,$request->get_param('status'));
    if (is_wp_error($item)) return $item;
    return new WP_REST_Response(array('id'=>$post->ID,'status'=>$item['state'],'link'=>get_permalink($post),
        'ybh_proof'=>$item['state'],'original_status'=>'publish','ybh_version'=>ybh_proof_version($post)),200,array('Cache-Control'=>'private, no-store'));
},10,3);

add_action('rest_api_init',function(){
    register_rest_route('ybh/v1','/proofs', array(
        'methods'=>'GET',
        'permission_callback'=>function(){return current_user_can('edit_posts');},
        'callback'=>function($request){
            $id=absint($request->get_param('post'));
            $q=array('post_type'=>'post','post_status'=>'publish','author'=>get_current_user_id(),'numberposts'=>-1);
            if ($id) $q['p']=$id;
            else $q['meta_key']=YBH_PROOF_KEY;
            $rows=array();
            foreach(get_posts($q) as $post){
                if (!ybh_proof_author($post)) continue;
                $p=ybh_proof_read($post->ID);
                if ($p && $p['author']!==get_current_user_id()) continue;
                $row=array('id'=>$post->ID,'state'=>$p['state']??'','reason'=>$p['reason']??'',
                    'title'=>$p['title']??$post->post_title,'updated'=>$p['updated']??'');
                if ($id) {
                    $row['version']=ybh_proof_version($post);
                    $row['conflict']=isset($p['base']) && $p['base']!==ybh_article_version($post);
                    if (isset($p['content'])) {
                        $row['content']=$p['content']; $row['format']=$p['format'];
                        foreach (array('drawing','audio') as $kind) {
                            $row[$kind.'_id']=(int)$p[$kind];
                            $row[$kind.'_url']=$p[$kind]?wp_get_attachment_url($p[$kind]):'';
                            $row[$kind.'_title']=$p[$kind]?get_the_title($p[$kind]):'';
                        }
                    }
                }
                $rows[]=$row;
            }
            return new WP_REST_Response($rows,200,array('Cache-Control'=>'private, no-store'));
        },
    ));
});

function ybh_review_url() {
    return add_query_arg('review',1,ybh_front_editor_url());
}
add_action('admin_menu',function(){
    if (ybh_review_allowed()) add_submenu_page('edit.php','审核队列','审核队列','edit_others_posts','ybh-proofs',function(){
        echo '<div class="wrap"><h1>'.esc_html(ybh_t('改稿审核')).'</h1><a href="'.esc_url(ybh_review_url()).'">进入审核队列</a></div>';
    });
});
add_action('admin_init',function(){
    global $pagenow;
    if ('edit.php' === $pagenow && ($_GET['page']??'')==='ybh-proofs' && ybh_review_allowed()) {
        wp_safe_redirect(ybh_review_url());exit;
    }
    if ('post.php' === $pagenow && isset($_GET['post']) && 'GET' === $_SERVER['REQUEST_METHOD']
        && ($_GET['action']??'edit')==='edit' && ybh_proof_author(get_post(absint($_GET['post'])))) {
        wp_safe_redirect(ybh_front_editor_url(absint($_GET['post'])));exit;
    }
});
add_action('admin_post_ybh_review',function(){
    $id=absint($_POST['article']??0);
    check_admin_referer('ybh_review_'.$id);
    $result=ybh_proof_review($id,sanitize_text_field(wp_unslash($_POST['token']??'')),
        sanitize_key($_POST['decision']??''),wp_unslash($_POST['reason']??''));
    if(is_wp_error($result)) wp_die(esc_html($result->get_error_message()),esc_html(ybh_t('改稿审核')),array('response'=>409,'back_link'=>true));
    wp_safe_redirect(add_query_arg('done',1,ybh_review_url()));exit;
});

function ybh_submission_return($id,$version,$reason) {
    $post=get_post($id);
    if (!$post || $post->post_type!=='post' || $post->post_status!=='pending' || !ybh_review_allowed($id)
        || (int)$post->post_author===get_current_user_id()) return ybh_proof_error('当前稿件不能退回。',403);
    $reason=mb_substr(sanitize_textarea_field($reason),0,1000);
    if (trim($reason)==='') return ybh_proof_error('请填写退回原因。',400);
    if (!hash_equals(ybh_article_version($post),$version)) return ybh_proof_error('稿件已更新，请刷新后重新核对。');
    $result=wp_update_post(array('ID'=>$id,'post_status'=>'draft'),true);
    if (is_wp_error($result)) return $result;
    update_post_meta($id,'_ybh_submission_return',wp_slash(array('author'=>(int)$post->post_author,'reason'=>$reason)));
    return true;
}

function ybh_submission_reason($post) {
    if (!$post || $post->post_status!=='draft' || !current_user_can('edit_post',$post->ID)) return '';
    $note=get_post_meta($post->ID,'_ybh_submission_return',true);
    return is_array($note) && ($note['author']??0)==(int)$post->post_author ? (string)$note['reason'] : '';
}
add_action('transition_post_status',function($to,$from,$post){
    if ($post->post_type==='post' && $from==='draft' && $to!=='draft') delete_post_meta($post->ID,'_ybh_submission_return');
},10,3);
add_action('admin_post_ybh_return_submission',function(){
    $id=absint($_POST['article']??0);
    check_admin_referer('ybh_return_submission_'.$id);
    $result=ybh_submission_return($id,sanitize_text_field(wp_unslash($_POST['version']??'')),
        wp_unslash($_POST['reason']??''));
    if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()),esc_html(ybh_t('审核队列')),array('response'=>409,'back_link'=>true));
    wp_safe_redirect(add_query_arg('done',1,ybh_review_url()));exit;
});

function ybh_first_reviews() {
    if (!ybh_review_allowed()) return;
    $page=min(100000,max(1,(int)($_GET['review_page']??1)));
    $pending=get_posts(array('post_type'=>'post','post_status'=>'pending','numberposts'=>11,'offset'=>10*($page-1),'orderby'=>'date','order'=>'ASC'));
    if (!$pending && $page===1) return;
    echo '<h2>'.esc_html(ybh_t('待审核')).'</h2>';
    foreach (array_slice($pending,0,10) as $post) {
        $id=$post->ID;
        if (!ybh_review_allowed($id)) continue; ?>
        <article>
        <small><?php echo esc_html('#'.$id.' · '.get_the_author_meta('display_name',$post->post_author)); ?></small>
        <h2><?php echo esc_html($post->post_title ?: ybh_t('无标题')); ?></h2>
        <p><?php echo esc_html(wp_html_excerpt(wp_strip_all_tags($post->post_content),180,'…')); ?></p>
        <a class="ybh-fe__btn primary" data-no-pjax href="<?php echo esc_url(ybh_front_editor_url($id)); ?>"><?php ybh_e('阅读全文并审核'); ?> →</a>
        <?php if ((int)$post->post_author!==get_current_user_id()): ?>
        <details><summary><?php ybh_e('退回修改'); ?></summary>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('ybh_return_submission_'.$id); ?>
        <input type="hidden" name="action" value="ybh_return_submission">
        <input type="hidden" name="article" value="<?php echo (int)$id; ?>">
        <input type="hidden" name="version" value="<?php echo esc_attr(ybh_article_version($post)); ?>">
        <label><?php ybh_e('退回原因'); ?><textarea name="reason" rows="3" maxlength="1000" required></textarea></label>
        <button class="ybh-fe__btn" type="submit"><?php ybh_e('退回修改'); ?></button>
        </form></details><?php endif; ?>
        </article>
    <?php }
    if ($page>1) echo '<a href="'.esc_url(add_query_arg('review_page',$page-1,ybh_review_url())).'">'.esc_html(ybh_t('上一页')).'</a> ';
    if (count($pending)>10) echo '<a href="'.esc_url(add_query_arg('review_page',$page+1,ybh_review_url())).'">'.esc_html(ybh_t('下一页')).'</a>';
}

function ybh_review_panel() {
    if(!ybh_review_allowed()) return '<div class="ybh-fe-gate">' . esc_html(ybh_t('当前账号没有审核权限。')) . '</div>';
    require_once ABSPATH.'wp-admin/includes/misc.php';
    $posts=get_posts(array('post_type'=>'post','post_status'=>'publish','meta_key'=>YBH_PROOF_KEY,'numberposts'=>-1));
    $total=0;
    ob_start(); ?>
    <div class="ybh-fe studio-review"><header><small>YBH &nbsp; / &nbsp; EDITORIAL</small><h1><?php ybh_e('审核队列'); ?></h1>
    <a href="<?php echo esc_url(ybh_profile_tab_url('posts')); ?>"><?php ybh_e('返回我的文章'); ?></a></header>
    <?php if(isset($_GET['done'])) echo '<p role="status">' . esc_html(ybh_t('已处理，作者可在「我的文章」查看结果。')) . '</p>';
    ybh_first_reviews();
    echo '<h2>'.esc_html(ybh_t('改稿审核')).'</h2>';
    foreach($posts as $post):
        $id=$post->ID; $p=ybh_proof_read($id);
        if(($p['state']??'')!=='pending' || !ybh_review_allowed($id) || (int)$p['author']===get_current_user_id())continue;
        $total++;
        $stale=$p['base']!==ybh_article_version($post);
        ?>
        <article><small><?php echo esc_html(get_the_author_meta('display_name',$p['author']).' · '.$p['updated']); ?></small>
        <h2><?php echo esc_html($p['title']); ?></h2>
        <a href="<?php echo esc_url(get_permalink($post)); ?>" target="_blank" rel="noopener"><?php ybh_e('阅读原文'); ?> ↗</a>
        <div class="studio-compare"><?php echo wp_text_diff($post->post_title."\n".$post->post_content,$p['title']."\n".$p['content'],
            array('title_left'=>esc_html(ybh_t('线上原文')),'title_right'=>esc_html(ybh_t('待审改稿')),'show_split_view'=>true)) ?: '<p>' . esc_html(ybh_t('标题和正文未改动。')) . '</p>'; ?></div>
        <details><summary><?php ybh_e('阅读改稿'); ?></summary><div class="entry-content"><?php echo ybh_studio_render_article($p['content']); ?></div></details>
        <p><?php echo esc_html(ybh_sprintf('形式 · %s　语言 · %s　标签 · %s',
            $p['format'], $p['lang'] ?? ybh_post_language($id),
            implode('、', $p['tags'] ?? wp_get_post_tags($id,array('fields'=>'names'))))); ?></p>
        <?php foreach(array('cover'=>'封面','drawing'=>'绘画作品','audio'=>'音频') as $key=>$label) {
            if(!empty($p[$key]))echo '<a target="_blank" rel="noopener" href="'.esc_url(wp_get_attachment_url($p[$key])).'">'.esc_html(ybh_t($label)).' ↗　</a>';
            elseif ($key==='cover' && isset($p[$key]))ybh_e('移除自定义封面');
        } ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('ybh_review_'.$id); ?>
        <input type="hidden" name="action" value="ybh_review"><input type="hidden" name="article" value="<?php echo (int)$id; ?>">
        <input type="hidden" name="token" value="<?php echo esc_attr($p['token']); ?>">
        <label><?php ybh_e('退回原因'); ?><textarea rows="2" name="reason" required></textarea></label>
        <button type="submit" class="ybh-fe__btn" name="decision" value="return"><?php ybh_e('退回修改'); ?></button>
        <?php if($stale): ybh_e('原文已变化，请退回作者核对。'); else: ?>
        <button type="submit" formnovalidate class="ybh-fe__btn primary" name="decision" value="approve"><?php ybh_e('通过并更新原文'); ?></button><?php endif; ?></form></article>
    <?php endforeach;
    if(!$total) echo '<p>'.esc_html(ybh_t('没有待审的改稿。')).'</p>';
    echo '</div>';
    return ob_get_clean();
}
