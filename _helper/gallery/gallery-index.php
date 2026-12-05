<?php
/**
 * YBH 图集索引重建器（router.php 的配套工具）
 *
 * 扫描 iro_gallery/img 下的全部 webp，维护 imglist.json：
 *   wide/long  按宽高比（w/h >= 0.9 为 wide）分桶的大图相对路径
 *   cards      存在 <id>-card.webp 的大图路径集合
 *   items      条目总数
 *
 * 策略：增量保序。已有条目在原位置保留（顺序决定 /v1/items 分页与主题
 * 按序封面分配，不能重排）；新文件按自然序追加到对应桶末尾。
 * 集合无变化时不写盘。
 */
declare(strict_types=1);

$ROOT  = "/www/wwwroot/api.yibianhui.cn/iro_gallery";
$IMG   = $ROOT . "/img";
$INDEX = $ROOT . "/imglist.json";

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($IMG, FilesystemIterator::SKIP_DOTS));
$big = [];
$cardSet = [];
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    if (!preg_match("/^(.+)\.webp$/u", $f->getFilename(), $m)) continue;
    $rel = str_replace("\\", "/", str_replace("/www/wwwroot/api.yibianhui.cn", "", $f->getPathname()));
    if (substr($m[1], -5) === "-card") {
        $cardSet[preg_replace("/-card\.webp$/u", ".webp", $rel)] = true;
    } else {
        $big[$rel] = true;
    }
}

$orient = [];
foreach (array_keys($big) as $p) {
    $info = @getimagesize("/www/wwwroot/api.yibianhui.cn" . $p);
    if (!$info) { fwrite(STDERR, "skip unreadable: " . $p . "\n"); continue; }
    $orient[$p] = ($info[0] * 10 >= $info[1] * 9) ? "wide" : "long";
}

$old = is_readable($INDEX) ? json_decode((string) file_get_contents($INDEX), true) : null;
$out = ["wide" => [], "long" => [], "cards" => []];
$seen = [];
if (is_array($old)) {
    foreach (["wide", "long"] as $b) {
        foreach ((array) ($old[$b] ?? []) as $p) {
            if (!is_string($p) || !isset($big[$p]) || isset($seen[$p])) continue;
            if (($orient[$p] ?? "") !== $b) continue;
            $out[$b][] = $p;
            $seen[$p] = true;
        }
    }
    foreach ((array) ($old["cards"] ?? []) as $p) {
        if (!is_string($p) || !isset($cardSet[$p])) continue;
        $out["cards"][] = $p;
        $seen["c:" . $p] = true;
    }
}
$fresh = [];
foreach (array_keys($big) as $p) {
    if (!isset($seen[$p]) && isset($orient[$p])) $fresh[] = $p;
}
usort($fresh, "strnatcmp");
$freshCards = [];
foreach ($fresh as $p) {
    $out[$orient[$p]][] = $p;
    if (isset($cardSet[$p])) $freshCards[] = $p;
}
$out["cards"] = array_merge($out["cards"], $freshCards);

$same = is_array($old)
    && ($old["wide"] ?? null) === $out["wide"]
    && ($old["long"] ?? null) === $out["long"]
    && ($old["cards"] ?? null) === $out["cards"];
if ($same) {
    printf("index unchanged (%d wide + %d long, %d cards)\n", count($out["wide"]), count($out["long"]), count($out["cards"]));
    exit(0);
}

$out["items"] = count($out["wide"]) + count($out["long"]);
$out["generated_at"] = gmdate("c");
$out["generator"] = "ybh-gallery-index/1.1";
$tmp = $INDEX . ".tmp." . getmypid();
file_put_contents($tmp, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
chmod($tmp, 0644);
rename($tmp, $INDEX);
printf("index written: %d wide + %d long, %d cards (new: %d)\n", count($out["wide"]), count($out["long"]), count($out["cards"]), count($fresh));
