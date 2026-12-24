你现在对 `supdger/sandadmin` 的根部 PR #258（N05 契约生成与不可变 assembly 原子装配）做最终只读安全与工程复审，并给出可合入 `main` 的判定。

本地仓库已克隆在 `./repo`，分支如下：
- `origin/main`：当前主干基线（已含 #268）
- `pr-258`：PR #258 最新提交（CI 10/10 全绿）

## 严格规则
1. 只读审查，绝不修改 `./repo` 内任何文件。
2. 必须基于 `git -C ./repo diff origin/main...pr-258` 与实际源码核对最新 commit，并确认三方合入 `origin/main` 无冲突。
3. 重点逐条核验第 74 批退回的 3 处 P1 是否已彻底闭环且无新 P0/P1：
   - 正式发行入口（`build-release.sh` / `AssemblyManifest`）不再固定零插件装配，已有安装插件实例升级装配校验闭环。
   - `.publish` 目录不再以 0700 被打入归档。
   - `tools/contract-build` 支持离线外部签名接口，不再要求直接读取签名私钥。
4. 只有确认**零 P0/P1 阻断**且与 `origin/main` 无冲突，才输出 `MERGE_ORDER: 258`；否则输出 `MERGE_ORDER: NONE`。

## 输出格式（严格遵守）
第一行必须是且仅是：
- `MERGE_ORDER: 258`
或
- `MERGE_ORDER: NONE`

随后用简体中文给出简明逐条核验结论；若有未通过项，写明精确文件、行号与最低验收标准。
