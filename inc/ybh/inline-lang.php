<?php
/**
 * ============================================================================
 * T79b：片段级语言声明（inline lang）—— 源语言保持单值，片段各标各的
 * ============================================================================
 *
 *   并非所有文章都以简体中文为原文；即使源语言是简体的文章，正文里也常嵌着
 *   日文歌词、谚文、俄文等片段。文章级的 `_ybh_lang` 只有一个值（它还承担
 *   翻译方向的语义，不能多值），**地区字形由渲染层在片段上声明 `lang` 解决**：
 *
 *     · 块级：一个 <p>/<blockquote> 里假名占主导（如《秋妈妈》的日语句 +
 *       中文翻译对照），整块开标签补 `lang="ja"`；
 *     · 行内：中文段落里夹的短假名 run（如歌名「かぐや」）包
 *       `<span lang="ja">…</span>`；
 *     · 浏览器按最近祖先的 lang 匹配 CSS —— css/ybh.css 里现成的
 *       `:lang(ja)` / `:lang(ko)` 栈（Hiragino / Yu Gothic / Noto Sans CJK JP，
 *       T65 起)自动命中，**日文汉字与假名按日文地区字形渲染**；`:lang(ru)`
 *       无专门栈，落回 body 默认（西里尔无字形分歧），但 lang 属性对屏幕
 *       阅读器选音、检索引擎分语种索引都是正确信号。
 *
 *   为什么放在 the_content 优先级 99：i18n-pages.php 的译文替换在优先级 5，
 *   wpautop/shortcodes 在 10-12 —— 注入是**最后一步**，且只加属性/包裹 span、
 *   不增删块级元素，分段翻译的块计数不受影响（分段 meta 在保存期已固化，
 *   与渲染链路独立）。
 *
 *   ⚠️ 防误伤（都是真踩过或推演过的）：
 *     · <pre>/<code> 内容先抽成占位符，注入完还原 —— 代码里的假名字符串
 *       不该被语言标记；
 *     · 标签属性（如 alt="かな"）不在注入范围 —— 先把标签切成占位段，
 *       只对文本段做包裹；
 *     · 已带 lang 属性的块不再注入（尊重手工/上游标记）；
 *     · 源语言本身就是 ja/ko/ru 的文章跳过对应语言的注入（整篇已声明）。
 *
 * @package SakurairoYBH
 */

if (!defined('ABSPATH')) {
    exit;
}

/** 片段级语言声明开关（默认开） */
function ybh_inline_lang_enabled()
{
    return (bool) ($GLOBALS['iro_options']['ybh_inline_lang'] ?? true);
}

/** 顶层块开标签 + 内容（非贪婪；嵌套块由行内兜底，不追求完美解析） */
function ybh_inline_lang_block_rx()
{
    return '/<(p|blockquote|li|h[1-6]|dd|dt)\b([^>]*)>(.*?)<\/\1>/is';
}

add_filter('the_content', 'ybh_inline_lang_mark', 99);
function ybh_inline_lang_mark($content)
{
    if (is_admin() || is_feed() || wp_doing_ajax() || trim((string) $content) === '') {
        return $content;
    }
    if (!ybh_inline_lang_enabled()) {
        return $content;
    }

    // 源语言：整篇已声明过的语言不做片段注入
    $post_lang = '';
    $pid = (int) get_the_ID();
    if ($pid > 0) {
        $post_lang = (string) get_post_meta($pid, '_ybh_lang', true);
    }
    if (function_exists('ybh_post_language_valid') && !ybh_post_language_valid($post_lang)) {
        $post_lang = '';
    }

    // 1) pre/code 占位保护
    $stash = array();
    $content = preg_replace_callback(
        '/(<pre[^>]*>.*?<\/pre>|<code[^>]*>.*?<\/code>)/is',
        function ($m) use (&$stash) {
            $stash[] = $m[0];
            return '<!--YBHLANG' . (count($stash) - 1) . '-->';
        },
        $content
    );

    // 2) 块级判定：块内某语言字符占主导 → 开标签补 lang="…"
    $content = preg_replace_callback(
        ybh_inline_lang_block_rx(),
        function ($m) use ($post_lang) {
            list(, $tag, $attrs, $inner) = $m;
            if (preg_match('/\blang\s*=/i', $attrs)) {
                return $m[0];   // 已有声明，尊重之
            }
            $text = wp_strip_all_tags($inner);
            $lang = ybh_inline_lang_pick($text, $post_lang);
            if ($lang === '') {
                return $m[0];
            }
            return '<' . $tag . $attrs . ' lang="' . esc_attr($lang) . '">' . $inner . '</' . $tag . '>';
        },
        $content
    );

    // 3) 行内 run：未进块级声明的片段包 <span lang="…">
    $content = ybh_inline_lang_wrap_runs($content, $post_lang);

    // 4) 还原 pre/code
    if ($stash) {
        $content = preg_replace_callback(
            '/<!--YBHLANG(\d+)-->/',
            function ($m) use ($stash) {
                return $stash[(int) $m[1]];
            },
            $content
        );
    }
    return $content;
}

/**
 * 对一段**纯文本**判定该声明哪种语言。返回 '' 表示不声明。
 * 阈值：假名 ≥5 且占主导（≥20%）→ ja；谚文 ≥4 → ko；西里尔 ≥6 → ru。
 * 拉丁语种不在此做 —— 英文嵌在中文文章里太常见，且拉丁字形本无分歧。
 */
function ybh_inline_lang_pick($text, $post_lang)
{
    $cnt = function ($re) use ($text) {
        preg_match_all($re, $text, $m);
        return count($m[0]);
    };
    $kana = $cnt('/[\x{3041}-\x{309F}\x{30A0}-\x{30FF}\x{31F0}-\x{31FF}]/u');
    $han  = $cnt('/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}]/u');
    if ($kana >= 5 && $post_lang !== 'ja'
        && $kana / max(1, $kana + $han) >= 0.2) {
        return 'ja';
    }
    if ($cnt('/[\x{AC00}-\x{D7AF}]/u') >= 4 && $post_lang !== 'ko') {
        return 'ko';
    }
    if ($cnt('/[\x{0400}-\x{04FF}]/u') >= 6 && $post_lang !== 'ru') {
        return 'ru';
    }
    return '';
}

/**
 * 行内 run 包裹。只对**文本段**操作（标签段原样跳过），避免打乱属性值。
 */
function ybh_inline_lang_wrap_runs($content, $post_lang)
{
    $rules = array(
        'ja' => '/([\x{3041}-\x{30FF}][\x{3041}-\x{309F}\x{30A0}-\x{30FF}ー・]{1,30})/u',
        'ko' => '/([\x{AC00}-\x{D7AF}][\x{AC00}-\x{D7AF}\s]{1,30})/u',
        'ru' => '/([\x{0400}-\x{04FF}][\x{0400}-\x{04FF}\s,\-]{3,60})/u',
    );
    $parts = preg_split('/(<[^>]+>)/s', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
    $minlen = array('ja' => 2, 'ko' => 2, 'ru' => 4);
    foreach ($rules as $lang => $rx) {
        if ($post_lang === $lang) {
            continue;
        }
        foreach ($parts as $i => $seg) {
            // preg_split DELIM_CAPTURE：偶数索引=文本，奇数索引=标签
            if ($i % 2 === 1 || $seg === '' || $seg === null) {
                continue;
            }
            $parts[$i] = preg_replace_callback(
                $rx,
                function ($m) use ($lang, $minlen) {
                    if (mb_strlen($m[0]) < $minlen[$lang]) {
                        return $m[0];
                    }
                    return '<span lang="' . $lang . '">' . $m[0] . '</span>';
                },
                $seg
            );
        }
    }
    return implode('', $parts);
}
