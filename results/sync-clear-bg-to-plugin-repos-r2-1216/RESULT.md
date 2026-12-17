sand-spatial：已同步并已推送 origin/main；最新 commit SHA：bb498135209c5dc3b442bfd14c413de30cb63168；变更文件列表：web/floorplan/useAuthorizedImageUrl.ts
sand-oa：源码已与独立仓库一致，无改动，已跳过提交/推送；最新 commit SHA：759d981f966cb7610cd9a347a43d7ea3a493a477；变更文件列表：无
保留文件：两个仓库远端自有 LICENSE、.gitignore、README.md 均未修改。
只读对比结果：按排除规则比较后 sand-spatial 101 个文件、sand-oa 60 个文件均 missing=0 / modified=0 / extra=0。
远端确认：sand-spatial main=bb498135209c5dc3b442bfd14c413de30cb63168；sand-oa main=759d981f966cb7610cd9a347a43d7ea3a493a477；未 force-push，未修改 sh-demo。

## 同步内容

- sand-spatial：提交 `bb498135209c5dc3b442bfd14c413de30cb63168`（`Sync clear background image state cleanup`），仅修改 `web/floorplan/useAuthorizedImageUrl.ts`。
- 该修改在受保护底图的下载 effect 清理阶段同步清空匹配 `fileId` 的 blob URL 状态，避免清除或切换底图后旧 blob 状态残留。
- sand-oa：克隆后按同一排除规则与 `/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-oa` 对比，无新增或修改文件，因此未创建新提交。

## 范围与排除规则

- 源目录只读使用：`/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-spatial` 与 `/Users/code/htdocs/shenghai/sh-demo/sandadmin/plugins/sand-oa`。
- 同步时排除：`node_modules/`、`vendor/`、`.DS_Store`、`.phpunit.result.cache`、`output/`、`.env`、`*.log`。
- 同步时额外排除根级 `README.md`、`LICENSE`、`.gitignore`，以保留独立仓库自有文件。
- 未触碰 `supdger/sandadmin` 主仓、`brain6`、`pet_retail`、进销存，也未操作 `8791`、`5174`、`3307`、`8787`、`3006` 服务。

## 验证证据

- `git diff --check`：通过，无输出。
- 推送输出：`d1225aa..bb49813  main -> main`。
- `git ls-remote https://github.com/supdger/sand-spatial refs/heads/main`：`bb498135209c5dc3b442bfd14c413de30cb63168`。
- `git ls-remote https://github.com/supdger/sand-oa refs/heads/main`：`759d981f966cb7610cd9a347a43d7ea3a493a477`。
- 提交后两个临时工作区均为 clean；哈希对比结果：`sand-spatial: missing=0 modified=0 extra=0 compared_files=101`，`sand-oa: missing=0 modified=0 extra=0 compared_files=60`。
- 临时克隆目录及本次临时路径文件已清理。

=== RUN COMPLETE ===
