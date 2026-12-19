# {{PLUGIN_TITLE}}插件

这是 SandAdmin 1.x 标准 Webman 应用插件骨架，后端源码在 `src/`，配置在 `config/`，声明式迁移在 `database/migrations/`。

## 已包含

- `manifest.json`：MIT 许可、1.x 内核兼容范围、双库声明与权限码；插件间依赖按需加 `requires`，格式是 `"插件标识": "最低版本,最高版本"`。
- `contract/openapi.yaml`：后台接口契约片段，路径在 `/api/admin/v1/plugin/{{PLUGIN_CODE}}/` 下。
- `src/Controller/ExampleController.php` 与 `src/Service/ExampleService.php`：最小后端例子。
- `database/migrations/`：PostgreSQL 15+ 与 MySQL 8.4+ 都能执行的建表模板和测试回退模板。
- `tests/ExampleTest.php`：不依赖 PHPUnit 的最小测试。

## 本地检查

在 SandAdmin 仓库根目录执行：

```bash
php tools/sand-plugin-check.php <本插件目录>
php <本插件目录>/tests/ExampleTest.php
```

`app/` 只放宿主构建期权限扫描需要的声明；业务代码写在 `src/`。不要提交 `vendor/`、`node_modules/`、`.env`、日志或 `output/`。

## AI 扩展

如果用 `--with-ai` 生成，`src/AiExtension.php` 会声明工具、Agent 和知识库作用域。它只返回安装期声明，不在加载时连接模型或读写数据库。

## 许可证

MIT，见 `LICENSE`。
