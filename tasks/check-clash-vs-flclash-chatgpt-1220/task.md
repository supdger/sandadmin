# 只读核对：Mac Clash Verge 与 Pixel 8 Pro FlClash 分流配置差异（ChatGPT / 支付域名是否走 ISP）

## 硬性约束
1. **严格只读**：严禁修改、写入、重载 Mac 或手机上的任何配置文件，不重启任何代理或应用。
2. **严禁泄露凭据**：输出的 `RESULT.md` 中不得出现任何代理用户名、密码、token、订阅 URL 或敏感密钥（涉及处一律用 `[REDACTED]` 脱敏）。
3. **不创建临时垃圾文件**；若有临时脚本，结束后务必删除。

## 检查目标
老板反馈：手机上使用 ChatGPT 支付时币种不对，怀疑手机 FlClash 配置与电脑 Clash Verge 不一致，导致 ChatGPT 或支付域名走成了普通机场节点而非静态 ISP（`Decodo-ISP-1`）。

请在本机执行以下只读比对并把清晰结论写入 `RESULT.md`：

1. **读取 Mac Clash Verge 当前实际生效配置**：
   - `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/profiles/Script.js`
   - `/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge.yaml`
   - 提取：
     - 所有涉及 `chatgpt`、`openai`、`oaistatic`、`oaiusercontent`、`auth0`、`stripe`、`google`、`play`、`payments`、`apple`、`claude`、`anthropic`、`ISP`、`Decodo` 的 `rules` 与 `proxy-groups`；
     - 查 Mihomo 运行态（`clash-verge.yaml` 或本地外部控制 API 若有）中相关策略组（如 `Claude专线` / `ISP` / `AI` / `ChatGPT` / `Proxy` 等）当前选中节点及规则顺序（特别是 `MATCH` 或兜底规则与上面规则的先后顺序）。

2. **读取 Pixel 8 Pro FlClash 配置**：
   - 先运行 `adb devices -l` 检查设备 `39271FDJG002M7` 是否在线且已授权：
     - **若在线且 `device`**：通过 `adb shell content read --uri ...` 只读拉取：
       - `content://com.follow.clash.files/document/%2Fdata%2Fdata%2Fcom.follow.clash%2Ffiles%2Fconfig.yaml`
       - `content://com.follow.clash.files/document/%2Fdata%2Fdata%2Fcom.follow.clash%2Ffiles%2Fprofiles%2F388962935340273664.yaml`
       - `content://com.follow.clash.files/document/%2Fdata%2Fdata%2Fcom.follow.clash%2Ffiles%2Fprofiles%2F388965472965496832.yaml`
       （以及列出 `files/profiles/` 下是否还有其他活跃 profile）
     - **若离线或 `unauthorized`**：明确写明「手机未连 USB/未授权，以下基于本机留存的最近一次部署文件」，读取 `/Users/supdger/agent-work/assistant/update-pixel-flclash-brightdata-1215/` 下的 `flclash_brightdata_noleak.deploy.yaml`、`flclash_brightdata_noleak.yaml`、`generate_flclash_brightdata.py`。
   - 提取与第 1 步完全同口径的 `rules`、`proxy-groups` 和节点选择顺序。

3. **逐项对比与根因定位**：
   - 明确列出 Mac Clash Verge vs Pixel FlClash 在以下 4 个维度的差异表：
     1. `chatgpt.com` / `openai.com` / `oaistatic.com` / `oaiusercontent.com` 命中了哪条规则、走哪个策略组/节点；
     2. 支付相关域名（`stripe.com`、`checkout.stripe.com`、`payments.google.com`、`play.googleapis.com`、`pay.google.com`）命中了哪条规则、走哪个策略组/节点；
     3. 手机端与电脑端的规则总数、前置规则、策略组名称与默认首节点差异；
     4. 直接给出「为什么手机上 ChatGPT 支付币种不对」的最可能根因（是 ChatGPT 域名本身没进 ISP 组、还是支付域名 `stripe`/`Google Play` 走到了非美国节点、还是手机策略组默认选到了机场节点、或是 Google Play 账号区服本身的影响），并给出最小修改建议（只给建议，不执行修改）。

## 输出要求
结果写入 `RESULT.md`，脱敏全部凭据，末尾必须单独一行输出：
=== RUN COMPLETE ===
