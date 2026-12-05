#!/bin/bash
# YBH 图集闭环：重建索引 -> 镜像到主题 -> OSS 增量同步
# 由 root cron 定时调用；日志 /www/wwwlogs/ybh-gallery-sync.log
LOG=/www/wwwlogs/ybh-gallery-sync.log

# 防止日志无限增长（1MB 上限，保留最后 300KB）
if [ -f "$LOG" ] && [ "$(stat -c%s "$LOG" 2>/dev/null || echo 0)" -gt 1048576 ]; then
    tail -c 300000 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"
fi
exec >>"$LOG" 2>&1

echo "=== $(date '+%F %T') ==="

IMG=/www/wwwroot/api.yibianhui.cn/iro_gallery/img
IDX=/www/wwwroot/api.yibianhui.cn/iro_gallery/imglist.json
MIR=/www/wwwroot/ybhcn/wp-content/uploads/iro_gallery/imglist.json

# 1) 索引：仅当存在比索引更新的图片时才重建
if [ -n "$(find "$IMG" -name '*.webp' -newer "$IDX" -print -quit 2>/dev/null)" ]; then
    php /www/ybh-bin/gallery-index.php || echo "index build FAILED (rc=$?)"
else
    echo "index fresh"
fi

# 2) 镜像到主题侧
if [ -f "$IDX" ] && ! cmp -s "$IDX" "$MIR"; then
    cp "$IDX" "$MIR.tmp.$$" \
        && chown www-data:www-data "$MIR.tmp.$$" \
        && chmod 644 "$MIR.tmp.$$" \
        && mv "$MIR.tmp.$$" "$MIR" \
        && echo "mirrored to theme"
fi

# 3) OSS 增量同步（只传源文件更新或新增的对象）
if [ -f /root/.oss-env ]; then
    . /root/.oss-env
    /root/ossutil-2.2.1-linux-amd64/ossutil cp -r "$IMG/" oss://yibianhui-images/iro_gallery/img/ \
        -e oss-cn-beijing.aliyuncs.com --region cn-beijing \
        -i "$OSS_AK" -k "$OSS_SK" \
        --content-type image/webp \
        --cache-control "public, max-age=31536000, immutable" \
        -j 4 -u 2>&1 | grep -vE "^\s*$" | tail -3
else
    echo "ERROR: /root/.oss-env missing, skip OSS sync"
fi
