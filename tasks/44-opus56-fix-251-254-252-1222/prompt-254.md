你是 SandAdmin 1.x 核心开发工程师（当前正在 `supdger/sandadmin` 仓库的 `feat/1x-n04-kernel-paths-dual-mode-1221` 分支，对应 PR #254）。

请严格阅读仓库根 `AGENTS.md`，并一次性闭环修复以下 **GPT Sol 独立终审（`gpt-6.2-sol` high）** 查出的全部 3 项 P1 问题：

1. **正式发包前 vendor 模式未锁死**
   - 现状：当前 `server/composer.json:26–47` 未声明正式内核包；`server/plugin/sandadmin/src/Infra/ComposerKernelAdapter.php:123–160` 仅要求依赖声明非空、锁定与安装版本相同、安装记录声明 ZIP；`server/plugin/sandadmin/tests/Unit/Infra/KernelPathsTest.php:384–413` 的通过样本没有正式发行来源。
   - 修改要求：在取得正式 Packagist 发包授权前硬关闭 vendor 模式（显式 fail-closed 拒启，依据 D04 铁律）；同时为发包后的 vendor 验证路径绑定指定官方包名与获准发行来源（官方 dist URL / 仓库白名单与发行引用），并交叉核验 `composer.json`、`composer.lock` 与 `vendor/composer/installed.json`。更新测试，未获准来源一律拒绝。

2. **真实路径检查已接入，实际类来源仍未核实**
   - 现状：`server/plugin/sandadmin/src/Infra/ComposerKernelAdapter.php:162–191,285–312,341–387` 缺 `install-path` 时仍推断路径，对实际加载来源只检查 `autoload_psr4.php` 文本。
   - 修改要求：缺失 `install-path` 立即拒启（不做路径猜测）；以运行时已注册的 Composer ClassLoader（`ClassLoader::getRegisteredLoaders()` / `findFile()`）及已加载关键类的 `ReflectionClass::getFileName()` 为准，核对实际类文件与配置目录的 `realpath` 均严格落在获准包目录内。

3. **默认关闭与错误拒绝分支已存在，启动链仍未闭合**
   - 现状：`server/plugin/sandadmin/config/assembly.php:12–16` 默认关闭，但 `server/plugin/sandadmin/src/Infra/KernelPaths.php:127–129,338–355,468–477` 允许激活路径覆盖宿主 `enabled=false`；`server/support/bootstrap.php:68–88,125–171,172–209` 先加载配置和启动回调，再校验代次；路由阶段二次读取清单后把目录交给 Webman，实际递归加载的路由可超出已登记文件集合，且清单在二次读取前消失时开发分支仍可回退扫描。
   - 修改要求：
     - 宿主显式关闭（`enabled=false`）绝对优先，不得被任何激活路径或环境变量/目录存在性静默覆盖。
     - 在执行任何代次 PHP 文件、配置加载或启动回调**之前**完成代次完整性与签名校验（使用固定生产只读根）。
     - 启用装配路径后，配置、启动回调与路由全程只消费**同一份**已校验通过的文件集合快照（按已登记文件精确加载，绝不把整目录交给 Webman 递归扫描，也不二次读盘或回退扫描），任何错误一律 fail-closed 拒启。
     - 补齐上述全部负向与顺序回归测试。

## 交付硬要求
- 在原分支 `feat/1x-n04-kernel-paths-dual-mode-1221` 上追加提交（`git commit -s` 带 DCO），**禁止 force-push，禁止新开 PR**。
- 提交前必须实跑并通过：`bash tools/pre-merge.sh --fast` 与 `KernelPathsTest` 等全部相关 PHPUnit 测试。
- 全部通过后执行 `git push origin feat/1x-n04-kernel-paths-dual-mode-1221`，输出简明修复摘要与验证结果后结束。
