结论：旧任务 `factory-zh-1129` 9 个多小时没回结果，是因为它在 2026-11-29 10:09 被另一个 assistant 停止后，`status.log` 既没有 `done factory-zh-1129` 也没有 `gave up`，队列脚本因此不会补发结果；同时 `.launched` 已存在，队列也不会重新拾取。Factory 汉化现在为**部分成功**：成品副本在 `/Users/supdger/agent-work/assistant/factory-zh/out/Factory-zh.app`，可用 `open -n /Users/supdger/agent-work/assistant/factory-zh/out/Factory-zh.app` 打开；主体本地界面已汉化且副本能启动，但最终重建后的完整登录态界面验证被 macOS 钥匙串授权弹窗挡住，按任务规则未输入密码、未点击授权。

## 1. 旧任务只读诊断

- 旧任务目录：`/Users/supdger/agent-work/assistant/factory-zh-1129/` 存在，含 `task.md`、`.launched`、`.pid`、`run.log`、`status.log`。
- 队列仓库任务：`/Users/supdger/agent-work/assistant/q/tasks/factory-zh-1129/task.md` 存在；诊断时 `/results/factory-zh-1129/` 不存在，本地也没有 `.published`。
- `.launched` 为 `Sun Nov 29 09:18:31 PST 2026`，说明任务不是“没被队列拾取”；`.pid` 为 `26636`。
- 诊断时 `ps -p 26636` 无对应进程，也未发现命令行包含 `factory-zh-1129` 或 `Factory-zh` 的旧任务进程仍在运行，所以它不是“还在跑”。
- 旧 `status.log`：
  - `[Sun Nov 29 09:18:31 PST 2026] start factory-zh-1129`
  - `[Sun Nov 29 10:09:40 PST 2026] stopped by assistant: no verified boss or product request found; freeing the dev slot per tech director. Only the Factory-zh copy and this queue job were stopped; /Applications/Factory.app was not touched. Work directory left in place.`
- 旧 `run.log` 末尾显示：旧任务已确认本地 asar 内有 Vite/React 界面和 i18next 语言包机制；已完成 16,747 条去重文案的机器翻译初版；副本已重新打包、更新 asar 完整性哈希并 ad-hoc 签名；第一次启动副本后进程未存活，正在查启动错误，随后被停止。
- 队列机制证据：`runjob.sh` 正常完成会写 `done <任务名>`，放弃会写 `gave up`；`qwatch.sh` 只在这两类状态出现且进程已死时补发结果。旧任务被外部停止后写的是 `stopped by assistant`，不满足补发条件；`.launched` 又阻止重新启动同一任务，因此结果既不推回也不重跑。
- 处理决定：旧进程已死，所以没有杀任何旧进程；未触碰 `/Applications/Factory.app`。既有半成品包含完整提取、翻译缓存、构建脚本、补丁报告和可运行副本，证据连贯，因此接着使用 `~/agent-work/assistant/factory-zh/`，没有另起 `run2/`。

## 2. 应用与界面位置

- 原版应用：`/Applications/Factory.app`
- 成品副本：`/Users/supdger/agent-work/assistant/factory-zh/out/Factory-zh.app`
- 应用名：Factory；版本 `1.23.0`；build `17064`；bundle id `com.electron.factory`；架构 `arm64`。
- 主界面不是纯远程网页：打包后主窗口走本地 `loadFile(.../renderer/main_window/index.html)`；界面资源在本地 `app.asar` 内的 Vite/React 包中，并有 i18next 语言包机制。
- 应用内嵌浏览器面板仍可加载远程网页；远程或动态下发的营销/提示内容不在本地语言包内，例如旧截图中的 “Introducing Workstreams” 推广卡片在本地包中不存在，因此无法靠本地语言包汉化。

## 3. 汉化实现与覆盖

采用“新增 zh-CN i18next 资源包 + 精确补丁点”的方式，不做模糊正则替换：

- 从原版副本解包 `app.asar`，提取 renderer 与 main process 的英文资源。
- 生成 `resources-zh-CN.js`，把 renderer 和 main 的支持语言、默认语言、zh-CN 资源加载/注册点补丁为简体中文。
- 只改用户可见文案；Factory、Droid、模型名、CLI 命令、URL、占位符、协议字段、键名保持原样。
- `zh-map.json` 记录了原文、译文、所在文件、key、出现次数和状态。
- 覆盖统计：
  - 资源叶子文案总数：21,369 条；
  - renderer：21,213 条已映射；
  - main/desktop：156 条已映射；
  - 未匹配原文：0；
  - 去重翻译缓存：16,749 条；
  - 人工/术语修正表：379 条；
  - `{{placeholder}}` 与 `<0>` 类标签校验不一致：0；
  - “工厂、机器人、拉动请求、回购、门票、装入、管弦乐”等典型误译残留：0。
- 14/14 个精确补丁点全部 `patched`，包括 zh-CN 资源加载、默认语言、macOS Edit/Window 菜单、初始加载文案等。
- 已中文的主要界面：macOS 菜单（文件/编辑/视图/窗口/帮助）、侧边栏（新会话/自动化/搜索/工作流/项目）、首页输入区（描述任务或提问、中等自主性、云端等）、登录/设置/会话/自动化等本地资源覆盖到的界面。
- 仍有英文的部分：
  - 远程或动态下发内容（如推广卡片）不在本地包内；
  - Factory、Droid、模型名、CLI 命令按任务要求保留英文；
  - 剩余无汉字的映射主要是 API、PR、FSC、MCP、GitHub、Linear、占位符模板或专有名词；最终仍有约 258 个叶子映射不含汉字，大多属于这类保留项。

## 4. 完整性、签名与安全边界

- Electron fuses：`EnableEmbeddedAsarIntegrityValidation` 和 `OnlyLoadAppFromAsar` 均为 Enabled；没有关闭这两个 fuse。
- 已按 Electron asar 完整性要求更新副本 `Info.plist` 的 `ElectronAsarIntegrity`；最终校验值匹配：`f22ebd76508cc3a9a61d5b858acb41cbaf408d3152d854256abf60caf704f8b5`。
- 副本按任务要求执行了 `codesign --force --deep --sign -` ad-hoc 本机临时签名，并执行 `xattr -cr`；最终 `codesign --verify --deep --strict` 返回 0。
- 这意味着副本不再保留原版 Developer ID/notarization 签名身份；这是修改 asar 后按任务要求重签的直接后果。原版应用没有被重签或修改。
- 未关闭 SIP/Gatekeeper，未使用 sudo，未改 `/Applications` 或 `~/Applications` 的原版应用。

## 5. 运行验证证据

- 2026-11-29 19:12（重建前同一版本候选）：`open -n` 返回 0，20 秒后副本仍有 6 个进程，主界面已渲染中文；随后只按副本路径匹配终止副本进程。
- 2026-11-29 19:23（最终重建后）：`open -n` 返回 0，20 秒后副本仍有 6 个进程，包括主进程、GPU/network/renderer helper 和副本内 `droid daemon`；`~/Library/Logs/DiagnosticReports` 在 19:20 后没有新的 Factory 崩溃报告。
- 最终重建后出现 macOS 钥匙串授权弹窗：Factory 请求使用钥匙串中的 `Factory-zh Safe Storage`，要求输入“登录”钥匙串密码。根据本次额外约束“任何一步需要人工点击、输入密码或 sudo 的一律跳过”，未输入密码、未点击“允许/始终允许/拒绝”。因此最终构建的进程启动和无崩溃已验证，但完整登录态界面未能绕过该人工授权点继续验收。
- 2026-11-29 19:26 已只按 `/Users/supdger/agent-work/assistant/factory-zh/out/Factory-zh.app/` 路径匹配终止副本进程；最终副本进程数为 0。未杀原版 Factory；验证前后原版 Factory 进程数均为 0。
- 截图均已检查；含邮箱、账号详情或整块桌面隐私的截图未保留。保留下来的无凭据截图在 `out/shots/` 和本任务 `artifacts/shots/`：
  - `validation-menu.png`：最终构建的中文菜单栏证据；
  - `validation-keychain-prompt.png`：最终构建被人工钥匙串授权挡住的证据（不含密码内容）；
  - `02-zh-sidebar.png`：中文侧边栏证据；
  - `03-zh-composer.png`、`validation-composer.png`：中文任务输入区证据。

## 6. 登录状态、更新和重跑风险

- 登录状态：副本进程参数显示 user-data 仍使用 `~/Library/Application Support/Factory`；代码路径也显示 Factory 的用户级目录默认仍指向用户 home 下的 `.factory`。因此它不是完全隔离环境，可能与原版的登录/会话状态有共享。没有读取、复制或输出任何认证文件、token、Keychain 内容。
- 副本内 `productName` 已改为 `Factory-zh`，所以 Electron Safe Storage 使用单独的 `Factory-zh Safe Storage` 钥匙串项；但因为 ad-hoc 重签后签名身份变化，macOS 会在访问既有钥匙串项时要求用户授权。每次重打包改变签名后都可能再次提示。
- 自动更新没有关闭；但副本在 `/Applications` 外且是 ad-hoc 签名，更新可能失败，或一旦更新成功会覆盖汉化。建议把副本当作汉化实验副本，不要让它替代原版自动升级链路。
- 重跑方法：`cd /Users/supdger/agent-work/assistant/factory-zh && ./rezh.sh`。脚本会重新读取 `/Applications/Factory.app`（也可用 `FACTORY_ORIGINAL` 指定其他原版副本），按现有翻译表重建 `out/Factory-zh.app`；若 `zh-translations.json` 缺失，会从 `zh-map.json` 重建翻译缓存。原文或精确补丁点对不上时会记录到 `unmatched-originals.json` 或直接失败，不会瞎替换。

## 7. 交付物位置

成品与脚本：

- 成品副本：`/Users/supdger/agent-work/assistant/factory-zh/out/Factory-zh.app`（约 664 MB）
- 重跑脚本：`/Users/supdger/agent-work/assistant/factory-zh/rezh.sh`
- 替换表：`/Users/supdger/agent-work/assistant/factory-zh/zh-map.json`
- 补丁报告：`/Users/supdger/agent-work/assistant/factory-zh/patch-report.json`

已复制进本任务结果目录：

- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/zh-map.json`
- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/rezh.sh`
- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/manual-overrides.json`
- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/patch-report.json`
- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/rezh-run.log`
- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/open-validation.log`
- `/Users/supdger/agent-work/assistant/factory-zh-b-1129/artifacts/shots/`

为让队列推回时能带上附件，也预先复制到：`/Users/supdger/agent-work/assistant/q/results/factory-zh-b-1129/artifacts/`。

## 8. 本轮执行记录

- 本任务由当前会话直接执行，未开下级会话，未使用 Cursor，未使用 Claude；执行模型为 SWE-2.1 High。
- 未读取、不输出登录凭据；文本交付物扫描未发现真实账号邮箱、Bearer token 或 AWS Access Key。`zh-map.json` 中仅有公开支持地址和示例邮箱占位文本。
