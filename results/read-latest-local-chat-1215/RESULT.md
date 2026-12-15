# Mac 本机最新 Devin Local 对话提取

Tables: refinery_schema_history, sessions, sqlite_sequence, prompt_history, message_nodes, rendered_commits, app_state, tool_call_state, subagent_heads, message_search, message_search_data, message_search_idx, message_search_docsize, message_search_config, live_row_times, session_window_tools 

- refinery_schema_history: version, name, applied_on, checksum
- sessions: id, working_directory, backend_type, model, agent_mode, created_at, last_activity_at, title, main_chain_id, shell_last_seen_index, cogs_json, workspace_dirs, hidden, metadata
- sqlite_sequence: name, seq
- prompt_history: id, content, timestamp, session_id, is_shell
- message_nodes: row_id, session_id, node_id, parent_node_id, chat_message, created_at, metadata
- rendered_commits: id, session_id, sequence_number, rendered_html, created_at
- app_state: key, value
- tool_call_state: session_id, tool_call_id, tool_call_json, tool_call_update_json, source_node_ids
- subagent_heads: session_id, agent_id, chain_node_id, updated_at
- message_search: content
- message_search_data: id, block
- message_search_idx: segid, term, pgno
- message_search_docsize: id, sz, origin
- message_search_config: k, v
- live_row_times: session_id, row_key, started_at
- session_window_tools: session_id, window_tools_json

---

## 最近 10 个本地会话

- {"id": "tungsten-nigella", "model": "claude-fable-5-2-medium", "created_at": "1797323373", "title": "只读调研并撰写 raw_fable.md 中文方案报告"}
- {"id": "fallacious-fernleaf", "model": "swe-2-1-high", "created_at": "1797240347", "title": "修复 PR #202 的 Composer 依赖安全审计失败并更新锁文件"}
- {"id": "neat-tune", "model": "claude-fable-5-2-medium", "created_at": "1797224424", "title": "按 audit-packet.md 要求完成独立审计并生成中文报告"}
- {"id": "blushing-geese", "model": "swe-2-1-medium", "created_at": "1796882691", "title": "确认海诺合同是否已在 Devin 或 Bot 中分析过"}
- {"id": "lightning-count", "model": "swe-2-1-high", "created_at": "1796828253", "title": "排查5小时内额度消耗数十个百分点的原因"}
- {"id": "orderly-meadowlark", "model": "swe-2-1-high", "created_at": "1796831004", "title": "切换账号后会话记录和 Bots 是否保留"}
- {"id": "empty-sherbet", "model": "swe-2-1-high", "created_at": "1796814699", "title": "修复 SandIAM 四项授权缺陷并补齐真库续签断言"}
- {"id": "hail-forest", "model": "swe-2-1-high", "created_at": "1796796232", "title": "修复 PR #189 Astra r7 冻结校验与宿主调度能力令牌缺口"}
- {"id": "loud-nylon", "model": "swe-2-1-high", "created_at": "1796817131", "title": "修复 PR #197 的 web 测试开发符号残留并验证门禁"}
- {"id": "deep-cartoon", "model": "swe-2-1-high", "created_at": "1796813488", "title": "修复 Astra 终审的三项前端阻断并完成验证与推送"}

---

=== RUN COMPLETE ===
