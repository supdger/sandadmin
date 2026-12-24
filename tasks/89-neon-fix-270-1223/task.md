你现在在当前目录（PR #270 分支 `feat/1x-perf-and-chaos-suite-1221`）彻底修复第 85 批 Sol 复审指出的最后 2 处 P1：

1. **HTTP 目标严格绑定实际监听 socket、地址族、PID 与 Master**：
   - 定位：`tools/perf/lib/WorkerProcess.php:14–47,125–133`、`tools/perf/lib/IsolationGuard.php:187–207`。
   - 修复：不能仅凭进程标题识别 Worker 或允许通配监听跨地址族匹配；在首个 HTTP 请求前，必须核实目标 IPv4/IPv6 地址族、实际监听该端口的 socket、对应 PID 及其父 Master 进程归属一致。若双栈挂了不同服务、或仅有匹配标题但未真正监听目标地址的进程，必须 fail-closed 拒绝。补齐对应单元测试。

2. **reload 直接向已核验的 Master PID 发送信号，不再由子命令重新解析 PID 文件**：
   - 定位：`tools/perf/lib/WhitelistCommand.php:53–63`。
   - 修复：核验 Master PID 与指纹后，直接按核验通过的 PID 与身份校验发送 reload 信号（或在信号前再次校验同一 PID 指纹，绝不交给外部子命令二次读取可能被替换的 PID 文件），确保核验后 PID 文件或 Master 发生变化时替换进程不会收到 reload 信号。补齐对应单元测试。

3. 跑通 `tests/Perf` 单元测试与 `git diff --check`，用 `git commit -s` 提交改动（外层脚本会负责推送）。
