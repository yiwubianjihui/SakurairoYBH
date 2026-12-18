<?php
/** A small, opt-in playlist of the publisher's own recordings. */
defined('ABSPATH') || exit;
function ybh_listening_tracks() {
    $tracks=get_option('ybh_listening_tracks',array());
    return is_array($tracks)?$tracks:array();
}

function ybh_parse_tracks($text) {
    $tracks=array();
    foreach (preg_split('/\R/',trim((string)$text)) as $line) {
        if (!trim($line)) continue;
        $fields=array_map('trim',explode('|',$line,3));
        if (count($fields)!==3 || !strlen($fields[0]) || count($tracks)>=80) return false;
        list($title,$artist,$src)=$fields;
        $url=esc_url_raw($src,array('https'));
        $parts=wp_parse_url($url);
        if (!$url || empty($parts['host']) || ($parts['scheme']??'')!=='https' || isset($parts['user']) || isset($parts['pass'])) return false;
        $id=substr(hash('sha256',$url),0,16);
        $tracks[$id]=array('id'=>$id,'title'=>sanitize_text_field($title),'artist'=>sanitize_text_field($artist),'src'=>$url);
    }
    return array_values($tracks);
}

add_action('admin_menu',function(){
    add_theme_page('站内音乐','站内音乐','manage_options','ybh-listening',function(){
        if (!current_user_can('manage_options')) return;
        $lines=array();
        foreach(ybh_listening_tracks() as $item) $lines[]=implode(' | ',array($item['title'],$item['artist'],$item['src']));
        $value=implode("\n",$lines);
        echo '<div class="wrap"><h1>站内音乐</h1>';
        if (isset($_POST['ybh_tracks'])) {
            check_admin_referer('ybh-listening');
            $value=wp_unslash((string)$_POST['ybh_tracks']);
            $tracks=ybh_parse_tracks($value);
            if ($tracks===false) echo '<div class="notice notice-error"><p>请检查曲名、字段分隔符、HTTPS 链接和行数。原歌单保留。</p></div>';
            else {
                update_option('ybh_listening_tracks',$tracks,false);
                echo '<div class="notice notice-success"><p>已保存 '.count($tracks).' 首。</p></div>';
            }
        }
        echo '<p>每行一首，最多 80 首。按「曲名 | 演奏者 | HTTPS 音频直链」填写。只添加获得授权的公开音频，链接对访客可见。</p>';
        echo '<p>有歌单时启用迷你播放器，首次播放由访客主动点击。清空并保存即可回到原主题的播放器设置。</p><form method="post">';
        wp_nonce_field('ybh-listening');
        echo '<label for="ybh-tracks">歌单</label><textarea id="ybh-tracks" rows="12" name="ybh_tracks" class="large-text code">'.esc_textarea($value).'</textarea>';
        submit_button('保存歌单');
        echo '</form></div>';
    });
});
add_action('wp_enqueue_scripts',function(){
    $tracks=ybh_listening_tracks();
    if (!$tracks || is_feed()) return;
    wp_enqueue_style('ybh-listening',get_template_directory_uri().'/css/ybh-listening.css',array(),ybh_asset_ver('css/ybh-listening.css'));
    wp_enqueue_script('ybh-queue-model',get_template_directory_uri().'/js/ybh-queue-model.js',array(),ybh_asset_ver('js/ybh-queue-model.js'),true);
    wp_enqueue_script('ybh-playback-model',get_template_directory_uri().'/js/ybh-playback-model.js',array(),ybh_asset_ver('js/ybh-playback-model.js'),true);
    wp_enqueue_script('ybh-listening',get_template_directory_uri().'/js/ybh-listening.js',array('ybh-queue-model','ybh-playback-model'),ybh_asset_ver('js/ybh-listening.js'),true);
    $words=array();
    foreach(array('站内音乐','播放','暂停','上一首','下一首','折叠','播放进度','静音','音量','歌单','顺序播放','随机播放',
        '重试','载入中…','浏览器阻止了播放，请允许后重试。','网络中断，请检查连接后重试。','音频解码失败，请重试或换一首。','音源不可用或格式不受支持，请换一首。',
        '暂时无法播放，请重试或切换曲目。') as $key) $words[$key]=ybh_t($key);
    wp_localize_script('ybh-listening','YBH_Listening',array('tracks'=>$tracks,'mode'=>iro_opt('aplayer_order','list'),'labels'=>$words));
},35);
