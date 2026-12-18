# 精读 SaiAdmin 6.x 与 Webman 插件/组件规范，输出 SandAdmin 1.x 对照学习与架构归位方案

硬约束：
1. 只读调研与写 `RESULT.md`，不改仓库代码，不启任何 Docker/MySQL 容器，不触碰 `pet_retail`、进销存、`brain6`。
2. 主代理与任何子代理严禁调用收费模型（锁定免费 `swe-2-1-high`）。
3. 结束前清理一切临时文件，末行必须为 `=== RUN COMPLETE ===`。

## 老板指定的 3 个必学基准
1. Webman 插件/组件市场：`https://www.workerman.net/webman`
2. Webman 组件范例页：`https://www.workerman.net/plugin/242`
3. SaiAdmin 6.x 源码与文档：`https://github.com/saithink/saiadmin/tree/6.x`

## 输出要求（写入 `RESULT.md`，首段 5 行要点）
1. **逐条拆解 SaiAdmin 6.x 仓库结构、composer.json 与安装部署文档**：
   - 它在标准 Webman 宿主里动了哪些文件、没动哪些文件？
   - 哪些依赖/组件是发到 Packagist 并在 `composer.json` 里声明由 Composer 自动装进 `vendor/` 的？
   - 哪些未发 Packagist 包的业务代码是放在 `plugin/` 下、按什么目录结构组织的？
   - 它的 README/安装部署文档怎么做到让人类最少操作、最少修改就能跑通并登录？
2. **拆解 `https://www.workerman.net/plugin/242` 与 Webman 官方组件机制**：说明标准 Webman 组件怎么发 Packagist、如何通过 `composer.json` 自动装载、如何通过 `Install.php` 注册配置。
3. **对照给出 SandAdmin 1.x 精确改造清单**：
   - 后端目录 `server` 如何回归干净的标准 Webman 宿主（彻底清除 `server/src`、`server/deploy`、上级 `contract/` 硬依赖）。
   - 前端目录统一改名为 `admin-web`（彻底清除 `sandadmin-artd`）。
   - 明确切分：哪些核心包应发布到 Packagist 进 `composer.json`，哪些留在 `plugin/sandadmin/` 及各独立插件目录。
   - 给出「最少操作、最少修改、最大效果」的新版 1.x 安装与部署流程草稿。
