#!/bin/bash
set -u
python3 - <<'PY' > RESULT.md 2>&1
import os, sqlite3, json, time

db_path = os.path.expanduser("~/.local/share/devin/cli/sessions.db")
print("# Mac 本机最新 Devin Local 对话提取\n")
if not os.path.exists(db_path):
    print("sessions.db not found")
    raise SystemExit(0)

conn = sqlite3.connect(f"file:{db_path}?mode=ro", uri=True, timeout=15)
conn.row_factory = sqlite3.Row
cur = conn.cursor()

tables = [r[0] for r in cur.execute("SELECT name FROM sqlite_master WHERE type='table'").fetchall()]
print("Tables:", ", ".join(tables), "\n")
for t in tables:
    cols = [r[1] for r in cur.execute(f"PRAGMA table_info({t})").fetchall()]
    print(f"- {t}: {', '.join(cols)}")
print("\n---\n")

# Try common session/message table schemas
sess_tbl = next((t for t in tables if t in ("sessions", "session")), None)
msg_tbl = next((t for t in tables if t in ("messages", "session_messages", "events", "turns")), None)

if sess_tbl:
    scols = [r[1] for r in cur.execute(f"PRAGMA table_info({sess_tbl})").fetchall()]
    order_col = next((c for c in ("updated_at", "last_activity_at", "modified_at", "created_at", "rowid") if c in scols), "rowid")
    rows = cur.execute(f"SELECT * FROM {sess_tbl} ORDER BY {order_col} DESC LIMIT 10").fetchall()
    print("## 最近 10 个本地会话\n")
    sess_ids = []
    id_col = next((c for c in ("id", "session_id", "uuid") if c in scols), scols[0])
    for r in rows:
        d = dict(r)
        sid = d.get(id_col)
        sess_ids.append(sid)
        summary = {k: (str(v)[:120] if v is not None else None) for k, v in d.items() if k in (id_col, "title", "name", "cwd", "model", "created_at", "updated_at", "status")}
        print("-", json.dumps(summary, ensure_ascii=False))
    print("\n---\n")

    if msg_tbl and sess_ids:
        mcols = [r[1] for r in cur.execute(f"PRAGMA table_info({msg_tbl})").fetchall()]
        fk_col = next((c for c in ("session_id", "session_uuid", "sid") if c in mcols), None)
        m_order = next((c for c in ("id", "seq", "created_at", "timestamp", "rowid") if c in mcols), "rowid")
        if fk_col:
            for sid in sess_ids[:3]:
                print(f"## 会话 {sid} 文本消息\n")
                mrows = cur.execute(f"SELECT * FROM {msg_tbl} WHERE {fk_col} = ? ORDER BY {m_order} ASC LIMIT 120", (sid,)).fetchall()
                print(f"总条数(前120): {len(mrows)}\n")
                for mr in mrows:
                    md = dict(mr)
                    role = md.get("role") or md.get("type") or md.get("sender") or ""
                    # extract text from content / payload / message / data
                    raw = md.get("content") or md.get("text") or md.get("message") or md.get("payload") or md.get("data") or ""
                    txt = ""
                    if isinstance(raw, bytes):
                        raw = raw.decode("utf-8", errors="replace")
                    if isinstance(raw, str):
                        s = raw.strip()
                        if s.startswith("{") or s.startswith("["):
                            try:
                                obj = json.loads(s)
                                if isinstance(obj, list):
                                    parts = []
                                    for item in obj:
                                        if isinstance(item, dict) and item.get("type") in ("text", "input_text", "output_text"):
                                            parts.append(str(item.get("text", "")))
                                        elif isinstance(item, str):
                                            parts.append(item)
                                    txt = "\n".join(p for p in parts if p)
                                elif isinstance(obj, dict):
                                    txt = str(obj.get("text") or obj.get("content") or obj.get("message") or "")
                            except Exception:
                                txt = s
                        else:
                            txt = s
                    if txt and len(txt.strip()) > 0:
                        if str(role).lower() in ("user", "assistant", "human", "model", "") or "user" in str(role).lower() or "assistant" in str(role).lower():
                            print(f"### [{role}]\n{txt[:2000]}\n")
                print("\n---\n")

print("=== RUN COMPLETE ===")
PY
