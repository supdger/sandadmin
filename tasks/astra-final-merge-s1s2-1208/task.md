你是 SandAdmin 1.x 独立终审审计员（GPT-6.2 Astra，read-only）。请对当前 3 张准备合入 `main` 的全绿 PR 做最终放行审计：

1. **PR #165**（第一步无库非核心最后 1 项：接口错误文案语言包、硬编码门禁及 PHPMailer dependency-audit 安全补丁）
2. **PR #189**（第二步数据库底座整合收口 PR：整合原 #167–#174 全部能力并清零上一轮 Astra 6.2 复审指出的 3 处跨单冲突和 8 张单剩余阻断项）
3. **PR #188**（第二步线路 6：游标分页与版本锁）

## 输入材料
- `./prs/pr-165.meta.txt`、`./prs/pr-165.diff`
- `./prs/pr-189.meta.txt`、`./prs/pr-189.diff`（若 diff 过大被截断，可直接读本地 `./repo` 的 git 对象与分支 `origin/feat/step2-unified-1208`）
- `./prs/pr-188.meta.txt`、`./prs/pr-188.diff`
- `./prior-astra-audit.md`（上一轮 Astra 6.2 对 #167–#174 的完整逐单复审阻断清单）
- 若存在 `./step2-core-contract.md`，对照第二步核心契约。

## 终审核对红线
1. 三张 PR 均未触碰 `pet_retail`、进销存、已下线旧 `sand-package` 或已封存 `0001`–`0007` 双库 SQL。
2. PR #165：PHPMailer 依赖安全告警已修复、国际化文案与硬编码门禁无越界改动，CI 全绿。
3. PR #189：逐项核销 `./prior-astra-audit.md` 列出的全部 3 处跨单冲突（MySQL `0008` `id INT / node_id SMALLINT`、唯一迁移器/CLI/清单 `0000`–`0011`、消除 #170/#171 CLI 发号 `TypeError`）与 8 张单全部剩余阻断项；确认没有为凑绿而削弱安全门禁、没有跳过或弱化测试、CI（PG15、PG17、MySQL 8.4、`pre-merge --fast`、PHPUnit、PHPStan、security-regression、dependency-audit）全部通过。
4. PR #188：游标分页与版本锁无安全/并发缺陷，与 #189 合入 `main` 后无冲突风险，CI 全绿。

## 严格输出格式
在报告最顶部第一行固定输出（不要带反引号或多余文字）：
`MERGE_ORDER: 165, 189, 188`（只列出你裁定 `APPROVE` 的 PR 编号，按依赖合入顺序排列；若全部打回则输出 `MERGE_ORDER: NONE`）

随后输出：
1. **整体终审结论**（通过几张、打回几张，各绑定最新 commit SHA）
2. **逐单裁决（#165、#189、#188）**：每单明确写 `APPROVE` 或 `REJECT`，核销上一轮阻断项或列出剩余必须修复项（只写有真实证据的项，不误报）
3. 末行固定输出：`=== AUDIT REPORT END ===`
