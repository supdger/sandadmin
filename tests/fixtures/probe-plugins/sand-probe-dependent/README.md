# 依赖探针

这是按 SandAdmin 1.x N00 冻结契约生成的插件源码包。后端源码在 `src/`，前端源码在 `plugin-web/sand-probe-dependent/`，声明式迁移夹具在 `database/migrations/`，N00 过渡期只供源码与测试入口使用，不进入发行 ZIP。

## 已声明

- `manifest.json`：插件标识、版本、MIT 许可、`kernel_api_min`/`kernel_api_max`、数据库支持、路由、菜单与权限。
- `contract/openapi.yaml`：后台接口契约片段，统一挂在 `/api/admin/v1/plugin/sand-probe-dependent/`。
- `src/`：最小后端控制器、服务与自动加载入口，PHP 命名空间为 `plugin\sandprobedependent\src`。
- `database/migrations/pgsql/` 与 `database/migrations/mysql/`：按方言拆分的 N00 过渡迁移夹具；每个目录都带 `schema-contract.json` 和测试回退脚本，发行打包时会被排除。
- `plugin-web/sand-probe-dependent/`：使用宿主共享 React/Semi 依赖的最小页面（用 `--with-frontend` 生成时存在）。
- `composer.lock` 与 `sbom.cdx.json`：随源码冻结的依赖锁和 CycloneDX SBOM；当前骨架没有第三方运行依赖。

## 数据库与卸载红线

普通卸载永远保留业务数据和迁移历史快照；本插件不提供 `uninstall.sql`，也没有默认删表钩子。迁移里的 `.down.sql` 只用于测试库验证“升级→回退→再升级”，生产环境不执行。

## 本地检查

在 SandAdmin 仓库根目录执行：

```bash
php tools/sand-plugin-check.php <本插件目录>
php <本插件目录>/tests/ExampleTest.php
php tools/sand-plugin-init.php --package=<本插件目录> --zip=<输出目录>/sand-probe-dependent-0.1.0.zip
php tools/sand-plugin-check.php <输出目录>/sand-probe-dependent-0.1.0.zip --json
```

## 可选 AI 适配

如果用 `--with-ai` 生成，`src/AiExtension.php` 只返回不可变声明，不导入或加载 SandAI 类；未安装 `sand-ai` 时不会触发运行期硬依赖或致命错误。

## 许可证

MIT，见 `LICENSE`。
