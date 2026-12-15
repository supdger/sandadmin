#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
{
  echo "# Weekly Token Ledger (2026-12-07 to 2026-12-14)"
  echo ""
  echo '```tsv'
  ~/agent-work/assistant/tokens.sh 2026-12-07 2026-12-14
  echo '```'
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
