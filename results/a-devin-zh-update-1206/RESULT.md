# Devin 中文包 v14 修复结果

中文消失是因为官方 Devin 已升到 3.16.16，旧 v13 包是按 3.14.30819 的界面结构做的：它能复制中文文件，但找不到新版语言注册表的位置。watcher 也没救回来，因为脚本放在 Downloads，macOS 隐私保护不让 launchd 读它。现在已经把“Devin中文”重新补好，语言注册表里已经有“简体中文”，日语文件和官方版逐字节一致，watcher 也挪到了能正常运行的位置。老板要做的是退出再打开“Devin中文”，然后到 Settings → Display language 选“简体中文”；如果系统弹隐私授权框，由老板自己决定要不要允许。

## 版本和原因

- 旧中文包制作依据：Devin `3.14.30819`。
- 当前官方 `/Applications/Devin.app`：`windsurfVersion 3.16.16`。
- 当前 `/Applications/Devin中文.app`：也是 `3.16.16`，说明官方更新已经把复制版内容覆盖过。
- v13 写死找 `chunk-entry-host-editor-mode-menu-*.js`；新版实际是 `chunk-entry-host-standalone-DcPYuJuW.js`，所以中文文件即使被复制进去，也没有进语言列表。
- launchd 日志显示 watcher 读 `/Users/supdger/Downloads/devin-zh/repatch-zh.sh` 被系统拒绝，最后退出码是 126。

## 已完成的修复

- 已重新补丁 `/Applications/Devin中文.app`；没有修改 `/Applications/Devin.app`。
- 语言注册表中已插入 `code: zh`、`label: 简体中文`，并引用 `chunk-zh-translation.js` / `chunk-zh-review.js`。
- 已恢复旧 `extra.map` 全局替换误改的 JS；两个 `chunk-ja-*.js` 与官方版逐字节一致。
- `zh` 仍只保存到本机 localStorage，不向服务端 PUT，避免服务端不认识这个语言码。
- watcher 已改为运行 `~/Library/Application Support/devin-zh-patcher/repatch-zh.sh`，不再直接读 Downloads；日志在 `~/Library/Logs/devin-zh-repatch.log`。
- watcher 重载后验证：`last exit code = 0`。因为 Devin中文正在运行，它按设计只记录“稍后补”，没有覆盖运行中的文件。

## 验证

- `repatch-zh.sh --force-running` 已完整跑通，输出 `done`。
- 静态核验通过：注册表恰好有 1 个 `zh` 项，标签为「简体中文」；两个中文 chunk 存在。
- `node --check` 通过：注册表、ui-language 补丁文件、两个中文 chunk。
- `codesign --verify --deep --strict /Applications/Devin中文.app` 通过。
- `bash -n` 通过：`install-zh.sh`、`repatch-zh.sh`。
- `python3 -m py_compile` 通过：`patch_zh.py`。
- 命名检查：`code`、`notes`、`terms` 均无 FAIL/WARN 输出。

## 截图情况

我尝试打开 Settings 截图，但 macOS 弹出“Devin 是否可查找本地网络设备”的隐私授权框，另有一条系统隐私通知挡住界面。我没有替老板点击任何隐私授权选择，所以没有截到「简体中文」语言项；本目录也没有放这张无效截图。Settings 页可能已被打开，老板重开 app 后可直接检查。

## 交付文件

- 修正后的整包：`/Users/supdger/agent-work/assistant/a-devin-zh-update-1206/devin-zh-v14.zip`
- 同内容未压缩目录：`/Users/supdger/agent-work/assistant/a-devin-zh-update-1206/devin-zh-v14/`
- 本次补丁输出：`/Users/supdger/agent-work/assistant/a-devin-zh-update-1206/repatch-final-run.log`
- watcher 旧 plist 备份：`/Users/supdger/agent-work/assistant/a-devin-zh-update-1206/com.devin.zh-repatch.plist.before-v14`
