# 星海 1.4.5 · 主题接手

[任务 #8](https://github.com/yiwubianjihui/SakurairoYBH/issues/8) · [贡献指南](../CONTRIBUTING.md) · [浏览器回归](../tests/live-theme/README.md)

交接时产品候选 1a8987ef。4523a87f 恢复两套页头的账户入口，1a8987ef 保留线上字体修复。此前主站生产基线为 1.4.4，未在本次交接部署。以实际环境和最新提交为准。

在主题根目录运行以下命令。已有 Edge 可跳过 Chromium 下载并设置 YBH_EDGE=1。

~~~sh
npm install --no-save --package-lock=false playwright-core@1.66.0
node node_modules/playwright-core/cli.js install chromium
node tests/live-theme/run.cjs .
~~~

历史 8f39ea81 隔离结果为 PERF05 15 项、EDIT45 12 项。新提交需要独立复测。补齐访客与会员、头像加载失败、320 像素宽度、登录返回、手机冷启动和输入法。报告滚动 P95、最长间隔及掉帧次数，区分真实设备和模拟。保留星光和换图。公开回件使用合成数据，运维记录留在内部。
