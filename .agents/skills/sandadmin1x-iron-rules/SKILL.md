---
name: sandadmin1x-iron-rules
description: 在 SandAdmin 1.x 仓库做任何开发、文档、部署、验收或审查前必读的跨领域铁律：Webman 目录边界、Composer/vendor 边界、Docker 限制、临时文件清理、真实生产部署与全站人工验收、学习基准。
---

# SandAdmin 1.x 跨领域铁律

本 skill 是所有任务的底线；backend、frontend、plugin、ai-loop 等专项 skill 只能补充，不能削弱。

## Webman 目录铁律

1. `server/` 必须保持标准 Webman 宿主形态：`server/plugin/sandadmin/src/` 是 1.x 内核权威源码，`server/app/` 是薄壳，`server/config/`、`server/public/`、`server/support/`、`server/start.php` 按 Webman 宿主职责使用。
2. 前端唯一命名为 `admin-web/`；`sandadmin-artd` 禁止再作为目录名、配置值或新文档路径，旧 0.x Vue 前端不承接新页面。
3. 只有发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件，才由 Composer 自动装进 `server/vendor/`。
4. 未发包代码全部放在 `server/plugin/`；不手工改 `server/vendor/`，不把 `server/vendor/` 当源码仓库。
5. 学习和对照基准固定为 Webman 官方文档 <https://www.workerman.net/webman>、Webman 官方插件规范 <https://www.workerman.net/plugin/242>、SaiAdmin 6.x <https://github.com/saithink/saiadmin/tree/6.x>。

## 开发环境铁律

1. 开发严禁擅自启动独立 MySQL/PostgreSQL 容器；只有自动化测试可以在受控 CI 或仓库测试脚本里使用 Docker。
2. 不为了本地联调新造一套数据库、端口、目录或安装流程；优先复用仓库声明的开发环境和外部已备数据库。
3. 真实 `.env`、密钥、token、数据库口令不进仓库、不进截图、不进日志。

## 收尾与验收铁律

1. 任务结束必须清理全部临时截图、日志、报告、测试残留、临时脚本和 `output/`。
2. 所有交付必须经过真实生产部署；部署形态、反向代理和启动方式以 `docs/deploy/` 为准。
3. 所有交付必须按普通使用者视角人工验收全站页面：登录、核心菜单、表单、上传/下载、流式输出、退出或会话异常路径都要看过；只看接口、构建成功或单页冒烟不算完成。
4. 汇报时区分「改过文件」「本地检查过」「已提交」「已部署」「已人工验收」，禁止把静态检查说成生产验收。
