# Mac Clash Verge vs Pixel 8 Pro FlClash 分流只读核对

核对时间：2026-12-20 19:24 PST  
任务边界：严格只读；未修改、写入、重载 Mac 或手机任何配置；未重启代理、VPN 或应用。

## 一句话结论

这次核对中出现了一个关键并发变化：**手机在检查过程中从 760 条规则的旧配置变成了 780 条规则的新配置；本任务没有写入手机，变化只能来自本任务之外的并发操作或 FlClash 自身/其他工具的更新流程。**

- **旧快照（约 19:08–19:15）**：手机确实没有把 Google Play / Google 支付域名送进 ISP；`payments.google.com`、`play.googleapis.com`、`pay.google.com` 会命中 `DOMAIN-KEYWORD,google,狗狗加速.com`，再进入自动机场节点。当时手机自动组落香港，而 Mac 同一兜底组落美国。这是当时配置里最可疑的支付网络差异。
- **新快照（约 19:20–19:23）**：手机已经新增并生效了 Google Play / Google 支付专用规则；上述支付域名以及 Play Store 进程现在都直接走 `Claude专线 -> Decodo-ISP-1`。因此，**按最后一次成功读取到的当前配置，手机端不再存在“支付域名走普通机场节点”的问题**。
- 所以根因要按老板复现时间分段判断：如果币种不对发生在旧配置生效期间，代理差异是合理嫌疑；如果发生在 19:20 后新配置生效期间，代理配置已经不是首要嫌疑，应优先查 Google Play 账号区服、Google Payments 家庭地址/付款资料、支付方式账单地址和账号长期地区信号。
- Mac 也不是“全都走 ISP”的正确基准：普通浏览器口径下 Mac 的 ChatGPT/OpenAI/Stripe 仍走 `🔥ChatGPT`，当前落台湾；只是 Mac 的 Google 支付兜底当前恰好落美国。

---

## 1. 采集范围与设备状态

### Mac Clash Verge

已只读核对：

- `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js`
- `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge.yaml`
- Mihomo 运行态 Unix socket API：`/proxies`、`/configs`、`/rules`、`/connections`

Mac 生效配置在核对期间保持：

- SHA-256：`28c2261af2ea9bc2a2717b320d63a53f2b3c45c77c14cba98a2e9870cb07a9cc`
- 大小：80,201 字节
- mtime：2026-12-20 19:00:25
- 规则数：726；策略组数：10；代理节点数：88
- 运行态模式：`rule`；TUN 启用；运行态 API 规则数也是 726

### Pixel 8 Pro FlClash

设备 `39271FDJG002M7` 在大部分核对时间内 USB 在线且已授权；约 19:24 后设备从 `adb devices` 中消失，最后无法再做一次连接快照复核。此前已成功读取实时配置和运行态。

已只读核对：

- `content://com.follow.clash.files/document/%2Fdata%2Fdata%2Fcom.follow.clash%2Ffiles%2Fconfig.yaml`
- `content://com.follow.clash.files/document/%2Fdata%2Fdata%2Fcom.follow.clash%2Ffiles%2Fprofiles%2F388962935340273664.yaml`
- `content://com.follow.clash.files/document/%2Fdata%2Fdata%2Fcom.follow.clash%2Ffiles%2Fprofiles%2F388965472965496832.yaml`
- FilesProvider 目录枚举
- 手机本机 Mihomo API `127.0.0.1:9097`：`/proxies`、`/configs`、`/rules`、`/connections`
- Android VPN 状态

核对时 Android VPN 状态：

- `always_on_vpn_app=com.follow.clash`
- `always_on_vpn_lockdown=1`
- 系统证据显示 `VPN CONNECTED`，`bypassable=false`

`files/profiles/` 下只有两个 YAML profile：`388962935340273664.yaml` 与 `388965472965496832.yaml`，另有 `providers/` 目录。

---

## 2. 关键时间线：手机配置在核对期间被外部更新

| 时间点 | 手机配置状态 | 证据 |
|---|---|---|
| 约 19:08–19:15，旧快照 | 95,000 字节；SHA-256 `c6a85a8d8af8f7d2849ac98089ba651e0e4a82b82634cac91624111fa26d2add`；760 条规则 | `files/config.yaml`、两个 profile、本机留存 `generated/flclash_brightdata_noleak.deploy.yaml` 四者哈希完全一致；运行态 API 也是 760 条规则 |
| 19:09–19:20 之间 | 配置发生变化并重新加载 | 本任务只读，未写入；后续运行态规则数从 760 变为 780，规则命中计数也清零重计 |
| 约 19:20–19:23，新快照 | 97,000 字节；SHA-256 `3c4c20e6eb0a19ddf0f82067a442b902b5febebafe07288ad4751222a8a8d2f7`；780 条规则 | `files/config.yaml` 与两个 profile 哈希一致；运行态 API 也是 780 条规则 |
| 约 19:24 后 | 手机从 ADB 离线 | 无法再做最后一次活跃连接复核；不影响已经成功读取的上述快照事实 |

新手机配置相对旧 760 规则快照**只新增了 20 条规则**，没有删除旧规则：

10 条 UDP 防泄漏规则：

```text
AND,((NETWORK,UDP),(PROCESS-NAME,com.android.vending)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,play.google.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,play.googleapis.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,play-fe.googleapis.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,playatoms-pa.googleapis.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,android.clients.google.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,payments.google.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,pay.google.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,paymentsweb-pa.googleapis.com)),REJECT
AND,((NETWORK,UDP),(DOMAIN-SUFFIX,billing-pa.googleapis.com)),REJECT
```

10 条支付/ Play 链路进 ISP 规则：

```text
PROCESS-NAME,com.android.vending,Claude专线
DOMAIN-SUFFIX,play.google.com,Claude专线
DOMAIN-SUFFIX,play.googleapis.com,Claude专线
DOMAIN-SUFFIX,play-fe.googleapis.com,Claude专线
DOMAIN-SUFFIX,playatoms-pa.googleapis.com,Claude专线
DOMAIN-SUFFIX,android.clients.google.com,Claude专线
DOMAIN-SUFFIX,payments.google.com,Claude专线
DOMAIN-SUFFIX,pay.google.com,Claude专线
DOMAIN-SUFFIX,paymentsweb-pa.googleapis.com,Claude专线
DOMAIN-SUFFIX,billing-pa.googleapis.com,Claude专线
```

这组新增内容正是针对 Google Play / 支付链路的精准修复方向，但**不是本任务执行的**；具体由谁或哪个流程写入，仅凭只读证据无法确定。

---

## 3. 最后一次成功读取时的策略组选择

时间敏感：`url-test` / 自动选择类之后可能变化。

| 策略组 | Mac Clash Verge 当前选择 | Pixel 新快照当前选择 | 差异说明 |
|---|---|---|---|
| `Claude专线` | `Decodo-ISP-1` | `Decodo-ISP-1` | 一致 |
| `Decodo-ISP-1` | HTTP 代理，凭据已脱敏，`udp=false`，`dialer-proxy=ISP前置` | 同左 | 配置口径一致 |
| `ISP前置` | `🇺🇸11美国西集群-全网优化(hy2)` | `🇺🇸12美国旧金山-专线(AnyTLS)` | 都是美国前置，但不是同一条 |
| `狗狗加速.com` | `🇺🇸11美国西集群-全网优化(M)` | `♻️自动选择` | Mac 直接落美国；手机兜底仍进入自动组 |
| `♻️自动选择` | `🇸🇬24新加坡-专线(AnyTLS)` | `🇭🇰3香港-专线(AnyTLS)` | 手机自动组最后读数为香港 3；旧快照曾读为香港 2 |
| `🔥ChatGPT` | `4台湾-专线(AnyTLS)` | 自动最优 hy2 节点 | Mac 当前落台湾；手机 OpenAI 域名因更靠前的 ISP 规则不再由该组决定 |
| `AnyTLS` | `🇺🇸12美国旧金山-专线(AnyTLS)` | 自动最优 AnyTLS 节点 | 不一致 |
| `hy2` | `🇩🇪16德国-电信/联通(hy2)` | 自动最优 hy2 节点 | 不一致 |
| `专线` | `🇦🇺19澳洲-专线(AnyTLS)` | `🇺🇸11美国西集群-专线(AnyTLS)` | 不一致 |
| `M` | `🇲🇾35马来西亚-移动/联通(M)` | `🇰🇷8韩国集群-全网优化(M)` | 不一致 |

`Claude专线 -> Decodo-ISP-1` 的 transport 会先经 `ISP前置` 连接静态 ISP 代理；目标网站出口仍是静态 ISP 侧出口。两端 `ISP前置` 当前都是美国节点。

---

## 4. ChatGPT / OpenAI / Auth0 域名命中对比

按普通 TCP 域名连接、且不带桌面/Android 进程名时，按**手机新快照**计算：

| 域名 | Mac 命中规则与出口 | Pixel 新快照命中规则与出口 | 判断 |
|---|---|---|---|
| `chatgpt.com` | 第 154 条 `DOMAIN-SUFFIX,chatgpt.com,🔥ChatGPT`；当前 `🔥ChatGPT` 落 `4台湾-专线(AnyTLS)` | 第 70 条 `DOMAIN-SUFFIX,chatgpt.com,Claude专线`；出口 `Decodo-ISP-1` | 手机走 ISP |
| `openai.com` | 第 155 条 `DOMAIN-SUFFIX,openai.com,🔥ChatGPT`；当前落台湾 | 第 69 条 `DOMAIN-SUFFIX,openai.com,Claude专线`；出口 `Decodo-ISP-1` | 手机走 ISP |
| `oaistatic.com` | 第 193 条 `DOMAIN-SUFFIX,oaistatic.com,🔥ChatGPT`；当前落台湾 | 第 72 条 `DOMAIN-SUFFIX,oaistatic.com,Claude专线`；出口 `Decodo-ISP-1` | 手机走 ISP |
| `oaiusercontent.com` | 第 194 条 `DOMAIN-SUFFIX,oaiusercontent.com,🔥ChatGPT`；当前落台湾 | 第 71 条 `DOMAIN-SUFFIX,oaiusercontent.com,Claude专线`；出口 `Decodo-ISP-1` | 手机走 ISP |
| `auth0.com` | 第 180 条 `DOMAIN-SUFFIX,auth0.com,🔥ChatGPT`；当前落台湾 | 第 84 条 `DOMAIN-SUFFIX,auth0.com,Claude专线`；出口 `Decodo-ISP-1` | 手机走 ISP |

进程维度补充：

- Mac 第 29 条是 `PROCESS-NAME,ChatGPT,Claude专线`，只匹配进程名严格等于 `ChatGPT` 的进程。
- Mac 运行态实际观察到 `ChatGPT Dot` 进程访问 `ws.chatgpt.com` 时没有命中这条精确进程规则，而是命中域名规则走 `🔥ChatGPT -> 4台湾-专线(AnyTLS)`。
- Mac 上 `Codex` / `Codex (Aperitif)` 访问 `chatgpt.com` / `openai.com` 会因第 26–27 条专门规则直接走 `Decodo-ISP-1`。
- Pixel 新快照第 50 条 `PROCESS-NAME,com.openai.chatgpt,Claude专线` 覆盖官方 Android ChatGPT 应用的全部连接。
- 即使不看 Android 进程名，Pixel 第 69–72 条也已把 OpenAI/ChatGPT 域名兜底进 `Claude专线`。

**结论：手机端 ChatGPT/OpenAI/Auth0 主域名不是根因；它们已经走静态 ISP。Mac 浏览器或非精确匹配进程反而可能走台湾机场节点。**

---

## 5. 支付相关域名命中对比

### Stripe

按手机新快照：

| 域名 | Mac 命中规则与出口 | Pixel 命中规则与出口 | 判断 |
|---|---|---|---|
| `stripe.com` | 第 198 条 `DOMAIN-SUFFIX,stripe.com,🔥ChatGPT`；当前落台湾 | 第 87 条 `DOMAIN-SUFFIX,stripe.com,Claude专线`；出口 `Decodo-ISP-1` | 手机走 ISP |
| `checkout.stripe.com` | 同上，第 198 条，当前落台湾 | 同上，第 87 条，走 `Decodo-ISP-1` | 手机走 ISP |

如果支付页面是在 Mac 的 ChatGPT 桌面进程严格名为 `ChatGPT` 内发起，则会先命中第 29 条进程规则走 `Claude专线`；但普通浏览器、以及实际观察到的 `ChatGPT Dot` 这类非精确进程名，不会命中该进程规则。

### Google / Play 支付：手机新快照

| 域名 | Mac 命中规则与出口 | Pixel 新快照命中规则与出口 | 判断 |
|---|---|---|---|
| `payments.google.com` | 第 348 条 `DOMAIN-KEYWORD,google,狗狗加速.com`；当前 `狗狗加速.com` 落 `🇺🇸11美国西集群-全网优化(M)` | 第 59 条 `DOMAIN-SUFFIX,payments.google.com,Claude专线`；出口 `Decodo-ISP-1` | **手机已修为 ISP** |
| `play.googleapis.com` | 第 348 条同规则；当前落美国 | 第 55 条 `DOMAIN-SUFFIX,play.googleapis.com,Claude专线`；出口 `Decodo-ISP-1` | **手机已修为 ISP** |
| `pay.google.com` | 第 348 条同规则；当前落美国 | 第 60 条 `DOMAIN-SUFFIX,pay.google.com,Claude专线`；出口 `Decodo-ISP-1` | **手机已修为 ISP** |

同时，手机新快照第 53 条 `PROCESS-NAME,com.android.vending,Claude专线` 已把 Play Store 进程整体送入 ISP；第 54–62 条还覆盖 `play.google.com`、`play-fe.googleapis.com`、`playatoms-pa.googleapis.com`、`android.clients.google.com`、`paymentsweb-pa.googleapis.com`、`billing-pa.googleapis.com`。

### Google / Play 支付：手机旧快照

旧快照中上述专用规则尚不存在，当时命中关系是：

| 域名 | Mac 旧/当前一致行为 | Pixel 旧快照行为 | 当时差异 |
|---|---|---|---|
| `payments.google.com` | 第 348 条 `DOMAIN-KEYWORD,google,狗狗加速.com`；当前落美国 | 第 382 条同规则；当时 `狗狗加速.com -> ♻️自动选择 -> 🇭🇰2香港-专线(AnyTLS)` | 手机走自动机场/香港 |
| `play.googleapis.com` | 同上 | 同上 | 手机走自动机场/香港 |
| `pay.google.com` | 同上 | 同上 | 手机走自动机场/香港 |

旧快照运行态还显示：

- `PROCESS-NAME,com.openai.chatgpt,Claude专线` 当时已有 76 次命中，说明官方 ChatGPT App 自身流量确实进过 ISP。
- `DOMAIN-KEYWORD,google,狗狗加速.com` 当时已有 1588 次命中，说明大量 Google 服务流量确实走兜底机场组。
- 当前活跃的 `com.google.android.gms` 等 Google 服务连接当时也显示链路为机场节点 / 自动组 / `狗狗加速.com`，不是 `Claude专线`。
- 未观察到正在进行的支付域名连接，所以无法回放老板实际支付那一刻的出口节点；以上是基于规则顺序和当时选中节点的确定性推断。

---

## 6. 关键词全集提取摘要

按用户指定关键词 `chatgpt/openai/oaistatic/oaiusercontent/auth0/stripe/google/play/payments/apple/claude/anthropic/ISP/Decodo` 对两端全部规则做同口径扫描。`play` 会 incidental 命中 `playstation*` 等无关订阅规则；`ISP` 按大写精确匹配，避免把 `whispersystems` 这类词误判为 ISP。关键词之间会重叠，分类计数不能相加。

按手机新快照：

| 项目 | Mac | Pixel |
|---|---:|---:|
| 命中任一指定关键词的规则 | 129 | 174 |
| 两端完全相同的关键词相关规则 | 118 | 118 |
| 本端独有的关键词相关规则 | 11 | 56 |
| Apple 相关命中 | 14 | 14 |
| Google / Play / payments 相关命中 | 23 | 42 |
| Claude / Anthropic 相关命中 | 43 | 78 |
| OpenAI / ChatGPT 相关系列命中 | 67 | 71 |

结构含义：

- 绝大多数订阅自带规则两端相同；Pixel 多出来的核心内容集中在 Android 进程规则、OpenAI/Stripe/Auth0 支撑域名、UDP 防泄漏，以及最后新增的 Google Play / 支付域名 ISP 规则。
- `playstation*` 相关规则两端相同，与 Google Play 支付无关。
- Apple 相关规则两端同为 14 条且内容相同；其中一部分 Apple 服务走 `狗狗加速.com`，另一部分系统/更新类域名走 `DIRECT`。这不是本次 ChatGPT 支付差异核心。
- `claude.ai/anthropic.com` 在两端前段都已进 `Claude专线`；后段订阅中再次出现到 `🔥ChatGPT` 的同名规则因顺序靠后而不会先生效。
- 手机旧快照中没有 Google 支付专用 ISP 规则；手机新快照已经补齐。Mac 至今仍没有这些专用规则，Google 支付域名在 Mac 上仍走 `狗狗加速.com` 兜底。

---

## 7. 规则数量、前置规则、策略组与节点差异

### 总量与共同性（按手机新快照）

| 项目 | Mac | Pixel |
|---|---:|---:|
| 规则总数 | 726 | 780 |
| 两端共同规则 | 711 | 711 |
| 本端独有规则 | 15 | 69 |
| 代理节点数 | 88 | 84 |
| 共同节点名 | 82 | 82 |
| 策略组数 | 10 | 10 |

### Pixel 相对 Mac 多出的关键前置规则

1. Android 防泄漏 / 进程规则：
   - `PROCESS-NAME,com.openai.chatgpt,Claude专线`
   - `PROCESS-NAME,com.anthropic.claude,Claude专线`
   - `PROCESS-NAME,com.google.android.apps.bard,Claude专线`
   - 新快照增加 `PROCESS-NAME,com.android.vending,Claude专线`
   - 多个 Android 浏览器、AI 应用和 Play/支付域名的 UDP REJECT

2. OpenAI / ChatGPT 支撑域名直接进 `Claude专线`：
   - `openai.com`
   - `chatgpt.com`
   - `oaiusercontent.com`
   - `oaistatic.com`
   - `auth0.com`
   - `stripe.com`
   - `openai` 关键字
   - 以及 arkose、livekit、statsig、intercom、azureedge 等支撑域名

3. 新快照新增 Play / 支付链路直接进 `Claude专线`：
   - `play.google.com`
   - `play.googleapis.com`
   - `play-fe.googleapis.com`
   - `playatoms-pa.googleapis.com`
   - `android.clients.google.com`
   - `payments.google.com`
   - `pay.google.com`
   - `paymentsweb-pa.googleapis.com`
   - `billing-pa.googleapis.com`

### Mac 相对 Pixel 多出的关键规则

Mac 主要是桌面进程导向：

- `PROCESS-NAME,ChatGPT,Claude专线`
- `PROCESS-NAME,Claude,Claude专线`
- `PROCESS-NAME,Gemini,Claude专线`
- `PROCESS-NAME,agy,Claude专线`
- `PROCESS-NAME-REGEX,^[Cc]odex([ ].*)?$` 与 `chatgpt.com` / `openai.com` 的 AND 规则直连 `Decodo-ISP-1`

这些对 Android 不适用。

### 兜底顺序

两端最后结构一致：

1. 私有/局域网/保留地址 `DIRECT`
2. `GEOIP,CN,DIRECT`
3. 最后 `MATCH,狗狗加速.com`

所以未命中前面规则的境外流量最终都会进入 `狗狗加速.com`。差异仍是策略组当前选择：

- Mac：`狗狗加速.com` 当前直接选中美国 M 节点。
- Pixel：`狗狗加速.com` 当前仍选中 `♻️自动选择`，自动组最后读数落香港 3。

但在手机新快照中，列明的 Google Play / 支付域名已经在更前面被 ISP 规则截获，不再到达这个兜底链。

### 策略组名称与首项

两端 10 个策略组名称完全一致：

`Claude专线`、`ISP前置`、`狗狗加速.com`、`♻️自动选择`、`🔯故障转移`、`hy2`、`🔥ChatGPT`、`AnyTLS`、`专线`、`M`

首项差异重点：

- `Claude专线` 两端首项且唯一成员都是 `Decodo-ISP-1`。
- `ISP前置`：
  - Mac 首项 `🇺🇸11美国西集群-全网优化(hy2)`
  - Pixel 首项 `🇺🇸12美国旧金山-专线(AnyTLS)`
- `狗狗加速.com` 两端首项都是 `♻️自动选择`，但 Mac 当前手工选择不是首项，而是美国 M 节点；Pixel 当前仍选中首项 `♻️自动选择`。

---

## 8. 根因判定

### A. 如果老板币种不对发生在旧快照期间

配置层面最可疑的原因是：

1. Google Play / Google 支付域名当时没有专门 ISP 规则；
2. 它们命中 `DOMAIN-KEYWORD,google,狗狗加速.com`；
3. Pixel 的 `狗狗加速.com` 当时进入 `♻️自动选择`，自动组落香港且会变化；
4. Mac 同一兜底组当时固定落美国；
5. Android 应用内购通常涉及 Play services / Play Store，不完全等同于 ChatGPT App 自己的网络进程，因此不能依赖 `PROCESS-NAME,com.openai.chatgpt,Claude专线` 覆盖支付链路。

这能解释“电脑与手机的网络地区信号不一致”。

### B. 如果老板币种不对发生在 19:20 后新快照生效期间

代理配置已经不是首要嫌疑。最后成功读取到的手机配置显示：

- ChatGPT/OpenAI/Auth0/Stripe 走 `Claude专线 -> Decodo-ISP-1`
- Play Store 进程走 `Claude专线`
- `payments.google.com`、`pay.google.com`、`play.googleapis.com` 以及更多 Play 结算域名走 `Claude专线`

此时应优先检查：

- Google Play 账号国家/地区
- Google Payments 家庭地址 / 付款资料国家地区
- 支付方式账单地址
- 账号历史消费地区和长期设备/SIM/Google 账号信号
- 是否使用了另一个 Google 账号或另一个 ChatGPT 账号
- 支付页面/应用缓存的早前地区状态

本次任务严格限定为代理配置只读核对，未读取也不能核验老板 Google 账号资料。

### C. 不是根因：手机 ChatGPT/OpenAI 主域名没走 ISP

这一点被证据否定。无论旧快照还是新快照，手机官方 ChatGPT App 进程和 OpenAI 主域名都已进入 `Claude专线`。

### D. 需要注意：Mac 并不是一个“全都走 ISP”的正确基准

Mac 普通域名口径下，`chatgpt.com/openai.com/oaistatic.com/oaiusercontent.com/auth0.com/stripe.com` 都走 `🔥ChatGPT`，而 `🔥ChatGPT` 当前落台湾。只有特定进程（如 Codex、严格名为 `ChatGPT` 的进程）才稳定进 ISP。实际运行态还看到 `ChatGPT Dot` 没命中精确进程规则而走台湾。因此不能用“Mac 配置全部正确”作为前提，只能说 Mac 当前 Google 支付兜底恰好落美国。

---

## 9. 最小修改建议（仅建议，未执行）

1. **先确认 19:09–19:20 之间是谁/什么流程更新了手机配置。** 这很重要：如果是另一个并发修复任务产生的 780 条规则，应避免本任务或后续任务把旧 760 规则文件回写回去。
2. 如果确认新快照是预期修复，**保留现状**，让老板重新复现一次支付页；不要再做额外代理改动。
3. 如果重新复现仍币种不对，优先核对 Google Play 账号国家/地区、Google Payments 家庭地址/付款资料和支付方式账单地址；这超出代理配置本身。
4. 如果以后订阅更新把新增 20 条规则冲掉，应在正式生成/部署流程中把这些规则做成持久覆盖，而不是手工临时补丁。
5. 如需让 Mac 浏览器也严格复刻“ChatGPT/Stripe 全走静态 ISP”，Mac `Script.js` 也应补上 Pixel 已有的 OpenAI/Auth0/Stripe 域名规则；否则 Mac 与手机仍会存在反向差异。
6. 不建议把 `DOMAIN-KEYWORD,google` 整体改到 `Claude专线`：范围太大，会把大量 Google 服务流量都送进静态 ISP，增加风控、稳定性和流量成本风险。

---

## 凭据与卫生说明

- 本文件不包含代理用户名、密码、token、订阅 URL 或密钥明文；涉及凭据处均已脱敏。
- 本次未创建临时脚本或临时工作文件。
- 排查初期终端摘要曾出现代理用户名标识类字段（未出现密码或订阅 URL）；云端对话记录无法由 Agent 删除，建议将该标识视为已暴露并评估是否轮换代理凭证。

=== RUN COMPLETE ===
