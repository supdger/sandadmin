# SandAdmin 1.x 架构归位与极简部署总方案（Fable 5.2 主写 + Astra 6.3 独立深审）

- Fable 5.2 (claude-fable-5-2-medium)：RC=143 | 超时=1 | 耗时=725s | 字节=   57057
- Astra 6.3 (gpt-6.3-astra high read-only)：RC=0 | 耗时=432s | 字节=   40176

## 第一部分：Fable 5.2 主设计方案

# SandAdmin 1.x 架构归位（Webman + SaiAdmin 6.x 标准）与极简部署总方案

- 主设计：Fable 5.2，2026-12-17；全程只读，未改任何仓库文件、未起容器、未调用子代理
- 调研对象：本地 `/Users/code/htdocs/shenghai/sh-demo/sandadmin`（分支 `demo/oa-1x-mysql-20261215`，HEAD `a06c9148`）

## 老板摘要（6 行）

1. **病灶**：现在的 `server/` 不是标准 Webman 宿主。对照上游骨架，21 个宿主文件被改、宿主根多出 12 个自定义目录/文件、`config/` 多出 26 个自定义配置；启动时还要读上级目录的 `contract/openapi.yaml`，离开整仓就起不来。
2. **最要命的不是目录，是"装完登不进去"**：1.x 后端根本没有账号密码登录接口，库里也没有默认管理员；唯一入口是"本机开发一键登录"，而它一看到反向代理头就关闭——所以一上 Nginx/宝塔就没有任何登录办法。
3. **归位办法**：`server/` 恢复成原样 Webman 宿主（只允许 3 个文件有白名单内的小差异）；所有自有代码整体平移进 `server/plugin/sandadmin/`，类名一个不改；前端 `web/` 改名 `admin-web/`，`sandadmin-artd` 与 0.x 旧载荷整体删除。
4. **Packagist 切分**：未发包前全部放 `plugin/sandadmin/`；稳定后只抽 1 个内核包 `supdger/sandadmin-kernel`（外加给独立插件仓用的 SDK 包），由 Composer 自动装进 `vendor/`，不手工往 `vendor/` 放任何东西。
5. **部署体验目标**：4 条命令装好并能用管理员账号密码登录；只占 1 个端口（8791，第二个端口 2206/2216 随旧载荷一起消失）；连不上数据库时给出明确提示而不是挂死；宝塔/Nginx 配置一份贴上就能用。
6. **施工与验收**：分 5 阶段 11 个施工包，先修"登不进去/挂死"再搬目录，最后抽包；总门禁三条写死——真实生产机独立部署、全站页面人工视角巡检、垃圾零残留。需要您拍板的 8 个选择题见第 7 节。

---

## 0. 调研依据与可信度

| 依据 | 取得方式 | 说明 |
| --- | --- | --- |
| 本地 1.x 仓库 | 直接只读 | 目录、`composer.json`、`start.php`、`config/`、`support/`、`app/bootstrap/`、`contract/`、`web/`、`plugins/`、`deploy/`、`tools/` |
| 上游 Webman 骨架 | 兄弟任务已下载的一手源码 `01b-…/.tmp-research/webman`（提交 `315296c`） | 用它与 `server/` 逐文件比对得出"改了哪些宿主文件" |
| SaiAdmin 6.x | 同目录 `saiadmin-6x`（Composer 包）、`saiadmin6x-full`（完整仓 `server/` + `saiadmin-artd/`） | 读了 `composer.json`、`Install.php`、`config/route.php`、`db/README.md`、`.env.example` |
| Webman 组件规范 | 在线读取 `workerman.net/plugin/242`（即 `tinywan/webman-pgsql`）与手册《基础插件生成及发布流程》；本地 `vendor/workerman/webman-framework` 源码核对 | 见第 3.1 节 |

需要说明的三点：

- 任务书提到的两份 `RESULT.md`（`01-study-…`、`01b-study-…`）在我调研时**都还不存在**（01b 仍在运行），所以我直接读了它下载好的一手源码，而不是它的结论。
- SaiAdmin 文档站 `saithink.top/documents/v6/` 两个地址均返回 404，安装体验的结论来自仓库 README、`plugin/saiadmin/db/README.md` 和安装控制器源码，不是文档站原文。
- 受"纯只读、不起容器"护栏限制，**所有运行期结论都没有实跑复现**。凡属推断的地方，文中标"推断"。

---

## 1. 现状病灶对照表

### 1.1 目录与装载（违背 Webman 目录铁律）

| # | 病灶 | 证据 | 标准做法（Webman / SaiAdmin 6.x） | 后果 |
| --- | --- | --- | --- | --- |
| A1 | 内核源码放在 `server/src`（707 个 PHP 文件，命名空间 `Sandadmin\`） | `composer.json` 自加 `"Sandadmin\\": "src/"`；上游的 `"": "./"` 映射被删 | 自有代码要么是 Composer 包（`vendor/`），要么在 `plugin/<名>/` | 宿主不再是标准骨架，Webman 升级无法直接对比 |
| A2 | 启动强依赖上级目录 `../contract/openapi.yaml` | `Sandadmin\Contract\GeneratedIntegrity` 读 `$repoRoot/contract/openapi.yaml`，缺失即拒绝启动；`SourceHash`、`ContractBuild`、`PackageExecutor` 同样引用 | 宿主目录自包含，单独拷走 `server/` 就能跑 | `server/` 无法独立部署 |
| A3 | `server/deploy/`、仓库根 `deploy/`、`server/bin/`、`server/database/`、`server/docs/`、`server/phpstan/`、`server/resource/`、`server/tests/` | 与上游骨架比对，宿主根多出 12 项 | 宿主根只有 `app config public runtime support vendor plugin` 加入口文件 | 目录越堆越多，AI 和人都要先学一遍"这个仓特有的摆法" |
| A4 | 21 个上游宿主文件被改 | 差异行数：`support/bootstrap.php` 177、`config/container.php` 191、`config/route.php` 55、`config/process.php` 47、`config/middleware.php` 43、`config/log.php` 43、`app/process/Http.php` 60、`app/process/Monitor.php` 46、`support/Request.php` 33、`config/bootstrap.php` 22、`config/session.php` 22 等 | SaiAdmin 6.x 的宿主除 `composer.json` 多两行依赖、多一份 `.env.example` 外基本保持原样；业务全在 `plugin/saiadmin/` | Webman 升级要人工合并；`support/bootstrap.php` 本应是一行转发，现在是整份复制后魔改 |
| A5 | `config/` 多出 26 个自定义配置文件 | `audit.php security.php idgen.php task.php rate_limit.php …` 以及 3 个 `*.generated.*` 生成物 | 组件配置进 `config/plugin/<厂商>/<包名>/`，应用插件配置进 `plugin/<名>/config/` | 宿主配置与内核配置混在一起 |
| A6 | `server/plugin/` 被 `.gitignore` 整体忽略，却又是运行必需 | `server/.gitignore` 有 `/plugin/`；`plugin/sandadmin` 实际来自 `vendor/supdger/sand-core/server/plugin/sandadmin` 的拷贝（146 个文件，同一份代码两处存在） | `plugin/` 是自有代码的正式位置，应入库 | 权威源不清，两处副本可能不一致 |
| A7 | 0.x 旧载荷仍在主链路 | `composer.json` 依赖 `supdger/sand-core`、`supdger/sand-package`（走 vcs 仓库，未上 Packagist）；`extra.sandadmin.frontend-path` 指向 `../sandadmin-artd`；`.env.example` 有 `FRONTEND_DIR = sandadmin-artd`；`sandadmin-artd/` 仍有 423 个入库文件 | 一个产品一套前端、一条安装链 | 双前端、双安装器；依赖 40 项，其中一批（think-orm、think-cache、tinywan/jwt、tinywan/storage 等）只为旧载荷服务 |
| A8 | 插件源码同时放在仓库根 `plugins/`（261 个入库文件：`sand-oa`、`sand-spatial`、`sand-workflow`）和 `server/plugin/` | `git ls-files plugins` | `sand-spatial`、`sand-oa` 已独立建仓，主仓不应再有副本 | 与"不并入主仓"的已定事项冲突 |
| A9 | 前端目录名不统一 | `web/`（1.x）与 `sandadmin-artd/`（0.x）并存 | 已定：`admin-web` | — |

### 1.2 开箱可用性（违背"最少操作"）

| # | 病灶 | 证据 | 标准做法 | 后果 |
| --- | --- | --- | --- | --- |
| B1 | **没有账号密码登录接口** | 前端 `web/src/api/auth.ts` 调 `POST /auth/login`；但 `contract/openapi.yaml` 与 `config/route.generated.php` 里没有这条路由，`server/src` 里也没有登录处理代码；只有限流中间件里预留了 `/api/admin/v1/auth/login` 这个路径名 | SaiAdmin：`POST /core/login`，演示账号 `admin / 123456` | 登录页的密码框是摆设 |
| B2 | **没有默认管理员** | 基线迁移 `0001_baseline_1_0_0.sql` 没有往 `sand_system_user` 插入任何账号；管理员只在"开发一键登录"时由 `DevPrincipal::ensure()` 临时创建，密码是随机值且不告诉任何人 | SaiAdmin 安装向导自动迁移 + 写入种子账号 | 装完没有可用账号 |
| B3 | **反向代理头让唯一的登录入口消失** | `DevLoginGate` 规则：请求带 `X-Forwarded-For` / `X-Real-IP` / `Forwarded` 任意一个就拒绝；前端据 `dev-login/available` 的结果隐藏"一键进入" | — | 这条规则本身是对的（防伪造本机地址），错在它是**唯一**入口。叠加 B1、B2：只要前面有 Nginx/宝塔，就彻底无法登录 |
| B4 | 安装向导接口不存在 | 前端 `web/src/api/install.ts` 调 `/install/status`、`/install/start`，后端契约里没有这两条；文件注释自己写着"遗留" | SaiAdmin：`/core/install` 网页向导，自动建库、迁移、写种子 | 前端有安装页，后端没有对应能力 |
| B5 | 连不上数据库时"挂死" | 启动守卫（`LegacyIdGuard`、`IdGeneratorGuard` 等）在每个工作进程启动时触库，失败就抛异常让进程退出；上游 `support/bootstrap.php` 对"启动即退出"的进程会 `sleep(1)` 后由主进程重新拉起 | 可恢复的依赖故障应降级启动并明确报错 | **推断**：工作进程反复崩溃重启，但监听端口由主进程持有，所以端口是通的、请求却一直没人处理——表现就是"挂死"，而且看不到一句人话 |
| B6 | 端口冲突 | 旧载荷的进程间通道 `webman/channel` 默认 `2206`（Workerman 的通用默认值，同机任何 Webman 项目都可能撞）；12-16 已临时改为 `2216` | — | 只是换了个数字，没有消除第二个端口。1.x 内核自己并不使用这个通道（只有旧载荷的定时任务在用） |
| B7 | `.env.example` 有 14KB、上百个键 | 文件实测 | SaiAdmin `.env.example` 共 18 行 | 新人不知道哪些必须填；生产还有一批"不填就拒绝启动"的键（站点源、发号节点、加密密钥等） |
| B8 | 文档互相矛盾且过长 | README 让读者去看 `DEPLOYMENT.md`（约 15KB，开头就是支持矩阵和不支持清单），真正的安装步骤散在第 4–7 节 | 安装文档第一屏就是能复制的命令 | — |
| B9 | 现行文档写死"不支持公共 Composer 基础包发布链" | `README.md`「明确不支持」第 8 条 | 老板新定原则：基础设施发 Packagist | 文档与新原则直接冲突，必须改（见第 7 节 D7） |

---

## 2. 目标仓库与目录蓝图

### 2.1 目录树

```
sandadmin/                              # supdger/sandadmin
├── README.md  LICENSE  NOTICE  CHANGELOG.md  SECURITY.md  AGENTS.md
├── docs/                               # 只留 4 篇：安装、部署、升级、插件开发
├── .github/  .agents/  tools/          # 仅开发期使用，不进发布包
│
├── server/                             # 标准 Webman 宿主
│   ├── start.php  windows.php  windows.bat          # 上游原样
│   ├── webman                                        # 由 webman/console 组件安装生成
│   ├── composer.json  composer.lock
│   ├── .env.example                                  # 约 12 行
│   ├── Dockerfile  docker-compose.yml                # 上游骨架本来就有这两个文件
│   ├── app/                                          # 上游原样
│   │   ├── functions.php
│   │   ├── controller/IndexController.php
│   │   ├── middleware/StaticFile.php
│   │   └── process/{Http.php, Monitor.php}
│   ├── config/                                       # 上游 17 个文件
│   │   └── plugin/<厂商>/<包名>/                     # 只由 Composer 组件的 Install.php 生成
│   ├── support/{bootstrap.php, Request.php, Response.php}   # 上游原样
│   ├── public/favicon.ico
│   ├── runtime/
│   ├── vendor/                                       # 只由 Composer 写入
│   └── plugin/
│       ├── sandadmin/                                # 主仓自有代码的唯一位置（入库）
│       │   ├── manifest.json                         # 版本号、kernel_api 版本
│       │   ├── app/
│       │   │   ├── functions.php
│       │   │   ├── bootstrap/                        # 原 server/app/bootstrap 的 9 个启动守卫
│       │   │   └── command/                          # 原 server/bin/*，改成 php webman sand:* 命令
│       │   ├── config/                               # 原 server/config 里所有自定义与被改的部分
│       │   │   ├── app.php  autoload.php  bootstrap.php
│       │   │   ├── middleware.php  route.php  process.php  log.php
│       │   │   ├── database.php  redis.php  cache.php
│       │   │   └── security.php  idgen.php  task.php  …（共约 20 个）
│       │   ├── src/                                  # 原 server/src 整体平移，命名空间 Sandadmin\ 不变
│       │   │   ├── Application/ Contract/ Domain/ Http/ Infra/ Module/ Task/
│       │   ├── contract/{openapi.yaml, api-conventions.md}   # 原仓库根 contract/
│       │   ├── generated/                            # 契约生成物（原 config/*.generated.* 与 src/Contract/Generated）
│       │   ├── migrations/                           # 原 server/database/migrations，文件名与内容不动
│       │   ├── resource/
│       │   │   ├── security/weak-passwords.txt
│       │   │   ├── translations/
│       │   │   └── deploy/{nginx.conf, sandadmin.service, supervisor.ini}   # 原 deploy/ 与 server/deploy/
│       │   ├── tests/  phpunit.xml.dist  phpstan.neon.dist  deptrac.yaml
│       │   └── docs/                                 # 原 server/docs（内核技术文档）
│       ├── sand-spatial/                             # 安装产物，不入库（来自独立仓）
│       └── sand-oa/                                  # 安装产物，不入库（来自独立仓）
│
└── admin-web/                          # 原 web/ 改名；React 19 + Semi Design
    ├── package.json  pnpm-lock.yaml  vite.config.ts  index.html
    ├── public/config.js                # 运行期配置（接口地址），改它不用重新打包
    ├── scripts/collect-plugin-pages.mjs
    └── src/
```

从主仓删除的东西：`sandadmin-artd/`、仓库根 `plugins/`、仓库根 `contract/`、仓库根 `deploy/`、仓库根 `tests/` 与 `e2e/`（并入 `plugin/sandadmin/tests` 与 `admin-web/e2e`）、`server/{src,bin,database,deploy,docs,phpstan,resource,tests}`、`RELEASE-NOTES-0.2.4.md`、`naming-allow.txt`（并入 `tools/`）。

### 2.2 宿主哪些文件保持原样

判定方法写成机器门禁：`server/` 下每个上游骨架文件，与**所用 webman-framework 版本对应的上游骨架提交**逐字节比对，只允许下面白名单里的差异。

| 文件 | 允许的差异 | 为什么不能为零 |
| --- | --- | --- |
| `composer.json` | 包名、`require` 列表；过渡期多一行 `"Sandadmin\\": "plugin/sandadmin/src/"`（内核发包后删除） | 项目自己的依赖声明，SaiAdmin 也改这个文件 |
| `config/process.php` | `listen` 与 `count` 两行改为读 `.env`（默认端口 8791） | 上游写死 8787，老板已定默认 8791 |
| `config/server.php` | `stop_timeout`（2 → 30 秒）、`max_package_size` 两行 | 发版不停服要等在途请求跑完；上传大文件要放宽包大小 |
| `.env.example` | 新增文件 | 上游没有这个文件 |

其余全部与上游一致：`start.php`、`windows.php`、`windows.bat`、`app/**`、`support/**`、`config/{app,autoload,bootstrap,container,dependence,exception,log,middleware,route,session,static,translation,view}.php`。

这张白名单比 SaiAdmin 更严：SaiAdmin 的 `Install.php` 会用正则往宿主 `support/Request.php` 里注入一个 `more()` 方法，本方案不允许安装程序改写任何宿主文件。

### 2.3 把宿主恢复原样的技术落点

这些都已对照本地 `vendor/workerman/webman-framework` 源码确认可行：

| 现在改了宿主的地方 | 归位到 | 依据 |
| --- | --- | --- |
| `config/middleware.php` 的 13 个全局中间件 | `plugin/sandadmin/config/middleware.php`，键用 `'@'` | `Middleware.php` 第 59 行：`'@'` 表示对宿主和所有插件都生效 |
| `config/route.php` 的路由、禁用默认路由、SPA 回退 | `plugin/sandadmin/config/route.php` | `Route::load` 会扫插件配置目录；`Route::fallback($cb, $plugin)` 与 `disableDefaultRoute($plugin)` 都支持从插件调用 |
| `config/bootstrap.php` 的 9 个守卫 | `plugin/sandadmin/config/bootstrap.php` | 上游 `support/bootstrap.php` 会逐个执行插件的 `bootstrap` 配置 |
| `config/process.php` 里的 5 个自定义进程 | `plugin/sandadmin/config/process.php` | 进程名变为 `plugin.sandadmin.task_worker` 等，运维文档与监控项同步改名 |
| `config/container.php` 的 191 行依赖定义 | 宿主恢复 `return new Webman\Container;`；定义由插件的自动加载文件调用 `support\Container::instance()->addDefinitions(...)` 注入 | `Container::addDefinitions()` 存在，现有文件本来也是用它 |
| `support/bootstrap.php` 里的"执行装配冻结" | 同上，放进插件的自动加载文件，在注入定义之后立即冻结 | 见下方风险说明 |
| `server/bin/*.php` | `plugin/sandadmin/app/command/` 下的控制台命令 | `webman/console` 会扫 `plugin/<名>/app/command` |
| 26 个自定义配置 | `plugin/sandadmin/config/`，读取键从 `config('security')` 变成 `config('plugin.sandadmin.security')` | 全仓约 80 处调用，脚本一次替换 |
| `support/Request.php` 的 33 行自定义 | 收回内核已有的 `RequestHeaders`、`RequestBody` 等类 | 需逐个方法核对调用方 |
| 开发期文件监控要覆盖 `plugin/sandadmin/src` | 插件自带一个仅开发构建启用的监控进程 | 上游监控只看 `plugin/*/app`、`config`、`api` |

**一处必须独立安全审计的风险**：现在"执行装配冻结"发生在所有插件代码之前；归位后它与其他插件的自动加载文件之间的先后顺序由目录名决定（`sand-oa`、`sand-spatial` 按字母序排在 `sandadmin` 前面）。现有代码注释写明安全不依赖先后顺序，而依赖"发现被提前绑定就拒绝启动"。这句话需要用测试钉住：构造一个抢先绑定的插件，断言启动被拒绝。如果审计认为必须保证顺序，退路是在宿主 `config/autoload.php` 加一行（进入白名单）。

---

## 3. Packagist 组件与 `plugin/` 的切分

### 3.1 标准 Webman 组件长什么样（以 `plugin/242` 即 `tinywan/webman-pgsql` 为例）

1. 是一个普通 Composer 库：`"type": "library"`，代码在 `src/`，PSR-4 命名空间。
2. `src/Install.php` 里有常量 `WEBMAN_PLUGIN = true` 和 `install()` / `uninstall()` 两个静态方法。
3. 默认配置放在包内 `src/config/plugin/<厂商>/<包名>/`；`install()` 把它拷到宿主 `config/plugin/<厂商>/<包名>/`，卸载时删除。
4. 宿主 `composer.json` 的 `post-package-install` 钩子 `support\Plugin::install` 负责在 `composer require` 时触发上面的拷贝。
5. 组件配置目录里能被 Webman 自动识别的文件：`app.php bootstrap.php route.php middleware.php process.php database.php redis.php thinkorm.php command.php`。读取方式 `config('plugin.厂商.包名.文件.键')`。
6. 手册明确要求：组件尽量不往宿主拷贝配置以外的文件，代码留在 `vendor/`。
7. 发布流程：GitHub 建仓 → 打 Release → 到 Packagist 提交仓库地址。

SaiAdmin 6.x 是另一种形态：`saithink/saiadmin` 也是 Packagist 包，但它的 `Install.php` 把包内 `src/plugin/saiadmin` 整个拷到宿主 `plugin/saiadmin`——业务代码最终落在 `plugin/`，Packagist 只是运输通道。

### 3.2 切分结论

判断标准只有一条：**"换一个完全不相干的 Webman 项目，这段代码还有没有用？"** 有用的是基础设施，发 Packagist；只对 SandAdmin 后台有意义的是业务，留在 `plugin/sandadmin/`。

**发 Packagist（稳定后）**

| 包 | 内容（现在的位置） | 文件数 | 配置落点 |
| --- | --- | --- | --- |
| `supdger/sandadmin-kernel` | `Domain`、`Infra`（数据库连接与读写分离、双库迁移执行器、雪花发号、锁、缓存、审计、加密、限流、可观测、流式）、`Application`、`Task`、`Contract`（契约校验与插件接口）、`Http` 里的中间件与插件入口类 | 约 550 | `config/plugin/supdger/sandadmin-kernel/` |
| `supdger/sandadmin-plugin-sdk` | 只含插件会引用到的接口与类型（见第 5.3 节的 10 个类名），供独立插件仓做自己的测试和静态检查 | 很少 | 无配置 |
| `supdger/sandadmin-contract-build`（仅开发依赖） | OpenAPI → 路由表/权限表/MCP 工具表的生成器（现 `tools/contract-build` 与 `Sandadmin\Contract\Build`） | 很少 | 无配置 |

**留在 `plugin/sandadmin/`（永远不必发 Packagist）**

- 后台业务模块：用户/部门/角色/岗位、字典、菜单、公告、通知、找回密码、生命周期请求、插件管理页面的后端（现 `Module/*` 与 `Http/*Controller`，约 160 个文件）。
- 主仓自己的接口契约 `contract/openapi.yaml`、迁移文件、翻译、弱密码表、部署模板、测试。
- 安装/体检/部署命令。

**为什么第一步只抽 1 个内核包，而不是拆成迁移器、发号器、连接层等五六个包**：实测 `Infra/Domain/Application/Task/Contract` 里有 44 个文件直接引用了 Webman 的类，迁移器和发号器都依赖连接层，现在硬拆会得到一堆互相锁版本的小包，AI 每改一处要同步发几个版本，反而更慢。做法是先发一个包，包内用分层检查工具（现有的 deptrac）把边界画死；等出现第二个真实使用方（比如别的项目只想用双库迁移器）时再把那一块搬成独立包——那时只是移动目录，不改代码。

### 3.3 发包之前怎么过渡

规则就是老板的原话：**没发 Packagist 的，全部放 `plugin/sandadmin/`**。

| 阶段 | 内核代码在哪 | 宿主 `composer.json` |
| --- | --- | --- |
| 过渡期（阶段 2 完成后） | `server/plugin/sandadmin/src/`，随主仓入库 | 多一行 `"Sandadmin\\": "plugin/sandadmin/src/"` |
| 发包后（阶段 4） | `vendor/supdger/sandadmin-kernel/src/`，由 Composer 安装 | 删除那一行，`require` 里多一行 `"supdger/sandadmin-kernel": "^1.0"` |

三条纪律：

1. 任何时候都不手工往 `vendor/` 放文件；`vendor/` 的内容必须能由 `composer install` 完整重建。
2. 内核包发布前在本机联调，用 Composer 的全局路径仓库（配置写在开发者自己的 `~/.composer/config.json`，不写进主仓），由 Composer 自己把本地检出链接进 `vendor/`。主仓里不出现 `packages/` 之类的新目录。
3. 现在 `composer.json` 里指向 `sand-core`、`sand-package` 的两条 vcs 仓库声明随旧载荷一起删除；新包直接上 Packagist，不再用 vcs 声明。

---

## 4. 人类安装与部署设计

### 4.1 与 SaiAdmin 6.x 的对照

| 环节 | SaiAdmin 6.x | 本方案 | 超出的地方 |
| --- | --- | --- | --- |
| 取得代码 | `git clone` 后 `composer install`，前端另装依赖并打包 | 下载发布包（已含 `vendor/` 和打包好的 `admin-web/dist`），或 `git clone` 自行构建 | 用发布包时服务器上不需要 Composer 和 Node |
| 配置 | 手工复制并编辑 `.env`（18 行） | 安装命令问 4 个问题后自动写 `.env`；密钥类全部自动生成 | 不需要手工编辑任何文件 |
| 建库建表 | 网页向导自动建库、迁移、写种子 | 命令行向导；库不存在时问一句是否创建 | 向导不暴露在公网（见 4.3） |
| 管理员 | 固定 `admin / 123456` | 安装时自己设密码 | 没有全网皆知的默认密码 |
| 端口 | 8787 + 2206 | 只有 8791 | 少一个端口，且启动前先检查占用 |
| 出问题时 | 看日志 | `php webman sand:doctor` 逐项体检并给出修复办法 | — |
| 反向代理 | 文档给示例 | `php webman sand:deploy nginx` 按当前实际端口和路径生成配置 | 生成的配置不用再改 |

### 4.2 安装流程（目标：4 条命令）

```bash
# 1. 解压发布包
tar xzf sandadmin-1.x.y.tar.gz && cd sandadmin/server

# 2. 安装（交互式，约 4 个问题）
php webman sand:install

# 3. 启动
php start.php start -d

# 4. 浏览器打开安装结束时打印的地址，用刚才设的管理员账号密码登录
```

`sand:install` 做的事，按顺序：

1. **环境体检**：PHP ≥ 8.4、必需扩展、被禁用的函数（宝塔默认禁用 `pcntl_*` 等，直接打印修复办法）、`runtime/` 可写、端口 8791 是否被占（被占就说出是哪个进程，并建议下一个空闲端口）。
2. **问数据库**：类型（MySQL / PostgreSQL）、地址、端口、库名、账号、密码。立即试连，2 秒超时；连不上当场说明原因（地址不通 / 账号密码错 / 库不存在 / 版本低于 MySQL 8.4 或 PostgreSQL 15）。库不存在时问"是否创建？"。
3. **问管理员**：账号默认 `admin`，密码自己输入（至少 8 位，过弱密码表）。
4. **问访问地址**：默认给出 `http://本机IP:8791`，有域名就填域名。
5. **自动完成**：生成所有密钥并写入 `.env`（文件权限 600，不在屏幕上显示）；执行迁移；创建超级管理员角色和管理员账号；写入安装完成标记。
6. **打印结果**：访问地址、管理员账号、下一步命令。密码不回显。

同一条命令支持全参数非交互模式，供脚本和容器使用：`php webman sand:install --db-type=mysql --db-host=… --admin-password-file=…`。

本机试用再加一个开关：`php webman sand:install --demo`，使用 `admin / 123456`，首次登录强制改密码；`APP_ENV=production` 时拒绝使用这个开关。

### 4.3 开箱即用的 `.env`

`.env.example` 压到约 12 行，其余全部有安全的默认值或由安装命令生成：

```ini
APP_ENV = production
APP_DEBUG = false

SERVER_PORT = 8791

DB_TYPE = mysql
DB_HOST = 127.0.0.1
DB_PORT = 3306
DB_NAME = sandadmin
DB_USER = sandadmin
DB_PASSWORD =

SITE_ORIGIN = http://127.0.0.1:8791
```

配套规则：

- 现在"生产环境不填就拒绝启动"的那批键（加密密钥、游标签名密钥、会话密钥、发号节点等），改为安装时生成；单机部署的发号节点默认固定为单节点，多实例才需要额外配置。
- 现有的全量说明保留为 `plugin/sandadmin/docs/env-reference.md`，供高级部署查阅，不再塞进 `.env.example`。
- 现有键名带 `SANDADMIN_`、`SAND_` 两种前缀。本次不做大规模改名（会连带改部署文档和现网配置），只对上面 12 行里出现的键提供短名，并继续接受旧名。
- 可信代理默认信任本机回环地址（`127.0.0.1`、`::1`）。同机 Nginx 反代不用配置；外部请求的对端不是回环地址，所以它伪造转发头不会被采信。

### 4.4 登录与默认管理员

- 新增 `POST /api/admin/v1/auth/login`（账号密码），进接口契约，接上已有的限流、防爆破、强制改密、双因素、审计。登录页永远显示账号密码表单。
- "开发一键登录"保持原样：仅开发构建存在、仅本机直连可用。它不再是唯一入口，所以反向代理下它消失是正确行为。
- 网页安装向导不做成公网可达的页面。SaiAdmin 的 `/core/install` 在安装完成前任何人都能访问并指定数据库，这是真实的抢装风险。本方案的前端安装页只做一件事：后端未安装时显示"请在服务器执行 `php webman sand:install`"。

### 4.5 连不上数据库时不挂死

把启动失败分成两类，分别处理：

| 类型 | 例子 | 处理 |
| --- | --- | --- |
| 配置本身就错（重试也没用） | `.env` 缺必填项、密钥格式不对、生产环境开了调试 | 打印一段汇总说明后**整个服务退出**，退出码非 0。不再让工作进程无限崩溃重启 |
| 依赖暂时不可用（可能自己恢复） | 数据库或 Redis 连不上 | **照常启动，进入"未就绪"状态**：`/health/ready` 返回 503 和原因；所有业务接口返回统一的 503 错误体；前端显示"后端已启动，但连不上数据库，请检查 `.env` 的 `DB_*`"并自动重试；后台按 2 秒起、30 秒封顶的间隔重试，恢复后自动转为就绪，无需重启 |

未就绪期间不处理任何业务请求，所以安全守卫"失败即关闭"的性质不变。数据库连接超时沿用现有的 2 秒，并用现有的熔断组件避免每个请求都等满 2 秒。

### 4.6 防端口冲突

1. 旧载荷删除后不再有第二个端口。
2. 默认端口 8791，在 `.env` 的 `SERVER_PORT` 一处修改；Nginx 配置由命令按这个值生成，不会出现两处不一致。
3. 安装和 `sand:doctor` 都会检查端口占用。
4. 启动时端口被占：打印"端口 8791 已被占用，请改 `.env` 的 `SERVER_PORT`"，而不是 Workerman 的原始报错。

### 4.7 独立部署 `server/` + `admin-web/dist`

- `server/` 自包含：不读取 `server/` 之外的任何路径。
- `admin-web/dist` 是纯静态文件，默认请求同域名下的 `/api`，所以换域名不用重新打包。前后端不同域名时，改 `dist/config.js` 里的接口地址一行，同样不用重新打包。
- 两种部署形态都支持：
  - **分离部署（推荐）**：Nginx 托管 `admin-web/dist`，把 `/api` 和 `/health` 转给后端。
  - **单端口部署**：`php webman sand:publish-web` 把 `dist` 复制到 `server/public/`，直接访问 `http://IP:8791`。适合内网和试用。

### 4.8 即贴即用的 Nginx 配置（宝塔同样适用）

```nginx
server {
    listen 80;
    server_name admin.example.com;            # 改成你的域名

    root /www/wwwroot/sandadmin/admin-web/dist;   # 改成实际路径
    index index.html;

    # 前端页面
    location / {
        try_files $uri $uri/ /index.html;
    }

    # 带哈希的静态资源长期缓存
    location /assets/ {
        expires 30d;
        add_header Cache-Control "public, immutable";
    }

    # 指标端点不对外
    location = /health/metrics {
        allow 127.0.0.1;
        deny all;
        proxy_pass http://127.0.0.1:8791;
    }

    # 后端接口与健康检查
    location ~ ^/(api|health)/ {
        proxy_pass http://127.0.0.1:8791;
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;      # 覆盖，不追加，防伪造
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        proxy_buffering off;                                 # 流式输出需要
        proxy_read_timeout 300s;
        client_max_body_size 100m;
    }

    # 禁止访问隐藏文件
    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

宝塔操作三步：

1. 「网站」→ 添加站点（纯静态），根目录指向 `admin-web/dist`；在站点「配置文件」里把上面 `location` 各段贴进 `server { }`。
2. 「软件商店」→ 进程守护管理器 → 添加：运行目录 `server/`，启动命令 `php start.php start`（守护管理器下不加 `-d`）。
3. 申请 SSL 证书后，把 `.env` 的 `SITE_ORIGIN` 改成 `https://你的域名`，重启进程。

如果 PHP 命令行禁用了 `pcntl_*`、`posix_*` 等函数，`sand:doctor` 会列出具体函数名和修改位置（Webman 手册《函数禁用检查》同一问题）。

### 4.9 极简安装文档结构

`README.md` 第一屏就是 4.2 节的 4 条命令，之后只链接 4 篇文档：

| 文档 | 内容 | 篇幅上限 |
| --- | --- | --- |
| `docs/install.md` | 环境要求（3 行）→ 4 条命令 → 常见报错与 `sand:doctor` | 1 屏半 |
| `docs/deploy.md` | Nginx/宝塔配置、守护进程、HTTPS、单端口形态 | 2 屏 |
| `docs/upgrade.md` | 备份 → 换包 → `php webman sand:migrate` → 平滑重载；回退 = 换回上一个包 | 1 屏 |
| `docs/plugin.md` | 插件怎么装、怎么开发 | 链接到技能文档 |

现在的 `DEPLOYMENT.md`、`PRIVACY.md`、`SUPPORT.md`、`CONTRIBUTING.md`、`RELEASE-CHECKLIST.md` 中仍有效的内容并入上面 4 篇或 `plugin/sandadmin/docs/`，根目录不再保留。

---

## 5. 现有成果无痛迁移路径

### 5.1 总原则

- **只移动、不重写**：阶段 2 的所有提交都是 `git mv` 加路径/配置键的机械替换，不夹带任何行为修改。
- **类名一个不改**：`Sandadmin\` 命名空间下的全部类保持原名。这是与独立插件仓兼容的前提（见 5.3）。
- **迁移文件不改名、不改内容**：只移动目录。

### 5.2 逐项去向

| 现有成果 | 现在的位置 | 新位置 | 迁移动作 | 风险点 |
| --- | --- | --- | --- | --- |
| 权限（会话、权限码、数据范围） | `src/Http/Middleware`、`src/Domain/Auth`、`src/Infra/Auth`、`src/Module/Org` | `plugin/sandadmin/src/` 同名子目录 | 平移 | 全局中间件改挂 `'@'` 后，要用现有安全回归套件证明每条路由的中间件链没有变化 |
| 安全（请求头、CSRF、限流、防爆破、双因素、审计、加密） | `src/Domain/Security`、`src/Infra/Security` 等 | 同上 | 平移 | "执行装配冻结"的时机变化需独立安全审计（见 2.3） |
| 双库迁移执行器 | `src/Infra/Migration`（23 个文件）+ `database/migrations/`（PostgreSQL 51 组 + MySQL 一套）+ `bin/migrate.php` | 代码平移；迁移文件到 `plugin/sandadmin/migrations/`；入口改为 `php webman sand:migrate` | 平移 + 改默认目录 | 必须先确认迁移账本记录的是"命名空间 + 文件名 + 内容摘要"而不是文件路径；`schema-contract.json` 的摘要逐字节复核 |
| 雪花发号 | `src/Infra/Id`（38 个文件）+ `database/id-strategy.json` + `bin/id-node.php` | 代码平移；命令改为 `php webman sand:id-node` | 平移 | 无 |
| 任务队列与定时任务 | `src/Task` + `bin/task-*.php` | 代码平移；命令改为 `php webman sand:task …` | 平移 | 进程名加前缀 `plugin.sandadmin.`，监控告警项同步改 |
| 接口契约与生成物 | 仓库根 `contract/`；生成物散在 `server/config/*.generated.*`、`src/Contract/Generated`、`web/src/api/v1/contract.generated.ts` | 契约到 `plugin/sandadmin/contract/`；PHP 生成物到 `plugin/sandadmin/generated/`；前端生成物到 `admin-web/src/api/v1/` | 改生成器里的 4 处路径常量后重新生成 | 生成物头部记录的来源路径和摘要会变，属预期；一致性校验必须在新路径下通过 |
| SandIAM | 主仓只有接缝（`Domain/Tenancy` 的组织上下文接口等）；插件本体在独立仓 `supdger/sand-iam` | 接缝随内核平移；插件本体不动 | 平移 | `catalog.json` 里登记的是 0.x 形态的包（带安装 SQL）。它迁到 1.x 插件契约是 SandIAM 自己的工作，不在本方案范围 |
| SandAI | 主仓只有接缝（MCP、流式输出、命名连接）；插件本体在独立仓 `supdger/sand-ai` | 同上 | 平移 | 同上 |
| Workflow | 源码现在在主仓 `plugins/sand-workflow`（115 个文件）；`catalog.json` 登记的仓库是 `supdger/sand-workflow` | 主仓副本删除，以独立仓为准 | 删除前先逐文件比对主仓副本与独立仓，确认独立仓不缺东西 | 两处可能不一致 |
| 前端（React 19 + Semi Design） | `web/`（499 个文件） | `admin-web/` | `git mv` 一次；改 CI、构建脚本、`.gitattributes`、技能文档里的路径 | 插件前端收集脚本用的是相对路径 `../server/plugin/<插件>/web`，改名后仍然成立 |
| 0.x 旧载荷 | `sandadmin-artd/`、`vendor/supdger/sand-core`、`sand-package`、`server/plugin/sandadmin`（旧）、`sandpackage` | 删除 | 先完成 5.4 的依赖清点 | `plugin/sandadmin` 这个名字要先腾出来，阶段 2 才能用 |

### 5.3 与 `sand-spatial`、`sand-oa` 完全兼容

实测这两个插件引用宿主的全部类名只有 10 个：

```
Sandadmin\Http\RequestContextStore            Sandadmin\Http\PluginHttpEntry
Sandadmin\Http\BizKernel                      Sandadmin\Module\Org\OrgActor
Sandadmin\Infra\Db\ProcessDatabase            Sandadmin\Infra\Id\SnowflakeRuntime
Sandadmin\Infra\Db\Connection\ConnectionRegistry
Sandadmin\Infra\Db\Connection\PluginConnectionIdentity
Sandadmin\Infra\Db\Connection\ConnectionAccessException
Sandadmin\Application\Security\CsrfConfig
```

兼容靠四件事保证，都不需要改这两个仓库：

1. 上面 10 个类名在归位全过程中保持不变，并登记为"插件接口白名单"，进合并门禁：谁改名或删掉其中任何一个，门禁直接失败。
2. 插件的安装位置不变（`server/plugin/sand-spatial/`、`server/plugin/sand-oa/`），包内结构（`manifest.json`、`contract/openapi.yaml`、`migrations/`、`web/`、`app/`）不变。
3. 契约生成器收集插件片段的规则不变（`plugin/*/contract/openapi.yaml`）；主仓自己的契约搬进 `plugin/sandadmin/contract/` 后，只是成了被收集的第一份。
4. 前端收集规则不变。

验收方式：把两个独立仓当前 `main` 的代码原样装进归位后的宿主，两仓零改动，各自的集成测试和页面巡检通过。

一处将来要统一、但本次不动的地方：`sand-spatial` 同时有 `app/`（Webman 风格）和 `server/src/`（现行插件契约风格）两套目录，且 `plugin.json` 与 `manifest.json` 并存。统一它需要改插件仓，会破坏"完全兼容"，所以留到内核发包之后再议（第 7 节 D8）。

### 5.4 删除旧载荷前的依赖清点

实测 1.x 代码对旧载荷的直接引用只剩两处：`app/controller/DevLoginController.php`（用了旧的用户模型和控制器基类）和 `config/think-cache.php`。删除前要完成：

1. 开发一键登录改为只用 1.x 自己的账号表（它已经有这条兜底分支）。
2. 逐个确认 `composer.json` 里 40 项依赖哪些仍被 `Sandadmin\` 代码使用。初步判断可删：`supdger/sand-core`、`supdger/sand-package`、`topthink/*`、`webman/think-orm`、`webman/think-cache`、`webman/channel`、`workerman/crontab`、`tinywan/jwt`、`tinywan/storage`、`twig/twig`、`illuminate/*`。**这只是按"旧载荷才用"做的初判，每一项都要用全仓搜索加测试确认后才能删。**
3. 演示环境（sh-demo 的物业 OA 演示）当前靠开发一键登录进入，要等账号密码登录上线后再切。

---

## 6. 分阶段施工顺序与真验收门禁

### 6.1 顺序与依赖

```
阶段 0  基线           W0
阶段 1  先能用         W1 → W2 → W3            （在现有目录上修，立刻见效）
阶段 2  目录归位       W4 → W5 → W6 → W7       （只移动不改行为）
阶段 3  安装部署体验   W8 → W9
阶段 4  抽 Packagist   W10
阶段 5  总验收         G
```

先修可用性再搬目录的原因：W1–W3 是用户今天就撞到的问题，且新代码都写在 `Sandadmin\` 命名空间下，搬目录时跟着整体平移，不会返工。

### 6.2 施工包

| 包 | 内容 | 验收标准（每条都要有可复核的证据） |
| --- | --- | --- |
| **W0 基线冻结** | 记录上游骨架对应提交；写 `tools/check-host-layout`（宿主文件比对 + 白名单 + 禁止路径清单），先以"只报告"方式接入；记录当前测试、静态检查通过数；登记 10 个插件接口类名 | 脚本能输出当前全部违规项，数量与本文第 1 节一致（21 个被改文件、12 项多余、26 个多余配置） |
| **W1 账号密码登录与安装初始化** | 契约新增登录接口并实现；`sand:install` 创建管理员；前端登录页接真实接口；安装页改为提示命令 | 全新空库执行安装后，用设定的账号密码登录成功；错误密码返回统一错误且触发限流；经 Nginx 反代（带转发头）同样能登录；`APP_ENV=production` 下 `--demo` 被拒绝；MySQL 8.4 与 PostgreSQL 各跑一遍 |
| **W2 连库失败不挂死** | 启动失败分两类处理；未就绪状态；前端错误页与自动重试 | 数据库停掉时启动：进程不反复重启，`/health/ready` 返回 503 且带原因，业务接口 3 秒内返回 503；数据库恢复后 60 秒内自动转就绪，期间不重启；故意写错 `.env`：服务整体退出，退出码非 0，屏幕上有一段汇总说明 |
| **W3 端口与反代** | `SERVER_PORT` 短名；端口占用检查与提示；可信代理默认信任回环 | 8791 被占时启动，提示里有端口号和修改方法；同机 Nginx 反代下审计日志记录的是真实客户端地址；从外部直连并伪造转发头，记录的仍是真实对端地址 |
| **W4 清除 0.x 旧载荷** | 按 5.4 清点并删除 `sand-core`、`sand-package`、`sandadmin-artd/`、旧 `plugin/sandadmin`、`plugin/sandpackage` 及只为它们服务的依赖和配置 | 全仓搜索 `sandadmin-artd`、`artd`、`sand-core`、`sand-package`、`FRONTEND_DIR`、`2206`、`2216` 结果为零（更新日志里的历史记录除外）；服务只监听 1 个端口；全部测试通过；演示环境的物业 OA 页面功能不受影响 |
| **W5 内核平移进 `plugin/sandadmin/`** | `server/src`、仓库根 `contract/`、`server/database`、`server/bin`、`server/tests`、`server/resource`、`server/docs`、`server/phpstan`、两处 `deploy/` 按第 2 节搬迁；改生成器路径并重新生成；`server/.gitignore` 改为入库 `plugin/sandadmin/`、忽略其他插件目录 | 把 `server/` 单独复制到一个空目录能安装依赖并启动（证明不再依赖上级目录）；迁移账本在已有库上显示"无待执行、无差异"；`schema-contract.json` 摘要逐字节一致；全部测试通过；提交里只有移动和路径替换 |
| **W6 宿主恢复原样** | 按 2.3 把配置、中间件、路由、启动守卫、进程、容器定义、`support/` 的改动全部收回插件 | `check-host-layout` 转为强制且通过（只剩白名单内的 3 个文件有差异）；安全回归套件通过；"执行装配冻结"的独立安全审计通过，含"抢先绑定即拒绝启动"测试；每条路由的中间件链与 W0 记录逐条一致 |
| **W7 前端改名与根目录清理** | `web/` → `admin-web/`；删除仓库根 `plugins/`（先比对独立仓）；合并根 `tests/`、`e2e/`；更新 CI、构建脚本、`AGENTS.md`、5 个技能文档、README | 类型检查、代码检查、单元测试通过；开发服务器能起；全仓搜索旧路径 `web/`（作为主仓前端目录的引用）为零；根目录只剩第 2.1 节列出的条目；`sand-spatial`、`sand-oa` 的独立仓 `main` 原样装入后集成测试通过 |
| **W8 安装体验** | `sand:install` 完整版、`sand:doctor`、`sand:deploy nginx`、`sand:publish-web`；`.env.example` 精简；密钥自动生成；`config.js` 运行期配置 | 按 `docs/install.md` 操作：命令不超过 4 条、不手工编辑任何文件；`sand:doctor` 能识别并说明至少这 6 种问题：PHP 版本低、缺扩展、函数被禁用、端口被占、数据库连不上、目录不可写 |
| **W9 发布包与文档** | 发布包含 `vendor/` 与 `admin-web/dist`；4 篇文档；Nginx/宝塔配置；回退脚本适配新路径 | 发布包在没有 Composer、没有 Node 的机器上能装能跑；文档里每条命令都由未参与实现的人照着执行过；升级 → 回退演练通过 |
| **W10 抽 Packagist 包** | 建 `supdger/sandadmin-kernel`、`supdger/sandadmin-plugin-sdk` 仓并发布；写 `Install.php`；主仓改为依赖它并删除过渡用的自动加载行 | 在一个全新的上游 Webman 骨架里执行 `composer require supdger/sandadmin-kernel`，配置自动出现在 `config/plugin/supdger/sandadmin-kernel/`，卸载后自动消失；主仓 `vendor/` 可由 `composer install` 完整重建；10 个插件接口类名不变；两个独立插件仓改为用 SDK 包跑自己的检查并通过 |

每个施工包的实现和验收由不同的上下文完成；W1、W2、W6、W10 涉及认证与安全边界，验收时加做安全审计。

### 6.3 总门禁 G（三条写死，缺一条不算完成）

**G1 真实生产独立部署**

- 机器：一台不是开发机的全新 Linux 服务器（宝塔环境和纯命令行环境各一台），机器上没有主仓的 `tools/`、没有开发依赖。
- 操作者：未参与实现的人或上下文，只看 `docs/install.md` 和 `docs/deploy.md`。
- 判据：从解压到登录成功，命令不超过 4 条、不手工编辑文件；MySQL 8.4 与 PostgreSQL 各部署一次；带域名和 HTTPS，经 Nginx 反代登录成功；只监听 8791 一个端口；`server/` 与 `admin-web/dist` 放在两个互不相干的路径下仍然可用；关掉数据库再打开，服务自己恢复；重启服务器后服务自动拉起。
- "测试通过""本机能跑"都不能代替这一条。

**G2 全站页面人工视角巡检**

- 范围：`admin-web` 的每一个菜单页面（认证、工作台、组织与权限、系统、数据、个人、插件管理），加上 `sand-spatial`、`sand-oa` 的全部页面。清单从菜单接口导出，不靠人回忆。
- 方法：真实浏览器，以第一次使用的人的视角逐页操作，1280×800、1366×768、1440×900 三种窗口；每页检查能否打开、主要操作能否完成、空数据和报错时的显示、浏览器控制台有无报错。
- 判据：阻断和严重问题为零；每页有截图和结论；最后交一份给老板亲自点的短清单。

**G3 垃圾零残留**

- 仓库：`check-host-layout` 通过；禁止清单全仓搜索为零——`server/src`、`server/deploy`、`server/bin`、`server/database`、`sandadmin-artd`、`../contract`、`sand-core`、`sand-package`、`FRONTEND_DIR`、`2206`、`2216`；`git status` 干净；没有入库的 `.DS_Store`、缓存目录、临时输出。
- 机器：每个施工包开工时记下自己新建的进程、端口、容器、镜像、数据卷、临时目录，结束时逐项删除并出具"创建清单 = 删除清单"的对照；不用全局清理命令代替。
- 部署机：验收结束后只留下产品本身，没有安装日志、导出文件、测试账号。

---

## 7. 需要老板拍板的选择题

| # | 问题 | 选项 | 我的建议 |
| --- | --- | --- | --- |
| D1 | Packagist 厂商名 | A `supdger/*`；B `sandadmin/*` | **A**。与 GitHub 组织名一致。现在两个插件仓的包名一个写 `supdger/sand-oa`、一个写 `sandadmin/sand-spatial`，要统一 |
| D2 | 内核类名要不要改成 Webman 应用插件的 `plugin\sandadmin\…` | A 不改，保留 `Sandadmin\`，过渡期在 `composer.json` 多一行映射；B 现在全部改名 | **A**。B 要改 700 多个文件，并直接打断两个独立插件仓 |
| D3 | 默认管理员密码 | A 安装时自己设，另给仅限非生产的 `--demo`（`admin/123456`，首登强制改）；B 固定默认密码 + 首登强制改；C 随机生成只显示一次 | **A**。B 在"装好到第一次登录"之间谁先到谁拿走管理员；C 多一步抄密码 |
| D4 | 开发工具目录 `tools/` 放哪 | A 留在仓库根（只开发期用，不进发布包）；B 也搬进 `plugin/sandadmin/` | **A**。我对目录铁律的理解是它约束 Webman 宿主 `server/`；如果您的意思是整个仓库，就选 B |
| D5 | 安装命令能不能在库不存在时创建数据库 | A 询问后创建；B 永不创建，只提示 | **A**。现行文档写的是 B（"安装器不创建数据库"），要改文档。创建前必须有人按一次确认 |
| D6 | 何时发 Packagist | A 归位和安装体验做完、总门禁前（阶段 4）；B 现在就发 | **A**。现在发出去的是还在搬家的代码，版本号会很快作废 |
| D7 | 现行 README 的"不支持公共 Composer 基础包发布链"是否作废 | A 作废；B 保留 | **A**。它与您新定的原则直接冲突 |
| D8 | 插件包内目录统一成 Webman 风格（`app/`）还是维持现行契约（`server/`） | A 本次不动，内核发包后再统一，统一时新旧两种都接受一个版本周期；B 现在统一 | **A**。B 要改两个已独立的插件仓 |

D7、D5、D8 一旦确定，要同步改 `README.md`、`DEPLOYMENT.md`、`AGENTS.md` 和 `sandadmin1x-backend`、`sandadmin1x-plugin`、`sandadmin1x-frontend`、`sandadmin1x-ai-loop` 四个技能文档，否则 AI 会继续按旧规矩干活。

---

## 8. 主要风险

| 风险 | 影响 | 对策 |
| --- | --- | --- |
| 全局中间件改挂 `'@'` 后，某些路由的中间件顺序或覆盖范围悄悄变了 | 认证或限流被绕过 | W0 先导出每条路由的中间件链，W6 逐条比对；安全回归套件必须全过 |
| "执行装配冻结"时机后移 | 插件有机会在冻结前替换执行面 | 独立安全审计 + 抢先绑定拒绝启动测试；退路是宿主 `config/autoload.php` 加一行 |
| 迁移账本如果记录了文件路径 | 搬目录后已有库被判为"有差异"而阻断迁移 | W5 开工第一步先读账本结构确认；确有路径就先加一次只改账本记录方式的兼容处理 |
| 删旧载荷时误删仍在用的依赖 | 运行期才暴露 | 每项依赖单独确认；W4 验收含演示环境全功能巡检 |
| 配置键从 `config('x')` 变为 `config('plugin.sandadmin.x')` 漏改 | 读到空值后走默认值，行为悄悄变化 | 读取不到必需键时直接报错而不是用默认值；脚本替换后全仓搜索旧写法为零 |
| 搬目录后性能回退（多了一层插件配置和中间件解析） | 吞吐下降 | W0 与 W6 各做一次同机同参数压测并对比，数值以实测为准 |
| 主仓 `plugins/sand-workflow` 与独立仓不一致 | 删除后丢代码 | 删除前逐文件比对，有差异先合入独立仓 |

---

## 附录：设计高标准清单 54 条逐项回答

本方案是"搬位置 + 补安装体验"，不改变既有的容量、性能和安全基线。下表"沿用"的意思是：代码原样平移，由 W5、W6 的回归门禁证明行为未变。本方案不新增任何性能数字；涉及数字的地方一律沿用现有基线，或写明"须压测定基线"。

### D 数据层

| 编号 | 本方案怎么做 |
| --- | --- |
| D1 主从与读写分离 | 沿用。连接层代码平移，配置移到 `plugin/sandadmin/config/database.php` |
| D2 连接池 | 有改善：删除旧载荷后不再有 think-orm 的第二套连接，每进程连接预算下降；连接预算账在 W4 后重算并更新 |
| D3 分库分区 | 不涉及：本方案不动表结构和路由接口；接口随内核平移 |
| D4 全局编号 | 沿用。单机安装默认单节点配置，减少必填项；多实例仍按现有号段登记流程 |
| D5 事务一致性 | 沿用。出箱中继进程改在插件进程配置里登记，数量不变 |
| D6 慢查询治理 | 沿用。慢查询阈值键保留 |

### H 高可用

| 编号 | 本方案怎么做 |
| --- | --- |
| H1 多实例无状态 | 沿用。宿主不再读上级目录后，实例更容易做成不可变制品 |
| H2 会话共享 | 沿用。须核实 1.x 是否仍用 Webman 自带会话；若仍用，`config/session.php` 要进白名单 |
| H3 故障切换 | 有改善：数据库不可达时降级为未就绪并自动恢复（W2），切主期间不需要人工重启 |
| H4 健康检查 | 沿用 `/health/live` 与 `/health/ready`；就绪检查增加"未安装""数据库不可达"两种明确原因 |
| H5 优雅停机 | 沿用。`stop_timeout` 30 秒是宿主白名单差异之一 |

### A 异步与并发

| 编号 | 本方案怎么做 |
| --- | --- |
| A1 任务队列 | 沿用。工作进程改名为 `plugin.sandadmin.task_worker` |
| A2 重试 | 沿用 |
| A3 死信 | 沿用 |
| A4 幂等 | 沿用。新增的登录接口不需要幂等键（登录本身可重复） |
| A5 分布式定时任务与锁 | 沿用内核调度；旧载荷的定时任务及其通道端口删除 |
| A6 容量目标 | 沿用现有基线，不改数字 |
| A7 进程或协程模型 | 沿用常驻多进程。进程清单从宿主配置移到插件配置，进程数与角色不变 |
| A8 背压 | 沿用。未就绪时统一返回 503 并带重试间隔，属于背压的补充 |

### C 缓存

| 编号 | 本方案怎么做 |
| --- | --- |
| C1 分级 | 沿用。旧载荷的 think-cache 删除后只剩内核一套缓存 |
| C2 失效 | 沿用 |
| C3 击穿与雪崩防护 | 沿用 |

### T 流量治理

| 编号 | 本方案怎么做 |
| --- | --- |
| T1 限流 | 沿用。新登录接口接入现有登录限流（限流中间件已预留该路径） |
| T2 熔断降级 | 有补充：数据库不可达时用现有熔断组件快速失败，不让每个请求等满连接超时 |
| T3 超时 | 沿用数据库连接 2 秒超时；安装命令试连同样 2 秒 |

### S 存储

| 编号 | 本方案怎么做 |
| --- | --- |
| S1 本机与对象存储可替换 | 沿用。上传大小上限跟随宿主 `max_package_size` |
| S2 CDN | 有改善：`admin-web/dist` 独立部署，静态资源可直接挂 CDN；接口地址在 `config.js` 运行期可改 |

### X 安全

| 编号 | 本方案怎么做 |
| --- | --- |
| X1 鉴权 | 补缺口：新增账号密码登录；开发一键登录范围不变；可信代理默认只信任回环地址 |
| X2 审计 | 沿用。登录成功/失败、安装创建管理员都写审计 |
| X3 密钥 | 有改善：密钥由安装命令生成并写入权限 600 的 `.env`，不回显、不进日志 |
| X4 加密 | 沿用 Argon2id；登录的计算开销须纳入压测 |
| X5 合规 | 沿用日志留存下限；安装命令不记录口令 |

### O 可观测

| 编号 | 本方案怎么做 |
| --- | --- |
| O1 日志 | 沿用结构化日志；日志通道配置移到插件配置，通道名加前缀，留存自检同步改 |
| O2 指标 | 沿用；Nginx 模板默认禁止外部访问指标端点 |
| O3 链路追踪 | 不涉及：本方案不改追踪方案 |
| O4 告警 | 沿用规则；进程改名后告警项同步改名 |

### M 运维

| 编号 | 本方案怎么做 |
| --- | --- |
| M1 备份恢复与 RPO/RTO | 沿用。升级文档第一步是取恢复点 |
| M2 容灾 | 不涉及：本方案不改部署拓扑要求 |
| M3 升级回滚 | 沿用"回退 = 换回上一版制品"；回退脚本适配新路径并演练（W9） |
| M4 灰度 | 沿用滚动升级 |
| M5 数据迁移 | 沿用；迁移文件只移动目录，不改名不改内容 |

### E 扩展性

| 编号 | 本方案怎么做 |
| --- | --- |
| E1 隔离 | 沿用组织上下文接缝，随内核平移 |
| E2 插件隔离 | 有加强：10 个插件接口类名登记为白名单并进门禁；发包后独立插件仓用 SDK 包自检 |
| E3 国际化 | 沿用；翻译资源移到 `plugin/sandadmin/resource/translations` |

### Q 质量

| 编号 | 本方案怎么做 |
| --- | --- |
| Q1 压测 | 沿用三条门禁；另加 W0 与 W6 的前后对比压测，数值须实测 |
| Q2 混沌 | 有补充：停数据库后自动恢复成为固定演练项（W2、G1） |
| Q3 契约 | 沿用；契约源搬进插件目录，生成器只改路径 |

### P 高性能

| 编号 | 本方案怎么做 |
| --- | --- |
| P1 单机请求吞吐 | 沿用现有目标。归位引入的额外开销（插件配置解析、`'@'` 中间件合并）发生在启动期或已被 Webman 缓存，预期无影响，但**须压测定基线**，以 W0/W6 对比为准 |
| P2 延迟分位 | 沿用。新登录接口纳入"登录"类门禁 |
| P3 AI 流式并发路数 | 沿用；Nginx 模板关闭代理缓冲并放宽读超时，保证流式输出经反代可用 |
| P4 发版不停服 | 沿用平滑重载；宿主 `stop_timeout` 白名单差异服务于此 |
| P5 单进程崩溃自愈 | 有改善：配置错误不再表现为无限崩溃重启，而是整体退出并说明原因；真正的偶发崩溃仍由主进程重建 |
| P6 常驻内存安全 | 沿用请求态残留断言与内存水位重启；开发期监控进程只在开发构建启用 |

### G 配置管理

| 编号 | 本方案怎么做 |
| --- | --- |
| G1 分环境配置、热更新与配置中心 | 沿用分环境 `.env` 与库内可调项；`.env.example` 精简到约 12 行，全量说明另存参考文档；配置中心接口不动 |

做了减法的两处，按清单要求写明理由与代价：

- **不做公网可达的网页安装向导**。理由：安装完成前任何人都能访问并指定数据库。以后补的代价：小——前端安装页已存在，后端补"一次性安装令牌 + 仅回环可达"的接口即可。
- **第一步只抽 1 个内核包，不细拆**。理由：现有代码有 44 个文件直接依赖 Webman，硬拆会产生互相锁版本的小包。以后补的代价：小——包内已用分层检查画好边界，细拆是移动目录。

---

## 第二部分：Astra 6.3 独立深审与补漏

# SandAdmin 1.x 架构归位与极简部署总方案
## Astra 6.3 独立架构审校与补充定稿意见

**审校结论：有条件通过架构方向，当前草案不通过施工定稿审查。**

Fable 5.2 找到了主要问题，尤其是宿主污染、旧载荷依赖、跨目录契约、账号密码登录缺失和数据库故障处理。但方案中仍存在违反老板硬原则的明确例外，以及容易导致生产事故的设计缺口。

最需要纠正的是三个承诺。

- 未发包的代码仍可能通过 Composer 进入 `vendor/`。
- 按现有安装步骤操作，不能保证首次打开就能登录后台。
- 现有代码迁移被过度简化，尚未覆盖在途 PR、数据库状态和新旧进程并存风险。

本次依据 [fable_draft.md](./fable_draft.md) 全文 660 行独立审校，文件 SHA-256 前缀为 `f7aae4f93ed5`。已核对官方技术资料及现行 1.x 技术规则。以下涉及实际仓库、PR、数据库和运行表现的内容均为待验证事项，未冒充实测结论。

---

# 一、老板五项硬要求审校结果

| 审查项 | 判定 | 核心问题 |
|---|---|---|
| Webman 架构归位 | 🔴 不通过 | 第 210 行明确允许未发包代码链接进入 `vendor/`，另有装载和插件规范问题 |
| `server`、`admin-web` 统一 | 🔴 不通过 | 第 470 行给历史记录留了旧名称例外 |
| 极简安装部署 | 🔴 不通过 | 快速安装缺前端发布，HTTPS、首次登录、Windows、升级恢复尚未闭环 |
| 现有成果、PR、并发和数据库迁移 | 🔴 不通过 | 缺少真实 PR 迁移机制，低估迁移互斥、发号及滚动升级风险 |
| 施工路线及老板决策 | 🟡 需收敛 | 11 个施工包可保留，但应重新排序，8 个选择题压缩为 3 个 |

**建议保留 Fable 的总体架构，重写第 3.3、4、5、6、7 节的关键条款。**

---

# 二、架构归位审查

## 2.1 必须删除未发包进入 vendor 的例外

**严重程度 P0，原稿第 198–211 行。**

原稿第 200 行规定未发包全部放在插件目录，第 210 行又允许使用开发者全局 Composer 路径仓库，把本地内核链接进 `vendor/`。

这两条直接冲突。

Composer 官方说明，`path` 仓库可以通过软链接或复制方式安装本地包。无论采用哪种方式，都会形成未发布包进入依赖安装目录的事实。[Composer 路径仓库说明](https://getcomposer.org/doc/05-repositories.md#path)

### 定稿条款

> SandAdmin 自有后端代码在正式发布到 Packagist 前，统一存放于 `server/plugin/`。开发、联调、测试、CI、演示及生产环境执行同一目录纪律，不设本地例外。

具体执行如下。

| 代码类型 | 唯一合法位置 |
|---|---|
| 未发布的 SandAdmin 内核 | `server/plugin/sandadmin/src/` |
| 后台业务 | `server/plugin/sandadmin/` |
| 未发布独立应用插件 | `server/plugin/<插件标识>/` |
| 未发布 PHP 契约生成器 | `server/plugin/sandadmin/` 内部开发工具目录 |
| 已发布公共组件 | Composer 根据声明和锁文件安装至 `server/vendor/` |
| 组件安装生成的配置 | `server/config/plugin/<厂商>/<组件>/` |
| 前端工程 | `admin-web/` |

禁止通过以下方式绕开规则。

- Composer `path`、私有 VCS 仓库替代正式发包。
- 全局 Composer 配置偷偷引入本地代码。
- 手工复制、软链接或挂载自有源码到 `vendor/`。
- 一个类同时存在于 `plugin/` 与 `vendor/`。

直接依赖必须在 `composer.json` 声明，传递依赖由 Composer 依赖树和 `composer.lock` 固定，避免要求开发者手工重复声明全部间接依赖。

需要明确，**Packagist 唯一来源是老板制定的项目硬规则**。Webman 和 Composer 自身允许更多组织方式，不能把项目约束误写为框架强制规定。

---

## 2.2 还有一个被忽略的 Webman 官方规范差异

原稿第 105、116–117、393、412–435 行。

Webman 官方应用插件规范要求插件标识由字母组成，并规定相应的插件命名空间、源码目录和表名前缀。[Webman 应用插件规范](https://www.workerman.net/doc/webman/app/standard.html) · [应用插件目录结构](https://www.workerman.net/doc/webman/app/directory.html)

原稿存在三处差异。

| 当前设计 | 审校意见 |
|---|---|
| `plugin/sand-oa/`、`plugin/sand-spatial/` | 带横线的标识与官方应用插件标识规范存在差异 |
| 保留 `Sandadmin\` 命名空间 | 可以通过 Composer 兼容装载，但与官方应用插件命名空间示例不同 |
| 插件内部 `server/src/` 与 `app/` 并存 | 保留兼容性有现实理由，但不能宣称已经完全统一 |

因此，原稿不能同时承诺“100% 官方应用插件规范”和“独立插件完全零改动”。

**建议定稿采用两层约束。**

1. 宿主目录、组件来源、部署自包含必须立即严格达标。
2. 应用插件内部采用 Webman 标准入口，现有类名通过明确的兼容映射保留，独立插件标识和历史契约列入兼容迁移计划。

如果老板要求连官方应用插件标识、命名空间也必须一次性百分之百一致，就必须扩大到独立插件仓迁移，不能再承诺两个插件仓零修改。

---

## 2.3 发包后直接删除自动加载映射会出问题

**严重程度 P0，原稿第 134、186–194、205、476 行。**

原稿设计内核发包后删除整个 `Sandadmin\` 映射，但同时又保留以下业务。

- `Sandadmin\Module\*`
- 部分 `Sandadmin\Http\*Controller`
- 安装命令及业务实现
- 插件内部契约生成类

如果直接删除映射，这部分代码可能失去装载入口。

SDK 与内核包还存在重复定义接口的风险。

### 定稿要求

- 每个完整类名只有一个权威实现来源。
- 发包前先生成“类名 → 所属包 → 实际文件”清单。
- 明确划分内核、SDK、业务插件的命名空间装载范围。
- SDK 若提供真实接口，内核应依赖该 SDK，避免复制一份相同接口。
- 不允许依赖自动加载顺序碰巧正确。

验收必须检查真实类加载路径、实例化、接口调用、登录、插件业务调用以及编译制品可用性。

仅验证十个类名还存在，远远不足。

---

## 2.4 宿主白名单不能只数三个文件

原稿第 130–160、471–472、554 行存在内部矛盾。

- W5 要修改 `.gitignore`。
- W6 要求只剩三个上游文件差异。
- 安全冻结可能需要修改 `config/autoload.php`。
- 会话机制可能要求修改 `config/session.php`。
- `.env.example` 又属于新增文件。

因此，“只改三个文件”目前只能作为目标。

**最终应按四类分别验收。**

| 分类 | 验收标准 |
|---|---|
| 上游骨架 | 固定准确版本和提交，逐文件比较 |
| 必要差异 | 每处有具体理由、范围和回归证据 |
| 安装生成物 | 可由确定的依赖和构建流程重建 |
| 禁止内容 | 未授权自定义根目录、越界依赖、重复源码为零 |

尤其不能为了追求三个文件的数字，牺牲启动安全、身份认证、会话隔离和请求生命周期。

---

## 2.5 推荐最终目录

```text
sandadmin/
├── README.md
├── LICENSE
├── NOTICE
├── docs/
├── .github/
├── tools/                         仅仓库开发与检查工具
│
├── server/
│   ├── start.php
│   ├── windows.php
│   ├── windows.bat
│   ├── webman
│   ├── composer.json
│   ├── composer.lock
│   ├── .env.example
│   ├── app/                       Webman 标准骨架
│   ├── support/                   Webman 标准骨架
│   ├── config/
│   │   └── plugin/                正式组件配置
│   ├── public/
│   ├── runtime/
│   ├── vendor/                    Composer 安装产物
│   └── plugin/
│       ├── sandadmin/
│       │   ├── app/
│       │   ├── api/
│       │   ├── config/
│       │   ├── src/
│       │   ├── contract/
│       │   ├── generated/
│       │   ├── migrations/
│       │   ├── resource/
│       │   │   └── deploy/
│       │   ├── tests/
│       │   └── manifest.json
│       └── <其他应用插件>/
│
└── admin-web/
    ├── public/
    ├── src/
    ├── scripts/
    ├── package.json
    ├── pnpm-lock.yaml
    └── vite.config.ts
```

核心要求只有三条。

- 单独拿走 `server/`，不依赖主仓其他目录即可运行后端。
- 单独拿走 `admin-web/dist/`，可以独立静态部署。
- 运行时不读取仓库根的契约、开发工具、测试文件或开发者机器上的任何路径。

---

# 三、目录命名必须彻底收口

原稿第 470 行允许更新日志保留历史名称，违反老板的零残留要求。

**取消历史记录例外。**

最终统一口径如下。

| 对象 | 唯一名称 |
|---|---|
| 后端主工程 | `server` |
| 前端主工程 | `admin-web` |
| 前端生产构建产物 | `admin-web/dist` |
| 应用插件 | `server/plugin/` |
| 主应用插件 | `server/plugin/sandadmin/` |

检查范围必须包括：

- Git 跟踪文件和路径。
- Composer、环境变量、锁文件及安装脚本。
- CI、Docker、Nginx、systemd、Supervisor 配置。
- README、Wiki、更新日志及项目规则。
- 代码生成器、测试夹具、E2E、插件收集脚本。
- 发布压缩包、解压目录及安装后的配置。
- 前端编译产物和构建时绝对路径。

旧名称在当前工作树和正式制品中忽略大小写后必须零命中。

历史 Git 提交无需重写。插件内部合法的 `web/` 目录也不能被误判成主工程旧目录。

建议把禁止名称检查留在仓库外检查规则中，或者采用结构化路径检查，避免检查器本身包含旧名称导致永远无法通过。

---

# 四、极简安装部署重新定稿

## 4.1 原稿的四条命令实际上缺了一步

原稿第 229–242 行给出的快速流程是解压、安装、启动、打开浏览器。

但第 314 行又规定，要通过 `sand:publish-web` 才能把前端放进 `server/public/`。

这意味着照着快速安装执行，打开 8791 端口时可能根本没有后台登录页面。

另外，`php start.php start -d` 只解决后台运行，不能自动保证服务器重启后恢复服务。

**这是首次使用的直接阻断项。**

### 推荐提供两条明确路径

#### A. 单机体验版

下载已经构建好的完整发布包，包内提前准备好单端口所需的前端静态资源。

目标操作如下，均为待实现的产品命令设计。

```bash
tar -xzf sandadmin-1.x.y.tar.gz
cd sandadmin/server
php webman sand:install
php start.php start
```

安装命令自动完成环境检查、配置、管理员初始化及前端资源完整性检查。

启动成功后打印真实可访问地址。

用户不需要安装 Node、Composer，不需要手工复制 `.env`，不需要寻找 SQL 文件，不需要另外执行前端发布命令。

#### B. Linux / 宝塔生产版

在已有 PHP、数据库、域名及 HTTPS 条件下，提供统一部署入口。

```bash
php webman sand:deploy
```

建议由该入口识别运行环境，生成对应的站点配置和进程守护配置，检查配置语法、权限、实际路径和端口。

涉及修改现有站点、覆盖配置、重启服务或变更系统状态时，必须展示具体影响并按实际授权执行。

生产部署单独统计真实操作步骤。证书申请、DNS、站点创建和守护进程配置不能从统计中消失。

---

## 4.2 安装前检查必须早于 Webman 启动

**严重程度 P0。**

原稿把全部环境诊断放在 `php webman sand:doctor` 里，会遇到一个循环依赖。

PHP 版本过低、扩展缺失、Composer 平台检查失败时，用户可能连 `doctor` 都执行不了。

### 必须提供两个层次的检查

第一层使用不加载业务框架和 Composer 自动加载器的轻量预检，能够在不满足目标 PHP 版本的环境里输出明确错误。

第二层由 `sand:doctor` 检查实际运行条件。

| 检查项 | 具体要求 |
|---|---|
| PHP | 显示实际 CLI 路径、版本、加载的 php.ini |
| PHP 版本 | 以项目锁文件、编译目标及实际测试矩阵确定 |
| 数据库驱动 | 根据用户选择检查 MySQL 或 PostgreSQL 驱动 |
| 扩展与函数 | 按锁定依赖和所选功能检查，给出缺失项 |
| 禁用函数 | 指出具体函数和实际配置文件位置 |
| 文件权限 | 检查配置、运行目录、日志、上传与缓存目录 |
| 运行账号 | 验证进程守护账号能够读取密钥及配置 |
| 端口 | 验证监听地址、端口及真实绑定结果 |
| 数据库 | 校验连接、版本、目标库身份、权限和迁移状态 |
| 制品 | 校验版本、构建清单、资源摘要和插件兼容性 |
| 磁盘 | 检查升级、临时上传和回滚所需空间 |

原稿 PHP ≥ 8.4 可以作为项目支持目标，但目前没有足够证据将它写成 Webman 的统一最低要求。Webman 当前官方安装手册列出的框架基础要求是 PHP ≥ 8.1。[Webman 安装手册](https://www.workerman.net/doc/webman/install.html)

---

## 4.3 Windows、Linux、宝塔必须分别设计

| 环境 | 推荐定位 | 必须处理的差异 |
|---|---|---|
| Windows | 开发及本机体验 | `php windows.php`、路径空格、盘符、ACL、无法照搬 Unix 信号机制 |
| Linux | 正式生产 | 前台启动交给 systemd 或 Supervisor，明确用户、目录和自启 |
| 宝塔 | 正式生产 | PHP CLI 与网站 PHP 版本可能不同，检查禁用函数、站点配置和进程守护 |
| macOS | 开发及本机体验 | PHP 安装路径、扩展、Apple Silicon 依赖与目录权限 |
| Docker | 可选部署 | 固定版本、数据持久化、健康检查、进程退出与重启策略 |

Windows 不能照抄 Linux 的 `-d`、`chmod 600` 或平滑重载方案。Workerman 官方也明确说明 Windows 不支持 `reload`。[Workerman 平滑重启说明](https://www.workerman.net/doc/workerman/faq/reload-principle.html)

宝塔特别需要避免以下误操作。

- 网站选择 PHP 8.4，但终端实际运行 PHP 8.2。
- 修改了 PHP-FPM 的配置，CLI 禁用函数仍然存在。
- 以 root 安装生成 `.env`，守护进程使用 `www` 用户无法读取。
- 同时使用守护管理器和 `-d`，导致进程管理失效。
- 默认站点伪静态规则覆盖 API 反代规则。

这些问题都应由安装程序尽可能提前检测。

---

## 4.4 端口冲突必须处理完整生命周期

原稿第 301–306 行方向正确，细节不足。

最终规则建议如下。

1. 默认后端端口 `8791`。
2. 后端只保留一个必要业务监听端口。
3. 删除旧通道前证明所有功能均不再依赖该通道。
4. 安装时发现占用，显示可确认的占用信息，并提供可选端口。
5. 用户确认后统一保存端口，禁止启动时静默漂移。
6. 实际启动绑定失败必须明确报错并返回非零退出码。
7. 已生成的 Nginx、守护进程及访问地址同步检查。

必须把监听地址和网站地址分开。

| 模式 | 后端监听 | 用户访问 |
|---|---|---|
| 本机体验 | `127.0.0.1:8791` | 本机地址 |
| 内网部署 | 明确指定的内网地址 | 内网地址或 HTTPS 域名 |
| 同机 Nginx | `127.0.0.1:8791` | `https://admin.example.com` |
| 容器部署 | 容器内部监听地址 | 受控端口映射或内部网络 |

“只占一个端口”应准确表述为 **SandAdmin 后端只监听一个业务端口**。Nginx 的 80、443 以及数据库端口另计。

---

## 4.5 数据库连接失败不能只配置两秒超时

原稿第 247、290–299、468、586 行。

单独设置连接超时，无法覆盖完整的网络及数据库等待过程。

还需要覆盖：

- DNS 解析阻塞。
- TCP 连接黑洞。
- TLS 握手等待。
- 数据库认证失败。
- 连接池耗尽。
- 主库不可写。
- SQL 执行超时。
- 事务锁等待。
- 服务运行途中断线。
- 数据库恢复后的失效连接。

### 最终状态机

| 状态 | 用户可见结果 | 系统行为 |
|---|---|---|
| 未初始化 | 明确提示执行初始化 | 生产业务拒绝启动或拒绝就绪，保留独立 CLI 入口 |
| 配置错误 | 展示错误项和修复方法 | 启动前退出，非零退出码 |
| 临时依赖故障 | 页面提示服务暂不可用 | 就绪检查 503，后台退避重试 |
| 数据结构不兼容 | 提示需要升级或修复 | 禁止业务自动放行 |
| 正常 | 正常登录与操作 | 开放业务 |
| 恢复检查中 | 提示正在恢复 | 重新验证数据库和安全守卫后开放 |

特别需要增加四条。

- 依赖故障时，HTTP、队列、定时任务、出箱中继和依赖数据库的发号操作同步受控。
- 各进程不能同时无限重连，避免数据库恢复瞬间被重试流量再次压垮。
- 前端自动重试只限健康探测和明确安全的读取，不自动重放写入请求。
- 公网错误信息不得暴露数据库地址、账号、SQL、密钥和内部堆栈。

保留原稿提出的业务请求三秒内失败、依赖恢复后六十秒内自动恢复作为**待验证验收目标**。两种数据库都必须通过故障注入验证。

---

## 4.6 首次安装、管理员登录必须真正闭环

原稿只解决了账号密码入口，尚未完整解决管理员首次使用。

现行 1.x 技术规则要求管理员绑定 TOTP 和恢复码，会话使用安全 Cookie，生产构建剔除开发免登录链。

因此，原稿默认提供 `http://本机IP:8791` 存在真实风险。普通 HTTP 地址通常无法正常设置 `Secure` Cookie，本机 localhost 有特殊处理。[MDN Cookie 安全属性说明](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Set-Cookie)

### 推荐首次使用流程

```text
安装
  ↓
输入数据库信息
  ↓
设置管理员密码
  ↓
初始化管理员、角色及基础权限
  ↓
启动并访问实际站点
  ↓
账号密码登录
  ↓
首次绑定管理员 TOTP
  ↓
保存一次性恢复码
  ↓
进入工作台并访问受保护功能
  ↓
刷新页面、重新登录、退出验证
```

### 必须补充的设计

- 默认管理员名称可为 `admin`，密码由安装者自行设置。
- 删除固定 `admin / 123456` 的发布包演示方案。
- 体验环境如需免输入，使用一次性随机凭据并限制访问范围。
- 密码输入不回显，不进入系统命令历史、日志或审计明文。
- 安装命令可安全重跑，不得重置已有管理员、密钥和权限。
- TOTP 绑定完成前仅允许最小必要操作，不得先授予完整管理权限。
- 明确管理员丢失验证器、恢复码和密码后的受控恢复流程。
- 生产包中彻底剔除开发一键登录实现。

**登录验收终点必须是成功进入受保护页面并持续保持正确会话。**

只看登录接口返回 200 不算验收通过。

---

## 4.7 Nginx 模板必须再补八处

原稿第 316–371 行的模板暂时不能宣传即贴即用。

| 缺口 | 定稿方案 |
|---|---|
| 只提供 HTTP | 正式环境提供 HTTPS 模板、证书配置及安全跳转 |
| 转发头处理不完整 | 覆盖真实来源头，清空未使用且可能被伪造的 `Forwarded` 等头 |
| 默认信任回环 | 根据实际代理拓扑明确可信来源，不能让所有部署方式共用一套信任假设 |
| `/api`、`/health` 裸路径 | 明确返回或转发，禁止落入 SPA |
| 静态资源不存在 | 返回真实 404，不能返回 `index.html` |
| `config.js` 缓存 | 入口页面与运行时配置及时重新验证，仅哈希资源长期缓存 |
| 上传大小 | 代理、Workerman、业务限制及临时目录统一校验 |
| 流式响应 | 按路由设置缓冲、超时与断开处理，避免所有接口统一放宽至 300 秒 |

Nginx 支持通过将代理请求头设为空值来禁止继续转发该字段。[Nginx 官方代理模块](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_set_header)

还应明确：

- 生产优先使用同域 `/api`。
- 真正跨域部署时必须同步处理凭据、允许源、Cookie、CSRF 和预检请求。
- `/health/metrics` 默认不对公网开放。
- `/health/ready` 对外只暴露必要状态。
- 生成配置后先执行语法检查，通过后才能进入切换流程。
- 不得覆盖用户已有证书、其他站点和无关 Nginx 配置。

---

## 4.8 上传文件和静态资源必须独立管理

这是原稿明显不足的一节。

第 592 行仅提及上传大小限制，没有说明用户文件最终存放在哪里。

如果上传文件跟着发布目录走，下一次覆盖升级就可能丢失数据。

### 建议部署结构

```text
产品部署目录/
├── releases/
│   ├── 1.x.y/
│   │   ├── server/
│   │   └── admin-web/dist/
│   └── 1.x.z/
├── current/
└── shared/
    ├── configuration/
    ├── uploads/
    ├── logs/
    └── backups/
```

这里是部署机的数据布局，源码仓仍然维持上一节的标准结构。

通过明确的受控配置或挂载将持久数据接入运行环境，不依赖 `../` 寻找仓库源码。

| 数据 | 升级处理 |
|---|---|
| 用户上传文件 | 永久保留，独立持久化 |
| 头像、附件 | 保持访问地址和权限一致 |
| 插件静态资源 | 随版本构建和发布 |
| 前端哈希资源 | 保留必要版本，防止旧页面加载失败 |
| 临时分片 | 按有效期和占用状态清理 |
| 私有文件 | 通过鉴权下载，不直接暴露静态目录 |
| `.env` 和密钥 | 保留原值，不随换包重新生成 |
| 审计日志 | 按既有留存规则保存 |

上传目录禁止执行 PHP 等脚本。大小限制之外还要验证路径穿越、文件类型、权限隔离、磁盘满和失败清理。

---

# 五、现有 1.x PR 和代码迁移专项审查

## 5.1 原稿缺少真正的 PR 迁移方案

**严重程度 P0。**

原稿分析的是演示分支 `demo/oa-1x-mysql-20261215`，HEAD 为 `a06c9148`。

这不能直接代表正式 1.x 分支的完整状态。

当前草案没有给出：

- 正式目标分支及固定提交。
- 已合并与未合并 PR 清单。
- 仍在开发的分支。
- 演示仓独有差异。
- 各 PR 之间的依赖关系。
- 目录切换期间的新提交如何处理。

本次只读范围没有覆盖真实 PR 仓库，因此不能虚构具体 PR 数量或编号。

### W0 必须增加 PR 迁移清单

| 字段 | 必须记录的内容 |
|---|---|
| 来源 | 仓库、分支、PR、提交 SHA |
| 当前状态 | 已合并、待合并、进行中、独有修改 |
| 功能范围 | 认证、权限、迁移、数据库、前端、插件等 |
| 原路径 | 现有文件及生成物 |
| 新路径 | 迁移后的唯一位置 |
| 前置依赖 | 依赖的其他 PR 或迁移 |
| 处置 | 已包含、先合入、重放、重新适配、明确淘汰 |
| 回归 | 原功能测试及新目录下的验收结果 |

每项成果必须有明确归宿。缺失、重复、冲突未解释时，禁止宣布迁移完成。

---

## 5.2 不允许把全部变化塞进一次大搬迁

原稿第 392、454 行承诺阶段二只移动不改行为，但 W4 删除旧依赖，W6 调整装配、路由、进程和安全守卫，都涉及真实行为变化。

推荐拆成以下独立变化。

| 顺序 | 内容 | 验收重点 |
|---|---|---|
| 1 | 固定当前功能基线和 PR 状态 | 每项成果可追溯 |
| 2 | 解开旧登录、旧缓存等真实依赖 | 不丢功能 |
| 3 | 清退旧安装器及目录占用 | 新源码不被旧安装过程覆盖 |
| 4 | 纯文件移动 | 文件、类、迁移内容保持一致 |
| 5 | 修改路径与生成器 | 契约和生成物全部通过 |
| 6 | 恢复宿主及装载机制 | 路由、鉴权、进程行为一致 |
| 7 | 前端改名和构建调整 | 页面、插件、API 可用 |
| 8 | 重放未合并成果 | PR 清单逐项销账 |

提交、删除和跨仓操作均保留相应的独立授权边界。

另外，W1–W3 完成后需要再次固定迁移前基线。否则新增的登录功能会导致 W6 无法与最初 W0 的路由清单逐条一致。

---

## 5.3 同名旧插件目录存在覆盖风险

原稿第 45、94、410 行。

原来的 `server/plugin/sandadmin/` 是旧组件安装生成的目录，而新的设计准备把它变成核心源码目录。

**这是整个迁移过程中最容易发生代码丢失的地方之一。**

必须在迁入前完成：

1. 核对 Git 已跟踪内容、忽略内容和现场实际文件。
2. 对旧副本与来源仓逐文件比较。
3. 保全所有现场独有修改。
4. 核查 Composer 安装、更新、卸载钩子。
5. 解除旧组件对目标目录的写入权。
6. 使用全新目录构建候选制品。
7. 验证 Composer 安装和卸载不会覆盖新应用插件。

同样要求适用于 OA、Spatial、Workflow，不能只核对 Workflow。

独立插件兼容性验证必须使用固定提交或正式版本，不能使用随时变化的 `main` 作为唯一证据。

---

# 六、数据库、并发和常驻进程补充定稿

原稿附录的 54 项设计清单覆盖面较广，但大量使用“沿用”作为结论。目录、依赖、进程生命周期和装配顺序变化后，“沿用”必须重新证明。

## 6.1 数据库迁移必须具备明确的状态边界

| 场景 | 正确处理 |
|---|---|
| 数据库不存在 | 明确提示，默认退出，建库单独授权 |
| 已有空库 | 经明确初始化操作执行建表和初始化 |
| 已有正常业务库 | 识别版本，进入升级流程 |
| 已有部分初始化库 | 根据迁移记录安全续跑 |
| 非本产品数据库 | 拒绝写入 |
| 数据结构异常 | 中止并输出差异 |
| 两个安装程序同时运行 | 仅一个获得执行权 |
| 安装中途失败 | 保留可核对状态，不盲目重置 |

数据库创建不能作为安装器默认副作用。按现行授权规则，建库必须单独明确授权。

纯目录调整必须保证：

- 既有迁移文件名和文件内容不变。
- 逻辑迁移身份不变。
- 新增待执行迁移数量为零。
- 原有待执行集合不变。
- 历史迁移不因路径变化再次执行。
- `schema-contract.json`、`id-strategy.json` 等关键资源有明确的新位置。
- 已有账号、密码、密钥、角色、业务数据保持不变。

MySQL 8.4 和 PostgreSQL 15+ 都要独立验证。

尤其注意 MySQL 部分 DDL 会隐式提交，不能假定安装事务失败后全部自动回滚。[MySQL 8.4 隐式提交说明](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)

---

## 6.2 安装、升级、插件迁移必须互斥

仅靠本地文件锁无法覆盖多机部署。

建议以现有迁移执行器为基础，对目标数据库及迁移范围建立统一执行互斥。

| 操作 | 并发要求 |
|---|---|
| 首次安装 | 同一目标库只允许一个执行者 |
| 核心升级 | 升级期间禁止第二个迁移执行者进入 |
| 插件升级 | 与相关核心迁移及同插件迁移互斥 |
| 管理员初始化 | 依赖唯一约束和事务保护 |
| 密钥初始化 | 首次生成，重复执行不得覆盖 |
| 失败恢复 | 先核对状态，再确定允许续跑的步骤 |

可以评估使用数据库原生咨询锁，但必须处理连接生命周期及故障切换边界。PostgreSQL 区分会话锁和事务锁，MySQL 的 `GET_LOCK()` 只在单个数据库服务器范围内生效。[PostgreSQL 锁机制](https://www.postgresql.org/docs/15/explicit-locking.html#ADVISORY-LOCKS) · [MySQL 命名锁](https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html)

不能把锁的存在直接等同于跨主库切换场景的完整互斥保证。

---

## 6.3 雪花发号的“风险点：无”必须删除

原稿第 403 行将发号迁移风险写为无，第 279 行又准备默认生成单节点配置。

两者叠加存在重大数据完整性风险。

必须验证：

- 不同实例是否可能领取相同节点。
- 同实例多个 Worker 如何分配发号能力。
- 新旧版本切换期间是否同时使用同一节点。
- 时钟回拨如何处理。
- 进程异常退出后节点租约如何释放和重新取得。
- 数据库断线后能否继续安全发号。
- 达到序列容量上限如何处理。
- 64 位编号传至 JavaScript 后是否仍保持精度。

单机默认值可以简化人类安装操作，但必须由系统保证唯一性，不能把固定节点值当成唯一性证明。

---

## 6.4 常驻进程必须补齐并发验收

| 风险 | 必须补充的验收 |
|---|---|
| 数据库连接总量 | 按各进程连接池上限、Worker 数及实例数重新核算 |
| 请求上下文串用 | 不同用户、权限和组织上下文交错请求无泄漏 |
| 事务残留 | 异常、超时、提前返回后连接状态清洁 |
| 登录并发 | 并发失败计数、账号限流、会话签发行为一致 |
| 密码计算 | 评估 Argon2id 对 CPU、内存和 Worker 的影响 |
| 队列 | 重试、重复消费、死信和消费中断不产生重复业务副作用 |
| 定时任务 | 新旧版本重叠时不重复执行 |
| 出箱中继 | 不漏发，重复投递可安全处理 |
| SSE 流式输出 | 慢客户端、中途断开、重载后资源得到释放 |
| 依赖恢复 | 不出现全部 Worker 同时无限重连 |
| 内存 | 长稳运行后无持续增长或跨请求残留 |

特别纠正原稿第 566 行。

登录接口可以不强制使用通用幂等键，但重复登录请求仍然可能产生多份会话、验证码、审计记录和失败计数。必须定义这些副作用的预期行为。

---

# 七、升级和回滚方案必须重写

原稿第 381、620 行将回退简化为换回上一版制品。

**这个描述在数据库已经发生不兼容变化时不成立。**

### 正确升级流程

```text
核对当前版本与目标版本
        ↓
检查插件、数据库及配置兼容性
        ↓
建立可恢复的备份点
        ↓
在新目录准备完整制品
        ↓
验证资源、配置、权限及依赖
        ↓
按兼容性决定暂时停写或允许滚动
        ↓
执行获授权的必要迁移
        ↓
切换版本
        ↓
验证登录、权限、数据、任务和上传
        ↓
保留上一版本及恢复点
```

### 回滚边界

| 情况 | 允许的回滚方式 |
|---|---|
| 只调整目录 | 切回上一版本制品 |
| 兼容性新增字段 | 旧版本经过验证可读写后切回 |
| 数据结构不兼容 | 停写、恢复方案或前向修复 |
| 已产生新增业务数据 | 必须核对新增数据，不能直接覆盖 |
| 密钥变化 | 保留旧密钥及必要的解密能力 |
| 插件版本变化 | 同步核对插件与宿主兼容范围 |

生产不得依赖未经验证的反向迁移脚本。

还要修正“不停服”的承诺。Workerman 平滑重载无法保证启动阶段已载入的全部代码和配置都得到更新，长连接也可能受到影响。[Workerman 重载原理](https://www.workerman.net/doc/workerman/faq/reload-principle.html)

未证明新旧版本可以并存时，应采用受控排空和切换。

---

# 八、临时垃圾清理重新定义

原稿第 495–499 行提出“创建清单等于删除清单”，思路正确，但容易误删需要持久保存的资源。

建议改为：

> 所有本任务创建的资源均有来源、用途和最终去向，无未经说明的临时残留。

| 资源 | 最终处理 |
|---|---|
| 构建临时文件 | 使用结束且确认可重建后清理 |
| 测试容器、网络、镜像 | 按任务归属和复用需要逐项核对 |
| 测试账号和数据 | 在授权测试范围内清理 |
| 安装压缩包、解压临时目录 | 确认非回滚依赖后清理 |
| 临时上传及导出 | 按生命周期清理 |
| 用户上传文件 | 保留 |
| 正式配置和密钥 | 保留 |
| 备份与上一版制品 | 按恢复策略保留 |
| 安全审计日志 | 按安全留存要求保留 |
| 既有共享资源 | 不认领、不误删 |

不得使用全局清理命令替代归属判断。

不要为了实现表面上的零垃圾而删除安装失败证据、审计记录或回滚所需资产。

---

# 九、最终验收标准

建议在 Fable 原有三条总门禁基础上，增加四条，合计七条。

| 编号 | 验收内容 | 通过标准 |
|---|---|---|
| G1 | 宿主架构 | 禁止目录、越界源码依赖、未发包进入 vendor 均为零 |
| G2 | 目录命名 | 当前源码、配置、文档、构建物和发布包旧名称零残留 |
| G3 | 首次安装 | 独立环境按公开说明完成安装、管理员初始化和实际登录 |
| G4 | 生产部署 | Linux、宝塔、HTTPS、Nginx、进程守护、服务器重启恢复均通过 |
| G5 | 业务迁移 | PR 成果逐项可追溯，双库已有业务数据及独立插件兼容 |
| G6 | 并发与恢复 | 数据库故障恢复、发号、任务、事务隔离、升级回滚通过 |
| G7 | 页面与资源 | 全部菜单、权限分支、插件页面、上传下载和临时资源清理通过 |

保留原稿全站真实页面巡检及多分辨率验收要求。

进一步要求所有验收绑定固定提交、制品摘要、环境版本、数据库类型和实际结果。

**源码测试通过、发布包可安装、生产环境可使用、真人首次使用成功，应分别记录。**

---

# 十、最终可执行施工路线图

## 优先级 1：先保护现有成果，解决真实不可用问题

**对应 W0–W3，并提前处理部分 W8。**

1. 固定正式 1.x 分支、演示分支、独立插件仓及在途 PR 基线。
2. 建立代码、迁移文件、接口、路由、权限和业务功能清单。
3. 记录宿主差异、当前依赖来源及禁止目录。
4. 完成账号密码登录、管理员初始化、TOTP 和恢复码闭环。
5. 完成不依赖框架启动的环境预检。
6. 解决数据库连接失败、进程反复重启、端口冲突。
7. 实现安装互斥、重复安装保护和已有数据库识别。
8. 在 MySQL、PostgreSQL 上分别确认现有功能基线。

**阶段出口**

- 管理员可以真实登录并使用后台。
- 数据库异常不挂死。
- 不会意外建库、重置管理员或覆盖密钥。
- 每个现有 PR 和独有成果都有明确归宿。
- 已形成可复核的迁移前基线。

---

## 优先级 2：完成宿主架构归位与目录统一

**对应 W4–W7。**

1. 清点旧载荷、安装钩子、配置、依赖和独有文件。
2. 解除旧组件对新插件目录的写入权。
3. 在保全现有成果后，清退旧载荷。
4. 将未发包代码、契约、迁移和资源迁入 `server/plugin/sandadmin/`。
5. 重建契约生成路径和自动加载映射。
6. 恢复 Webman 宿主骨架。
7. 独立验证路由、中间件、容器装配、启动守卫及进程行为。
8. 统一前端目录为 `admin-web`，消除旧名称残留。
9. 重放仍有效的在途 PR，验证 OA、Spatial、Workflow 等适用插件。
10. 验证生产编译制品和后端单独部署。

**阶段出口**

- `server/` 后端可以独立运行。
- `admin-web/dist/` 可以独立部署。
- 未发布代码进入 `vendor/` 的数量为零。
- 现有数据和功能无未解释损失。
- 现有迁移没有因搬目录产生新的待执行项。
- 安全机制、编译兼容性和并发行为验证通过。

---

## 优先级 3：完成极简交付、生产验收和公共组件发布

**对应 W8–W10 和总门禁 G。**

1. 制作开箱即用的完整发布包。
2. 实现统一安装、诊断、部署和升级入口。
3. 完成 Linux、宝塔、Windows 对应操作说明。
4. 完成 Nginx、HTTPS、静态资源、上传及数据持久化。
5. 完成双库升级、失败恢复、回滚和并发测试。
6. 由未参与实现的人或独立上下文执行首次安装。
7. 完成全部页面及插件真实操作验收。
8. 核查临时资源与发布包内容卫生。
9. 在内核边界稳定后，完成公共组件及 SDK 的正式发布。
10. 使用正式 Packagist 依赖重新生成最终制品，重新执行受影响验收。

**阶段出口**

老板拿到完整发布包后，无需了解内部源码结构，无需自行拼配置、找 SQL、修 Composer 或编译前端，即可按对应部署路径完成初始化并使用后台。

公共组件实际发布仍须获得相应的发布授权。

---

# 十一、真正需要老板拍板的三个取舍

Fable 原稿提出八个选择题，其中大部分属于工程团队应该自行落实的技术决策。

建议只保留以下三个。

### 1. Webman 规范统一到什么程度？

| 方案 | 影响 |
|---|---|
| **A．宿主和包来源立即严格归位，既有插件接口兼容迁移** | 保护现有 1.x 成果和独立插件，逐步消除内部历史差异 |
| B．本次同步统一全部插件标识、命名空间及内部目录 | 一次性规范更彻底，但需要同时调整独立仓及兼容契约 |

**建议 A。** 老板明确规定的目录和包来源立即执行，不保留例外。涉及独立插件内部接口的破坏性调整单独迁移。

### 2. 正式生产包采用哪种交付形态？

| 方案 | 影响 |
|---|---|
| **A．生产使用 CI 编译制品，同时提供开发源码和本机体验包** | 保持现行 1.x 编译及安全要求，需要维护明确的制品矩阵 |
| B．生产同时正式支持普通 PHP 源码发布包 | 部署环境覆盖更广，但增加兼容性、安全和维护成本 |

**建议 A。** 普通用户下载安装包即可使用，开发者仍可取得源码。安装命令负责初始化已有制品，不在生产机器安装和编译依赖。

这是原稿与现行 1.x 生产规则之间需要明确解决的真实冲突。

### 3. 公共内核和 SDK 何时正式发包？

| 方案 | 影响 |
|---|---|
| **A．先完成归位、登录、部署和候选验收，再发布稳定组件并复验** | 避免提前固化错误接口及包边界 |
| B．立即发布内核，再围绕已发布版本迁移 | 更早形成公共组件，但可能产生大量不必要的破坏性版本 |

**建议 A。**

厂商名沿用现有 `supdger` 组织作为推荐默认值，实际发布前核对 Packagist 命名权和仓库归属。

---

# 十二、最终审校结论

建议老板批准以下总原则作为施工依据。

> **一个标准 Webman 宿主，一个独立前端工程。未发布的自有后端代码全部归入应用插件，正式公共组件由 Composer 管理。后端与前端可以独立部署，也可以通过完整发布包一次交付。**
>
> **用户只提供必要的数据库信息、管理员凭据和访问地址。系统负责环境检测、配置生成、依赖诊断、初始化、部署检查与失败恢复。**
>
> **架构调整必须保护既有 PR、业务数据、权限体系、插件接口和并发安全。任何目录优化都不能以现有能力丢失为代价。**

Fable 的原稿可以继续作为详细设计底稿。本审校意见建议作为其强制修订清单，修订完成后再进入施工。

---

**本轮工作状态**

- 已完成原稿全文只读审查、官方规范核对及三个独立专项交叉审查。
- 未修改原稿或任何项目文件，未提交、未推送、未部署。
- 未实际核查目标仓库 PR、运行数据库迁移、启动服务或执行生产验收。
- 模型记录脚本成功返回，系统缓存写入受到只读环境限制。

**模型实录**

主 Agent 为 `gpt-6.3-astra / high / openai`。

| 子任务 | 请求配置 | 实际记录 |
|---|---|---|
| `astra63medium__layout` | gpt-6.3-astra / medium | gpt-6.3-astra / medium / openai |
| `astra63medium__install` | gpt-6.3-astra / medium | gpt-6.3-astra / medium / openai |
| `astra63high__migration` | gpt-6.3-astra / high | gpt-6.3-astra / high / openai |
=== RUN COMPLETE ===
