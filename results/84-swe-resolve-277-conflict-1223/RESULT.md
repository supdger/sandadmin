# RESULT：合并 origin/main 到 docs/1x-oss-release-and-prod-baseline-1222 并解决冲突

执行时间：2026-12-23（本地）。执行者：dv-implementer 子代理。仓库：supdger/sandadmin（HTTPS 克隆，gh keyring 凭证）。

## 最终结果

- **最新提交 SHA**：`8fd7e4f05c8e5e582173fc13d0b74179683aca26`
- **合并父提交**：
  - 父 1（分支侧）：`d0a228a15c76a55bc279536e2cb5fcf3460ce61c`（fix: close remaining production baseline gaps）
  - 父 2（main 侧）：`0f5b310f9f6ab9b14ce22bf1f8bdc3885a3ba570`（feat(plugin): S08 N00 插件脚手架与探针插件 (#263)，origin/main 顶点）
- **signoff**：`Signed-off-by: supdger <supdger@163.com>`（git commit -s，未 amend）
- **推送**：`git push origin HEAD:docs/1x-oss-release-and-prod-baseline-1222` → `d0a228a1..8fd7e4f0`，退出码 0，普通推送（无 force/no-lease），未碰 main/master，未建 PR。

## 冲突文件清单与解决方式

4 个冲突文件全部位于 docs/deploy/，均为两侧整体改写同一文件造成：

| 文件 | 解决方式 |
| --- | --- |
| docs/deploy/nginx-sandadmin.conf | 并集：保留 main 的 map/WebSocket、安全响应头、`/var/www/sandadmin` 路径（与权威模板一致），补回分支的上传目录禁直出警示注释与 certbot/SSE 说明注释 |
| docs/deploy/baota-sandadmin.conf | 并集：保留 main 的 80→443 跳转、HTTPS server 块、安全响应头、WebSocket，补回分支的「不要恢复任何 uploads 静态别名」「禁止 alias server/runtime/files」警示注释 |
| docs/deploy/README.md | 并集：main 的权威文档指引（docs/install/*、发行制品、回环、HTTPS-only）+ 分支的详细操作步骤、日志防爆磁盘、易错点表（含上传鉴权、Forwarded 清空两行安全语义） |
| docs/deploy/troubleshooting.md | 并集：main 的制品导向排错行 + 分支的 `/uploads/` 严格禁止直出排错行；main 侧「需要直出再核对 alias 路径」的旧排错行按 #277 口径收敛为禁止直出——该行与合并后 DEPLOYMENT.md 的强制禁令直接矛盾，且 check-production-baseline.php 要求 DEPLOYMENT.md 维持禁令，保留它会造成文档自相矛盾并弱化 #277 P1a 修复 |

**为保持 main 文档声明的一致性 invariant**（README：「本目录两份模板与 deploy/ 下的权威模板保持一致」），把同样的警示注释同步补进了 `deploy/nginx/sandadmin.conf` 与 `deploy/bt-panel/nginx-bt.conf` 两份权威模板（仅注释，无 nginx 行为变化；测试对这两份文件只做 grep 匹配，无字节一致性校验）。除此 6 个文件外未做任何主动改动。

## 验证命令实测结果

| 命令 | 退出码 | 关键输出 |
| --- | --- | --- |
| `php tools/check-production-baseline.php` | 0 | `PASS 生产部署基线：附件鉴权、witness 挂载、MySQL TLS、日志容量保护齐备` |
| `bash tools/pre-merge.sh --fast` | 0 | `全部门禁通过`（24 个门禁步骤全过：php -l、契约一致性、路由权限、生产基线、compose 渲染、危险函数/三禁令/出站 HTTP 扫描、dev-only、双库迁移、TypePHP、PHPStan level max、deptrac、命名自查、基线只减不增、前端 tsc/eslint/vitest 142 文件 636 测试通过、PHPUnit unit Tests: 2012, Assertions: 12750）。完整日志存于 `premerge-fast.log`（本目录） |
| `git diff --check` | 0 | 无输出（干净） |

说明：
- 首次跑 pre-merge 时因 `server/vendor` 未安装失败（环境问题，非合并造成）；按脚本自身提示 `cd server && composer install`（退出码 0）后复测全过。
- 额外自查 `git diff --check HEAD^1 HEAD` 有 9 处 "new blank line at EOF" 警告，全部位于 origin/main 原样带入的 fixture/template 文件（已逐字节核对与 origin/main 完全一致，属 main 既有内容，非本次合并引入），未扩大改动去修。
- 命名自查由 pre-merge 内置门禁执行（diff 模式对照 origin/main）：FAIL=0；1 条 WARN（`StdoutLogCap.php:81 $finalSize`）属分支既有代码、非本次合并改动，未扩大范围处理。

## #277 三项 P1 保留证据（合并后工作树）

- **P1a** SECURITY.md:75-77：`私有附件只能经带鉴权的后端下载接口 /api/admin/v1/files/{file_id}/download 访问，禁止通过 /uploads/ 或任何指向 server/runtime/files 的公开静态 alias 直出`；全文件无残余直出指引。DEPLOYMENT.md:24 同为禁止口径并含「必须先删除原有的 `/uploads/` `location`/`alias`」。
- **P1b** `server/plugin/sandadmin/src/Infra/Log/SizeRotatingFileHandler.php` `closeStaleStream()` 内：`clearstatcache(true, $this->url);`（第 157 行）保留。
- **P1c** `docker-compose.prod.yml:191`：`MYSQL_PWD="$${MYSQL_PASSWORD}"`（compose 双美元转义原样保留，未退化为 shell 展开）。

## origin/main 安全加固保留证据

- PG 非超管：`deploy/docker/bootstrap-pg-role.sh:55/75` `ALTER ROLE sandadmin WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS`；compose 含 `pg-role-bootstrap` 服务。
- 回环绑定：`deploy/docker/docker-compose.pg.yml:36` 与 mysql.yml `SANDADMIN_SERVER_LISTEN: http://127.0.0.1:8791`；两套 compose 均无 `0.0.0.0`。
- 生产制品：`deploy/release-artifact.sh`、`tools/strip-dev.php`、`Dockerfile.server` 的 strip-dev/compiled 标记均在；deploy-static-test 要求的文件齐备（pre-merge 全过即覆盖）。
- main 新增的安全响应头（X-Frame-Options/HSTS/nosniff 等）与 WebSocket 反代在合并后的两份 nginx 模板中完整保留。

## 临时目录清理

- 临时克隆 `repo/`（含 composer vendor、phpunit cache 等全部临时产物）已在推送成功后 `rm -rf` 删除；工作目录根部其他文件未动。本目录新增仅有 `RESULT.md` 与 `premerge-fast.log`（验证证据）。

## 与契约的偏离

1. 除 4 个冲突文件外，额外编辑了 `deploy/nginx/sandadmin.conf`、`deploy/bt-panel/nginx-bt.conf` 两份权威模板：仅补入与 docs/deploy 副本一致的禁直出警示注释，以同时满足「两边安全语义都保留」和 main 的「docs 副本与权威模板保持一致」invariant。无行为变化。
2. troubleshooting.md 中 main 侧「/uploads/ 可选直出」的旧排错行未保留：该行是 merge-base 遗留、main 从未主动加强的弱安全口径，与 #277 修复及合并后 DEPLOYMENT.md 强制禁令直接冲突；按「两边安全语义都保留」取更严格口径。

## 未完成事项

无。全部授权范围内步骤完成：克隆→对齐分支→merge origin/main→解冲突→三项验证全过→signoff 提交→普通推送成功→临时克隆已删除。
