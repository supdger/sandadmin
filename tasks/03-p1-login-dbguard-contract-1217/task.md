# 任务：SandAdmin 1.x 架构归位与极简部署 — 优先级 1（登录闭环 + 独立启动 + 防连库挂死 + 端口 8791）

## 铁律（必须严格遵守）
1. **模型与子代理**：本任务只用默认免费 SWE 模型执行；严禁调用任何收费模型或任何子代理。
2. **数据库与环境**：严禁擅自新建或启动独立 MySQL/PG 容器或额外数据库实例；不要修改 `/Users/code/htdocs/shenghai/sh-demo` 里的演示数据；不要触碰 `pet_retail`、进销存、`brain6`。
3. **清理垃圾**：结束前清理本任务产生的所有临时文件、日志、截图、临时目录（如 `output/`），保证工作区干净。
4. **学习基准**：不确定怎么设计时，直接参考本机已拉取的 SaiAdmin 6.x 源码与 Webman 规范（可查阅 `results/01b-study-saiadmin6x-and-webman-plugin242-1217/RESULT.md` 与 `results/02-fable52-and-astra63-1x-webman-arch-1217/RESULT.md`）。

## 任务目标（在 `supdger/sandadmin` 主仓落地 1 个高质量 PR）
先在本地干净工作区（如 `~/agent-work/pub-sandadmin` 或临时工作区，切勿破坏正在用的目录）拉取 `origin/main` 并快速核对在途 PR 分支 `origin/feat/server-web-contract-wiring-1214`（PR #209）与 `origin/chore/default-backend-port-8791-1215`（PR #213）的可复用改动，然后基于 `origin/main` 创建新分支 `feat/1x-p1-login-dbguard-standalone-1217`，完成以下 4 项核心改动：

1. **真实账号密码登录与管理员初始化闭环**
   - 补齐后端真实账号密码登录接口（`POST /api/admin/v1/auth/login`、`POST /api/admin/v1/auth/logout`、`GET /api/admin/v1/auth/me`，优先复用 PR #209 中已验证的安全实现，对齐前端 `web/src/api/auth.ts` 的请求与响应结构）。
   - 提供幂等的 CLI 管理员初始化命令（如 `php webman sand:init-admin` 或兼容现有 CLI 入口），支持指定或生成初始管理员账号密码；若已有管理员则不覆盖密码，明确提示。
   - 保留开发免登录作为显式开发选项，但不再作为唯一登录途径，确保经过 Nginx/宝塔反代后可用账号密码正常登录。

2. **解除 `server/` 对上级 `../contract/openapi.yaml` 的硬依赖**
   - 修复 `ContractIntegrityGuard` / `GeneratedIntegrity` 等启动检查：当 `server/` 被单独部署到目标机器（不存在上级 `../contract/openapi.yaml`）时，允许使用 `server/` 内部自包含的契约副本或跳过源码仓级校验，绝不抛出 `RuntimeException` 拒绝启动。
   - 保留开发期/CI 期的契约一致性校验能力。

3. **修复连不上数据库时进程无限崩溃与接口挂死**
   - 修复启动守卫（如 `LegacyIdGuard`、`IdGeneratorGuard` 等）在数据库暂不可达时的致命退出循环：确保 `/health/live` 在无数据库连接时也能毫秒级返回 200；业务 API 在连库失败时快速返回 HTTP 503 与可读 JSON 错误信息（带排查提示），绝不无限重启或阻塞超时。

4. **默认端口统一为 `8791` 与 `.env.example` 精简**
   - 整合 PR #213 的 8791 默认端口配置，统一后端默认监听 `8791`、前端代理指向 `8791`。
   - 精简 `server/.env.example` 顶部核心必填项（数据库、端口、站点地址、密钥），让人类复制改几行就能跑，高级项放到下方可选区。

## 验收与提交
1. 运行 PHP 语法检查（`php -l`）和仓库现有的单元测试/静态检查，确保新增/修改代码全部通过，无新增回归。
2. 推送分支 `feat/1x-p1-login-dbguard-standalone-1217` 到 `supdger/sandadmin`，创建 PR 到 `main`（写清改动要点、测试结果、复用了哪些在途 PR）。
3. 清理所有临时文件与日志，将结果写入 `RESULT.md`（包含：PR 链接、4 项改动摘要、测试命令与结果、下一步优先级 2 目录归位的衔接说明）。
4. 最后一行必须输出：`=== RUN COMPLETE ===`
