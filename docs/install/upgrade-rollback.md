# 升级与回滚手册

原则：先备份，再升级；新版必须先完成受控迁移并通过 `/health/ready`，才能接流量。迁移失败时就地阻断和安全重试，不跳过迁移，不手工放行。

## 升级前

1. 做数据库备份或快照，确认知道怎么恢复；记录备份编号/快照号，它就是下面的 `--recovery-point`；
2. 备份上传文件目录。制品部署的上传文件在 `<部署根目录>/shared/runtime/`；
3. 保存当前版本号和当前制品包；
4. 阅读新版 release notes，确认是否有必须手工处理的配置项；
5. 选低峰窗口，准备短暂维护提示。

## Docker 升级

Docker 镜像构建本身会执行开发代码剔除并标记 compiled 制品；Compose 的 installer 会在后端启动前处理首装或存量升级的受控迁移，后端健康检查使用 `/health/ready`。

```bash
git fetch --tags
git checkout <新版本tag>
bash deploy/docker/init-env.sh
SAND_UPGRADE_RECOVERY_POINT=<数据库备份或快照编号> \
  docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build
```

MySQL 部署把文件名换成 `docker-compose.mysql.yml`。PostgreSQL 老部署的 `.env` 没有 `POSTGRES_APP_PASSWORD` 时，上面的 `init-env.sh` 只会在末尾补一个新的业务账号口令，不会覆盖既有密码和密钥；缺少它时新版 Compose 会拒绝启动。

升级后确认：

```bash
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env ps
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env exec -T server php /usr/local/bin/sandadmin-health-ready
```

如果 installer 退出非零，先按它的迁移诊断修复，再带同一个 `SAND_UPGRADE_RECOVERY_POINT` 重跑同一条 `up -d --build`。没有真实备份或快照编号时它会拒绝升级，不会自动编一个恢复点。不要绕过 installer 直接启动后端。

## 宝塔/裸机升级

生产服务器只消费 `sandadmin-<版本>.tar.gz` 发行制品；不要在生产服务器上从源码树执行 `git checkout`、`composer install`、`pnpm install`、`pnpm build` 或手工复制 `admin-web/dist`。

上传新制品后执行：

```bash
cd /www/wwwroot
PKG=sandadmin-<新版本>.tar.gz
TOP=sandadmin-<新版本>
tar -xOf "$PKG" "$TOP/deploy/release-artifact.sh" > release-artifact.sh
sudo env PHP_BIN=/www/server/php/84/bin/php bash release-artifact.sh upgrade "$PKG" /www/wwwroot/sandadmin \
  --recovery-point=<数据库备份或快照编号> \
  --systemd-service=sandadmin
rm -f release-artifact.sh
```

用 supervisor 时把 `--systemd-service=sandadmin` 换成 `--supervisor-program=sandadmin`；只有手工直接守护 Webman 时才两个参数都不传。脚本固定按这个顺序执行：

1. 解包并校验新版制品，确认生产路由表没有开发登录、开发 MCP、演示路由；
2. 停止当前服务，阻断升级期间流量；
3. 原子切换 `current` 到新版制品；
4. 执行 `migrate.php up --recovery-point=<备份或快照编号>`；
5. 执行 `sand:reconcile-admin` 幂等对账内置管理角色权限；
6. 启动新版；
7. 等待 `/health/ready` 返回就绪。

迁移或权限对账失败时脚本原样返回对应退出码，服务保持停止，新版不会接流量。修好数据库，或按 `migrate.php diagnose/reconcile` 输出结案后，重跑同一条 upgrade 命令即可；已经解包的制品会重新校验并复用，权限对账可安全重复执行。`/health/ready` 失败时脚本会再次停止服务，修好以后同样重跑原命令。不要绕过脚本手工 `start`，也不要先恢复 Nginx 流量再补迁移和对账。

## 升级后验收

至少按普通使用者检查：

- 登录页能打开，管理员能登录；
- 核心菜单和列表页正常；
- 一个表单能保存；
- 上传/下载一个允许类型文件；
- 流式输出逐步出现；
- 退出登录后受保护页面回到登录页；
- 服务器无临时截图、日志、报告和 `output/` 残留。

## 回滚

致命问题确认后，优先切回上一版制品，必要时恢复备份。生产不把迁移回退脚本当常规回滚手段。

```bash
cd /www/wwwroot/sandadmin
bash current/tools/rollback-release.sh --root /www/wwwroot/sandadmin <上一版制品目录名>
sudo systemctl restart sandadmin
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8791/health/ready
```

数据库升级过扩展版本（`0042` 起）后直接切回上一版，不需要执行迁移回退脚本：这些版本在账本里记为 `host:expand` 命名空间，上一版只核对自己认识的 `host` 行。

如果新版已经写入的数据与旧版不兼容，先停机，再按升级前备份恢复数据库和 `shared/runtime/`，最后切回旧制品并重复验收。迁移回退脚本只用于测试库验证，或刚上线未写入真实数据时由负责人明确确认的应急操作。

## 最少保留

- 上一版可运行制品；
- 上一份数据库备份或快照编号；
- 上一份上传文件备份；
- 本版与上一版的版本号记录。
