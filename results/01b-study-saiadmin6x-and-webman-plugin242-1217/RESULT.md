# RESULT — SaiAdmin 6.x / Webman 插件机制对照与 SandAdmin 1.x 架构归位方案

日期：2026-12-17。范围：只读调研与方案；未改 SandAdmin 仓库代码，未启动 Docker/MySQL/PostgreSQL，未触碰 `pet_retail`、进销存、`brain6`。证据来自 Webman 官方文档/命令源码、`https://www.workerman.net/plugin/242` 对应的 `tinywan/webman-pgsql`、SaiAdmin 6.x 两个仓库、Packagist 元数据，以及 `~/agent-work/pub-sandadmin` 当前 tracked tree 的只读扫描。

## 首段 5 行要点

1. SaiAdmin 6.x 的 Packagist 包不是完整宿主，而是「Composer library + `Install.php` 把整棵业务后台复制到宿主 `plugin/saiadmin`」；它操作少，靠的是 Composer 自动复制、`/core/install` 网页初始化、前端独立 `pnpm dev`，代价是升级不可控和网页高危面。
2. Webman 官方机制分两类：基础组件像 `tinywan/webman-pgsql` 这样代码留在 `vendor/`、Composer PSR-4 自动加载、`Install.php` 只发布 `config/plugin/...`；应用插件才是 `plugin/<app>` 目录/zip，二者不能混为一种模型。
3. SandAdmin 1.x 应学「Packagist 分发、Composer 自动加载、代码留 vendor、配置按约定显式发布、宿主薄壳、完整项目与组件包分仓」；不应学「网页安装器、上传/下载 zip 解包即执行、网页终端、`install.sql` 自执行、插件私有迁移账、把核心业务复制进宿主后让用户直接改」。
4. 精确归位建议：`server/` 回到薄 Webman 宿主；内核从 `server/src` 迁入独立 `supdger/sandadmin-kernel` Composer 包；`web/` 改名 `admin-web/`；根 `contract/`、迁移、翻译/安全资源随内核包走；`server/deploy/` 移出宿主；`sand-core`、`sand-package`、`sandadmin-artd/` 只作 0.x 退役对象；迁移前还必须先补插件 `Sand<Plugin>` autoload 与统一迁移执行器两个空洞。
5. 核心包建议正面拍板：**发布一个新的 `supdger/sandadmin-kernel` 到 Packagist，作为宿主内核实现包；不发布独立的公共插件 SDK/基础包**。这与「插件 SDK 随宿主内核版本提供、不发独立公共 Composer 基础包」可以兼容，但必须把「不复用/不继续发布旧 `supdger/sandadmin` library 形态」写进决策；若老板把既定口径解释为任何公共内核包都禁止，则退化方案是私有/VCS/path Composer 包，代价在本文第 4.3 节列明。

---

## 1. SaiAdmin 6.x 逐条拆解

### 1.1 它其实是两层仓库，不是一个仓库解决所有事

| 层 | 仓库/包 | 角色 | 关键事实 |
| --- | --- | --- | --- |
| 完整可跑项目 | `saithink/saiadmin6.x` | Webman project 骨架 + 前端工程 | 根下分 `server/` 与 `saiadmin-artd/`；`server/composer.json` 仍是 `workerman/webman`、type=`project`，只额外要求 `saithink/saiadmin:^6.0` 与 `saithink/saipackage:^6.0`；前端不进 PHP Composer 包。 |
| 后端 Composer 包 | `saithink/saiadmin` | 可安装 library | type=`library`，PSR-4 为 `Webman\saiadmin\ => src/`；真实业务载荷在 `src/plugin/saiadmin/`，靠 `src/Install.php` 复制到宿主 `plugin/saiadmin`。 |
| 插件管理包 | `saithink/saipackage` | 插件市场/安装器 | type=`library`，只直接要求 `nelexa/zip`；同样靠 `Install.php` 把 `src/plugin/saipackage` 复制进宿主。 |

这个分仓方向是对的：完整项目和可复用包不是一种东西。问题不在分仓，而在包安装后把整套业务代码复制进宿主，形成第二份可修改副本。

### 1.2 `saithink/saiadmin` 的 composer.json：哪些东西进 Packagist/vendor

`saithink/saiadmin` 的 `require` 有 26 个条目（含 PHP；第三方/扩展包 25 个），可分成三组：

| 组 | 依赖 |
| --- | --- |
| Webman/Workerman 组件 | `webman/think-orm`、`webman/think-cache`、`webman/cache`、`webman/redis`、`webman/captcha`、`webman/event`、`webman/channel`、`webman/console`、`webman/database`、`workerman/crontab` |
| ORM/分页/验证/视图 | `topthink/think-orm`、`topthink/think-validate`、`illuminate/pagination`、`illuminate/events`、`twig/twig` |
| 业务通用库 | `tinywan/jwt`、`tinywan/storage`、`guzzlehttp/guzzle`、`ramsey/uuid`、`zoujingli/ip2region`、`openspout/openspout`、`phpmailer/phpmailer`、`godruoyi/php-snowflake`、`vlucas/phpdotenv`、`robmorgan/phinx` |

这些包都由 Composer 装入 `vendor/`，不是手工复制。Sai 的学习价值在这里：依赖归属写在包自己的 `composer.json` 中，宿主只声明顶层包，传递依赖由 Composer 解。

但它不是「纯 vendor 组件」：`src/Install.php` 的 `pathRelation` 是：

```php
'plugin/saiadmin' => 'plugin/saiadmin'
```

安装时把 `src/plugin/saiadmin` 整棵复制到宿主根 `plugin/saiadmin`，并额外调用 `addMethod()` 修改宿主 `support/Request.php`，向类里插入 `more()` 方法。这已经超过「注册配置」边界，是在 Composer 安装阶段改写宿主源代码。

另一个容易漏掉的点是：Sai 完整宿主的 composer autoload 保留了 Webman 骨架的空前缀 `"" => "./"`，所以复制后的 `plugin\saiadmin\...` 类能按 `plugin/saiadmin/...` 路径被 Composer 自动加载；Composer 包自己的 `Webman\saiadmin\` PSR-4 只覆盖 vendor 内安装器/辅助代码，并不直接覆盖复制后的业务插件类。

### 1.3 在标准 Webman 宿主里动了哪些、没动哪些

以 vanilla `walkor/webman` 对 `saiadmin6.x/server` 做目录级对照，结果是：

| 类别 | 路径/文件 | 结论 |
| --- | --- | --- |
| 基本没动 | `start.php`、`windows.bat`、多数 `config/*.php`、`public/`、`LICENSE`、目录布局 | 仍是 Webman project 骨架。 |
| Composer 明确改动 | `server/composer.json` | 增加 `saithink/saiadmin`、`saithink/saipackage`；保留 `post-package-install`/`post-package-update`/`pre-package-uninstall` 三个 `support\Plugin` 钩子。 |
| 新增环境/DB 配置 | `.env.example`、`config/database.php`、`config/think-orm.php`、`config/cache.php`、`config/redis.php`、`config/think-cache.php` | 这些主要是 env 驱动的数据库/缓存配置，安装器会生成或覆盖其中一部分。 |
| 复制/改写框架实现 | `support/bootstrap.php` | vanilla 当前骨架通常只是转引 `vendor/workerman/webman-framework/src/support/bootstrap.php`；Sai 项目里复制了整份实现，后续上游修复不会自动流入。 |
| 改写宿主类 | `support/Request.php` | 添加 `more()`；而且该方法可能由 `saithink/saiadmin` 安装器现场插入，不只是人工预置。 |
| 复制了过时/有风险的骨架文件 | `app/middleware/StaticFile.php`、`app/process/Monitor.php`、`windows.php` | 与当前 vanilla 相比仍保留旧实现：静态文件 dot-path 检查少了 `urldecode` 后的口径；Monitor 用 `exec` 拼命令而不是新版 `proc_open` 数组参数；Windows 进程启动也保留旧拼接方式。这是复制上游代码的直接腐化证据。 |
| 首页小幅改动 | `app/controller/IndexController.php` | 基本是欢迎 iframe 的 sandbox 差异，不是核心机制。 |
| 没有提交的东西 | `server/plugin/` | 完整仓库源码树里没有 tracked `plugin/saiadmin`；它由 Composer 安装后复制生成。 |
| vanilla 有而 Sai 完整项目没有 | `Dockerfile`、`docker-compose.yml`、`support/Setup.php` | Sai 不靠 Docker 或 create-project setup 向导，而靠自己的 Web 安装器/手工 SQL。 |

结论：Sai 对宿主的「文件数改动」不大，但改在关键处：复制框架启动链、改请求类、加数据库配置、用 Composer 钩子在宿主生成业务代码。

### 1.4 未发 Packagist 独立插件包的业务代码在 `plugin/` 下怎么组织

严格说，`saiadmin` 本身已经发到 Packagist；但它的**业务后台代码不是留在 vendor 被直接 autoload**，而是作为包内载荷复制到宿主 `plugin/saiadmin`。本次快照中该载荷约 207 个文件、其中 144 个 PHP 文件，结构是典型 Webman 应用插件：

```text
plugin/saiadmin/
  app/
    controller/       # Install/Login/System + system/*、tool/*
    event/
    logic/
    middleware/
    model/
    validate/
    view/install/
    cache/
    functions.php
  basic/              # BaseController/BaseLogic/BaseModel/BaseValidate 等
  command/            # SaiMigrate/SaiOrm/SaiPlugin/SaiUpgrade
  config/             # app/autoload/container/database/event/log/middleware/process/route/...
  db/                 # migrations、seeds、phinx.php、MySQL 转储 SQL、support
  exception/
  process/
  public/
  service/
  utils/
```

`config/route.php` 显式声明 `/core`、`/tool` 两组路由，并在末尾 `Route::disableDefaultRoute('saiadmin')`。这点比「全靠默认路由」好；但它仍是复制到宿主后的可变代码。

`saipackage` 的载荷约 20 个插件 PHP 文件，外加 `src/service/Depends.php`、`Filesystem.php`、`Server.php`、`Terminal.php`、`Version.php` 等安装器服务。它支持 zip 上传/下载、解包到 `plugin/`、备份、迁移/安装逻辑；`Terminal` 还通过 `proc_open` 跑配置白名单命令，配置示例包含 `composer update --no-interaction`、切换 Composer 源。即便有 JWT 简单认证，这也是网页终端能力，和 SandAdmin 1.x 插件禁止清单直接冲突。

### 1.5 README/安装部署为什么显得「最少操作」

Sai 有两条路径：

1. **全新安装完整项目**：克隆 `saiadmin6.x`；前端进 `saiadmin-artd` 跑 `pnpm install && pnpm dev`；后端进 `server` 跑 `composer install && php start.php`；然后访问 `/core/install` 初始化，或手工导入 SQL/复制 `.env.example`。
2. **已有 Webman 项目**：前端仍从完整仓库取；后端 `composer require saithink/saiadmin:~6.0`，导入 SQL，手工修改 `config/database.php`、`config/think-orm.php`、`config/cache.php`、`config/redis.php`、`config/think-cache.php`，重启 Webman。

它省操作的真实来源是：

- `composer install/require` 自动触发 Webman 钩子并复制 `plugin/saiadmin`，用户不用手工复制目录；
- `/core/install` 网页向导收集 host/user/password/port/database/dbType，必要时尝试建库，在进程内跑 Phinx migrate + seed，写 `.env` 和若干 DB/cache 配置，最后尝试给父进程发 `SIGUSR1` reload；
- seed 内置管理员、菜单、角色等初始数据，前端仓库开箱即是匹配后端的工程；
- README 只写最短路径，把复杂性和风险隐藏在安装器里。

这不是没有代价。Sai 自己升级文档承认：`composer update` 不会强制覆盖根目录 `plugin/saiadmin`，因为用户可能改过核心代码；升级要删目录重装或手工从 `vendor/saithink/saiadmin/src/plugin/saiadmin` 复制覆盖。也就是说，它的低操作是用「权威代码可复制、可本地改、升级不可控」换来的。SandAdmin 1.x 不能继承这个交换。

### 1.6 Sai 可借鉴与必须拒收的清单

| 可借鉴 | 必须拒收/改造 |
| --- | --- |
| 完整项目与 Composer 包分仓。 | 把整套业务后台复制进宿主 `plugin/` 形成第二权威副本。 |
| 依赖写进包自己的 composer.json，由 Composer 解传递依赖。 | `Install.php` 修改宿主 `support/Request.php`；安装期改宿主源代码。 |
| 迁移/种子有 CLI 与 Phinx 账本意识；`PhinxRunner` 用 `setAutoExit(false)`、缓冲输出，是在常驻进程内调用 CLI 工具时可借鉴的工程细节。 | 未登录网页安装器、安装器写 `.env`/多份配置/尝试建库/直接 reload；SandAdmin 只许 CLI 或受控维护通道，不开 HTTP 初始化面。 |
| `db/README.md` 对双库方言差异写得很实。 | 插件私有 `phinxlog_{app}` 与插件自行 rollback/drop 台账；SandAdmin 必须统一迁移执行器和统一账本。 |
| 前端独立工程，不塞进 PHP Composer 包。 | 网页上传/下载 zip 解包后执行 PHP/SQL；网页终端跑 Composer/shell 命令。 |
| 显式路由与禁用默认路由的方向。 | 复制过时 `Monitor/StaticFile/windows` 实现导致上游安全修复断流。 |

---

## 2. `plugin/242` 与 Webman 官方组件机制拆解

### 2.1 官方 Composer 基础插件/组件的安装链

Webman project 骨架的 `composer.json` 里有三个脚本：

```json
"post-package-install": ["support\\Plugin::install"],
"post-package-update": ["support\\Plugin::install"],
"pre-package-uninstall": ["support\\Plugin::uninstall"]
```

`webman-framework` 的 `support\Plugin` 在 Composer 事件里读取被安装/更新/卸载包的 PSR-4 配置，定位 `vendor/<vendor>/<package>/<第一个psr4路径>/Install.php`；如果该类的 `Install::WEBMAN_PLUGIN` 常量存在且为真，就调用 `Install::install()` / `uninstall()`。这就是「Composer 包装进 vendor + Webman 钩子发布少量宿主文件」的链路。

关键点：**Composer 负责 PHP 代码 autoload；`Install.php` 只负责宿主可见文件的发布/清理**。理想组件不应在安装器里写业务迁移、执行 SQL、改宿主类、启动服务或跑 shell。

### 2.2 `plugin/242`：`tinywan/webman-pgsql` 的具体形态

`tinywan/webman-pgsql` 是标准基础组件范例：

- 调研时 `https://www.workerman.net/plugin/242` 页面对应版本为 v1.0.1；
- Composer 包名：`tinywan/webman-pgsql`，type=`library`；
- require 只有 `php>=8.1` 与 `ext-pgsql`；
- PSR-4：`Tinywan\WebmanPgsql\ => src/`；
- 代码约 11 个 PHP 文件，主要是 `Connection.php`、`Pg.php`、`StatementCache.php`、`Driver/*`、`Support/SqlHelper.php`；
- README 明确：`composer require tinywan/webman-pgsql` 后自动发布配置到 `config/plugin/tinywan/webman-pgsql/database.php`；
- `src/Install.php` 的 `pathRelation` 精确为：

```php
protected static array $pathRelation = [
    'config/plugin/tinywan/webman-pgsql' => 'config/plugin/tinywan/webman-pgsql',
];
```

它复制的只是 `src/config/plugin/tinywan/webman-pgsql/{app.php,database.php}` 这组配置；连接、门面、语句缓存等代码全部留在 vendor。卸载时按同一 relation 删除宿主配置目录。

这就是 SandAdmin 应学的方向：**代码权威只有 vendor 一份；宿主只持有环境相关配置/薄 glue；升级就是 Composer 换 vendor，不存在 vendor 与 plugin 两份业务代码漂移。**

### 2.3 基础插件与应用插件不能混用

| 维度 | 基础插件/组件（Composer） | 应用插件（`plugin/<app>`） |
| --- | --- | --- |
| 分发 | Packagist/Composer 包 | 通常手工 zip 或市场包 |
| 代码位置 | 留在 `vendor/<vendor>/<package>` | 解包到宿主根 `plugin/<app>` |
| 命名空间 | 包自己的 PSR-4 命名空间 | 通常 `plugin\<app>` |
| 安装钩子 | Composer 事件 + `Install.php` | `php webman app-plugin:install <name>` 调 `plugin\<app>\api\Install` |
| 适合内容 | 数据库驱动、缓存、通用库、基础设施 | 一个完整业务应用/后台模块 |
| 官方典型风险 | `Install.php` 越权写宿主 | 官方脚手架可直接导入 `install.sql`、菜单 SQL、`update.php` |

Webman 应用插件能按 `plugin\<app>` 自动加载，前提是 project 骨架 composer autoload 里的空前缀 `"" => "./"` 仍在；这不是 Composer 包传递依赖机制，而是宿主根目录映射。删掉空前缀后，应用插件类加载就必须另有显式 classmap/PSR-4 注册设计。

Webman Console 的 `plugin:create` 面向 Composer 风格基础插件：创建 `vendor/<vendor>/<package>` 结构、修改宿主 composer.json PSR-4、创建 `config/plugin/<name>`；`plugin:export` 会把宿主路径复制进包内 `src/` 并生成 `Install.php`。而 `app-plugin:install/uninstall/update` 调用的是 `plugin\<name>\api\Install` 静态方法；官方应用插件脚手架常见 `install.sql` 导入、菜单导入、卸载 drop table、update include `update.php`。

SandAdmin 1.x 的插件契约已经明确禁止 `install.sql`/`update.sql`/`uninstall.sql`、解包即执行入口、私有迁移账、网页终端。这意味着：**可以借 Webman 应用插件的目录隔离和 `plugin/<app>` 运行时位置，但不能照抄官方应用插件安装执行模型。**

---

## 3. SandAdmin 1.x 当前偏差盘点（只读证据）

### 3.1 规模与硬边界

| 项 | 当前证据 | 架构含义 |
| --- | --- | --- |
| `server/src` | 424 个 PHP 文件、约 43,463 行；tracked 文件 425 个 | 内核事实权威仍在宿主 `server/`，不是 Composer 包。 |
| `server/plugin` tracked 源码 | 0 个 tracked 文件 | 插件运行目录不是源码权威，这是正确方向；但 legacy Composer 包仍会在安装后生成它。 |
| `web/` | tracked 439 个文件；React 19 + Semi + Vite；`collect:plugins` 在 dev/build 前收集插件前端 | 1.x 前端已经是 `web/`，不是还停在 artd；改名应是一次机械 `git mv web admin-web` + 引用更新。 |
| `sandadmin-artd/` | tracked 423 个文件 | 0.x Vue 工程仍在仓内，并且 Composer legacy 发布链还会复制/生成它。 |
| 根 `contract/` | tracked 2 个文件：`openapi.yaml`、`api-conventions.md` | 文件不多，但它是内核契约权威；49 个仓内文件/脚本有字符串引用。 |
| `server/deploy/` | tracked 1 个文件：`systemd/sandadmin.service.example` | 部署样例不应放在 Webman 宿主运行目录；可移到根 `deploy/systemd/` 或发行文档。 |
| `server/composer.json` | require 42 个条目（含 PHP/ext；38 个包），require-dev 3 个 | 宿主直接背了内核、legacy、 transitional plugin、未用库的混合依赖。 |

### 3.2 当前宿主并非干净 Webman 骨架

当前 `server/` 相对 vanilla Webman 的主要额外/改写面包括：

- `.env.example`、`build-manifest.json`、`database/`、`docs/`、`phpstan*`、`phpunit.xml.dist`、`bin/`、`src/`、`resource/`、generated route/config、`support/sand-publish.php`、大量 `app/bootstrap` 守卫、`FileController`、`DevLoginController`、自定义 `Http` drain process；
- `support/bootstrap.php` 不是 vanilla 的薄转引，而是复制整份框架实现后插入 GSSAPI、dev-build 标记、插件路由 manifest 逻辑；
- `app/process/Monitor.php`、`app/middleware/StaticFile.php`、`windows.php` 与 Sai 一样保留了旧实现，和当前 vanilla 相比存在 `exec` 拼接、dot-path 检查未 URL decode 等退化；
- `support/Request.php` 仍有 Sai 式 `more()`，但当前 `server/src`、`server/app`、`server/plugin`、`server/tests` 中 `->more(` 命中为 0，说明它是 legacy 残留，不是 1.x 内核能力；
- `server/config/bootstrap.php` 直接引用 8 个 `app\bootstrap\*` 守卫，`config/process.php` 引用 `app\process\Http` 与 monitor，`route.generated.php` 引用 `app\controller\FileController`。这些都可以归位到内核包，宿主配置只引用 vendor 类。

### 3.3 退役 legacy 的真实硬钩子很少，但必须逐个拆掉

在 `server/config`、`server/app`、`server/src`、`server/bin`、`server/support`、`tools` 范围内，直接引用 legacy `plugin\sandadmin` 的命中只有两类：

1. `server/config/think-cache.php`：文件缓存 driver 指向 `\plugin\sandadmin\app\cache\driver\File::class`；
2. `server/app/controller/DevLoginController.php`：继承 `plugin\sandadmin\basic\OpenController`，并引用 legacy `SystemUser`、`SystemOperLog`、`ForcedPasswordChange`、`JwtSecretGuard`。

另有一个反向分层问题：`server/src/Http/DevPrincipal.php` 引用 `app\support\DevLoginGate`，即内核层反向依赖宿主薄壳。迁移时必须把 dev gate 收进内核或重写 dev 登录链。

这意味着 `sand-core/sand-package` 不是被 1.x 内核深度缠绕，而是被 dev 登录兼容链和一个缓存配置牵住。先重写这两处，再删 Composer 依赖，技术上可行。

### 3.4 依赖归属初扫：很多包不是 1.x 内核真实依赖

对 `server/src` 424 个 PHP 文件的静态引用扫描（只代表内核源码直接引用，不代表插件运行时需要）：

| 依赖 | `server/src` 命中 | 初步判断 |
| --- | ---: | --- |
| `doctrine/dbal` | 52 个文件 | 内核真实核心依赖。 |
| `mcp/sdk` | 23 个文件 | 有真实引用；但部分链路被生产 dev-only 剔除，需做生产可达性复核后决定 require 还是 require-dev/延后。 |
| `monolog/monolog` | 1 个源文件 + 配置/测试 | 日志格式化真实使用，保留但可由内核声明。 |
| `ramsey/uuid` | 1 个文件 | 内核小依赖，可保留或评估替代。 |
| `guzzlehttp/guzzle` | 1 个源文件 + 安全扫描脚本 | MCP HTTP bridge 使用；若该链路 dev-only，则降级。 |
| `webman/redis` / `support\Redis` | 3 个源文件 | Redis 限流、就绪检查、流式通道真实使用。 |
| `symfony/yaml` | 契约构建使用 | 内核契约构建真实依赖。 |
| `symfony/http-foundation` | `IpUtils` 一处 | 可信代理 CIDR 判定使用；安全敏感，建议保留而不是手写 CIDR。 |
| `symfony/http-kernel` | 0 | 删除。 |
| `webman/think-orm`/`think` | 1 个 guard 源文件 | 不是业务主依赖，但用于常驻连接收尾 guard；因过渡期插件可用 think-orm，不能未盘点就删。 |
| `webman/database`/Illuminate | 1 个 guard 源文件 | 同上，属过渡兼容/护栏依赖。 |
| `tinywan/jwt` | `server/src` 0；`DevLoginController` 使用 | legacy/dev 登录链依赖，重写后删除或转 dev-only。 |
| `tinywan/storage` | 0 业务引用，仅 config 残留 | 删除依赖与配置，除非明确插件白名单需要。 |
| `webman/event` | `server/src` 0；dev login/config 残留 | 1.x 应走内核事件/审计接口；盘点后退出。 |
| `workerman/crontab`、`nelexa/zip`、`godruoyi/php-snowflake`、`openspout/openspout`、`phpmailer/phpmailer`、`topthink/think-validate`、`twig/twig`、`zoujingli/ip2region`、`aliyuncs/oss-sdk-php`、`smalot/pdfparser`、`league/flysystem` | `server/src` 均为 0 | 不应由宿主惯性携带；要么确认 transitional 插件白名单，要么删除，未来真正需要时由内核模块显式引入。 |

`composer why` 还显示大量包同时由根项目 `supdger/sandadmin dev-main` 和 `supdger/sand-core 0.2.10` 要求，说明当前依赖图仍被 0.x monolith/legacy 兼容层污染。最终不能只看 `server/src`，还要做「现有 signed 插件运行时依赖清单」；否则会误删 transitional 插件需要的共享库。

### 3.5 新发现的 1.x 插件 autoload/迁移空洞

当前 `server/composer.json` 已经删除 Webman 骨架的空前缀 `"" => "./"`；这有利于宿主干净，但现有 fixture 仍用 `plugin\sandhello\...` 命名空间，仓内也没有 `spl_autoload_register`、Composer classmap 生成或插件 PSR-4 合并机制。与此同时 1.x 契约文本要求插件命名空间是 `Sand<Plugin>`。三者目前没有闭合：插件 zip 解到 `server/plugin/<app>` 后，PHP 类到底靠什么 autoload，现有代码没有给出可运行答案。

另一个过渡空洞是 `PackageArchive` 当前把任何 `migrations` 条目都作为 `PLUGIN_MIGRATIONS_FORBIDDEN` 拒绝，因为统一迁移执行器尚未完全落地；这与终态契约「包内 migrations/ 由内核执行」不一致。架构方案必须把这两件事列为插件链路 blocker，不能只改目录名。

### 3.6 插件契约已经比 Sai/Webman 官方应用插件更严格，方案不能倒退

1.x 既定插件契约要点：

- 插件是独立仓库、zip 分发、`catalog.json` 登记、真实签名的功能包；插件是完全受信代码，等同内核，没有沙箱；
- 包根有 `manifest.json`、`README.md`、`migrations/`、`server/`、`web/`、lockfile、SBOM、tests；
- 禁止 `vendor/`、`node_modules/`、安装器/更新器/终端脚本、`install.sql`/`update.sql`/`uninstall.sql`、任何解包即执行入口；
- 内核提供语义化内核 API、插件 SDK、扩展点、统一迁移执行器和账本、审计、安全响应头、定时任务执行；
- 插件不得自带登录/权限/用户体系、网页安装器/终端、私有迁移账、运行时反射注册路由/权限/MCP 工具；
- 生产/编译版只有查看、启用、停用；安装和升级走离线包 + CLI/维护流程，安装动作与代码生效分离。

当前根 `catalog.json` 仍大量记录 0.x/过渡形态：`host_min` 单版本号、notes 中反复提到 `install/update/uninstall SQL`、内嵌 SandIAM zip 等。它与 1.x 目标契约不一致，架构迁移时必须做 catalog schema/versioned cutover，不能假装现有条目天然兼容目标宿主。

---

## 4. SandAdmin 1.x 目标架构与精确改造清单

### 4.1 目标目录形态

推荐目标树（权威边界，不是立即施工）：

```text
sandadmin/                         # 宿主发行仓（薄壳 + 前端 + 发布工具）
  admin-web/                       # 由 web/ 改名；React 19 + Semi + Vite
    src/plugins/                   # 构建期收集产物，不手改
    scripts/collect-plugin-pages.mjs
  deploy/
    systemd/sandadmin.service.example
  server/                          # 标准 Webman project 薄壳
    app/                           # 尽量回到骨架；SandAdmin 特定 glue 尽量入内核包；generated 仅为构建产物
    config/                        # env 绑定、generated route/config、宿主开关
    generated/                     # 不进 config 扫描面的宿主构建产物（如插件 autoload 注册文件）
    public/                        # 静态品牌资源 + 发布构建并入的 admin-web dist
    support/                       # 尽量回到上游薄转引/骨架；无 sand-publish.php
    start.php
    windows.php / windows.bat      # 若保留 Windows 开发，必须与上游安全修复同步
    composer.json / composer.lock
    .env.example
  tools/                           # 发布、契约、检查工具；不进生产包
  catalog.json                     # 1.x schema 切版后的插件目录
```

目标态明确不存在：

- `server/src/`；
- `server/deploy/`；
- 根 `contract/`；
- `sandadmin-artd/`；
- `support/sand-publish.php`；
- `composer.json` 的 `extra.sandadmin.frontend-path`；
- `supdger/sand-core`、`supdger/sand-package` 依赖；
- tracked `server/plugin/sandadmin` 内核业务源码。

`server/plugin/<app>` 仍可作为**已验签插件包的运行安装产物目录**，但它不是宿主仓源码权威；宿主仓 tracked `server/plugin` 目标仍为 0。

### 4.2 内核包与宿主薄壳边界

推荐新建独立包/仓库：`supdger/sandadmin-kernel`，type=`library`，PHP >=8.4，PSR-4 保持 `Sandadmin\ => src/`。第一刀**不重命名 namespace、不重排模块**，以降低迁移风险；架构归位先解决「物理归属和分发」，不要在同一 diff 里做大规模类名清洗。

首版 `sandadmin-kernel` **不提供复制业务代码的 `Install.php`**：参考宿主已经持有显式 config，内核代码直接由 Composer autoload；不支持把它塞进任意 Webman 宿主后自动改配置。未来若拆出真正通用的基础设施组件，才按 `tinywan/webman-pgsql` 模式提供「只复制 `config/plugin/...`、不执行 SQL、不改宿主 PHP」的 Install。

迁入内核包的内容：

| 来源 | 目标 | 说明 |
| --- | --- | --- |
| `server/src/**` | `sandadmin-kernel/src/**` | 全部 Application/Contract/Domain/Http/Infra/Module/Task。 |
| `contract/openapi.yaml`、`contract/api-conventions.md` | `sandadmin-kernel/resources/contract/` | 宿主契约权威随内核版本走；插件片段仍在各插件包。 |
| `server/database/migrations/**` | `sandadmin-kernel/resources/migrations/` | PG/MySQL 方言与账本规则不变。 |
| `server/resource/translations/**`、`resource/security/weak-passwords.txt` | `sandadmin-kernel/resources/` | 内核资源随版本签名/发布。 |
| `server/app/bootstrap/*Guard.php` | `sandadmin-kernel/src/Infra/Bootstrap/` 或同等命名 | 宿主 config 改为引用 vendor 类。 |
| `server/app/controller/FileController.php` | `sandadmin-kernel/src/Http/FileController.php` | generated route 同步改命名空间。 |
| `server/app/support/DevLoginGate.php` + dev 登录链 | 内核 dev 模块重写 | 先去掉 legacy `OpenController/SystemUser/JwtSecretGuard` 依赖；生产仍物理剔除。 |
| `server/app/process/Http.php` drain 子类 | `sandadmin-kernel/src/Infra/Runtime/DrainingHttp.php` 等 | 宿主 `config/process.php` 引用 vendor 类。 |
| `server/src` 对应单元/集成测试、phpstan/deptrac 配置 | 内核仓 | 宿主仓只保留薄壳集成/发布验证。 |
| 迁移/包生命周期/契约构建 CLI 的实质逻辑 | 内核包 `bin/` 或 `src/Command` | 通过 Composer `bin` 暴露 `vendor/bin/sandadmin-*`；宿主只留极薄兼容 wrapper（也可不留）。 |

留在宿主仓/宿主目录的内容：

| 内容 | 理由 |
| --- | --- |
| `server/composer.json/.lock`、`.env.example`、`config/*.php` | 环境绑定与部署拓扑是宿主责任。 |
| `config/route.generated.php`、`plugin-routes.generated.json`、`connection-budget.generated.json` | 与当前安装插件集合相关，是宿主构建产物。 |
| `generated/plugin-autoload.php` | 插件 autoload 是宿主构建产物；放 `generated/` 是为了避开 Webman 对 `config/*.php` 的配置扫描。 |
| `public/` 与 `admin-web` 构建产物落点 | 静态服务根属宿主。 |
| `start.php`、骨架 `support/`、标准 `app/middleware/StaticFile.php`、`app/process/Monitor.php` | Webman 宿主入口与开发监控。 |
| 发布工具 `tools/build-release.sh`、catalog、根部署文档 | 产品发行与插件目录属宿主仓。 |

### 4.3 核心包是否发 Packagist：正面取舍

**推荐结论：发 `supdger/sandadmin-kernel`，不发独立插件 SDK/基础包。**

理由：

1. 用户/老板明确要求学习 Sai/Webman 的 Composer/Packagist 机制；内核如果不进 Composer 包，`server/src` 就无法真正消失。
2. `sandadmin-kernel` 是宿主内核实现包，不是 `sand-core` 那种被业务插件继承、复制、兼容的公共基础包；插件仍不得依赖 legacy 基类/中间件/模型。
3. 插件 SDK 不单独发 `supdger/sandadmin-sdk` 或新 `sand-core`；SDK 的接口、DTO、版本号随内核同包同版本提供。插件开发期可以把**精确版本的内核包**作为 dev 依赖来类型检查，但发行 zip 不带 vendor、运行时不自带第二份内核。
4. 这符合「SDK 由宿主内核随版本提供」的原意；需要做的是把契约文字补成「可随内核实现包传递获得，不产生独立 SDK 发布线」，避免歧义。

版本口径也必须分开：`sandadmin-kernel` 的 Composer 版本是实现版本；`kernel_api` 兼容版本是对插件承诺的 API 版本。建议在包 `extra.sandadmin.kernel-api` 与内核常量中同时声明同一 API 版本，catalog 的 `kernel_api_min/max` 只对这个 API 版本判断，不把实现补丁号误当兼容边界。

必须同时处理旧包名：

- 不再把根宿主 project `supdger/sandadmin` 当 library 发布/推广；既有 Packagist 上 0.1.0 monolithic library 形态应标记废弃或至少冻结在 0.x，并明确指向 1.x 宿主发行说明。
- 不建议复用 `supdger/sand-core` 名称；它语义已被 legacy 兼容层污染。
- 不建议首发 meta-package 支持「任意既有 Webman 宿主一键安装 SandAdmin」。SandAdmin 1.x 是带安全/部署/进程/契约约束的参考宿主，不是 Sai 那种可插进任意宿主的后台插件。

老板可选备选方案：若「任何公共 Composer 包都不行」是必须守的字面口径，则 `sandadmin-kernel` 可以放在独立 Git 仓库但不提交 Packagist，宿主用 VCS repository；或放 monorepo `packages/sandadmin-kernel` 用 path repository。代价：Composer 元数据发现性差、CI/开发机要维护仓库授权或 path、版本解析慢、无法给第三方清晰复用；对生产用户影响小，因为生产仍发编译制品。这个退化方案可接受，但不应作为首选。

### 4.4 内核、插件、共享依赖的切分

| 类别 | 目标位置 | 分发方式 | 例子/说明 |
| --- | --- | --- | --- |
| Webman/Workerman 框架 | `vendor/` | Packagist，宿主 direct/transitive | `workerman/webman-framework`、`workerman/workerman`、`monolog/monolog`、`vlucas/phpdotenv`（env 加载必须在引导前可用，建议宿主 direct）。 |
| SandAdmin 内核实现 | `vendor/supdger/sandadmin-kernel/` | Packagist（推荐） | 包含 1.x HTTP、Domain、Application、Infra、Module、Task、契约构建、迁移执行器、PackageOps。 |
| 可复用基础设施组件 | `vendor/` | Packagist；只有确实独立可复用时才拆 | 目前不强行新拆；`tinywan/webman-pgsql` 只是机制范例，不自动采用，是否替换 PDO/DBAL 是单独性能/兼容性决策。 |
| 内核应用插件 `plugin/sandadmin` | 目标态不存在 | 不分发 | 1.x 内核不再复制一棵业务后台到宿主；否则重演 Sai 双副本升级病。若迁移期必须留兼容壳，只能放配置/静态兼容 shim，并写 sunset，不放业务 PHP。 |
| 独立业务插件 | 插件仓 + zip；安装后 `server/plugin/<app>` | 签名 zip + catalog | 如 SandIAM、SandWorkflow、SandLicense、SandAI 等；包内含 `server/`、`web/`、`migrations/`、`manifest.json`、SBOM、lockfile、tests。 |
| 插件 SDK/契约接口 | 随 `sandadmin-kernel` 同版本提供 | 不独立发线 | 插件 dev 依赖精确内核版本；zip 不带 vendor。 |
| 前端共享依赖 | `admin-web/package.json` 白名单 | pnpm lockfile | 插件前端只用宿主共享白名单，不自带第二套 UI/依赖。 |

**插件 PHP 第三方依赖是当前契约的一个空洞，必须补齐。** 包内禁 `vendor/`，但又要求 lockfile/SBOM/依赖审计，却没有说明运行时依赖由谁提供。建议补一条硬规则：插件只允许使用「内核 API + 宿主共享 PHP 依赖白名单」；新库必须经过插件 RFC，由宿主/内核 composer 明确引入并记录兼容版本，或者插件把能力改写成自身源码并承担许可证/审计责任。不能恢复 zip 内 vendor，也不能让每个插件隐式假设宿主碰巧装有某库。PHP 单一 autoload 下，不同插件本来就不能并存同一库的不兼容版本，集中裁决是唯一一致模型。

**插件 autoload 也必须补成显式构建契约。** 推荐终态不是恢复 Webman 骨架的空前缀 `"" => "./"`，也不是让 zip 自带 autoload 脚本，而是：

1. 插件包根必须有 `composer.json`，且只允许一个运行时 PSR-4 根：`Sand<Plugin>\` 映射到包内 `server/src/`（或契约钉死的唯一等价路径）；dev autoload 不进运行时载荷。
2. 安装闸静态读取该 composer 元数据，校验命名空间与插件标识一致、路径存在、禁 `autoload.files` / `exclude-from-classmap` 逃逸 / 多根命名空间；不执行插件 composer 脚本。
3. `PackageOps`/`ContractBuild` 在安装、升级、卸载后生成宿主侧的 `server/generated/plugin-autoload.php`：内容是静态 `Sand<Plugin>\ => base_path()/plugin/<app>/src/` 映射，不做运行期目录扫描。
4. 宿主 `config/autoload.php` 固定把 `base_path()/generated/plugin-autoload.php` 加进 `files`；该文件调用内核 `PluginAutoload` 注册 PSR-4 前缀。权威生成物由宿主构建产生，插件包不提供任何可执行 autoload 入口；干净宿主基线提交空映射，缺文件/格式错误按契约构建不完整 fail-closed，不回退目录扫描。
5. 现有 `plugin\sandhello` fixture 是旧命名口径遗留，必须迁到 `SandHello\`；契约文本里的 `Sand<Plugin>` 不变。

这是一处**有记录的、刻意偏离 vanilla composer 空前缀**的宿主差异：偏离理由是 1.x 插件不是 Webman 通用 `plugin\<app>` 应用插件，而是带签名/catalog/kernel_api 的产品插件；差异只限 autoload 配置与生成物，不扩散到复制内核源码或改写宿主 PHP。若老板最终决定完全恢复 vanilla 空前缀，则插件命名空间契约也必须同步改回 `plugin\<app>`，不能两样都要。

### 4.5 `server/composer.json` 目标草稿

目标不是最终 lockfile，而是依赖归属方向：

```json
{
  "name": "supdger/sandadmin",
  "type": "project",
  "require": {
    "php": ">=8.4",
    "ext-fileinfo": "*",
    "ext-mbstring": "*",
    "ext-pdo": "*",
    "workerman/webman-framework": "~2.2.5",
    "monolog/monolog": "^2.0",
    "vlucas/phpdotenv": "^5.6",
    "supdger/sandadmin-kernel": "^1.0"
  },
  "require-dev": {
    "phpunit/phpunit": "^11.5",
    "phpstan/phpstan": "^2.1"
  },
  "autoload": {
    "psr-4": {
      "app\\": "./app",
      "App\\": "./app",
      "app\\View\\Components\\": "./app/view/components"
    }
  },
  "scripts": {
    "post-package-install": ["support\\Plugin::install"],
    "post-package-update": ["support\\Plugin::install"],
    "pre-package-uninstall": ["support\\Plugin::uninstall"]
  }
}
```

要点：

- 删除 `repositories` 里 `supdger/sand-core`、`supdger/sand-package` 两个 VCS 源；
- 删除 `supdger/sand-core`、`supdger/sand-package` require；
- 删除 `post-install-cmd/post-update-cmd/sand:publish` 与 `extra.sandadmin.frontend-path`；
- 不保留 `Sandadmin\ => src/` PSR-4；
- `workerman/workerman` 可由 framework 传递，lockfile 钉版；只有存在明确兼容/安全约束时才 direct pin；
- `webman/console` 若内核提供 `php webman` 命令，应由内核包声明，不该由宿主惯性声明；
- `deptrac` 更像内核仓架构检查工具，可随内核 require-dev，不必留在宿主。

### 4.6 依赖处置清单（第一批机械口径）

| 处置 | 包 | 理由/条件 |
| --- | --- | --- |
| 内核保留 | `doctrine/dbal`、`symfony/yaml`、`symfony/http-foundation`、`monolog/monolog`、`ramsey/uuid`、`webman/redis` | 当前内核有真实引用或安全敏感用途。 |
| 内核暂留但复核可达性 | `mcp/sdk`、`guzzlehttp/guzzle` | MCP/dev/生产边界要先做生产剔除后的 reachability；若只服务 dev 工具则转 require-dev。 |
| 过渡共享平台，设 sunset | `webman/think-orm`、`topthink/think-orm`、`webman/database`/Illuminate 相关、`webman/think-cache`、`webman/cache`、`webman/event` | 插件契约允许存量过渡用 think-orm，且内核有连接收尾 guard；必须先盘点 signed 插件实际使用，再定删除版本。 |
| dev-only 或重写后删除 | `tinywan/jwt` | 当前只被 legacy dev login 使用；重写 dev login 后不应进生产依赖。 |
| 删除候选 | `tinywan/storage`、`webman/captcha`、`webman/channel`、`workerman/crontab`、`nelexa/zip`、`godruoyi/php-snowflake`、`openspout/openspout`、`phpmailer/phpmailer`、`topthink/think-validate`、`twig/twig`、`zoujingli/ip2region`、`aliyuncs/oss-sdk-php`、`smalot/pdfparser`、`league/flysystem`、`symfony/http-kernel` | 当前 `server/src` 零直接引用；不得以「以后可能用」为由携带。若插件白名单确实需要，单独登记并补 sunset/版本责任。 |
| require-dev | `phpunit/phpunit`、`phpstan/phpstan`、`deptrac/deptrac` | 不进生产依赖闭包。 |

执行时必须用三重证据收口，而不是只靠文本扫描：`composer why`、PHP 静态引用/生产 reachability、已签名插件运行时依赖清单。

### 4.7 契约/生成物归位：这次迁移的最大技术 blocker

当前 `ContractBuild` 硬编码仓根布局：

- host 契约固定读 `<repo>/contract/openapi.yaml`；
- 构建产物写到 `server/src/Contract/Generated/*.php`、`server/resource/translations/...`、`web/src/api/v1/contract.generated.ts`；
- `PackageOps` 用 `dirname(__DIR__, 4)` 推 repo root；
- `GeneratedIntegrity` 用 `dirname($serverRoot)` 推 contract；
- 插件装升卸后调用 `ContractBuild::collectPlugins($repoRoot)` 重写宿主+插件合成注册表。

内核进 vendor 后这些推断全部失效，而且**不能将运行期/插件集合相关的生成 PHP 写回只读 vendor 包**。推荐目标：

1. `ContractBuild` 改为显式参数化：`--host-contract`、`--plugin-root`、`--output-root`、`--frontend-root`，禁止用 `__DIR__` 反推宿主仓根；默认路径由宿主 CLI wrapper 注入。
2. 宿主契约源在开发/发布构建时从 `vendor/supdger/sandadmin-kernel/resources/contract/openapi.yaml` 读取；内核包自身 CI 也在包仓内读同一份。
3. `server/config/*.generated` 继续是宿主构建产物。
4. `admin-web/src/api/v1/contract.generated.ts` 继续是前端生成产物，仅路径从 `web/` 改 `admin-web/`。
5. `PermissionRegistry` / `McpToolRegistry` / `ErrorCodeRegistry` 这类 PHP 生成物必须改架构：
   - 推荐：内核只依赖接口/读取器，宿主构建期把合成注册表生成到 `server/app/Generated/Contract/`（或 `server/generated/`）并纳入 host autoload；生产发布时随插件集合烘焙进制品；
   - 内核包只提交「宿主内置契约的基准 fixture/测试生成物」，不作为运行时覆盖源；
   - 过渡短方案是用 Composer 更具体 PSR-4 前缀让 host generated namespace 优先，但这依赖 autoload 细节，不建议作为终态。
6. `GeneratedIntegrity` 校验对象改为「内核契约源 hash + 已安装插件片段 hash + 输出产物 hash」，不再假定根 `contract/`。
7. 迁移执行器、PackageOps、MCP dev 工具全部改为显式接收 `base_path()`/宿主 root/内核 resource root；禁止 `dirname(__DIR__, N)` 依赖包内深度。
8. 同一构建链还要生成/清理 `server/generated/plugin-autoload.php`，并与插件路由清单同事务口径更新：装升卸任一步失败回滚时，路由清单、权限/MCP/错误码合成表、autoload 映射不能出现半新半旧。

这是必须先设计再动刀的部分；否则会出现「代码搬进 vendor 后契约构建仍想写 vendor」的架构倒退。

### 4.8 宿主回归标准 Webman 的施工清单

按依赖顺序执行，不许跳步：

1. **冻结决策**：确认 `supdger/sandadmin-kernel` 名称、Packagist 口径、旧 `supdger/sandadmin` Packagist 处置、是否支持任意既有 Webman 宿主（本方案建议首发不支持）。
2. **先拆 legacy 钩子**：重写/替换 `DevLoginController`，去掉 `plugin\sandadmin` 继承、模型、JWT guard 依赖；`think-cache.php` 改用非 legacy driver或直接删除未用配置；把 `DevLoginGate` 归入内层或重写。
3. **建立内核包骨架**：独立仓 `sandadmin-kernel`，先机械移动 `server/src`、测试、契约、迁移、resources；namespace 不变；包自身跑 phpunit/phpstan/contract fixture 测试。
4. **修路径注入与插件装载闭环**：完成 4.7 的 ContractBuild/PackageOps/Migration/GeneratedIntegrity 参数化，并先实现插件 composer 元数据校验、`Sand<Plugin>` autoload 生成物、统一迁移执行器/账本闭环；否则不切换宿主 composer。
5. **移动宿主 glue**：guard、FileController、DrainingHttp 等进内核；更新 `server/config/*.php` 引用；`route.generated.php` 由构建重新生成。
6. **宿主 composer 切换**：删除 sand-core/sand-package、VCS repositories、`sand:publish`、legacy extra；加入 `supdger/sandadmin-kernel`；`composer update` 生成新 lock。
7. **恢复上游骨架文件**：把 `app/middleware/StaticFile.php`、`app/process/Monitor.php`、`windows.php` 对齐当前 vanilla 安全实现；SandAdmin 差异必须用配置/内核类表达，不再复制整份上游文件。`support/bootstrap.php` 目标也回到薄转引；若插件路由 manifest 仍需特殊控制，先评估能否接受官方 scanDir + 每插件 generated route shell，或向上游提出扩展点，不再无声 fork。过渡期可保留最小 diff，但必须登记 sunset。
8. **删除 legacy 运行产物**：开发环境清理 `server/vendor/supdger/sand-core`、`server/vendor/supdger/sand-package`、`server/plugin/sandadmin`、`server/plugin/sandpackage` 等生成物；这是实现阶段的授权操作，本报告未执行。
9. **简化发布脚本**：`strip-sand-core.php`、vendor artd/legacy publish 相关分支、`tools/dev-only-paths.sand-core.txt` 全部退役；`build-release.sh` 不再检查/修复 sand-core 载荷。
10. **部署文件移位**：`server/deploy/systemd/sandadmin.service.example` 移到根 `deploy/systemd/`，更新 `server/README.md` 与 `SystemdUnitTemplateTest`。
11. **目录删除门禁**：CI 加断言：`server/src`、`server/deploy`、根 `contract`、`sandadmin-artd` 不存在；`composer.json` 无 legacy 包/脚本/extra；源码无 `plugin\sandadmin`、`Saithink\Saipackage` 引用（历史文档例外须白名单）。

### 4.9 前端统一改名 `admin-web` 的施工清单

1. 先完成 legacy 前端发布链拆除；否则 `sandadmin-artd` 仍会被 `sand-publish` 生成/引用，改名只会制造双真相。
2. `git mv web admin-web`，保留历史。
3. 更新真实路径引用，至少覆盖：
   - `admin-web/package.json` 自身脚本/项目名称；
   - `web/scripts/collect-plugin-pages.mjs` → `admin-web/scripts/collect-plugin-pages.mjs`：当前实际行为是把 `../server/plugin/<app>/plugin-web/<app>/` 复制进前端 `src/plugins/<app>/`，`server/plugin` 不存在时安静退出；改名后输入仍可指 `../server/plugin`，输出为 `admin-web/src/plugins`。注册器按目录收集 `index.ts(x)`，模块声明 `code/routes/permission/locales`，路由挂 `/plugin/<code>`，词条进 `plugin-<code>` 命名空间；这套机制保留。
   - `tools/build-release.sh`、`.github/workflows/*`、`tools/pre-merge.sh`、`dependency-audit` 相关脚本；
   - `tools/dev-only-paths.txt` 中前端剔除清单；
   - `ContractBuild`/`TsEmit` 输出路径；
   - `.agents/skills/sandadmin1x-frontend`、AGENTS、README/DEPLOYMENT 等文档。
4. 不做全局盲目替换：`server/config/idgen.php` 与 `StreamRuntime.php` 里的 `web` 多数指 Webman Web 进程角色，不是前端目录；必须人工区分。
5. `sandadmin-artd/` 的 tracked 423 个文件在目标态删除。删除前先确认：生产 build 不再打它、legacy Composer 包不再复制它、文档不再把它当回退前端。删除是实施阶段的显式授权变更，本报告未执行。
6. 插件前端契约目录建议从包内 `web/` 改成 `admin-web/` 或至少明确「包内 `web/` 是历史字段名」。为了不破坏现有 zip 契约，推荐首版仍读 `web/`，manifest 新增 `frontend_root` 默认 `web`，下一 schema 再统一命名；不要为目录词一致性制造插件格式 breaking change。

### 4.10 新版安装与部署流程草稿

原则：生产环境不安装 Composer 依赖、不编译前端、不跑网页安装器、不让安装器隐式建库；用户使用编译制品。最少操作来自「制品完整 + env 单点配置 + CLI 幂等初始化」，不是来自网页后门。

#### A. 生产/客户部署（推荐主路径）

前置：用户按文档准备 PostgreSQL 15+ 或 MySQL 8.4+、Redis（如部署口径要求）、PHP 8.4+ 与必要扩展；数据库与账号由用户/DBA 预先创建。

```bash
# 1. 下载并核验发行制品（sha256/SBOM/provenance/签名，具体签名链随发布制度）
tar -xzf sandadmin-<version>.tar.gz
cd sandadmin-<version>/server

# 2. 唯一必须手工编辑的配置：复制并填写 .env
cp .env.example .env
$EDITOR .env

# 3. 幂等初始化/升级检查：验证环境、恢复点、执行内核迁移、创建/轮换初始管理员或打印一次性引导信息
php vendor/bin/sandadmin-install --check --migrate --create-admin

# 4. 启动或 reload
php start.php -d        # 首次
php start.php reload    # 已运行实例按发布编排执行
```

`sandadmin-install` 是建议新增/归位的 CLI 入口，不是网页安装器：默认 fail-closed；不创建数据库；迁移前检查恢复点；初始管理员密码只可一次性打印或写入用户指定密钥通道，禁止固定 `admin/123456`。

systemd 示例放根 `deploy/systemd/`；生产滚动发布沿用「先加后删、整包切换、reload/排干」门禁。升级是下载新制品、切目录/链接、执行已授权迁移、reload；回滚是切回上一版制品并按需恢复备份，不执行生产 down 脚本。

#### B. 开发源码安装

```bash
git clone <sandadmin-host-repo>
cd sandadmin/server
composer install
cp .env.example .env   # 填本机 DB/Redis/安全项
php vendor/bin/sandadmin-migrate

cd ../admin-web
pnpm install --frozen-lockfile
pnpm dev

cd ../server
php start.php
```

开发者不需要 Node 构建生产包；本地前端用 Vite dev server。`collect:plugins` 仍在 dev/build 前运行，但只收集已验签/已登记插件包的前端源，不回退到 artd。

#### C. 插件安装/升级（维护环境，不是生产网页）

```bash
php vendor/bin/sandadmin-package-ops install --zip sand-iam-<version>.zip --sha256 <digest>
php vendor/bin/sandadmin-contract-build
# 按维护窗口重启/发布，使代码生效；迁移账本与生命周期状态由内核统一写入
```

生产编译版仍只有查看、启用、停用；安装/升级只许离线包 + CLI/维护流程。这保留了 1.x 安全契约，同时比 Sai 少了手工 SQL、手工复制 plugin、手工改多份 config 的步骤。

### 4.11 验收门禁草稿

迁移实施完成后至少要有以下机械证据：

1. `test ! -d server/src && test ! -d server/deploy && test ! -d contract && test ! -d sandadmin-artd`。
2. `server/composer.json` 不含 `supdger/sand-core`、`supdger/sand-package`、`sand:publish`、`extra.sandadmin.frontend-path`；`composer validate --strict` 通过。
3. 用含至少一个真实插件的隔离宿主验证：`Sand<Plugin>` 控制器/迁移/定时任务类可加载，`server/generated/plugin-autoload.php` 与插件路由清单同事务更新，卸载后类映射同步消失；不允许靠恢复 composer 空前缀或插件自带 autoload 脚本过关。
4. 全仓除白名单历史文档外无 `plugin\sandadmin`、`plugin\sandpackage`、`Saithink\Saipackage` 引用；`server/src` 不存在自然也无该树。
5. `composer why` 输出中不再由 sand-core/sand-package 引入依赖；依赖闭包与第 4.6 表一致。
6. `php tools/contract-build --check`、`cd server && vendor/bin/phpunit`、`vendor/bin/phpstan analyse`、`tools/pre-merge.sh --fast` 通过；慢档按发布要求跑。
7. `admin-web` 下 `pnpm typecheck`、`pnpm lint`、`pnpm test` 通过；生产只在 `tools/build-release.sh` 内执行 `pnpm build`。
8. `tools/build-release.sh --self-check` 通过；制品内无 dev-login、`.env`、密钥、artd、sand-core/sand-package 载荷、测试文件。
9. 用干净目录解包制品做启动烟测；数据库/Redis 集成验收另按授权环境执行，不在本调研任务内。
10. 对 vanilla Webman 做 `diff -qr` 白名单审计：只允许配置/入口薄差异，不允许复制过时 `Monitor/StaticFile/windows/bootstrap` 实现。
11. catalog schema 切版后，旧 `host_min` 条目要么迁到 `kernel_api_min/max` 并重新验签验收，要么保留在 legacy catalog，不进 1.x 生产目录。

---

## 5. 风险、开放问题与不做事项

### 5.1 必须在施工前拍板的问题

1. **内核公共包口径**：是否同意发布 `supdger/sandadmin-kernel`；旧 `supdger/sandadmin` Packagist 条目如何废弃/跳转。
2. **插件 PHP 共享依赖白名单**：现有 signed 插件到底用了哪些库；哪些由宿主统一提供，哪些必须移除/替代。
3. **契约生成 PHP 注册表终态**：采用「内核接口 + host generated implementation」还是生成数据读取器；这是动 `server/src` 前必须先定的契约。
4. **插件 autoload 终态**：本方案推荐 `Sand<Plugin>` + 宿主生成静态 PSR-4 映射；若选择恢复 vanilla 空前缀，则必须同步修改插件命名空间契约与所有 fixture/生成路由，不能只改 composer。
5. **统一迁移执行器落地顺序**：当前包闸仍拒绝 migrations；是先在内核仓完成执行器再允许插件迁移包，还是短期只允许无迁移插件，必须写入切版计划。
6. **是否支持任意既有 Webman 宿主**：本方案建议 1.0 不支持。减法理由：宿主安全、进程、配置、契约构建、发布形态强耦合，支持任意宿主需要配置合并矩阵和兼容测试；以后补的代价是要做安装矩阵、升级矩阵、冲突检测与文档，属于中大型追加，不是简单写一个 Install.php。
7. **dev 登录新形态**：保留本机开发便利可以，但必须脱离 legacy auth/model/JWT，并继续物理剔除出生产制品。

### 5.2 明确不做/不学

- 不做 `/core/install` 类网页安装器；不写 `.env`、不隐式建库、不在 web 请求里跑迁移或 reload。
- 不做网页上传/下载 zip 解包即执行；不做网页终端；不执行包内 `install.sql/update.sql/uninstall.sql`。
- 不把 `sandadmin-kernel` 的业务代码复制到 `plugin/sandadmin`；不让用户直接改内核副本。
- 不恢复 `sand-core` 公共基础包消费链；不发独立插件 SDK Composer 基础包。
- 不因 `tinywan/webman-pgsql` 是范例就替换现有 PDO/DBAL；是否采用原生 pgsql 驱动要单独做性能、事务、双库一致性评估。
- 不在同一迁移 diff 中做大 namespace rename/模块重排；先归位物理边界，再小步清理。

---

## 6. `sandadmin1x-design-standard` 54 条逐项回答

本方案是「代码/依赖/插件分发与宿主边界归位」方案，不重写 v4 已定的数据、性能、安全、容量目标。凡标「承接基线」的条目，含义是：本次搬迁不得改变该能力语义；验收仍按原基线。凡做减法均写明理由与以后补的代价。

| 编号 | 本方案回答 |
| --- | --- |
| D1 主从与读写分离 | 承接基线：DBAL 路由层随内核包原样迁移，搬迁不改读写分流、写后读主、授权读主规则； composer 归位不得引入第二套连接入口。无新减法。 |
| D2 连接池 | 相关：删除重复/未用 ORM 与 legacy 包会降低误开连接面的风险，但连接预算、命名连接入账、启动自检、峰值 ≤70% 仍按原门禁。迁移后必须重跑连接账，因为 vendor 路径和插件依赖闭包变了。 |
| D3 分库分区 | 承接基线：本方案不实现分库，只要求内核资源/迁移路径参数化不得堵死租户路由接口；不做的理由与代价沿用 v4——首期单库足够，已留接口时升档为路由层实现+搬迁工具。 |
| D4 全局编号 | 承接基线：雪花/自增/nanoid 口径不因包搬迁改变；即使 `godruoyi/php-snowflake` 库被删，也不能删应用层既定发号器，二者不是同一回事。 |
| D5 事务一致性 | 承接基线：DBAL 事务、outbox、relay、message id 去重随内核迁移；迁移执行器路径参数化不得绕过同事务/可靠外发规则。 |
| D6 慢查询治理 | 承接基线：迁移文件搬入内核资源目录后，`statement_timeout`、迁移 `lock_timeout`、大表在线变更通道不变；本方案只改文件位置和执行入口。 |
| H1 多实例无状态 | 相关且承接：vendor 内核与编译制品天然有利于任意实例一致；仍禁止请求状态落进程，四实例门禁不变。 |
| H2 会话共享 | 承接基线：Redis 会话及六条件不变；依赖清理时不得误删 `webman/redis`，因为它支撑 readiness/限流/流式等真实能力。 |
| H3 故障切换 | 不涉及实现变化：主库/Redis 主备、双 AZ 文档、SandIAM 实例要求不变；部署样例只移动位置。 |
| H4 健康检查 | 承接：`/health/live`、`/health/ready`、`/health/release` 端点与语义不变，仅控制器 namespace/文件归属迁入内核；上线验收必须证明路由无回归。 |
| H5 优雅停机 | 相关：`app\process\Http` drain 子类迁入内核包，不能因宿主薄壳化删掉 WorkerDrain；生产仍以整包切换 + reload/滚动发布为准。 |
| A1 任务队列 | 承接：`Sandadmin\Task` 与 task_worker 进程随内核迁移；独立 MQ 仍不做，理由与代价沿用 v4（库表队列够首期，升级只换执行器实现）。 |
| A2 重试 | 承接：任务/迁移/外呼重试策略不因包位置改变；本方案不新增重试能力。 |
| A3 死信 | 承接：死信/失败终态记录不进 Sai 模型；迁移执行和任务执行仍写统一账本/审计。 |
| A4 幂等 | 相关：包生命周期和迁移必须保持幂等；新 CLI `sandadmin-install` 也必须幂等，重复执行不得重复 seed、重置密码或重建账本。 |
| A5 分布式定时任务与锁 | 承接：schedule/claim/锁实现随内核迁移；锁仍走共享存储，不用进程内状态。 |
| A6 容量目标 | 本方案不修改容量目标：仍为设计 300、压测 750、峰值 900 请求/秒等 v4 口径；代码搬迁后必须重跑既有压测确认无回归，数字来源仍是 v4/1.0 压测基线。 |
| A7 进程或协程模型 | 承接：web/task_worker/monitor/log_retention/插件进程角色不变；宿主薄壳化不是减少进程纪律，monitor 监控路径需从 `server/src` 改为 vendor 内核或制品路径口径。 |
| A8 背压 | 承接：流式/任务/文件写背压策略不变；本方案不引入新队列或无限缓冲。 |
| C1 分级 | 相关但只做减法：legacy `think-cache` driver 不再指向 `plugin\sandadmin`；是否保留 think-cache 作为过渡共享依赖须插件盘点后定。不得借清理删掉 1.x 真实缓存分级设计。 |
| C2 失效 | 承接：缓存失效语义不随包迁移改变；若 think-cache 退出，需给过渡插件明确替代接口和 sunset。 |
| C3 击穿与雪崩防护 | 承接：不新增也不删除既有防护；本方案只要求依赖闭包可审计。 |
| T1 限流 | 承接：多维限流、共享计数、配置热更不变；Redis 依赖保留。 |
| T2 熔断降级 | 承接：SandIAM/AI 特判与外呼统一接口层不变；本方案不新增通用熔断器，理由和代价沿用基线（首期外部依赖少，1.1 统一 wrap 更可控）。 |
| T3 超时 | 承接：DB、迁移、邮件/对象存储、AI 上游超时表不变；CLI 安装器也必须显式超时，不准网页请求内长跑。 |
| S1 本机与对象存储可替换 | 相关：`league/flysystem`/`tinywan/storage` 当前无内核直接引用，不因 legacy 惯性携带；文件抽象仍保留。以后若接对象存储，代价是按内核抽象显式选择驱动并补测试，不允许直接恢复 vendor 大杂烩。 |
| S2 CDN | 承接：只留 URL 前缀配置口，首期不接 CDN；前端目录改名时必须确保静态资源 base/path 可配置，不写死 `web/`。 |
| X1 鉴权 | 强相关：删除 legacy 登录/权限/用户模型依赖，dev 登录重写；生产鉴权链、机器令牌、sudo 再验证不变。Sai 式固定 seed admin/网页登录初始化不采用。 |
| X2 审计 | 强相关：插件生命周期、CLI 初始化、信任根/白名单变更都进内核审计；迁移只是代码位置变化，不得绕过 `AuditSinkInterface` 与 outbox。 |
| X3 密钥 | 强相关：CLI 初始化生成/轮换密钥，不明文落库、不写仓库；禁止网页安装器收集 DB 密码后写 `.env`。接 KMS/Vault 仍不做，代价沿用基线：实现接口即可，使用方不改。 |
| X4 加密 | 承接：Argon2id、令牌摘要、TLS 前置不变；初始管理员不得用固定弱口令，必须一次性随机或用户显式设置。 |
| X5 合规 | 承接：安全日志留存、双因素、等保开关不因搬迁变化；安装/升级审计证据需随制品与账本保留。 |
| O1 日志 | 承接：结构化日志/request_id 贯穿；CLI 安装与迁移也要输出结构化/可审计结果，不能只 echo 无上下文文本。 |
| O2 指标 | 承接：基础指标与 metrics 端点不变；迁移后压测需确认 vendor autoload/进程路径变化不影响指标采集。 |
| O3 链路追踪 | 承接基线：1.0 仍不接 OTel，理由是单体内链路收益小于成本；注入点不得因重构删除。以后补代价沿用基线：已留点则加 SDK+配置，小改。 |
| O4 告警 | 承接：阈值与错误预算规则不变；本方案新增的一个告警点是发行/安装依赖闭包与签名/来源证明失败必须可见。 |
| M1 备份恢复与 RPO/RTO | 强相关：`sandadmin-install --migrate` 必须先取恢复点，无恢复点拒绝迁移；恢复点接口随内核迁移。RTO/RPO 口径不变。 |
| M2 容灾 | 不涉及实现变化：双 AZ 文档、跨地域备份口径不变；部署样例移位后仍要可执行。 |
| M3 升级回滚 | 核心相关：升级 = 新编译制品 + 授权迁移 + reload；回滚 = 切上一版制品 + 按需恢复备份，不执行生产 down。Sai 式 composer update 后手工覆盖 plugin 明确排除。 |
| M4 灰度 | 承接：实例级滚动先加后删；用户级灰度仍不做，理由是首期实例少且依赖租户路由，代价沿用基线（D3 路由层升档后再做）。 |
| M5 数据迁移 | 强相关：宿主迁移资源进内核包，执行器与账本统一；插件迁移仍由内核执行，禁止 Sai/官方应用插件 SQL 自执行。 |
| E1 隔离 | 承接：`TenantContextProviderInterface`/RequestContext 机制不变；框架仍不自带多租户功能，理由与代价沿用老板已定口径。 |
| E2 插件隔离 | 核心相关：本方案强化边界——内核 vendor、插件 zip/catalog/signature、`server/plugin/<app>` 运行产物三分；权限/连接/前端/契约/autoload 冲突检查不得削弱。插件类加载走宿主生成的静态 PSR-4 映射，不恢复目录扫描或 zip 内可执行 autoload。 |
| E3 国际化 | 相关：翻译资源随内核包迁移动，加载路径必须参数化；中文包与 i18n 接口不变。新增语言包是否做仍待老板定，代价是翻译工作而非架构重写。 |
| Q1 压测 | 承接：三条门禁数字不变；架构归位本身不宣称性能提升，必须以同一压测基线证明无回归。CI 持续性能回归仍不做，理由/代价沿用基线（脚本接流水线是小改但非本期）。 |
| Q2 混沌 | 承接：停 Redis、停 SandIAM、主库切换、杀进程演练不变；新增部署演练是制品切换/reload，不改混沌清单口径。 |
| Q3 契约 | 核心相关：OpenAPI 仍是唯一契约来源，但宿主契约物理位置迁到内核包资源；生成物一致性门禁改为显式源/输出路径。若这一点不先落地，不能删根 `contract/`。 |
| P1 单机请求吞吐 | 目标不变：裸吞吐对标公开基准，业务 750 req/s 门禁不变。 vendor autoload 可能减少宿主 autoload 噪音，但不以此承诺提升；必须实测。 |
| P2 延迟分位 | 目标不变：登录/列表/写入/同步/AI 首字 P95/P99 按 v4；迁移后复测。 |
| P3 AI 流式并发路数 | 目标不变：300 路设计值、慢模型隔离、断线补发不变；本方案只要求进程/依赖路径调整不影响流式运行时。 |
| P4 发版不停服 | 核心相关：编译制品 + reload/滚动发布是主路径；`support/bootstrap.php` 若回上游薄壳，必须证明路由/guard/drain 不回归。 |
| P5 单进程崩溃自愈 | 承接：workerman 主进程重建和 monitor 内存水位不变；恢复 Monitor 上游安全实现反而是修复退化。 |
| P6 常驻内存安全 | 承接：static/单例卫生、请求结束断言、max_requests/水位重启不变；删除 legacy 包可降低隐藏全局状态面，但不能替代断言。 |
| G1 分环境配置、热更新与配置中心 | 核心相关：`.env` 是唯一必须手工编辑入口，config 不由网页安装器重写；库内可调开关和热更清单不变。`ConfigProviderInterface` 仍按基线 1.1 做，理由是首期单部署，代价是接口先留则实现后置为小改。 |

---

## 7. 用户问题覆盖核对与补充证据

### 7.1 对照输出要求逐项核对

| 要求 | 本文位置 | 覆盖结论 |
| --- | --- | --- |
| SaiAdmin 在标准 Webman 宿主动了哪些/没动哪些 | 1.3 | 已按 composer、config、support、app、plugin、Docker/Setup 逐项列出。 |
| SaiAdmin 哪些依赖发 Packagist 并由 Composer 装 vendor | 1.2 | 已列 26 个 require 条目分组；`saipackage` 单独说明。 |
| 哪些业务代码放 `plugin/`、按什么结构组织 | 1.4 | 已列 `plugin/saiadmin` 结构、路由与 `saipackage` 载荷。 |
| README/安装部署如何最少操作跑通登录 | 1.5 | 已拆全新/已有 Webman 两路径，并说明低操作来源与代价。 |
| `plugin/242` 与 Webman 官方组件机制 | 2.1–2.3 | 已说明 Packagist、PSR-4、Composer hook、`Install.php`、基础/应用插件差异。 |
| `server` 如何回归干净标准宿主、清除 `server/src`/`server/deploy`/根 `contract` | 4.1、4.2、4.7、4.8、4.11 | 已给目标树、迁移内容、blocker、施工顺序和验收门禁。 |
| 前端统一改名 `admin-web`、清除 `sandadmin-artd` | 4.9 | 已给 `git mv`、引用更新、盲替风险和 artd 删除前置条件。 |
| 哪些核心包发 Packagist、哪些留 `plugin/sandadmin`/独立插件 | 4.3、4.4、4.5、4.6 | 已建议 kernel 发 Packagist、独立 SDK 不发；`plugin/sandadmin` 目标态不存在；业务插件仍 zip/catalog。 |
| 最少操作、最少修改、最大效果的新版安装部署流程 | 4.10 | 已给生产制品、开发源码、插件维护三条流程。 |

### 7.2 Packagist 现状补充

本次只读核对到的公开包状态：

- `supdger/sand-core` 最新约 0.2.10，描述仍指向 core backend + matching `sandadmin-artd` source，PSR-4 含 `SandAdmin\Core\` 与 `plugin\sandadmin\`，并携带 artd 前端载荷；
- `supdger/sand-package` 最新约 0.2.26，仍是旧安装器/兼容层形态，含 `plugin\sandpackage` 与 `Saithink\Saipackage\` 兼容命名空间；
- `supdger/sandadmin` 已存在 0.1.0 library 形态，PSR-4 直接映射 monolithic `server/`、`plugin\sandadmin`、`plugin\sandpackage`、`Saithink\Saipackage`。

这正是不能简单「继续用旧包名发 1.x」的原因：旧包名语义已经是 monolith/legacy。新内核若发 Packagist，应使用新名字并让包边界干净；旧条目的废弃/跳转需作为发布治理动作处理。

### 7.3 本报告未做的事

- 未改 SandAdmin 仓库任何 tracked/untracked 文件；
- 未执行 `composer install/update/remove`、未跑迁移、未连接数据库；
- 未启动 Docker、MySQL、PostgreSQL、Redis 或 Webman；
- 未删除 `server/plugin`、vendor legacy 载荷、`sandadmin-artd` 等任何项目内容；
- 未核验 Sai/Webman 运行时行为，只核源码、配置、文档与包元数据。

