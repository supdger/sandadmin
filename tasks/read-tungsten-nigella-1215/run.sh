#!/bin/bash
set -u
python3 - <<'PY' > RESULT.md 2>&1
import os, sqlite3, json

db_path = os.path.expanduser("~/.local/share/devin/cli/sessions.db")
conn = sqlite3.connect(f"file:{db_path}?mode=ro", uri=True, timeout=15)
conn.row_factory = sqlite3.Row
cur = conn.cursor()

print("# tungsten-nigella 对话记录\n")
rows = cur.execute(
    "SELECT row_id, node_id, created_at, chat_message FROM message_nodes WHERE session_id = ? ORDER BY row_id ASC",
    ("tungsten-nigella",),
).fetchall()
print(f"Total nodes: {len(rows)}\n")

for r in rows:
    raw = r["chat_message"]
    if not raw:
        continue
    if isinstance(raw, bytes):
        raw = raw.decode("utf-8", errors="replace")
    try:
        msg = json.loads(raw)
    except Exception:
        continue
    role = msg.get("role") or msg.get("type") or ""
    if str(role).lower() not in ("user", "assistant"):
        continue
    content = msg.get("content", "")
    texts = []
    if isinstance(content, str):
        texts.append(content)
    elif isinstance(content, list):
        for item in content:
            if isinstance(item, dict) and item.get("type") in ("text", "input_text", "output_text"):
                t = item.get("text", "")
                if t:
                    texts.append(t)
            elif isinstance(item, str):
                texts.append(item)
    joined = "\n".join(texts).strip()
    if not joined:
        continue
    # Skip the initial system prompt-file instruction if huge, keep user follow-ups & assistant replies
    print(f"## [{role}] (row {r['row_id']})\n{joined[:3500]}\n")

print("=== RUN COMPLETE ===")
PY
