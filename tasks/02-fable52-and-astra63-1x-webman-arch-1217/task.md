# SandAdmin 1.x 架构归位（Webman + SaiAdmin 6.x 标准）与极简部署总方案（Fable 5.2 主设计）

## 严格护栏
1. 纯只读调研与方案设计，严禁修改任何仓库代码、严禁启动 Docker/MySQL 容器、严禁调用任何子代理、严禁触碰 `pet_retail`、进销存和 `brain6` 写操作。
2. 完整中文方案写入当前目录 `raw_fable.md` 后立即结束。

## 老板已定硬原则（不得违背）
1. **Webman 目录铁律**：发布到 Packagist 且写入 `composer.json` 的标准 Webman 组件才由 Composer 自动装进 `vendor/`（绝不能手动往 `vendor/` 堆代码）；未发 Packagist 包的全部老老实实放在 `plugin/` 下（如 `plugin/sandadmin/` 及各独立插件），严禁在 `plugin/` 外随意堆放自定义业务目录（如当前 `server/src`、`server/deploy`、强依赖上级 `../contract/openapi.yaml`）。
2. **指定学习基准**：
   - Webman 插件/组件市场：`https://www.workerman.net/webman`
   - Webman 组件范例页：`https://www.workerman.net/plugin/242`
   - SaiAdmin 6.x 源码与文档：`https://github.com/saithink/saiadmin/tree/6.x`
3. **前后端目录命名定案**：后端用 `server`，前端用 `admin-web`（彻底清除 `sandadmin-artd` 遗留名）。
4. **核心宗旨**：让 AI 开发/维护更便捷、机器运行更高效、最终用户（人类）使用和部署「越少操作越好、越少修改越好，用最少的操作得到最大的效果」。
5. **其他已定事项**：默认后端端口 `8791`；MySQL 最低 8.4 LTS、双库兼容；MIT 许可证；`sand-spatial` 和 `sand-oa` 已独立建仓，不并入 `supdger/sandadmin` 主仓；任何临时文件/垃圾任务结束立即清理。

## 调研输入
- 如 `~/agent-work/assistant/q/results/01-study-webman-saiadmin-docs-arch-1217/RESULT.md` 或 `01b-study-saiadmin6x-and-webman-plugin242-1217/RESULT.md` 已存在，先读取其中的一手资料。
- 同时直接只读查阅 `https://github.com/saithink/saiadmin/tree/6.x`、`https://www.workerman.net/plugin/242` 以及本地 `/Users/code/htdocs/shenghai/sh-demo/sandadmin` 的实际目录结构、启动引导（`start.php`、`app/bootstrap/`、`config/`、`composer.json`、`plugin/`、`web/`）。

## 方案必须回答清的 6 个部分（首段先给 6 行老板摘要）
1. **现状病灶对照表**：逐项列出当前 1.x 与标准 Webman + SaiAdmin 6.x 违背的地方（`server/src`、`../contract/` 强依赖、`deploy/`、`sandadmin-artd`、无开箱账号密码登录、连库失败挂死、`2206` 撞端口、反代头隐藏免登录等）。
2. **目标仓库与目录蓝图**：给出重构后 `supdger/sandadmin`（`server/` + `admin-web/`）的完整干净目录树，说明宿主 Webman 哪些文件保持原样不动。
3. **Packagist 组件 vs `plugin/` 明确切分**：哪些基础设施应拆成标准 Webman Composer 包（发 Packagist、写进 `composer.json`、`Install.php` 拷贝配置），哪些直接放 `plugin/sandadmin/`，前期未发包前如何在本地/仓库开发过渡而不污染宿主目录。
4. **“最少操作、最少修改、最大效果”人类安装与部署设计**：对标并超越 SaiAdmin 6.x 文档体验，给出开箱即用的 `.env`、数据库初始化/默认管理员账号密码登录、独立部署 `server/` + `admin-web/dist`、防端口冲突、一份即贴即用的宝塔/Nginx 配置与极简安装文档结构。
5. **现有 1.x 成果无痛迁移路径**：如何把已有核心功能（权限、安全、双库迁移器、SandIAM、SandAI、Workflow、前端 Semi UI）平滑迁入新目录而不推倒重写、且与已独立建仓的 `sand-spatial`/`sand-oa` 完全兼容。
6. **分阶段施工顺序与真验收门禁**：拆成可落地施工包（每包含明确验收标准），并定死「真实生产独立部署 + 全站页面人工视角巡检 + 垃圾零残留」验收门禁。
