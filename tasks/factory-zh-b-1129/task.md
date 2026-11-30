# factory-zh-b-1129 查清 factory-zh-1129 为什么 9 个多小时没回结果，并接着把 Factory 汉化做完

你本身就是执行这项任务的会话，不许再开下级会话。不使用 Cursor。只用默认模型，不用 Claude。

## 第一步：只读诊断（先做，先写进 RESULT.md）

1. 看 `~/agent-work/assistant/` 下与 `factory-zh-1129` 有关的一切：任务工作目录、status.log、run 日志、qwatch/runjob 的日志和“已跑过”标记。
2. `ps aux | grep -i factory-zh-1129`（以及 runjob、devin 进程）看它是不是还在跑；记录 pid、已运行时长、最后一段日志（约 60 行，去掉任何 token、Key、邮箱）。
3. 判断原因：没被队列拾取 / 启动失败 / 还在跑 / 卡在某一步（如等待确认、npx 下载、应用启动）/ 跑完但结果没推回。写清证据。

## 第二步：按诊断结果处理

- 如果旧任务进程还在跑而且日志在前进：不要动它，不要动 `~/agent-work/assistant/factory-zh/`，只交诊断，结束。
- 如果旧任务进程还在但已卡死（日志 30 分钟以上没动）：只结束那一个任务自己的进程（按 pid，确认命令行里含 factory-zh-1129），不要杀别的任务、不要杀老板正在用的 Factory 原版。
- 如果旧任务没跑、已死或已结束没交结果：读同目录 `../factory-zh-1129/task.md`（队列仓库 `tasks/factory-zh-1129/task.md`），严格按其中全部硬性约束和步骤把汉化做完；`~/agent-work/assistant/factory-zh/` 里已有的半成品能用就接着用，不能确定就另起 `factory-zh/run2/`。成品和 RESULT 要求同原任务。

## 额外约束

- 任何一步需要人工点击、输入密码或 sudo 的，一律跳过并写明，不要等待。
- npx 安装包带 `--yes`；单步命令超过 10 分钟没输出就中止该步并记录。
- 不读取、不输出任何登录凭据；不改 /Applications、~/Applications 里的原版应用。

RESULT.md 第一句写结论：旧任务没回结果的原因，以及汉化现在成功/部分成功/失败和成品副本完整路径。

最后一行输出：
=== RUN COMPLETE ===
