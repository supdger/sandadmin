你现在对 `supdger/sandadmin` 刚由 Astra 修完最后 2 处 P1 的 1 号根部 PR #251 做最终只读安全与工程复审。

本地仓库在 `./repo`，分支为 `origin/main` 与 `pr-251`。
1. 只读审查，绝不修改 `./repo`。
2. 重点核验第 91 批 Sol 退回的 2 处 P1 是否已彻底闭环且无新 P0/P1：
   - 卸载日志绑定操作 ID、账本代次与目录指纹，清理故障后同版/新版重装并连续两次 `recover` 均保留新目录、manifest、版本、账本和执行资格，旧回滚快照不覆盖新代账本。
   - 首装与重装落为 `disabled`，经正式可达入口（`tools/package-ops enable` / 服务层 `recordEnable()`）转入 `enabled` 且失败可重试；OpenAPI 与生成产物同步，完整保留 `#268` AI 清退且与 `origin/main` 无冲突；`0015–0040` 104 份迁移零变更。
3. 第一行严格输出 `MERGE_ORDER: 251` 或 `MERGE_ORDER: NONE`，随后给出简明核验结论。
