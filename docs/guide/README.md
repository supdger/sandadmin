# SandAdmin 1.x 开发者与运维指南

这套文档面向插件开发者和部署维护者，语言以简体中文为准。接口、权限码、迁移和插件包结构如与本文不一致，以仓库内的 OpenAPI 契约、`AGENTS.md`、`.agents/skills/` 和实际 Release 验收证据为准。

## 阅读顺序

1. [架构总览与目录约定](architecture.md)：先弄清宿主内核、插件、前端、双库和常驻内存边界。
2. [插件开发指南](plugin-development.md)：用官方脚手架生成插件，再按 PackageOps 契约补齐业务实现。
3. [安装部署与运维手册](deployment-operations.md)：部署、升级、回滚、备份恢复和生产安全检查。

## 一分钟生成插件骨架

```bash
php tools/plugin-scaffold/bin/sand-plugin-init /tmp/sand-oa \
  --app=sand-oa \
  --title=办公自动化 \
  --resource=record

php tools/plugin-scaffold/bin/sand-plugin-check /tmp/sand-oa
```

生成结果包含：`plugin.json` 与宿主消费的 `manifest.json`、MIT `LICENSE`、PostgreSQL 15/17 和 MySQL 8.4 成对迁移、严格类型 PHP 后端骨架、Semi Design 前端骨架、真实数据库 PHPUnit 测试骨架和 Vitest 前端测试骨架。

`plugin.json` 是给开发者阅读和复制的清单入口；`manifest.json` 是当前 PackageOps 与宿主加载器实际消费的权威文件。脚手架把两者写成同一份内容，改动后必须保持逐字节一致。

## 硬性边界

- 不改 `server/src`、`web/src` 内核代码来“接入”某个业务插件；插件只经 manifest、扩展点、迁移和包内代码接入。
- 不引用已下线的 `sand-package`，不新增对旧 `sand-core` 基类、旧中间件或旧安装器的依赖。
- 不碰封存的 `0001`–`0007` 宿主迁移；新结构只写新的迁移文件。
- 插件表使用 `sand_<插件词干>_*` 前缀，不写 `sand_system_*` 内核表。
- 生产环境只查看、启用、停用插件；安装和升级走离线包加 CLI，不在生产网页通道执行。
