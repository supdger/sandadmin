# Changelog

本项目的用户可见变更记录遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)
通用格式，并使用语义化版本号。`0.x` 阶段仍可能在次版本号中引入不兼容变化；
每次升级前必须阅读对应版本条目与发行说明。

## [Unreleased]

本段用于登记已合并但尚未进入正式 release 的用户可见变化；发布时移动到新版本号下。

### Added

- 补齐 1.x 开源发行与生产部署文档：README 5 分钟本机跑通、生产部署手册、安全边界说明、宿主机 logrotate 示例，以及带容器日志上限、数据库 TLS 初始化、外部 `.env`/runtime 挂载和 MySQL binlog 过期配置的 `docker-compose.prod.yml` 参考编排。

### Changed

- 生产部署文档与 Nginx/宝塔模板统一改用发行包内 `server/public` 作为静态根，明确 `admin-web/` 只是源码目录、生产编译制品不在生产安装或升级插件。

### Fixed

- 文件管理的「清理」按钮不再每次都报失败：后台任务会真正删除登记过用途、已无引用且上传超过 30 天的附件，正在用作头像或安装包的文件不会被清理。
- MySQL 下后台任务在同一秒内重复上报相同进度时，不再被误判为租约失效而失败。
- 插件页面不再因缺少运行清单接口而打不开：新增只读接口 `GET /api/admin/v1/plugins/runtime`，返回已启用插件及其页面入口。
- 插件列表与详情改读实际安装记录，不再显示内置示例；网页未开放插件操作时不再显示启用、停用按钮。

## [0.2.4] - 2026-11-16

### Security

- 安全发布，对应 GHSA-vq7f-m265-jf3w（根因公告 GHSA-pr9j-xpm5-jprg）：依赖下限提升为 Sand Core `^0.2.10`、SandPackage `^0.2.26`（含网页终端修复与安装路由收口 GHSA-g7rv-6hmp-476c）；升级后须按发行说明更换 JWT 密钥并排查访问日志。
- 宿主 debug 默认关闭、生产环境拒绝开启；后台移除 HTTP 终端入口并加执行函数门控；修改密码后吊销该账号全部会话；新增依赖审计工作流。

### Added

- 新增 `server/plugin/sandadmin/src` 1.x 模块层（`/api/admin/v1`）：公告、组织域、选项组、通知、菜单、工作台、个人域、插件包等接口。
- 组织创建支持幂等键、`base_version` 乐观锁、`dict_item_ref` 引用追踪、插件卸载停用扩展（`suspend_time`）。
- 新增 `SAND_DEV_LOGIN` 本机开发一键登录。
- 新增开发中预览工程 `admin-web/`（React 19 + Semi Design）；本版本的安装与发布仍以 `旧 Vue 前端` 为准，受管载荷与 SandPackage 0.2.26 对齐。
- 工程治理新增依赖审计 CI、`AGENTS.md`、`RELEASE-CHECKLIST.md`、`tests/` 宿主验证脚本，require-dev 引入 PHPUnit 与 PHPStan，LICENSE/NOTICE 补齐双版权行。

### Changed

- 附带宿主迁移 0004–0007（release_version 1.1.0），由迁移执行器逐迁移事务自动执行：0004–0006 兼容；0007 为破坏性迁移，只改 `sand_system_metric_sample`（列改名并把字节列换算为 MB/GB，丢精度、不能逆向）。升级前须备份数据库，回退须程序代码与数据库一起回到备份。
- 管理端 `旧 Vue 前端` 交互收口：操作列与确认弹窗统一、空状态、升级进度封顶 90%、`dev=1` 门控等。
- 插件目录跟进 SandIAM 0.9.5、SandAI 0.4.8、sandworkflow 1.0.8、SandLicense 0.1.2。
- 从低于 Sand Core 0.2.7 升级的实例仍须在目标库手动执行一次幂等的 `server/plugin/sandadmin/db/update-0.2.7.pgsql`；本发行不自动升级已有部署，已有实例需更新依赖并重新构建、发布管理端。

### Fixed

- 修复 macOS 下 libpq 建立 PostgreSQL 连接时的 GSSAPI 加密协商与 webman worker fork 叠加、导致 worker 以 SIGSEGV（exit status 11）崩溃的问题：进程引导在用户未显式设置 `PGGSSENCMODE`（真实环境变量或 `.env`）时默认置为 `disable`，用户显式设置一律尊重、不覆盖；think-orm 连接在上述默认场景同时在 DSN 写入 `gssencmode=disable`，webman/database（illuminate）路径因 PostgresConnector 不支持自定义 DSN 参数仍由环境变量统一生效。

## [0.2.3] - 2026-10-05

### Changed

- 锁定 Sand Core、SandPackage 0.2.4，并发布匹配的前端源码。
- 更新标准宿主系统升级说明：框架自动识别并准备服务重载、健康检查及静态发布环境，自定义部署沿用可信配置扩展。
- 无数据库迁移或宿主骨架变更；本发行不自动升级已有部署。新实例使用正常 Composer install 消费锁定版本，已有实例需更新依赖并重新构建、发布管理端。

### Fixed

- 修复插件安装后加载遮罩不退出及仓库只读请求遇到服务重载暂态失败后不恢复的问题。
- 原生 Windows Chrome 实际安装 SandIAM 0.8.4、SandLicense 0.1.2，均无需手动刷新恢复插件仓库；持续故障、权限和业务错误保留既有失败边界，安装写请求不自动重放。

## [0.2.2] - 2026-10-05

### Changed

- 锁定 Sand Core 0.2.3；保留最新主线的 SandPackage 0.2.3 组合及插件目录，并同步该已锁定版本的管理端载荷与发布清单。
- 无数据库迁移；本发行不自动升级已有部署。

### Fixed

- 修复登录页 1920×1080、2560×1440、3840×2160 的布局比例，表单高度随内容、限制桌面宽度，品牌与圆环保持对齐；中间断点及短屏可滚动。
- 深色登录卡片采用深青灰半透明背景，输入框和按钮保持清晰层次；保留浅色主题及窄屏布局。

## [0.2.1] - 2026-10-04

### Changed

- 将 Sand Core 最低依赖提高到 0.2.2；SandPackage 最低依赖提高到 0.2.2。
- 本次不执行数据库迁移；已有实例需更新依赖并重新构建、发布管理端。
- 支持明确的公开后台地址与子路径；开发端口占用会明确报错，不再自动换端口导致安装页指向错误服务。
- 管理端使用固定 pnpm 11.19.0，推荐 Node.js 22（至少 22.12.0）。静态资源检查不替代实际登录和业务验收。

### Fixed

- 修复插件安装触发服务重启后管理端停留在 500 页的问题；初始化对短暂连接中断进行有界恢复，持续故障及认证、权限和业务拒绝仍走原错误页。
- 修复 Windows 宿主系统更新被误判为不支持的问题；Windows 更新仍需配置 PHP CLI、PowerShell、本机更新、静态发布和健康检查命令。
- 首次安装后检查管理端静态资源，未启动前端时保留成功页并提供恢复步骤，启动后可重检进入登录；重新访问安装入口也可恢复，不重复初始化数据库或显示初始密码。

## [0.2.0] - 2026-10-03

### Added

- 提供后台「插件管理 → 系统更新」入口，超级管理员配置本机更新、静态发布与健康检查命令后，可检查并执行受信基础包更新；当前执行器支持 Linux/macOS。

### Changed

- 锁定 Sand Core 0.2.0 与 SandPackage 0.2.1，并更新源码下载内匹配的管理前端及发布清单。
- 基础包维护方修复发布后主动向宿主交接版本、固定源码引用、变更、兼容范围和验证结果；宿主跟进依赖与匹配载荷，完成组合验收后发布，再由测试和部署宿主选择明确版本同步。
- 升级前检查基础包及业务插件的兼容范围，并保留数据库、私有配置和构建产物备份。本次发行不执行数据库迁移，也不升级已有消费宿主。完整安装、数据库登录和后台真实更新事务仍需在各消费环境验收；源码安装与前端构建不能替代这些结果。

### Removed

- 维护流程更正（2026-10-04）：撤回本次误加的 Dependabot 定时配置及跟进说明；基础包更新由提供方主动交接。此更正不改变 0.2.0 已发布的运行载荷、依赖锁定或标签。

## [0.1.1] - 2026-09-27

### Changed

- 公开源码工作区聚焦 Webman 宿主与 Vue 前端；`docs/` 与变更记录迁移到项目 Wiki。
- 插件目录验证迁移到独立的 SandAdmin 维护仓库。
- 生成的源码压缩包包含 `server/`、`旧 Vue 前端/`、`LICENSE` 和 `NOTICE`。
- 根目录 `catalog.json` 继续保留在 Git 工作区用于插件发现；目录检查可从维护仓库 workflow 执行。

### Fixed

- 通过 Sand Core 0.1.7 更新后台文档链接。
- Composer 安装示例在未显式指定版本时选择默认兼容包版本。

## [0.1.0] - 2026-09-21

### Added

- 早期 Composer 分发形态，面向标准 Webman 项目：`composer require supdger/sandadmin`。
- 仓库根目录包含后端源码、前端源码、公开文档和发布必需文件；插件目录维护在根目录 `catalog.json`。
- 宿主运行版本使用 SandAdmin `0.x` 版本线。

### 验证边界

- 已验证：Composer 安装契约、仓库传输/分发契约、HTTP 响应契约、干净宿主检查和严格 Composer 元数据校验。
- 未纳入本版本验证：数据库创建、迁移、浏览器登录或真实插件生命周期回放。该早期版本不构成 1.0 稳定性承诺。

## [0.1.0-rc.1] - 2026-09-21

### Added

- 首个预发布候选：SandAdmin 以 Composer 可安装的 Webman 库交付，源码仓库保留后端载荷、测试、维护脚本、Vue 前端、文档和兼容目录。

### 验证边界

- 已验证：隔离安装/更新/卸载契约、消费方状态保护、可配置 HTTP 与 Channel 端口、后端非数据库套件、干净宿主边界、镜像消费安装、Webman 命令加载和前端生产构建。
- 证据边界：未创建数据库、未运行迁移、未启动服务，也未回放首次登录和真实插件生命周期；因此标记为预发布。

[Unreleased]: https://github.com/supdger/sandadmin/compare/0.2.4...HEAD
[0.2.4]: https://github.com/supdger/sandadmin/compare/0.2.3...0.2.4
[0.2.3]: https://github.com/supdger/sandadmin/compare/0.2.2...0.2.3
[0.2.2]: https://github.com/supdger/sandadmin/compare/0.2.1...0.2.2
[0.2.1]: https://github.com/supdger/sandadmin/compare/0.2.0...0.2.1
[0.2.0]: https://github.com/supdger/sandadmin/compare/0.1.1...0.2.0
[0.1.1]: https://github.com/supdger/sandadmin/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/supdger/sandadmin/compare/0.1.0-rc.1...0.1.0
[0.1.0-rc.1]: https://github.com/supdger/sandadmin/releases/tag/0.1.0-rc.1
