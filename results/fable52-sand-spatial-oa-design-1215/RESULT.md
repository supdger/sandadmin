# sand-spatial + sand-oa 一期架构设计（Fable 5.2 主设计）

- 模型：claude-fable-5-2-medium（单会话无子代理，硬超时 720s）
- 退出码：143 | 超时：1 | 耗时：726s | 产文字节：   41526

---

# SandAdmin 1.x 插件架构设计：`sand-spatial` + `sand-oa` 一期

> 主设计：Fable 5.2 ｜ 日期：2026-12-15 ｜ 性质：只读调研 + 方案设计（未改任何仓库文件、未跑编译/迁移/测试、未调用子代理）

## 0. 调研范围与证据边界（先读这一节）

| 项 | 实际情况 |
| --- | --- |
| 已读 `brain6` 源码 | `server/plugin/brain/db/install.sql`（空间树相关 4 张表 + 幂等表）、`server/app/model/Scope.php`、`server/app/logic/base/ScopeLogic.php`（全文）、`WorkspaceLogic.php`（全文）、`BatchCreateLogic.php`（试算后半段 + `confirm` 全文）、`server/plugin/brain/config/route.php`（路由与中间件段）、`plugin/brain/app/service/AdminScope.php`（前 80 行）、`plugin/brain/app/controller/api/TwinSceneController.php`、`WorkspaceController.php`（前 60 行）、`DOC/brain-v2-current.md`（空间树相关行）、`saiadmin-artd/.../brain/base/workspace/index.vue`（仅检索 SVG 相关行） |
| 未读 | `ScopeModelingLogic.php`（3D 挂载，本期不做）、`sandoa`/`sandworkflow` 等旧业务代码（红线，未碰） |
| **重要事实 1** | **`brain6` 里不存在「平面图画房间」实现**。全仓检索 `polygon / floor plan / 平面图 / 底图 / 圈选 / viewBox`，空间树侧唯一命中的是 `workspace/index.vue` 里的 `<svg class="relation-lines">`——它只是层级卡片之间的**关系折线**，不是平面图。库里也没有任何平面图/多边形表。所以第 2 部分的平面图能力是**全新设计**，没有可移植的旧实现。 |
| **重要事实 2** | 桌面《楼层房间圈选演示.html》**文件存在但读不出来**（读取被系统挂起，疑似 macOS 桌面目录访问授权未放行），本报告**未参考该演示**。若演示里有既定交互（吸附、合并手势等），需老板另行提供或放行后补对照。 |
| 1.x 规矩来源 | `task.md` 铁律 + 共享技能 `sandadmin1x-plugin`（contract.md）、`sandadmin1x-backend`（database.md）、`sandadmin1x-frontend` |

**读规矩时发现的 3 处口径冲突（已按 task.md 处理，需总监确认）**

1. database.md 写「宿主表一律不加 `org_id`，1.x 框架单租户」；task.md 要求插件表带 `org_id` 且强校验。本设计：**插件表全部带 `org_id`**，取值只从 `RequestContext`（`TenantContextProviderInterface`/`OrgContext`）拿，单租户部署恒为固定值。`org_id` 的**物理类型**（`bigint` 还是字符串——宿主审计口径里租户号是 `'default'` 字符串）未见定稿，本稿按 `bigint` 写，**待确认项 Q1**。
2. database.md 的 MySQL 示例用了 `int unsigned`；task.md 明令禁 `unsigned`。本设计一律不用 `unsigned`。
3. 宿主启停口径 `status`：1 启用 / 2 停用（不是 brain6 的 1/0）；流转状态用字符串 `state` + CHECK。本设计照此执行。

---

## 1. `brain6` 空间树初稿审计

### 1.1 现状一句话

一张 `brain_base_scope`（父指针 + ENUM 写死的 5 级：project/building/unit/floor/space），NanoID 主键，`founder_id` 当租户列，ThinkORM + MySQL 专用写法；写操作靠「锁 founder 行 → 锁父节点」串行化；批量初始化带一张幂等表；3D 模型走 `scope_modeling` 中间表。无平面图。

### 1.2 P0（不改就不能进 1.x / 有数据或安全事故面）

| 编号 | 缺陷 | 证据 | 后果 |
| --- | --- | --- | --- |
| P0-1 | **前台接口无任何鉴权，组织号由客户端传** | `route.php`：`/app/brain/api/base` 路由组没挂任何中间件；`TwinSceneController::chain` 直接用请求里的 `founder_id` 查整条链；`batchModels` 直接收 `scope_ids` | 任何人不登录即可枚举任一组织的完整空间树和模型挂载（`batchList` 内部是否另有过滤未读，但路由层和控制器层确认没有） |
| P0-2 | **组织隔离靠调用方自觉，不在数据层强制** | `ScopeLogic::read/edit/destroy`、`Scope::where('id', $id)` 均不带 `founder_id` 条件；隔离只存在于控制器调用的 `AdminScope::scopeQuery()/assertFounder()` | 新增一个入口忘了包一层就越权；与「所有查询/更新强校验 `org_id`」直接冲突 |
| P0-3 | **超管用 `userId === 1` 特判** | `AdminScope::forActor`：`$userId === 1 ? null : ...`，`null` 即全组织通行 | 1.x 明令禁止 id 特判，超管只认服务端 `is_super` |
| P0-4 | **层级写死，不可配置** | 表上 `ENUM('project','building','unit','floor','space')`；`ScopeLogic::validateHierarchy` 里 PHP 数组写死父子关系 | 加「园区/分区/户内房间」要改 ENUM + 改代码 + 发版——正是老板要替掉的「僵化层级」，只是从多张表僵化变成一张表僵化 |
| P0-5 | **主键 NanoID `char(21)`** | 全部 `brain_base_*` 表 | 违反「增长型表雪花 bigint、nanoid 不当主键」 |
| P0-6 | **MySQL 专用，双库不可移植** | DDL：`ENUM`、`UNSIGNED`、`JSON`、反引号；代码：`whereRaw('BINARY \`founder_id\` = ?')`、`duplicate()`（ON DUPLICATE KEY）、`$connection instanceof \think\db\connector\Mysql` 硬判断、保存点依赖 | PG 上跑不起来；方言字面量散落在业务层 |
| P0-7 | **`install.sql` 每张表先 `DROP TABLE IF EXISTS`** | `install.sql` 全文 | 重跑一次安装脚本即清库；1.x 已废自执行 SQL 三件套 |
| P0-8 | **软删 + 唯一键打架，用「复活旧 ID」硬解** | `uk_scope_floor_number(parent_id, floor_number)` 不含删除标记；`createNode` 遇到已软删的同层号楼层就 `restore()` 并用新数据覆盖 | 一个「新建的 3 层」拿到的是「以前被删的 3 层」的 ID：任何外部引用过旧 ID 的历史记录（将来的合同、资产）会静默指到语义上的新楼层——**稳定 ID 被破坏**，对 OA 对接是致命的 |
| P0-9 | **除楼层外没有任何同级唯一约束** | 表上只有楼层号唯一 | 同一楼层可建两个「301」，并发双击即可复现；后续资产绑定对不上 |

### 1.3 P1（并发、性能、模型缺陷）

| 编号 | 缺陷 | 说明 |
| --- | --- | --- |
| P1-1 | **组织级大锁** | 每次增/改/删/批量都 `lockFounder()`（`SELECT ... FOR UPDATE` 锁 founder 行），整个组织的空间写入完全串行；批量建 200 个节点期间其他人全部排队。这是用大锁掩盖「没有唯一约束」的问题 |
| P1-2 | **整树一次性进内存** | `getTree()` 把组织下全部节点 `select()->toArray()` 再在 PHP 里拼树；`attachNodeState` 对全部 id 做 `whereIn`。十万级房间时常驻进程内存与 SQL `IN` 列表都会爆 |
| P1-3 | **没有路径/深度列** | 「某栋楼下全部房间」只能逐层 N 次查询；`getChain()` 为固定 5 级写了 5 段查询，接口形状（`projects/buildings/units/floors/spaces`）把固定层级焊进了契约 |
| P1-4 | **`name` 存全路径拼接串** | 如 `1号楼-1单元-3F-301`，创建时由父名拼出；父节点改名后子孙不联动，数据立刻变脏 |
| P1-5 | **停用不级联也不校验** | 父节点停用后子节点仍是启用；`tree()` 展示全部、`getChildren()` 只过滤本级 `status`，两处口径不一致 |
| P1-6 | **幂等表设计有洞** | `uk_operation_request_id(request_id)` 全局唯一、不带组织 → 跨组织撞键/探测；`processing` 占位与结果在同一事务里写，别的连接永远看不到 `processing`，该状态形同虚设；失败结果靠 MySQL 保存点保住，PG 行为不同 |
| P1-7 | **空间树核心反向依赖 3D** | 每次读树都查 `scope_modeling` 算 `has_model`；删节点要先清模型挂载。空间主干离不开 3D 表，与「暂不做 3D、预留锚点」方向相反 |
| P1-8 | **户/房间不能嵌套** | `space` 只能挂在 `floor` 下，`household` 与 `room` 是同级二选一，「户内房间」无法表达 |
| P1-9 | **楼层父级二义** | `floor` 允许挂 `building` 或 `unit`，同一栋楼可同时存在直属楼层与单元内楼层，层号唯一性只在各自父级内，同楼会出现两个 3F |
| P1-10 | **TypePHP/常驻内存冲突** | ThinkORM 魔术属性（`$scope->$field` 动态属性读取）、`mixed` 返回、大量 `static` 方法 + 控制器里 `new Logic`、Logic 实例上挂 `$this->adminInfo` 请求态；依赖 `BaseLogic/BaseController/ApiException/CheckLogin/CheckAuth/Permission 注解`——全部在 1.x 插件禁止清单里 |
| P1-11 | **插件边界不干净** | 核心逻辑放在宿主 `server/app/logic/base/`、模型在 `app/model/` 与 `plugin/brain/app/model/` 各一份；同一组控制器挂两套路由前缀（`/app/brain/admin/base` 与 `/brain/base`），攻击面翻倍 |
| P1-12 | **表上没有任何 CHECK/外键** | 父子类型合法性、`floor_number` 只属于楼层等规则全在 PHP；`parent_id=''` 空串当哨兵 |

### 1.4 P2（规范与体验）

- `status` 1/0（应为 1/2）；`sort_no`（1.x 用 `sort_num`）；审计时间列可空无默认；`created_by` 用 bigint 而宿主账号是 int。
- 没有乐观锁 `version`，两人同时改同一节点后写覆盖先写。
- 批量上限（项目 100/单元 50/其余 200）硬编码；别名为空时回填全名等隐式规则散落。
- 权限码 `brain:base:workspace:tree` 四段式，不符合 `<域>:<资源>:<动作>`。
- 节点 id 排序用字符串序（NanoID 无时间序），列表顺序不稳定可读。

### 1.5 值得保留的思路

- 「建后禁改父级/类型」的保守策略（一期沿用，移动另开受控接口）。
- 批量初始化「先试算预览 → 再确认写入 + 幂等键」的两步交互。
- 写前锁父节点再校验的顺序（保留锁父，去掉锁组织）。
- 3D 用独立关联表而不是往空间表加列（方向对，只是依赖方向要反过来）。

---

## 2. `sand-spatial` 独立插件设计

### 2.1 边界

| 归 `sand-spatial` | 不归（硬红线） |
| --- | --- |
| 可配置节点类型与父子规则、空间节点树、楼层/房间物理属性（层号、面积、用途）、平面图底图引用、房间多边形、合并/拆分与血缘、对外只读查询与守卫契约、平面图渲染容器组件 | 合同、金额、租期、租赁状态、客户、资产台账、任何财务字段；3D 模型文件与构件（二期另表）；审批 |

表前缀 `sand_spatial_*`，权限域 `sand_spatial:*`，命名空间 `SandSpatial\`，接口前缀 `/api/admin/v1/plugin/sand-spatial/`。

### 2.2 树形存储选型

| 方案 | 读子树 | 移动子树 | 写入成本 | 双库风险 | 结论 |
| --- | --- | --- | --- | --- | --- |
| 纯父指针 + 递归 CTE | 每次递归 | 改 1 行 | 最低 | 两库都支持 `WITH RECURSIVE`，但仓储层要放行递归写法 | 作**对账兜底**，不作主查询 |
| 闭包表 | 一次连接 | 删插 O(子树×深度) 行 | 每建 1 节点写 depth 行；十万房间约 60–80 万行 | 无方言问题，但批量建 200 节点要写上千行，锁面大 | 不选：空间树浅（≤12 层）、几乎不移动，闭包表的优势用不上 |
| **父指针 + 物化路径（选定）** | 一次前缀范围查询 | 批量改子孙 `path`（罕见操作） | 每节点 1 行 | 前缀查询受排序规则影响（见下） | **选定** |

**选定理由**：物业空间树的真实特征是「浅、宽、读多写少、几乎不搬家」。父指针保证直接子级查询和约束简单；`path` 一次解决「某楼/某园区下全部房间」和祖先面包屑；移动是低频受控操作，付得起批量改路径的代价。

**路径列的三条硬约定**

1. 格式：`/祖先id/…/自身id/`，含自身；雪花 id 十进制最长 19 位，深度上限 12 → 最长 241 字符，`varchar(255)`。
2. **不用 `LIKE 'x%'`**（PG 非 C 排序规则下 btree 不走前缀匹配，要 `varchar_pattern_ops`，是方言特性）。子树查询统一写成范围：`path >= :p AND path < :q`，其中 `p='/1/5/'`、`q='/1/50'`（把末尾 `/`(0x2F) 换成下一个字符 `0`(0x30)）。为此 `path` 列在两库都声明**字节序排序规则**：PG `COLLATE "C"`，MySQL `CHARACTER SET ascii COLLATE ascii_bin`（这是建表方言差异，由迁移层分流，查询语句两库同一份）。
3. `path`/`depth` 只由仓储层在「建节点」「移动子树」两处写，任何其他入口不许改；附一个定时对账任务（清单声明的定时任务扩展点）用递归 CTE 重算比对，发现不一致只告警不自动修。

### 2.3 可配置层级

- `sand_spatial_node_type`：每个组织一套类型（预置模板一键生成：项目/园区/楼栋/单元/楼层/房间）。类型有一个**固定语义类别** `kind`，系统只认 4 种：

| kind | 含义 | 系统赋予的能力 |
| --- | --- | --- |
| `group` | 纯分组容器（甲方、项目、园区、分区、单元…） | 无特殊能力，可任意多级 |
| `building` | 楼栋 | 二期 3D 整体模型的默认挂点 |
| `floor` | 楼层 | **唯一可挂平面图**；有层号 |
| `room` | 最小可圈选空间单元（房间/户/商铺/车位…） | **唯一可绑定多边形**；一期为叶子，不许有子节点；必须有一个 `floor` 祖先 |

- `sand_spatial_type_rule`：允许的「父类型 → 子类型」对（`parent_type_id=0` 表示可作根）。建节点时校验规则存在。
- 类型的 `kind` 建后不可改；类型下已有节点时不许删类型、不许删正在被用的规则。
- 这样「甲方/项目/园区/楼栋/楼层/房间」只是一套默认配置，不是表结构。

### 2.4 建表 SQL 草案

**写法约定**（下列 DDL 以 PG 方言书写；MySQL 方言由迁移层分流，逐项替换如下，其余逐字相同）

| PG 写法 | MySQL 8.4 写法 |
| --- | --- |
| `int GENERATED BY DEFAULT AS IDENTITY` | `int NOT NULL AUTO_INCREMENT` |
| `timestamp` | `datetime` |
| `jsonb` | `json` |
| `boolean` | `boolean`（落 `tinyint(1)`） |
| `DEFAULT now()` | `DEFAULT CURRENT_TIMESTAMP` |
| `varchar(255) COLLATE "C"` | `varchar(255) CHARACTER SET ascii COLLATE ascii_bin` |
| `COMMENT ON ...` 语句 | 列尾 `COMMENT '...'`，表尾 `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4` |

通用纪律：不用 enum/set/unsigned/触发器/`ON UPDATE CURRENT_TIMESTAMP`（`update_time` 由仓储层写）；不用 `IF NOT EXISTS`；**每份迁移一个结构单元，建表一份、每个索引各一份**（下文索引写在一起只为阅读）；每份带回退脚本；时间存 UTC。

**软删与唯一键的统一解法**：所有带业务唯一键的表加 `delete_token bigint NOT NULL DEFAULT 0`——存活行为 0，软删时在同一条 UPDATE 里置为自身 `id`。唯一键末尾带上它，两库行为一致（不依赖部分索引、不依赖 NULL 语义），也**杜绝 brain6「复活旧 ID」**。

```sql
-- 0001 节点类型（可预见量级 → int 自增）
CREATE TABLE sand_spatial_node_type (
  id            int GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  org_id        bigint       NOT NULL,
  code          varchar(32)  NOT NULL,               -- 组织内编码，如 building
  name          varchar(50)  NOT NULL,
  kind          varchar(16)  NOT NULL,               -- group/building/floor/room
  sort_num      int          NOT NULL DEFAULT 0,
  status        smallint     NOT NULL DEFAULT 1,     -- 1 启用 2 停用
  version       int          NOT NULL DEFAULT 1,     -- 乐观锁
  created_by    int, updated_by int,
  create_time   timestamp    NOT NULL DEFAULT now(),
  update_time   timestamp, delete_time timestamp,
  delete_token  bigint       NOT NULL DEFAULT 0,
  CONSTRAINT uk_sand_spatial_node_type_code UNIQUE (org_id, code, delete_token),
  CONSTRAINT ck_sand_spatial_node_type_kind CHECK (kind IN ('group','building','floor','room')),
  CONSTRAINT ck_sand_spatial_node_type_status CHECK (status IN (1, 2))
);

-- 0002 父子类型规则
CREATE TABLE sand_spatial_type_rule (
  id              int GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  org_id          bigint NOT NULL,
  parent_type_id  int    NOT NULL DEFAULT 0,         -- 0 = 允许作根
  child_type_id   int    NOT NULL,
  created_by      int,
  create_time     timestamp NOT NULL DEFAULT now(),
  CONSTRAINT uk_sand_spatial_type_rule_pair UNIQUE (org_id, parent_type_id, child_type_id)
);

-- 0003 空间节点（增长型 → 雪花）
CREATE TABLE sand_spatial_node (
  id            bigint       NOT NULL PRIMARY KEY,   -- 雪花，接口输出字符串，永不复用
  org_id        bigint       NOT NULL,
  parent_id     bigint       NOT NULL DEFAULT 0,     -- 0 = 根
  type_id       int          NOT NULL,
  kind          varchar(16)  NOT NULL,               -- 冗余自类型，建后不可变
  code          varchar(64),                         -- 可选业务编码，NULL 不参与唯一
  name          varchar(100) NOT NULL,               -- 只存本级名称，不拼全路径
  short_name    varchar(50)  NOT NULL DEFAULT '',
  path          varchar(255) COLLATE "C" NOT NULL,   -- /祖先/…/自身/
  depth         smallint     NOT NULL,               -- 根 = 1
  sort_num      int          NOT NULL DEFAULT 0,
  status        smallint     NOT NULL DEFAULT 1,     -- 1 启用 2 停用（人工开关）
  state         varchar(16)  NOT NULL DEFAULT 'active', -- active / retired（被合并或拆分后归档）
  retire_change_id bigint,                           -- 归档它的那次变更
  remark        varchar(500) NOT NULL DEFAULT '',
  version       int          NOT NULL DEFAULT 1,
  created_by    int, updated_by int,
  create_time   timestamp    NOT NULL DEFAULT now(),
  update_time   timestamp, delete_time timestamp,
  delete_token  bigint       NOT NULL DEFAULT 0,
  CONSTRAINT uk_sand_spatial_node_name UNIQUE (org_id, parent_id, name, state, delete_token),
  CONSTRAINT uk_sand_spatial_node_code UNIQUE (org_id, code, delete_token),
  CONSTRAINT ck_sand_spatial_node_kind  CHECK (kind IN ('group','building','floor','room')),
  CONSTRAINT ck_sand_spatial_node_state CHECK (state IN ('active','retired')),
  CONSTRAINT ck_sand_spatial_node_status CHECK (status IN (1, 2)),
  CONSTRAINT ck_sand_spatial_node_depth CHECK (depth BETWEEN 1 AND 12)
);
CREATE INDEX ix_sand_spatial_node_parent ON sand_spatial_node (org_id, parent_id, sort_num, id);
CREATE INDEX ix_sand_spatial_node_path   ON sand_spatial_node (org_id, path);
CREATE INDEX ix_sand_spatial_node_kind   ON sand_spatial_node (org_id, kind, state);
-- 说明：同名唯一键含 state，是为了允许「已归档的 301」与「拆分后新建的 301」并存；
--       同一父级下多个同名归档节点的冲突，由归档时把 name 追加「#变更号」后缀解决（见 2.7）。

-- 0004 楼层扩展（1:1）
CREATE TABLE sand_spatial_floor (
  node_id       bigint      NOT NULL PRIMARY KEY,
  org_id        bigint      NOT NULL,
  parent_id     bigint      NOT NULL,                -- 冗余父节点，只为层号唯一
  floor_num     smallint    NOT NULL,                -- 可为负（地下层）
  floor_kind    varchar(16) NOT NULL DEFAULT 'standard', -- standard/refuge/equipment/transfer/other
  delete_token  bigint      NOT NULL DEFAULT 0,
  CONSTRAINT uk_sand_spatial_floor_num UNIQUE (org_id, parent_id, floor_num, delete_token),
  CONSTRAINT ck_sand_spatial_floor_kind CHECK (floor_kind IN ('standard','refuge','equipment','transfer','other'))
);

-- 0005 房间扩展（1:1，只放物理属性）
CREATE TABLE sand_spatial_room (
  node_id        bigint NOT NULL PRIMARY KEY,
  org_id         bigint NOT NULL,
  floor_node_id  bigint NOT NULL,                    -- 最近的楼层祖先，平面图查询直达
  build_area     numeric(12,2),                      -- 建筑面积 ㎡
  inner_area     numeric(12,2),                      -- 套内面积 ㎡
  usage_code     varchar(32) NOT NULL DEFAULT '',    -- 物理用途：office/shop/residence/parking/public…
  ext            jsonb,                              -- 朝向、层高等低频物理属性；禁止放任何业务/金额字段
  version        int    NOT NULL DEFAULT 1
);
CREATE INDEX ix_sand_spatial_room_floor ON sand_spatial_room (org_id, floor_node_id);
```

**房间扩展属性的原则**：高频、要筛选/统计的物理属性（面积、用途）建列；低频展示性属性进 `ext`（有 JSON Schema 校验、键白名单）；**任何带「租、价、合同、客户」含义的键在校验层直接拒绝**——这是插件边界在数据层的落地。

### 2.5 3D 锚点预留（一期不建表，只冻结契约）

**不改主表、不洗数据的三个保证**

1. **节点 id 永不变、永不复用**（合并/拆分产生新 id，旧 id 归档可查）——3D 构件只需要一个稳定的 `node_id` 可挂。
2. **3D 一律外挂新表**，`sand_spatial_node` 不为 3D 加任何列；读树接口不联查 3D（纠正 brain6 的反向依赖）。
3. 平面坐标与 3D 坐标的换算参数放在锚点表，不放平面图表。

二期新增表草案（仅示意，届时走新迁移，一期迁移链不含）：

```sql
-- 二期：sand_spatial_anchor（节点 ↔ 3D 模型/构件）
--   id bigint PK, org_id bigint, node_id bigint,
--   anchor_kind varchar(16)   -- model（整体模型）/ element（模型内构件）
--   model_ref   varchar(64)   -- 模型资源标识（由将来的模型库插件或文件记录提供）
--   element_ref varchar(128)  -- 构件 GUID（IFC GlobalId / glTF node 名），model 类为空
--   role        varchar(32)   -- default/surrounding/pipeline…
--   transform   jsonb         -- position/rotation/scale
--   UNIQUE (org_id, node_id, model_ref, element_ref, role, delete_token)
```

前端同理：平面图容器的图层机制（2.9）里预留 `layer_kind='scene3d'` 的注册位，二期加 3D 视图是加一个图层实现，不改容器契约。

### 2.6 平面图与多边形数据结构

```sql
-- 0006 楼层平面图（每楼层至多一张生效图）
CREATE TABLE sand_spatial_plan (
  id             bigint NOT NULL PRIMARY KEY,
  org_id         bigint NOT NULL,
  floor_node_id  bigint NOT NULL,
  file_id        bigint NOT NULL,                    -- 宿主文件记录 id（不存 URL）
  view_width     int    NOT NULL,                    -- 坐标系宽（建图时取底图像素宽，之后固定）
  view_height    int    NOT NULL,
  meter_per_unit numeric(12,6),                      -- 比例尺：每坐标单位多少米，可空
  revision       int    NOT NULL DEFAULT 1,          -- 拓扑版本：增/删/合并/拆分图形时 +1
  created_by     int, updated_by int,
  create_time    timestamp NOT NULL DEFAULT now(),
  update_time    timestamp, delete_time timestamp,
  delete_token   bigint NOT NULL DEFAULT 0,
  CONSTRAINT uk_sand_spatial_plan_floor UNIQUE (org_id, floor_node_id, delete_token),
  CONSTRAINT ck_sand_spatial_plan_size CHECK (view_width > 0 AND view_height > 0)
);

-- 0007 房间多边形
CREATE TABLE sand_spatial_shape (
  id            bigint NOT NULL PRIMARY KEY,
  org_id        bigint NOT NULL,
  plan_id       bigint NOT NULL,
  node_id       bigint,                              -- 绑定的 room 节点；NULL = 已画未绑定
  points        jsonb  NOT NULL,                     -- [[x,y],…] 整数坐标，顺时针，首尾不重复
  min_x int NOT NULL, min_y int NOT NULL, max_x int NOT NULL, max_y int NOT NULL, -- 包围盒
  label_x int NOT NULL, label_y int NOT NULL,        -- 标签锚点（默认可视中心）
  area_value    numeric(16,2) NOT NULL,              -- 坐标系面积（鞋带公式），用于守恒校验
  state         varchar(16) NOT NULL DEFAULT 'active', -- active / retired
  version       int    NOT NULL DEFAULT 1,           -- 单图形乐观锁
  created_by    int, updated_by int,
  create_time   timestamp NOT NULL DEFAULT now(),
  update_time   timestamp, delete_time timestamp,
  delete_token  bigint NOT NULL DEFAULT 0,
  CONSTRAINT uk_sand_spatial_shape_node UNIQUE (org_id, node_id, delete_token), -- 一个房间至多一个图形
  CONSTRAINT ck_sand_spatial_shape_state CHECK (state IN ('active','retired'))
);
CREATE INDEX ix_sand_spatial_shape_plan ON sand_spatial_shape (org_id, plan_id, state);

-- 0008 结构变更记录（合并/拆分的不可变账）
CREATE TABLE sand_spatial_change (
  id             bigint NOT NULL PRIMARY KEY,
  org_id         bigint NOT NULL,
  floor_node_id  bigint NOT NULL,
  plan_id        bigint,
  kind           varchar(16) NOT NULL,               -- merge / split
  request_key    varchar(64) NOT NULL,               -- 客户端幂等键
  snapshot       jsonb  NOT NULL,                    -- 变更前后节点名、面积、points 快照
  created_by     int    NOT NULL,
  create_time    timestamp NOT NULL DEFAULT now(),
  CONSTRAINT uk_sand_spatial_change_key UNIQUE (org_id, request_key),
  CONSTRAINT ck_sand_spatial_change_kind CHECK (kind IN ('merge','split'))
);

-- 0009 节点血缘（旧 → 新）
CREATE TABLE sand_spatial_lineage (
  id            bigint NOT NULL PRIMARY KEY,
  org_id        bigint NOT NULL,
  change_id     bigint NOT NULL,
  from_node_id  bigint NOT NULL,
  to_node_id    bigint NOT NULL,
  CONSTRAINT uk_sand_spatial_lineage_pair UNIQUE (org_id, change_id, from_node_id, to_node_id)
);
CREATE INDEX ix_sand_spatial_lineage_from ON sand_spatial_lineage (org_id, from_node_id);
CREATE INDEX ix_sand_spatial_lineage_to   ON sand_spatial_lineage (org_id, to_node_id);
```

**几何约定**

- **不用 PostGIS / MySQL 空间类型**（不在双库交集内）。几何存 JSON 整数坐标 + 包围盒列，所有几何判断在应用层。
- 坐标系 = 建图时底图的像素尺寸（`view_width × view_height`），之后**固定不变**。前端 SVG `viewBox="0 0 view_width view_height"`，底图 `<image>` 铺满。
- **换底图**：新图宽高比与坐标系偏差 ≤1% 才允许直接替换（只改 `file_id`，图形不动）；否则必须走「重新校准」流程（一期可先只做拒绝 + 提示，校准二期做）。
- 单图形限制：简单多边形（无自交、无洞）、3–200 个顶点、全部落在坐标系内。一期一房一形；跨区域房间（多块）二期放宽唯一键即可，属兼容变更。
- **服务端只做校验，不做几何运算**：合并的并集、拆分的切割由前端算好提交（前端几何库需进宿主前端依赖白名单），服务端校验不变量：
  1. 每个结果图形是合法简单多边形且在界内；
  2. 与同一平面图其他 `active` 图形**不重叠**（包围盒预筛 → 线段相交 + 点在多边形内判定，纯 PHP、O(n·m)，单层几百个房间无压力）；
  3. 拆分：结果面积之和与原图形面积相差 ≤2%，且结果包围盒不超出原包围盒；
  4. 合并：结果包围盒覆盖所有来源包围盒，面积 ≥ 来源面积之和 × 98%（允许吞并墙体缝隙，上限为来源包围盒并集面积）。

**底图上传（复用 1.x 上传，不造轮子）**

1. 前端调宿主上传接口（含分片）拿到文件记录 id；
2. `POST .../floors/{id}/plan` 只提交 `file_id`；服务端经插件 SDK 读文件元数据校验：属于当前组织/当前会话可见、类型白名单 `png/jpeg/webp`、尺寸上限；**SVG 底图一期不收**（SVG 可带脚本，XSS 面，除非宿主上传链路已做消毒——待确认项 Q3）；宽高由服务端读取，不信客户端；
3. 经清单「文件使用登记」扩展点登记占用，防止宿主文件清理误删；换图/删图时解除登记；
4. 展示时由宿主文件服务出签名临时地址，平面图表里不存 URL。

### 2.7 合并 / 拆分：身份策略、事务边界、并发

**身份策略（本设计最关键的一个决定）：合并、拆分一律「新发 id + 旧节点归档」，不存在幸存 id。**

- 合并 A+B → 新建节点 C；A、B 置 `state='retired'`（**不是删除**，永久可按 id 读到名称、面积、当时的图形快照），其图形同步 `retired`；写血缘 A→C、B→C。
- 拆分 A → 新建 A1、A2…；A 归档；写血缘 A→A1、A→A2。
- 归档节点名称追加后缀（如 `301#变更号后6位`）让出同名位，原名留在 `sand_spatial_change.snapshot`。
- 归档节点：不出现在默认树和平面图里，不可再编辑/绑定/作为新合同标的，但详情接口永远可读（供历史合同展示）。
- 理由：外部插件（OA 的历史合同）引用的是「当时那个房间」。如果让 A 的 id 继续代表合并后的大房间，三年前「A 室 50㎡」的合同会被静默改写成指向「120㎡ 的大房间」。新发 id 让历史引用自然冻结。

**单次合并/拆分的事务（一个数据库事务内，顺序固定）**

1. 按 `(org_id, request_key)` 查 `sand_spatial_change`：已存在则直接返回原结果（幂等重放）；
2. 锁平面图行（悲观行锁，经仓储方言层）→ 比对客户端带来的 `base_revision`，不等返回 409；
3. 按 id 升序锁来源节点行，校验：同组织、同一楼层、`kind='room'`、`state='active'`、`delete_token=0`；
4. 调用**变更参与方**的预检（2.8 节，OA 在此否决「有在租/未来合同的房间」）——任何一方否决即整体回滚并返回阻断原因；
5. 几何不变量校验（2.6）；
6. 写入：新节点 + 房间扩展 + 新图形；旧节点/旧图形归档；`change` + `lineage`；`plan.revision + 1`；
7. 调用变更参与方的**事务内落账**（OA 在此归档旧房间资产、生成新房间资产）；
8. 同事务写出事件（经内核事件出口，供通知、搜索等非关键订阅方异步消费）；
9. 提交。事务内不做文件 IO、不调外部服务；死锁有限重试 ≤3 次。

**并发防冲突（三层）**

| 层 | 机制 | 管什么 |
| --- | --- | --- |
| 平面图行悲观锁 | 所有图形写操作（新建/改顶点/删/合并/拆分）先锁 `sand_spatial_plan` 行 | 让「不重叠」校验串行化；锁面只到一个楼层，不是 brain6 的整组织 |
| `plan.revision` | 拓扑类操作（新建、删除、合并、拆分）必须带 `base_revision` | 两人同时改同一层的房间结构，后到者 409 并提示刷新 |
| `shape.version` / `node.version` | 改顶点、改属性带 `version` | 同一图形/节点的并发编辑；改顶点**不**推进 `plan.revision`，避免两人分别微调不同房间互相打断 |

树侧并发：建子节点锁父节点行 + 唯一键兜底；删除锁本节点后查子节点；**不再锁组织**。移动子树（一期只开放给管理员、且 `room` 不许跨楼层移动）：锁新旧父节点 + 子树根，同事务批量改子孙 `path/depth` 与 `sand_spatial_room.floor_node_id`。

**停用与删除规则**

- 停用父节点：不级联改子节点 `status`，但读侧统一用「祖先链全启用才算可用」口径（查询时取祖先 `status`，一处实现，消除 brain6 两处口径不一）。
- 删除：有未删子节点禁删；有 `active` 图形先解绑/删图形；再过守卫（2.8）。删除是软删，id 不复用。

### 2.8 对外契约（给 `sand-oa` 等业务插件）

业务插件**不直接查 `sand_spatial_*` 表**，只走下面的 PHP 契约（随 `sand-spatial` 包提供，`SandSpatial\Contract\` 命名空间，语义化版本，冻结后才交他人开发）：

| 契约 | 方向 | 用途 |
| --- | --- | --- |
| `SpatialQuery`：`findNode(orgId, nodeId)`、`findNodes(orgId, ids)`、`listRoomsOfFloor(orgId, floorNodeId)`、`ancestors(orgId, nodeId)`、`lineage(orgId, nodeId)` | 业务 → 空间 | 只读；返回只读 DTO（含 `state`、路径名称、面积）；归档节点也能读 |
| `SpatialLock::lockActiveNode(orgId, nodeId)` | 业务 → 空间 | 在**调用方当前事务内**锁住节点行并断言 `active` 未删；业务插件绑定资产/新增标的前必调，堵住「这边在绑定、那边在删除/合并」的竞态 |
| `NodeGuard`：`checkDelete(orgId, nodeIds)`、`checkRestructure(orgId, kind, nodeIds)` → 阻断原因清单 | 空间 → 业务 | 删除/合并/拆分前的同步否决；返回 `{node_id, code, message, ref}`，空间插件原样展示 |
| `ChangeParticipant::onRestructured(orgId, changeDto)` | 空间 → 业务 | 合并/拆分事务内同步落账；抛异常即整体回滚 |
| 事件 `sand_spatial.node.deleted`、`sand_spatial.room.merged`、`sand_spatial.room.split`、`sand_spatial.plan.changed` | 空间 → 任意订阅方 | 提交后异步通知，载荷只含 id 与变更号，订阅方回查 |

**注册方式**：业务插件在自己的 `manifest.json` 里声明实现类，宿主构建期收集生成注册表（不扫目录、不运行期反射）。「插件自定义扩展点能否经清单声明并由构建期收集」在已读的契约文档里**没有明文**——内核已定扩展位是固定清单——这是**待确认项 Q2**；若内核不支持，退路是 `sand-spatial` 自己在清单里用 `requires` 的反向信息 + 内核事件出口的同步订阅实现，或向内核提一个通用「插件间守卫」扩展位。

**同库前提**：`ChangeParticipant` 事务内落账要求两个插件用**同一条数据库连接**。若某部署给插件配了独立命名连接，则退化为「预检否决 + 提交后事件 + 对账任务」，一致性变弱——安装闸应在 `sand-oa` 清单里声明「须与 `sand-spatial` 同连接」。

### 2.9 REST API（前缀 `/api/admin/v1/plugin/sand-spatial`）

通用约定：v1 信封；id 一律字符串；`org_id` **不出现在任何入参**；写接口带 `version` 或 `base_revision`，冲突 409；破坏性操作前端二次确认；合并/拆分/批量建带 `Idempotency-Key`。

| 方法 | 路径 | 权限码 | 说明 |
| --- | --- | --- | --- |
| GET | `/node-types` | `sand_spatial:node_type:read` | 类型 + 规则 |
| POST/PUT/DELETE | `/node-types[/{id}]` | `sand_spatial:node_type:write` | 类型维护；`kind` 建后不可改 |
| PUT | `/node-types/rules` | `sand_spatial:node_type:write` | 整体保存父子规则 |
| POST | `/node-types/preset` | `sand_spatial:node_type:write` | 套用预置模板（空组织时可用） |
| GET | `/nodes?parent_id=&cursor=` | `sand_spatial:node:read` | **懒加载**直接子级（带 `child_count`），游标分页，不提供整树接口 |
| GET | `/nodes/search?keyword=&kind=&under=` | `sand_spatial:node:read` | 子树内搜索，返回带祖先面包屑 |
| GET | `/nodes/{id}` | `sand_spatial:node:read` | 详情 + 祖先链 + 扩展属性；归档节点可读 |
| POST | `/nodes` | `sand_spatial:node:create` | 新建（校验类型规则） |
| POST | `/nodes/batch-preview`、`/nodes/batch` | `sand_spatial:node:create` | 批量初始化：试算 → 确认（幂等键） |
| PUT | `/nodes/{id}` | `sand_spatial:node:update` | 改名称/排序/启停/扩展属性；不许改父级、类型 |
| POST | `/nodes/{id}/move` | `sand_spatial:node:move` | 受控移动子树 |
| DELETE | `/nodes/{id}` | `sand_spatial:node:delete` | 软删；过守卫，阻断时返回原因清单 |
| GET | `/nodes/{id}/lineage` | `sand_spatial:node:read` | 合并/拆分血缘（前后各一层或全链） |
| GET | `/floors/{floor_id}/plan` | `sand_spatial:plan:read` | 平面图 + 全部 `active` 图形 + 房间基础信息（一次取回） |
| POST | `/floors/{floor_id}/plan` | `sand_spatial:plan:write` | 建图/换底图（`file_id`） |
| DELETE | `/plans/{plan_id}` | `sand_spatial:plan:write` | 删图（须先无 `active` 图形） |
| POST | `/plans/{plan_id}/shapes` | `sand_spatial:shape:write` | 新画图形，可同时「绑定已有房间」或「顺带新建房间节点」 |
| PUT | `/shapes/{id}` | `sand_spatial:shape:write` | 改顶点/标签点（`version`） |
| PUT | `/shapes/{id}/binding` | `sand_spatial:shape:write` | 绑定/解绑房间 |
| DELETE | `/shapes/{id}` | `sand_spatial:shape:write` | 删图形（不删房间节点） |
| POST | `/plans/{plan_id}/merge` | `sand_spatial:room:restructure` | 入参：`base_revision`、来源 `node_ids`、新房间属性、结果 `points` |
| POST | `/plans/{plan_id}/split` | `sand_spatial:room:restructure` | 入参：`base_revision`、来源 `node_id`、结果数组（各自属性 + `points`） |
| POST | `/plans/{plan_id}/restructure-check` | `sand_spatial:room:restructure` | 只跑守卫预检，先告诉用户「能不能合/拆、被什么挡住」 |

错误码域 `sand_spatial.*`（登记进 `x-error-codes`）：`node_has_children`、`node_blocked`（带阻断清单）、`type_rule_violation`、`plan_revision_conflict`、`shape_overlap`、`shape_invalid`、`area_not_conserved`、`node_retired`、`version_conflict`。

### 2.10 前端渲染容器契约（React 19 + Semi Design）

`sand-spatial` 的 `web/` 导出三个公共组件，业务插件构建期直接引用（靠 `requires` 保证存在）：

- `SpatialTreeSelect`：懒加载节点选择器（可限定 `kind`、是否可选归档）。
- `FloorPlanCanvas`：**只读/编辑两用的平面图画布**（下表）。
- `FloorPlanWorkbench`：空间插件自己的编辑页外壳（左树 + 中画布 + 右抽屉），带图层切换。

```ts
interface FloorPlanCanvasProps {
  floor_node_id: string
  mode: 'view' | 'edit'                       // edit 仅 sand-spatial 自身页面使用
  overlay?: PlanOverlay                       // 业务图层：配色 + 图例 + 抽屉
  selected_node_id?: string
  on_select?: (room: PlanRoom | null) => void
  toolbar_extra?: React.ReactNode             // 工具条右侧插槽
}
interface PlanRoom { node_id: string; shape_id: string; name: string; build_area: string | null; usage_code: string }

interface PlanOverlay {
  key: string                                 // 如 'sand-oa.lease'
  title: string                               // 图层名：租赁状态
  permission: string                          // 无此权限码则图层不出现
  load_status: (floor_node_id: string, signal: AbortSignal) => Promise<Record<string, RoomStatus>> // key = node_id
  legend: LegendItem[]
  render_drawer?: (room: PlanRoom, status: RoomStatus | undefined) => React.ReactNode // 侧边抽屉内容插槽
  render_tooltip?: (room: PlanRoom, status: RoomStatus | undefined) => React.ReactNode
}
interface RoomStatus { code: string; label: string; tone: StatusTone; badge?: string }
interface LegendItem { code: string; label: string; tone: StatusTone }
type StatusTone = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'tertiary' // 映射 Semi 语义色变量
```

契约要点：

1. **配色只传语义色调 `tone`，不传色值**——容器内部映射到 Semi 的语义色变量，暗色模式与主题自动跟随，业务插件不能自带调色板。无状态的房间用 `neutral`。
2. **抽屉是插槽**：容器负责 Semi `SideSheet` 的开合、标题（房间名 + 路径面包屑）和空间基础信息区；业务内容由 `render_drawer` 返回，业务插件自己在里面发请求。
3. **状态与几何分开取**：几何走空间接口，状态走业务插件自己的接口（`load_status`），两者按 `node_id` 在前端合并——空间插件永远不知道「租赁」是什么。
4. **两种接入方式**：
   - 业务插件自己的页面里直接放 `<FloorPlanCanvas overlay={…} />`（OA 的「租赁平面图」页就这么做）；
   - 在空间工作台里以图层出现：业务插件清单 `frontend` 段声明图层入口模块，宿主构建期生成图层注册表，`FloorPlanWorkbench` 顶部用 Semi `Select`/`RadioGroup` 切换。未装任何业务插件时只有「空间」默认图层。
5. `edit` 模式的工具：选择、画多边形（顶点吸附到已有顶点/边、网格吸附）、改顶点、合并（多选相邻房间 → 预览并集）、拆分（画切割线 → 预览两块）、绑定房间。未保存改动离开有确认；409 时提示「他人已修改，刷新后重做」。
6. 画布是纯 SVG（一层楼几百个多边形足够）；缩放平移自行实现或用白名单内依赖；`dangerouslySetInnerHTML` 不用。
7. 预留 `layer_kind`：`plan2d`（本期）/`scene3d`（二期），注册表结构一期就带这个字段。

### 2.11 `sand-spatial` 清单（示意，字段名以内核 manifest schema 为准）

```json
{
  "app": "sand-spatial",
  "version": "1.0.0",
  "kernel_api_min": "1.0.0",
  "kernel_api_max": "1.x",
  "databases": ["pgsql", "mysql"],
  "requires": {},
  "migrations": { "dir": "migrations", "namespace": "sand-spatial" },
  "frontend": { "entry": "web/index.ts", "route_prefix": "/spatial" },
  "extensions": {
    "menus": [
      { "key": "spatial.workbench", "title": "空间与平面图", "path": "/spatial/workbench", "permission": "sand_spatial:node:read" },
      { "key": "spatial.node_type", "title": "层级配置", "path": "/spatial/node-types", "permission": "sand_spatial:node_type:read" }
    ],
    "file_usage": [{ "source": "sand_spatial_plan.file_id" }],
    "schedules": [{ "code": "sand_spatial.path_audit", "handler": "SandSpatial\\Task\\PathAuditTask" }],
    "search_sources": [{ "code": "sand_spatial.node", "permission": "sand_spatial:node:read" }],
    "disable_check": { "handler": "SandSpatial\\Lifecycle\\DisableCheck" }
  }
}
```

生命周期：安装 = 验签 → 安装闸 → 迁移 0001–00NN → 扩展点注册；卸载默认**保留数据**；停用前检查：有已启用且 `requires` 本插件的插件时拒绝停用。

=== RUN COMPLETE ===
