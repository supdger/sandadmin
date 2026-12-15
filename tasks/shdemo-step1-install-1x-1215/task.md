# 在 /Users/code/htdocs/shenghai/sh-demo 模拟开源开发者全新安装 SandAdmin 1.x

## 严格红线
1. 仅使用免费 SWE-2.1 主模型，**严禁调用任何收费模型或收费子代理**（Fable、Opus、Astra、Sol、Carbon、Neon、Fusion 等）。
2. 工作目录限定 `/Users/code/htdocs/shenghai/sh-demo`；严禁触碰 `pet_retail`、进销存或旧 `sand-package`。
3. 严禁修改 `supdger/sandadmin` 远端主干或强推分支；安装过程中遇到的任何 1.x 文档/脚本/迁移/启动问题，全部如实记录进 `/Users/code/htdocs/shenghai/sh-demo/1x-install-bugs.md`（作为 1.x Bug 清单），并在本机环境做最小可复现记录。

## 任务步骤
1. 检查 `/Users/code/htdocs/shenghai/sh-demo` 当前目录状态（若为空或旧试验目录先列出说明，不误删用户重要文件）。
2. 按开源开发者方式在 `/Users/code/htdocs/shenghai/sh-demo` 准备 SandAdmin 1.x 运行基线（克隆 `https://github.com/supdger/sandadmin`，如 `main` 尚未包含前端/文件上传/安全闭合，记清当前 `main` 缺失项，并在本地演示分支合并当前全绿的前端与插件底座分支用于 OA 演示）。
3. 严格按开源文档配置 MySQL 8.4（优先使用本机可用 MySQL 8.4 或 OrbStack 容器，禁止使用 Docker Desktop），执行数据库迁移、启动后端与前端开发/构建服务，验证后台登录与文件上传接口可用。
4. 将安装步骤、实际运行地址、MySQL 配置和踩到的全部 1.x Bug 清单写入当前目录的 `RESULT.md`（首段 5 行要点），末尾输出 `=== RUN COMPLETE ===`。
