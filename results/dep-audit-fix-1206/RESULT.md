这次把 `main` 上新披露且已有修复版本的依赖升好了：后端 PHPMailer 升到 7.4.1，`sandadmin-artd` 的 vue-i18n 和前端构建链升到修复线，`web` 的 dompurify 和 eslint 开发链也升到修复线。没有兼容修复版的只剩 wangEditor 间接带入的 i18next 20.6.1：上游 20.x 没有修复版，仓库补丁已修运行副本，`web` 里按规矩补登记了忽略和 2027-01-06 复查日期。另有一条 low 级 `minimatch@11.0.9` 只在 `web` 开发链里，修复版 11.0.10 因仓库 7 天供应链年龄限制当时还不能选；它不影响 high 档审计。PR 是 https://github.com/supdger/sandadmin/pull/162 ，ready、未合并，reviewer 最终 PASS。

## 交付物

- PR：https://github.com/supdger/sandadmin/pull/162
- 分支：`fix/dependency-audit-1206`
- 提交：`62e0e97226877151d1dcda25979df9b1a251dc66`
- 状态：OPEN、非 draft、`mergeStateStatus=CLEAN`；未合并。
- 本地证据目录：`/Users/supdger/agent-work/assistant/dep-audit-fix-1206/evidence/`

## 修复内容

- `server/composer.lock`：`phpmailer/phpmailer` 7.1.1 -> 7.4.1，覆盖 2026-12-04 披露的 8 条公告；`composer.json` 原约束已允许 7.x，未改。
- `sandadmin-artd`：`vue-i18n` / `@intlify/*` 11.4.18 -> 11.4.24；vite、tailwind/oxide、cross-spawn、brace-expansion、minimatch、nanoid、picomatch、browserslist、probe-image-size、terser、yaml 等 dev 构建链收敛到修复线。
- `sandadmin-artd` 必要约束调整：`vite-plugin-vue-devtools` `^7.7.6` -> `^8.2.1`（消除 vite 7 peer 冲突），`vue-tsc` `~2.1.6` -> `~3.1.8`（脱离旧 minimatch 漏洞链）。
- `web`：`dompurify` 3.4.18 -> 3.5.0；`typescript-eslint` 8.72.1 -> 8.74.0。
- `web/pnpm-workspace.yaml`：按仓库现有补丁事实登记 GHSA-6jcc-5g8w-32mx 忽略，理由是无兼容 20.x 修复版且 `patchedDependencies` 已修运行副本；复查日期 2027-01-06。
- 未改业务代码，未提交 `.env`、证据目录或临时产物。

## 剩余项

- `sandadmin-artd` audit 剩 1 条 moderate，但全部是既有 GHSA-6jcc-5g8w-32mx 忽略项；退出码为 0。
- `web` production audit 只剩同一已登记忽略项；退出码为 0。
- `web` 普通 audit 仍因 1 条 low `minimatch@11.0.9`（GHSA-3924-r96c-gp9w）退出码为 1；该依赖只在 `typescript-eslint` 开发链中，不影响 `--audit-level=high`。修复版 11.0.10 发布于 2026-11-30 19:39 UTC，生成锁文件时尚未满足 `web` 的 7 天 `minimumReleaseAge`，没有绕过供应链年龄约束。

## 验证结果

本地：

- `cd server && composer audit --locked`：exit 0，无公告。
- `cd sandadmin-artd && pnpm audit --prod`：exit 0。
- `cd sandadmin-artd && pnpm audit --audit-level=high`：exit 0。
- `cd sandadmin-artd && pnpm audit`：exit 0。
- `cd web && pnpm audit --audit-level=high`：exit 0。
- `cd web && pnpm audit --prod`：exit 0。
- `PHP_INI_SCAN_DIR=<临时 memory_limit=1G 目录> tools/pre-merge.sh --fast`：exit 0，全部门禁通过。首次本机默认 128M PHP memory limit 使 PHPStan worker 崩溃；临时环境只提高本地 CLI 内存，不改仓库配置。
- `cd server && vendor/bin/phpunit --testsuite unit,contract`：exit 0；1562 tests、10081 assertions、104 incomplete。
- `cd web && pnpm install --frozen-lockfile --ignore-scripts && pnpm typecheck && pnpm lint && pnpm test`：exit 0；536 passed、2 skipped。
- `cd sandadmin-artd && pnpm install --frozen-lockfile --ignore-scripts && pnpm build`：exit 0。
- `cd sandadmin-artd && pnpm lint`：exit 0；0 errors，934 warnings。
- `cd sandadmin-artd && pnpm peers check`：exit 0。
- `bash tools/build-release.sh --self-check`：exit 0；复审后的有效日志版本串为 `sandadmin-0.2.4-257-g62e0e97`，证明是在最终提交上运行。
- `php tests/http-error-data-test.php`：exit 0。
- `cd server && composer validate --strict --no-check-publish`：exit 0。
- `cd server && php bin/ci/check-release-tags.php`：exit 0。
- `git diff --check`：exit 0。

CI（PR #162 当前查询）：

- `dependency-audit`：pass。
- `快档：pre-merge --fast（本地同一套门禁）`：pass。
- `phpstan`：pass。
- `phpunit`：pass。
- `security-regression`：pass。
- PostgreSQL 15 / 17 集成：pass。
- MySQL 8.4 集成：pass。

本地没有配置 `PRE_MERGE_DB`，所以未跑完整 `tools/pre-merge.sh --full`；数据库集成由上述 CI 矩阵覆盖。

## 独立 review

- reviewer 初审发现 `build-release` 自检证据是在提交前生成、版本串仍对应 main，判 REJECT。
- 已在最终提交 `62e0e97` 上重跑 `bash tools/build-release.sh --self-check`，替换证据；reviewer 复审确认版本串为 `0.2.4-257-g62e0e97`、证据链一致，最终结论 PASS。

## 模型与代理

- 已核对 `swe-2-1-high` 在 `~/agent-work/assistant/models.txt` 标为 Free。
- 主会话使用 SWE-2.1 High；唯一子代理为本目录 `reviewer`（同为 `swe-2-1-high`）。
- 未使用收费模型、ChatGPT CLI 或 Antigravity。

=== RUN COMPLETE ===
