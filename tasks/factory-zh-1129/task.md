# factory-zh-1129 给老板 Mac 上的 Factory 桌面版做简体中文汉化（只改副本，原版不动）

老板 2026-11-29 要求：用本地 Devin 汉化 Factory 桌面应用（已确认是 Electron，包内有 Electron Framework.framework）。你本身就是执行这项任务的会话，不许再开下级会话。不使用 Cursor。只用默认模型，不用 Claude。

## 硬性约束

- 绝不改动、移动、删除 /Applications 或 ~/Applications 里的原版应用；不退出老板正在运行的 Factory；不关闭 SIP、Gatekeeper，不用 sudo。
- 所有工作只在 `~/agent-work/assistant/factory-zh/` 里做；成品是一份副本应用，放 `~/agent-work/assistant/factory-zh/out/`，名字在原名后加 `-zh`（如 `Factory-zh.app`）。
- 不读取、不复制、不输出任何登录凭据、token、Key（包括应用数据目录、Keychain、~/.factory 里的认证文件）；RESULT 里不出现这些内容。
- 不碰 sandadmin、pet_retail、进销存任何仓库；不提交任何代码仓库（结果照常由队列推回）。
- 只翻译界面显示文字，不改程序逻辑、不改网络地址、不关更新检查、不去除任何校验以外的安全功能。

## 步骤

1. 找应用：在 /Applications 和 ~/Applications 里找 Factory 的桌面应用（名字可能是 Factory、Droid 等，以 Info.plist 的 CFBundleIdentifier/CFBundleName 含 factory 或 droid 为准）。找不到就写明并停止。记录名称、版本、bundle id、架构。
2. 复制一份到工作目录（`cp -R`），以下只动副本。
3. 检查：`Contents/Resources` 下是 `app.asar` 还是 `app/` 目录；Info.plist 有没有 `ElectronAsarIntegrity`；用 `npx @electron/fuses read --app <副本>` 看 fuse（EnableEmbeddedAsarIntegrityValidation、OnlyLoadAppFromAsar）；`codesign -dv --verbose=4` 看签名和 entitlements。
4. 解包（`npx @electron/asar extract`），找界面文字在哪：有没有现成的 i18n/locale 资源（如 locales/*.json、i18next、react-intl）；没有就是写死在打包后的 JS 里。界面如果是远程网页加载（主窗口 loadURL 到线上地址）而不是本地包，照实写明“本地包里没有可汉化的界面文字”，只汉化本地有的部分（菜单、对话框、设置等）。
5. 汉化：
   - 有语言包机制：新增或替换 zh-CN 语言包，并把默认语言设为 zh-CN。
   - 写死在 JS 里：只替换确定是用户可见文案的字符串（菜单、按钮、标题、提示、设置项、空状态、错误提示），用精确匹配的替换表，不做模糊正则；不动标识符、键名、协议字段、日志、URL、命令名、模型名。替换表存 `zh-map.json`（原文、译文、所在文件、出现次数）。
   - 术语：Droid、Factory、模型名、CLI 命令保留英文；译文用简体中文、简短口语化。
6. 重新打包副本（asar pack，保持 unpacked 文件布局不变）。若开启了 asar 完整性校验：按 Electron 文档更新副本 Info.plist 里 `ElectronAsarIntegrity` 的哈希；不行再用 `@electron/fuses` 在副本上关掉该校验，并在 RESULT 写明。
7. 对副本做本机临时签名：`codesign --force --deep --sign - <副本>`，`xattr -cr <副本>`。
8. 验证：用 `open -n <副本>` 启动副本，等 20 秒，确认进程在、无崩溃报告，`screencapture` 截 1 到 3 张图存 `out/shots/`（截图里若出现账号、邮箱、token 等隐私就不要保存该图，只文字描述）；然后只退出这份副本的进程（按副本路径匹配 pid，不要杀原版）。启动不了就回退到上一步排查，最多试 3 轮，仍不行照实写失败原因，不要硬说成功。
9. 写一个可重复执行的脚本 `~/agent-work/assistant/factory-zh/rezh.sh`：应用更新后重跑它就能按 `zh-map.json` 重新生成汉化副本（原文对不上的条目列出来，不要瞎替换）。

## RESULT.md 要写

- 第一句结论：汉化成功/部分成功/失败，成品副本的完整路径，怎么打开。
- 应用名称、版本、界面文字所在位置（本地包/远程网页）、是否有完整性校验及怎么处理的。
- 汉化覆盖：翻了多少条、哪些界面已中文、哪些没法汉化及原因。
- 验证证据：启动是否成功、截图文件名。
- 风险：登录状态是否与原版共用、自动更新会不会覆盖、重跑方法（rezh.sh）。
- 把 `zh-map.json` 和 `rezh.sh`、截图（无隐私的）复制进本任务结果目录。

最后一行输出：
=== RUN COMPLETE ===
