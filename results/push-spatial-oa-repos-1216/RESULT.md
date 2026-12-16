仓库：https://github.com/supdger/sand-spatial ；https://github.com/supdger/sand-oa
推送后 commit SHA：sand-spatial=d1225aa9a288c2dcc54cfdd127606d8aefcb9443；sand-oa=759d981f966cb7610cd9a347a43d7ea3a493a477
文件数：sand-spatial=104；sand-oa=63
MIT LICENSE 与 README 核验：通过；两仓库 LICENSE 均为 MIT 且 Copyright (c) 2026 supdger，README 均含插件定位、SandAdmin 1.x、MySQL 8.4、安装说明；sand-oa README 明确依赖 supdger/sand-spatial 且说明独立仓库/独立插件
主仓或 Demo 运行服务：未触碰；未修改 /Users/code/htdocs/shenghai/sh-demo/sandadmin 主仓或源目录，未启动/停止/reload/干扰 8791、5174、3307、8787、3006 服务

## 最终结论

- 独立验收：PASS。
- 远端 main 核验：sand-spatial=d1225aa9a288c2dcc54cfdd127606d8aefcb9443（104 文件），sand-oa=759d981f966cb7610cd9a347a43d7ea3a493a477（63 文件）；推送后本地 HEAD 与远端 main 一致。
- 未 force-push：sand-spatial 初始提交 8cfa7ebb669703c3b2c02bebef7d35f01580b434 仍在 HEAD 祖先链；sand-oa 初始提交 72aea31ca58cdf2eb3ff1bfb3cdf115da5b8cf05 仍在 HEAD 祖先链。
- 远端已有内容处理：两个远端初始提交均只含简短 README；已吸收其插件定位表述并以普通提交演进历史，未粗暴覆盖有价值内容。

## 源一致性结论

- sand-oa 与源目录一致；仓库相比源仅增加仓库级 `.gitignore`、`LICENSE`，`README.md` 为仓库级增强。
- sand-spatial 与发布快照一致；发布收口时的逐文件核对为 missing=0、unexpected_changed=0，仓库相比源仅增加仓库级 `.gitignore`、`LICENSE`，`README.md` 为仓库级增强。
- 源目录曾出现 `.phpunit.result.cache`，已按缓存文件排除，未进入仓库。
- 发布后外部继续改动说明：`web/floorplan/useAuthorizedImageUrl.ts` 在发布完成后于源目录又被外部修改（独立验收记录 mtime Dec 16 02:34）；这是发布后源变化，不是本轮漏拷，也不构成本轮失败。

## shdemo-pkg4c 核验摘要

- 源和仓库中均未发现字面量 `shdemo-pkg4c`；按关键实现证据核验通过。
- `sand-spatial/web/floorplan/imageAspectRatio.ts` 含 `readFileAspectRatio`、`useImageAspectRatio`、`resolveAspectRatio`。
- `sand-spatial/web/floorplan/FloorPlanCanvas.tsx` 含 `PlanBackground`、`measuredImageRatio`、`canvasHeight`、`preserveAspectRatio="xMidYMid meet"`，并通过 `shouldFillHeight`、`min-h-0`、`overflow-hidden`、侧栏 `overflow-y-auto` 支撑平面图原比例显示与滚动布局。
- `sand-spatial/web/floorplan/FloorPlanEditorPage.tsx` 上传底图时读取原图比例并写入 `aspect_ratio`，界面含“底图比例自动跟随原图”。
- `sand-spatial/web/floorplan/FloorPlanCanvas.test.tsx` 含“确认后清除底图只清空底图字段，撤销可找回且房间绑定保留”用例。
- `sand-spatial/tests/Floorplan/Integration/FloorPlanServiceTest.php` 覆盖底图字段与 `aspect_ratio` 的清除、重传和历史版本恢复。
- `sand-oa/web/floorplans/OaPlanWorkspace.tsx` 在全屏工作台使用 `minHeight: 0, overflow: 'hidden'`、`h-full min-h-0`、`min-h-0 flex-1`，并传递 `shouldFillHeight` 与 `onBackgroundAspectRatioChange`。

## 卫生、扫描与检查

- 高置信密钥模式扫描：两仓库均 0 命中；未输出任何密钥值。
- 敏感/垃圾文件扫描：`node_modules`、`vendor`、`.DS_Store`、`.env`、`.env.*`、日志、输出目录、PHPUnit 缓存、归档包、超过 1MB 文件均 0 命中。
- `php -l`：sand-spatial 51 个 PHP 文件失败 0；sand-oa 26 个 PHP 文件失败 0。
- `manifest.json` / `plugin.json` / `composer.json` JSON 解析通过；`git diff --cached --check` 无输出；仓库内容审查记录/复核通过。
- sand-oa 源既有 `composer.lock` 已保留；未安装依赖、未运行构建。

## 未运行范围

- 未运行前端 typecheck/test/build、PHPUnit 全量测试、宿主安装、迁移执行、接口联调或线上验证；本结果证明独立仓库 main 发布、静态卫生与验收要求通过，不证明宿主运行或线上行为。

## 收尾

- `/tmp/stage-plugins-1216` 与 `/tmp/verify-plugins-1216` 已清理。
- 清理前已确认两个路径均为本次任务临时目录且不是 symlink；未删除任何其它目录。
=== RUN COMPLETE ===