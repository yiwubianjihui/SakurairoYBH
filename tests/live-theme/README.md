# 主仓库回归

在协作仓库根目录安装锁定版本的 playwright-core，准备对应的 Chromium 浏览器，然后传入当前主题根目录。

```sh
node node_modules/playwright-core/cli.js install chromium
node tests/live-theme/run.cjs "$THEME_ROOT"
```

本机可设置 `YBH_EDGE=1` 复用 Edge，或用 `PLAYWRIGHT_CORE` 指向已安装的模块。运行器只输出控制台结果，失败时返回非零退出码。

- PERF05 从主题 PHP 文件中提取实际脚本和样式。覆盖初次渲染、动态插入、无观察器、减少动态、PJAX、历史跳转、分批展示和积压超时。虚拟时钟校验触发顺序和可见性，真实设备帧率需要另行实测。
- EDIT45 在 5 万字合成稿上运行主题编辑器，模拟 TinyMCE 事件和延迟回执，检查全文读取次数、后台副本、撤销及重做、并发操作、旧回执和失败恢复。完整 WordPress、真实 TinyMCE 与输入法仍需单独验收。

测试上下文以拦截响应生成页面，阻断外部网络请求和 WebSocket，禁用 Service Worker。所有草稿都由测试创建，关闭上下文时销毁。
