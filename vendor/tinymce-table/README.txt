TinyMCE 4.9.11 · table plugin
=============================

Source : https://unpkg.com/tinymce@4.9.11/plugins/table/plugin.min.js
Version: 4.9.11 (与 WordPress 6.7 内核自带 TinyMCE 49110-20250317 同代)
License: MIT (TinyMCE / Ephox)

为什么单独放这里
----------------
WordPress 内核只打包了 TinyMCE 的部分插件，`table` 不在其中
（请求 wp-includes/js/tinymce/plugins/table/plugin.min.js 会 404）。
前台写作页需要插入/编辑表格，所以主题自带一份官方插件，
由 inc/ybh/frontend-editor-mce.php 以 mce_external_plugins 的方式注册。

升级方式
--------
替换 plugin.min.js 时同步改本文件里的版本号；
文件名/路径不要变，主题按路径取 filemtime 做缓存版本。
