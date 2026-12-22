你是 SandAdmin 1.x 核心安全与架构独立终审官（Sol）。请对已完成首轮 Sol 返修且 GitHub CI 全部 9/9 全绿的 3 张核心地基 PR 进行严格只读复审：

- PR #251（N01 插件生命周期与对象所有权双库表结构，base: main）
- PR #254（N04 KernelPaths 与 Webman 双模装配入口，base: main，独立无冲突）
- PR #252（N03 生命周期锁、租约与并发协议，当前 base: feat/1x-n01-lifecycle-db-schema-1221，须在 #251 之后合入）

仓库已克隆在 `./repo`，`origin/main` 与 `pr-251`、`pr-252`、`pr-254` 本地分支均已拉取完毕。

请逐张对照上一轮 `38-sol-audit-neon-wave2-n01-n06-1221` 的全部打回项做闭环复核（只读，不修改任何文件）：
1. **#251**：核验历史插件七态回填是否真正进入迁移流程且按真实启停证据区分 `enabled`/`disabled`、`DbalPluginRegistry`/`ScheduleClaim` 七态一致、PG/MySQL `sand_system_plugin_object` 尾空格语义等价与外键支撑索引对齐、`tools/check-db-schema.php` 对 D01 退役清单缺失/损坏 fail-closed、`0015–0040` 冻结区零改动。
2. **#254**：核验正式发包前 `vendor` 模式是否严格 fail-closed、`ComposerKernelAdapter` 是否校验 `composer.json`/`composer.lock`/`installed.json`/`realpath`、装配代次是否默认关闭且损坏/缺清单/签名失败一律拒启绝不静默回落。
3. **#252**：核验终态写入事务内是否持锁核验 owner/token/fence/过期时间并在提交前复核、L4 发布切换是否原子验证当前执行权与 fence、幂等重放与接管及 MySQL DDL 保护是否闭合、是否补齐真库并发测试（非仅 JSON/flock）。

输出格式（必须严格遵守）：
- 第 1 行必须是：`MERGE_ORDER: <空格分隔的通过 PR 号，按安全合入顺序，例如 MERGE_ORDER: 251 254 252；若全部不通过则写 MERGE_ORDER: NONE>`
- 注意：如果 `#251` 未通过，`#252` 不得出现在 `MERGE_ORDER` 中（因为 `#252` 依赖 `#251`）；`#254` 独立于 `#251`，只要自身通过即可独立进入 `MERGE_ORDER`。
- 随后逐张给出：结论（PASS / REJECT）、风险分级、逐条复核结果；若 REJECT 必须给出精确文件路径、行号与修改要求。
