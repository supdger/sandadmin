# 深度学习 Webman 与 SaiAdmin 规范，输出 SandAdmin 1.x 架构归位与极简部署整改方案

重要约束：
1. 本任务只做调研与方案输出，不改任何仓库代码，不启任何 Docker/MySQL 容器，不触碰 `pet_retail`、进销存、`brain6`（`brain6` 仅允许只读参考 SaiAdmin 目录结构与用法）。
2. 主代理与任何子代理严禁调用收费模型（只允许免费 `swe-2-1-high`）。
3. 结束前清理所有临时文件，只留下干净的 `RESULT.md`，末行必须为 `=== RUN COMPLETE ===`。

## 任务目标
老板指出当前 SandAdmin 1.x 存在严重违背 Webman 规范、对人类不友好的部署体验、目录命名混乱和页面质量问题，要求先系统学习 Webman 和 SaiAdmin（代码与官方文档都要学），再按「让人越少操作越好、越少修改越好、最少的操作得到最大的效果」的宗旨给出彻底整改方案。

请完成以下 4 项产出写入 `RESULT.md`（首段先给 5 行核心结论要点）：
1. **Webman 官方架构与插件规范梳理**：明确区分 Webman 基础插件（发布到 Packagist、通过 `composer require` 自动装进 `vendor/` 并利用 `Install.php` 拷贝配置）与 Webman 应用插件（放在 `plugin/<app>/` 下独立自包含），指出当前 `supdger/sandadmin` 哪些目录违背了规范（如 `server/src`、`server/deploy`、强依赖上级 `contract/` 等）。
2. **SaiAdmin 代码与文档学习总结**：研读 SaiAdmin 的项目结构、前后端目录组织（我们已定后端 `server`、前端 `admin-web`）、安装与部署文档（为什么人类能按文档几步直接部署访问、Nginx/Webman/账号密码登录/升级怎么做）。
3. **SandAdmin 1.x 架构归位与极简部署方案**：
   - 明确哪些核心基础设施应该抽成 Packagist Composer 包，哪些老老实实留在 `plugin/sandadmin/`，如何让宿主 `server/` 回归干净的标准 Webman 目录。
   - 如何去掉 `sandadmin-artd` 遗留命名并统一为 `server` + `admin-web`。
   - 如何做到人类最少操作即可部署上线（开箱默认管理员账号密码登录、去掉外部 `contract/` 硬依赖、不撞端口、连库失败清晰报错、一份可直接复制的 Nginx 配置与极简安装文档）。
4. **当前 1.x 页面与交互问题自查清单**：通读 `sandadmin` 前端页面与路由代码，按真实用户视角列出最突出的页面/功能/交互缺陷清单（按 P0/P1 排序），作为下一轮整机清理修复的输入。
