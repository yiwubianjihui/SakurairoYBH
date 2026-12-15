<?php
if (!function_exists('render_meta_views')) {
    function render_meta_views() {
        ?><span><i class="fa-regular fa-eye"></i><?= esc_html(get_post_views(get_the_ID())) ?></span><?php
    }
}

// @related inc/post-metadata.php
if (!function_exists('render_article_meta')) {
    function render_article_meta() {
        $article_meta_display_options = iro_opt("article_meta_displays", array("post_views", "comment_count", "category"));
        if (is_array($article_meta_display_options)) {
            $post_id = get_the_ID();
            // 音乐 / 绘画投稿在列表里就能认出来（文字投稿不输出）
            if (function_exists('ybh_submission_badge_html')) {
                echo ybh_submission_badge_html($post_id);
            }
            foreach ($article_meta_display_options as $key) {
                switch ($key) {
                    case "author":
                        render_author_meta();
                        break;
                    case "category":
                        echo get_meta_category_html($post_id);
                        break;
                    case "comment_count":
                        render_meta_comments();
                        break;
                    case "post_views":
                        render_meta_views();
                        break;
                    case "post_words_count":
                        $str = get_meta_words_count($post_id);
                        if ($str) {
                            ?><span><i class="fa-regular fa-pen-to-square"></i><?= esc_html($str) ?></span><?php
                        }
                        break;
                    case "reading_time":
                        $str = get_meta_estimate_reading_time($post_id);
                        if ($str) {
                            ?><span title="<?= esc_attr(__("Estimate Reading Time", "sakurairo")) ?>"><i class="fa-solid fa-hourglass"></i><?= esc_html($str) ?></span><?php
                        }
                    default:
                }
            }
        }
    }
}

if (!function_exists('get_post_cover_html')) {
    function get_post_cover_html() {
        global $post;
        $use_as_thumb = get_post_meta(get_the_ID(), 'use_as_thumb', true); //'true','only',(default)
        $cover_type = ($use_as_thumb == 'true' || $use_as_thumb == 'only') ? get_post_meta(get_the_ID(), 'cover_type', true) : '';
        $cover_html = "";
        switch ($cover_type) {
            case 'hls':
                $video_cover = get_post_meta(get_the_ID(), 'video_cover', true);
                $cover_html = '<video class="hls" poster="' . esc_url(iro_opt('load_out_svg')) . '#lazyload-blur" src="' . esc_url($video_cover) . '" loop muted="true" disablePictureInPicture disableRemotePlayback playsinline>'
                    . __('Your browser does not support HTML5 video.', 'sakurairo')
                    . '</video>';
                break;
            case 'normal':
                $video_cover = get_post_meta(get_the_ID(), 'video_cover', true);
                $cover_html = '<video class="lazyload" poster="' . esc_url(iro_opt('load_out_svg')) . '#lazyload-blur" data-src="' . esc_url($video_cover) . '" autoplay loop muted="true" disablePictureInPicture disableRemotePlayback playsinline>'
                    . __('Your browser does not support HTML5 video.', 'sakurairo')
                    . '</video>';
                break;
            default:
                $post_img = '';
                if (has_post_thumbnail()) {
                    $post_thumbnail_id = get_post_thumbnail_id($post->ID);
                    $large_image_url = wp_get_attachment_image_src($post_thumbnail_id, 'large');
                    if ($large_image_url == false) {
                        $large_image_url = wp_get_attachment_image_src($post_thumbnail_id, 'medium');
                        if ($large_image_url == false) {
                            $large_image_url = wp_get_attachment_image_src($post_thumbnail_id);
                            if ($large_image_url == false) {
                                $post_img = DEFAULT_FEATURE_IMAGE();
                            }
                        }
                    }
                    $post_img = $large_image_url[0] ?? DEFAULT_FEATURE_IMAGE('th');
                } else {
                    $post_img = DEFAULT_FEATURE_IMAGE('th');
                }

                /*
                 * 首屏那几张卡片**不做懒加载**，直接出图。
                 *
                 * 原先全都写成 `class="lazyload" src="<外部 CDN 的占位 SVG>" data-src="<真图>"`
                 * —— 真图要等主题 JS 跑起来、扫到 data-src 才开始下载。对首屏来说这是纯亏：
                 *   · 真图晚一步才开始下，直接拖慢 LCP（最大内容绘制）；
                 *   · 多依赖一次**跨站**请求（占位图在 s.nmxc.ltd）；
                 *   · 关掉 JS 就只剩占位图，卡片一片灰。
                 * 屏幕外的卡片继续懒加载才是划算的（那时省流量 > 早下载）。
                 *
                 * 取 4：桌面两列时首屏能看到两行，手机一列能看到两三条，都覆盖到了。
                 */
                static $ybh_card_seq = 0;
                $ybh_card_seq++;
                if ($ybh_card_seq <= 4) {
                    $cover_html = '<img alt="post_img" src="' . esc_url($post_img) . '"'
                        . ' loading="eager" decoding="async" onerror="imgError(this)"/>';
                } else {
                    $cover_html = '<img alt="post_img" class="lazyload" src="' . esc_url(iro_opt('load_out_svg')) . '#lazyload-blur" data-src="' . esc_url($post_img) . '"/>';
                }
                break;
        }
        return $cover_html;
    }
}

        // Determine post type
        $post_type = get_post_type();

        /*
         * 首页列表卡片的装饰开关（2026-12-10）。
         * 套件样式只在首页 enqueue（inc/ybh/home-fx.php），所以在归档页/搜索页输出这些类
         * 只会留下一堆不生效的垃圾；这里判定一次，非首页走**与改动前逐字相同**的输出路径。
         */
        $ybh_fx_home = function_exists('ybh_home_fx_is_home') && ybh_home_fx_is_home();

        /* 时间标的「现在」（2026-12-11 修 E）：与跑马灯共用 inc/ybh/home-fx.php 的
         * ybh_post_when()。以前这里直接调 poi_time_since()，没有未来/无效日期守卫，
         * 于是同一篇文章列表写「3 小时前」、跑马灯留空。
         * current_time('timestamp') 只是 time()+偏移 的算术，每篇调一次不影响性能。 */
        $ybh_when_now = (int) current_time('timestamp');
        $ybh_when_ts  = (int) strtotime($post->post_date);   // 只给上面的回落分支用

        if ($post_type == 'shuoshuo') {
            // shuoshuo 样式
            $cover_html = get_post_cover_html();
            $emotion = get_post_meta(get_the_ID(), 'emotion', true);
            if (empty($emotion)) {
                $emotion = '\f86d'; // 默认值
            }
            $emotion_color = get_post_meta(get_the_ID(), 'emotion_color', true);
            if (empty($emotion_color)) {
                $emotion_color = iro_opt('theme_skin_matching'); 
            }
            $unique_id = 'shuoshuo-' . get_the_ID();
            ?>
            <article class="shuoshuo-item" id="<?php echo esc_attr($unique_id); ?>">
                <div class="shuoshuo-content-wrapper">
                    <div class="shuoshuo-avatar">
                        <a href="<?php echo esc_url(get_author_posts_url(get_the_author_meta('ID'))); ?>">
                            <img src="<?php echo esc_url(get_avatar_profile_url(get_the_author_meta('ID'))); ?>" class="avatar avatar-48" width="48" height="48" alt="author_avatar">
                        </a>
                        <style>
                            #<?php echo esc_attr($unique_id); ?> .shuoshuo-avatar::after {
                                content: "<?php echo esc_attr($emotion); ?>";
                                font-family:'FontAwesome';
                                position: absolute;
                                bottom: 0;
                                right: -3px;
                                background-color: <?php echo esc_attr($emotion_color); ?>;
                                color: #fff;
                                padding: 3px 6px;
                                border-radius: 30px;
                                font-size: 12px;
                            }
                        </style>
                    </div>
                    <div class="shuoshuo-wrapper">
                        <div class="shuoshuo-meta">
                            <span class="shuoshuo-author-name">
                                <a href="<?php echo esc_url(get_author_posts_url(get_the_author_meta('ID'))); ?>">
                                    <?php the_author(); ?>
                                </a>
                            </span>
                            <span class="shuoshuo-title"><h3><?php the_title(); ?> </h3></span>
                            <div class="shuoshuo-info">
                                <?php if (get_comments_number() > 0) : ?>
                                    <span class="shuoshuo-comments"><i class="fa-regular fa-comment"></i> <?php comments_number('0', '1', '%'); ?> </span>
                                <?php endif; ?>
                                <span class="shuoshuo-date"><i class="fa-regular fa-clock"> </i> <?php the_time('Y-m-d H:i'); ?> </span>
                            </div>
                        </div>
                        <a href="<?php the_permalink(); ?>" class="shuoshuo-content-link">
                            <div class="shuoshuo-content">
                                <?php the_content(); ?>
                            </div>
                        </a>
                    </div>
                </div>
            </article>
            <?php
        } else {
            // 原文章样式
            $cover_html = get_post_cover_html();

            /*
             * 把封面地址也交给 CSS（--ybh-cover）。
             *
             * 为什么：开启「展台图片完整显示（防裁切）」后卡片图走 object-fit: contain，
             * 比例不符时两侧会留白；留白想用「同一张图放大模糊」当底，CSS 就必须知道图片地址
             * —— 而 CSS 读不到 <img src>。
             *
             * 从 $cover_html 里取地址，避免把「取封面地址」的逻辑抄第二遍
             * （抄一遍就会和上面那个函数各自漂移）。
             *
             * ⚠️ **只认 data-src 是不够的**（本站踩过）：首屏那 4 张卡片为了 LCP
             * **去掉了懒加载**，直接写成 `src="<真图>"`，根本没有 data-src ——
             * 于是它们拿不到 --ybh-cover，防裁切模式下两侧的模糊底就出不来。
             * 所以这里两级取：先 data-src，没有再看 src。
             *
             * 取 src 时要**排除占位图**：懒加载那批的 src 是 load_out_svg
             * （占位 SVG，还可能带 #lazyload-blur 片段），真图在 data-src 里 ——
             * 顺序上先 data-src 已经挡住了大部分，这里再兜一道。
             *
             * 视频封面（<video poster=... data-src=...>）走的是 data-src 那一路；
             * 两种都取不到就不加，那时也不需要底色。
             */
            $cover_var = '';
            $ybh_html  = (string) $cover_html;
            if (preg_match('/data-src="([^"]+)"/', $ybh_html, $ybh_m)) {
                $cover_var = $ybh_m[1];
            } elseif (preg_match('/\ssrc="([^"]+)"/', $ybh_html, $ybh_m2)) {
                $ybh_src = $ybh_m2[1];
                $ybh_ph  = (string) iro_opt('load_out_svg');
                // 占位图（含其 #lazyload-blur 片段）不是封面
                if ('' === $ybh_ph || 0 !== strpos($ybh_src, $ybh_ph)) {
                    $cover_var = $ybh_src;
                }
            }

            // 摘要字数限制
            $ai_excerpt = get_post_meta($post->ID, "ai_summon_excerpt", true);
            $excerpt = has_excerpt();
            ?>
            <article class="post post-list-thumb<?php echo $ybh_fx_home ? ' fx-hover-rim' : ''; ?>" style ="<?php echo var_post_theme_color(get_the_ID()) != 'false' ? "--article-theme-highlight: " . var_post_theme_color(get_the_ID()) : ""; ?>" itemscope="" itemtype="http://schema.org/BlogPosting">
                <?php /* 悬停渐变描边（子元素，不抢伪元素）：只在首页挂（套件样式仅首页加载），
                           归档/搜索页的输出与改动前逐字一致；style 属性一字未动。 */ ?>
                <?php if ($ybh_fx_home) : ?>
                    <span class="fx-edge" aria-hidden="true"></span>
                <?php endif; ?>
                <div class="post-thumb">
                    <a href="<?php the_permalink(); ?>"<?php echo $cover_var ? ' style="--ybh-cover:url(\'' . esc_url($cover_var) . '\')"' : ''; ?>>
                        <?php echo $cover_html; ?>
                    </a>
                </div><!-- thumbnail-->
                <div class="post-topbar">
                    <div class="post-date">
                        <?php /* 时间标口径（2026-12-11 修 E/F）：改走 inc/ybh/home-fx.php 的
                                 ybh_post_when(..., 'list')，与首页「刚刚发出」跑马灯同一个函数、
                                 同一套边界。它内部仍是 poi_time_since($ts, false, true)
                                 （第三参数 $text=true ⇒ 不输出「发布于」前缀，只留时间本身，
                                 胶囊更短、压在封面上的遮挡更少），另外多做两件事：
                                   · post_date 在未来 → 给绝对日期 Y-m-d，不再给假的「N 小时前」；
                                   · post_date 无效（空 / 0000-00-00 / 解析失败）→ 留空，
                                     不再印 1970-01-01 这种荒谬日期。
                                 30 天内正常日期与改动前逐字相同。
                                 万一 home-fx.php 没载入（子主题单独引本模板），回落成绝对日期，
                                 不报 fatal。 */ ?>
                        <?php $ybh_when_txt = function_exists('ybh_post_when')
                            ? ybh_post_when(strtotime($post->post_date), $ybh_when_now, 'list')
                            : ($ybh_when_ts > 0 ? date('Y-m-d', $ybh_when_ts) : ''); ?>
                        <i class="fa-regular fa-clock"></i><?= esc_html($ybh_when_txt) ?>
                        <?php if (is_sticky()) : ?>
                            &nbsp;<div class="post-top"><i class="fa-solid fa-chess-queen"></i><?php _e("Sticky", "sakurairo") ?></div>
                        <?php endif ?>
                    </div>
                    <div class="post-meta">
                        <?php render_article_meta() ?>
                    </div>
                </div>
                <?php $title_style = get_post_meta(get_the_ID(), 'title_style', true); ?>
                <div class="post-title" style="<?php echo esc_attr($title_style); ?>">
                    <a href="<?php the_permalink(); ?>">
                        <h3><?php the_title(); ?></h3>
                    </a>
                </div>
                <div class="post-excerpt">
                    <?php if (!empty($ai_excerpt) && empty($excerpt)) { ?>
                        <div class="ai-excerpt-tip"><i class="fa-solid fa-atom"></i><?php _e("AI Excerpt", "sakurairo") ?></div>
                    <?php } ?>
                    <?php if (empty($ai_excerpt)) { ?>
                        <div class="ai-excerpt-tip"><i class="fa-solid fa-bars-staggered"></i><?php _e("Excerpt", "sakurairo") ?></div>
                    <?php } ?>
                    <?php the_excerpt() ?>
                </div>
            </article>
            <?php
        }