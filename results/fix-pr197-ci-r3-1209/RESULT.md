提交 SHA：9cd109a58f744c059a883e7819a87ad57887d9c9（`fix(tools): 登记 vite 配置测试剥离路径`，已普通推送 `HEAD:feat/web-unified-1208`，远端 SHA 已核对一致）
门禁输出：`bash tools/pre-merge.sh --fast` => `全部门禁通过`；`cd web && pnpm test && pnpm build` => `150 passed` 测试文件、`647 passed / 2 skipped`、Vite 生产构建成功
门禁输出：`bash tools/build-release.sh --self-check` => `PASS 未发现未登记的 dev-only 引用（8329 个文件）`、`PASS 生产包无免登录/dev 链符号残留（8182 个文件）`、`OK 自检通过`

## 修复内容

- 修改 `repo/tools/dev-only-paths.txt`：新增 `rm web/vite.config.test.ts`。
- 未修改 `web/vite.config.test.ts` 或 `web/vite.config.ts`，因此没有削弱 `VITE_ENABLE_MOCKS=true` 下相对/绝对 `outDir` 生产构建零 `mockServiceWorker.js` 残留的两条断言。
- 采用仓内既有规范：测试继续放在被测文件旁；含 dev/mock 符号的开发期测试登记进 `dev-only-paths.txt`，发布打包时由 `tools/strip-dev.php` 物理剔除。

## 验证记录

- 修复前复现：`php tools/check-dev-refs.php` 命中 `web/vite.config.test.ts` 的 `mockServiceWorker` / `VITE_ENABLE_MOCKS` 共 8 处并失败。
- 修复后同一门禁：`PASS 未发现未登记的 dev-only 引用（1925 个文件）`。
- `cd web && pnpm test && pnpm build`：150 个测试文件通过，647 个测试通过、2 个跳过，生产构建成功；日志 `web-test-build.log`。
- `bash tools/pre-merge.sh --fast`：全部门禁通过；日志 `pre-merge-fast.log`。本机 PHP CLI 默认 `memory_limit=128M` 导致 PHPStan 首次崩溃，未改仓库，仅通过本地 `PHP_INI_SCAN_DIR` 将 CLI 内存调为 1G 后重跑通过；除此之外无 FAIL。
- `bash tools/build-release.sh --self-check`：发布剥离输出明确包含 `rm web/vite.config.test.ts`；最终 `PASS 清单所列路径均不存在`、`PASS 未发现未登记的 dev-only 引用（8329 个文件）`、`PASS 生产包无免登录/dev 链符号残留（8182 个文件）`、`OK 自检通过`；日志 `release-self-check.log`。
- 推送：`git push origin HEAD:feat/web-unified-1208` 普通推送成功，`b3e062e..9cd109a`；日志 `push.log`。未 force push、未新建 PR、未合并 PR。

## 遗留说明

- `pre-merge --fast` 中命名/TypePHP 有既有 WARN，但门禁判定 FAIL=0；本次新增的一行清单未引入命名 FAIL/WARN。
- 发布自检提示未指定 `--package-trust-root`，这是自检模式既有 WARN，不影响本次 dev-only 剥离与符号扫描结论。

=== RUN COMPLETE ===
