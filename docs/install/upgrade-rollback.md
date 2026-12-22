# 升级与回滚手册

原则：升级先备份，回滚切上一版制品；生产不把迁移回退脚本当常规回滚手段。

## 升级前

1. 确认数据库备份或快照可用，且知道怎么恢复；
2. 备份上传文件目录（默认 `server/runtime/files`）；
3. 保存当前版本号、commit 或制品包；
4. 阅读新版 release notes，确认是否有必须手工处理的配置项；
5. 选低峰窗口，准备短暂维护提示。

## Docker 升级

```bash
git fetch --tags
git checkout <新版本tag>
docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build
```

MySQL 部署把文件名换成 `docker-compose.mysql.yml`。

如果新版包含迁移，按该版本 release notes 声明的统一迁移入口执行；不要手工执行来历不明的 SQL。升级后打开后台做人工检查。

## 宝塔/裸机升级

```bash
cd /www/wwwroot/sandadmin
git fetch --tags
git checkout <新版本tag>

cd server
composer install --no-dev --optimize-autoloader

cd ../admin-web
pnpm install --frozen-lockfile
pnpm build

cd ..
cp -R admin-web/dist/. server/public/

cd server
php start.php reload
```

发行包升级已自带 `server/public/index.html` 时跳过前端构建和复制。`reload` 后仍异常时，先 `php start.php stop`，确认无残留进程，再 `php start.php start -d`。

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

致命问题确认后：

1. 切回上一版制品或上一版 Git tag；
2. 重新安装上一版生产依赖和前端产物；
3. 重启 Webman；
4. 只有数据已被新版破坏时，才按备份恢复数据库和上传文件；
5. 回滚后重复上面的验收。

生产环境不执行迁移回退脚本。回退脚本只用于测试库验证，或刚上线未写入真实数据时由负责人明确确认的应急操作。

## 最少保留

- 上一版可运行制品；
- 上一份数据库备份；
- 上一份上传文件备份；
- 本版与上一版的版本号/commit 记录。
