## 任务：将「清除底图」最新改动同步推送至 `sand-spatial` 与 `sand-oa` 独立仓库（重试）

### 硬性约束
- 只使用免费模型 `swe-2-1-high`，严禁调用任何收费模型或收费子代理。
- **绝不修改** `/Users/code/htdocs/shenghai/sh-demo` 下的任何源码或运行状态，不触碰 `supdger/sandadmin` 主仓、`brain6`、`pet_retail`、进销存，不干扰 `8791`、`5174`、`3307`、`8787`、`3006` 服务。
- 严禁 force-push，保留远端 `LICENSE`、`.gitignore` 与 `README.md`。

### 执行步骤
1. 在临时目录分别 clone `https://github.com/supdger/sand-spatial` 和 `https://github.com/supdger/sand-oa` 的 `main` 分支。
2. 只读对比 `/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-spatial` 与 `plugins/sand-oa` 最新源码（排除 `node_modules`、`vendor`、`.DS_Store`、`.phpunit.result.cache`、`output/`、`.env`、`*.log`），把新增/修改的代码（主要是「清除底图」功能及相关测试）同步复制到临时仓库中（保留各仓自己的 `LICENSE`、`.gitignore`、`README.md`）。
3. 对有改动的仓库使用 `-c user.name="supdger" -c user.email="supdger@gmail.com"` 提交并推送到 `origin main`；无改动的仓库跳过提交并如实说明。
4. 清理临时目录，写出 `RESULT.md`，前 5 行写清两个仓库的同步状态、最新 commit SHA 和变更文件列表，末行精确写 `=== RUN COMPLETE ===`。
