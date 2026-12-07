数据位置：Devin 本地可计量数据在 `~/.local/share/devin/cli/sessions.db` 的 `message_nodes.chat_message.metadata`（`metrics` 与 `generation_model`）；`~/Library/Application Support/Devin/User/acp-messages/*.db` 是 Devin.app 会话缓存，未找到可可靠汇总的按模型 token 表。
分模型：可以；`generation_model` 记录实际生成模型，主代理、Fusion 配角和子代理用量都归到实际模型；同一 `message_id` 的 DAG 复制行已去重，本轮复核跨 session 重复为 0、冲突为 0。
指定区间合计（2026-11-29 至 2026-12-06，含起止日；顺序为 输入/输出/缓存读/缓存写）：claude-fable-5-2-high 10466/156291/11898525/475794；claude-fable-5-2-medium 9240/206080/10207341/1321569；claude-opus-5-5-medium 51020/125534/13911635/679940；compactor 342899/27425/0/0；gpt-6-2-astra-high 435/81690/6061265/783422；swe-2-1-high 124749581/9263064/1719274624/0；swe-2-1-low 24712/434/8064/0；swe-2-1-medium 100444/3926/84064/0。
拿不到：Antigravity(agy) 只有配额剩余比例，拿不到本地 token 明细；ChatGPT CLI 拿不到（本机未发现 chatgpt/openai/codex 命令；`~/.codex` 里只有线程级累计 `tokens_used`，没有可拆到日期×模型的记录）；不估不编。

## TSV

快照是在脚本运行时刻取得的；Devin 会话继续运行会继续写入本地库。

```tsv
date	source	model	input_tokens	output_tokens	cache_read_tokens	cache_write_tokens
2026-11-29	devin-local	claude-fable-5-2-high	10466	156291	11898525	475794
2026-11-29	devin-local	compactor	342899	27425	0	0
2026-11-29	devin-local	swe-2-1-high	27895403	2945180	583380896	0
2026-11-30	devin-local	swe-2-1-high	53371442	3090894	578871712	0
2026-12-01	devin-local	claude-fable-5-2-medium	212	1253	70612	15263
2026-12-01	devin-local	claude-opus-5-5-medium	11124	22366	1395933	121576
2026-12-01	devin-local	gpt-6-2-astra-high	21	6944	158348	30285
2026-12-01	devin-local	swe-2-1-high	11215407	1194328	176208320	0
2026-12-01	devin-local	swe-2-1-low	24712	434	8064	0
2026-12-01	devin-local	swe-2-1-medium	100444	3926	84064	0
2026-12-02	devin-local	claude-fable-5-2-medium	9028	204827	10136729	1306306
2026-12-02	devin-local	claude-opus-5-5-medium	39896	103168	12515702	558364
2026-12-02	devin-local	gpt-6-2-astra-high	414	74746	5902917	753137
2026-12-02	devin-local	swe-2-1-high	29385297	1624604	303284256	0
2026-12-06	devin-local	swe-2-1-high	2882032	408058	77529440	0
-	antigravity(agy)	无记录	NA	NA	NA	NA
-	chatgpt-cli	无记录	NA	NA	NA	NA
```

## tokens.sh 用法

```bash
~/agent-work/assistant/tokens.sh <开始日期YYYY-MM-DD> <结束日期YYYY-MM-DD>
# 例：
~/agent-work/assistant/tokens.sh 2026-11-29 2026-12-06
```

输出列：`date source model input_tokens output_tokens cache_read_tokens cache_write_tokens`。日期按本机时区；`input_tokens` 是不含缓存读的输入，`cache_write_tokens` 取 Devin 字段 `cache_creation_tokens`；`NA` 表示无记录，不代表 0。

## 只读核查依据

- `devin --help` 无 usage/token 子命令；`devin list` 也只有会话列表输出格式选项。
- Devin CLI 日志 `~/.local/share/devin/cli/logs/` 只看到模型解析记录，没有 token 明细；`~/agent-work/assistant/*/run.log` 只看到额度耗尽提示，没有按模型 token 字段。
- Devin 本地库口径复核：`generation_model` 在目标区间带 metrics 的去重 generation 中无缺失；2026-12-06 样本全部满足 `input_tokens + cache_read_tokens = context_input_tokens`。
- Devin.app 的 acp 缓存中命中的 token 字符串位于工具调用文本，不是结构化用量表；其中还有云端会话缓存，不能当成本地模型 token 底账。
- Antigravity：`agy` 存在且有 `agy usage`，但输出的是 weekly/5h 剩余比例；`~/Library/Application Support/Antigravity`、`~/.cache/antigravity` 未找到按日期×模型的结构化 token 记录。
- ChatGPT CLI：`chatgpt`、`openai`、`codex` 均不在 PATH；`~/.codex` 存在，目标周没有 rollout sessions 文件，`logs_2.sqlite` 未检出 token 字段，`state_5.sqlite` 只有线程级累计 `tokens_used`（且含历史累计），不能拆成日期×模型，所以没有把它当作可用记录。
- `compactor` 是 Devin 库中内部压缩生成使用的 `generation_model` 取值，不是用户手选模型；因有实际 token metrics，所以单独保留。
- 扫描统计：`devin scan: sessions=136 candidate_rows=83297 generation_messages=20806 duplicate_rows_skipped=21760 conflict_message_ids=0`。
- 命名检查：`notes` 无 FAIL；`terms` 报 7 处 `created_at`，全部是 Devin 私有 SQLite 已发布 schema 的只读列名，按规范中契约/存量字段优先原则不能改名；本脚本没有新增业务表、字段或接口名。

=== RUN COMPLETE ===
