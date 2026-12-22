#!/bin/bash
set -u
SRC="$HOME/agent-work/assistant/42-bench-opus56-vs-neon-core-1222"
{
  echo "# Claude Opus 5.6 vs Gemini 4 Neon 核心代码盲测结果（GPT Sol 匿名评审）"
  echo ""
  echo "## 客观指标"
  echo "- **候选 X = Claude Opus 5.6**（\`claude-opus-5-6-medium\`）：耗时 173s | 882 行 | php -l 通过 | **PASS 18/18**"
  echo "- **候选 Y = Gemini 4 Neon**（\`gemini-4-neon-medium\`）：耗时 177s | 903 行 | php -l 通过 | **PASS 18/18**"
  echo "- **评审模型**：ChatGPT CLI \`gpt-6.2-sol\`（high reasoning，盲审）"
  echo ""
  echo "## GPT（Sol）匿名盲审报告"
  if [ -s "$SRC/judge_report.md" ]; then
    cat "$SRC/judge_report.md"
  else
    echo "(judge_report.md 为空，tail log_judge.txt 如下)"
    tail -n 60 "$SRC/log_judge.txt" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
