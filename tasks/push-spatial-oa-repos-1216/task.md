## 任务：将 `sand-spatial` 和 `sand-oa` 推送到各自独立 GitHub 仓库

### 硬性约束
- 只使用当前免费模型 `swe-2-1-high`，严禁调用任何收费模型或收费子代理（Fable、Opus、Astra、Sol、Carbon、Neon、Fusion 等）。
- 不修改 `supdger/sandadmin` 主仓，不触碰 `brain6`、`pet_retail`、进销存，不干扰正在运行的 `8791`、`5174`、`3307`、`8787`、`3006` 服务。
- 不在日志、提交记录或 `RESULT.md` 中输出任何密钥、Token 或密码。

### 目标仓库
1. `https://github.com/supdger/sand-spatial`（`main` 分支）
   - 源目录：`/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-spatial`
2. `https://github.com/supdger/sand-oa`（`main` 分支）
   - 源目录：`/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-oa`

### 执行步骤
1. 在临时目录（例如 `/tmp/stage-plugins-1216/`）分别整理 `sand-spatial` 与 `sand-oa` 两套插件源码，绝不破坏 `/Users/code/htdocs/shenghai/sh-demo/sandadmin` 的运行状态。
2. 清理打包产物中的无关或敏感文件（如 `node_modules`、`.DS_Store`、`output/`、临时日志、缓存、`.env` 等），核对两个插件的前后端源码和刚完成的 `shdemo-pkg4c` 平面图原比例与滚动修复都在源目录内完整一致。
3. 为两个仓库各自补齐：
   - `LICENSE`（MIT License，Copyright (c) 2026 supdger）
   - `.gitignore`（排除 `node_modules`、`vendor`、`.DS_Store`、`*.log`、`.env` 等）
   - `README.md`（简体中文：插件定位、适配 SandAdmin 1.x、数据库要求 MySQL 8.4、安装说明；`sand-oa` 的 README 明确写清依赖 `supdger/sand-spatial` 及独立仓库说明）
4. 使用本机已有 Git/GitHub 凭据（git commit 时加 `-c user.name="supdger" -c user.email="supdger@gmail.com"`，不改全局 git config），分别初始化并推送到：
   - `https://github.com/supdger/sand-spatial` 的 `main` 分支
   - `https://github.com/supdger/sand-oa` 的 `main` 分支
   （如果远端已有初始 README/LICENSE 提交，先 `git pull --rebase` 或检查后再整理提交，不粗暴覆盖已有有价值文件。）
5. 推送完成后，验证两个远端仓库 `git ls-remote` 均已包含最新 `main` 提交，并清理临时目录。
6. 在任务结果中写出 `RESULT.md`：
   - 前 5 行写清：两个仓库的 URL、推送后的 commit SHA、文件数、MIT LICENSE 与 README 核验状态、是否触碰主仓或 Demo 运行服务。
   - 末行精确写 `=== RUN COMPLETE ===`。
