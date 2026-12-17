#!/usr/bin/env bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"

SRV_DIR="/Users/code/htdocs/shenghai/sh-demo/sandadmin/server"
PHP_BIN=$(command -v php || echo "/opt/homebrew/bin/php")

# 1. 搜索非 vendor 文件里的 2206
NON_VENDOR_HITS=$(grep -rn --exclude-dir=vendor --exclude-dir=runtime --exclude-dir=.git --exclude-dir=node_modules '2206' "$SRV_DIR" 2>/dev/null || true)

# 2. 搜索 vendor 里的 2206（仅作定位参考，不改 vendor）
VENDOR_HITS=$(grep -rn '2206' "$SRV_DIR/vendor" 2>/dev/null | head -n 20 || true)

# 3. 替换非 vendor 匹配文件里的 2206 -> 2216，并做 php -l 语法校验
CHANGED_FILES=()
if [ -n "$NON_VENDOR_HITS" ]; then
  while IFS= read -r f; do
    [ -f "$f" ] || continue
    python3 -c '
import sys
p = sys.argv[1]
s = open(p, "r", encoding="utf-8", errors="ignore").read()
ns = s.replace("2206", "2216")
if ns != s:
    open(p, "w", encoding="utf-8").write(ns)
' "$f"
    CHANGED_FILES+=("$f")
    if [[ "$f" == *.php ]]; then
      "$PHP_BIN" -l "$f" >> lint.log 2>&1 || true
    fi
  done < <(printf '%s\n' "$NON_VENDOR_HITS" | cut -d: -f1 | sort -u)
fi

AFTER_HITS=$(grep -rn --exclude-dir=vendor --exclude-dir=runtime --exclude-dir=.git --exclude-dir=node_modules '2206' "$SRV_DIR" 2>/dev/null || true)

{
  echo "# sh-demo 2206 端口定位与替换结果"
  echo ""
  echo "## 修改前非 vendor 命中"
  echo '```'
  echo "${NON_VENDOR_HITS:-无}"
  echo '```'
  echo ""
  echo "## 已改为 2216 的文件"
  if [ "${#CHANGED_FILES[@]}" -gt 0 ]; then
    printf '%s\n' "${CHANGED_FILES[@]/#/- }"
  else
    echo "- 无（未在非 vendor 文件中发现 2206）"
  fi
  echo ""
  echo "## 修改后非 vendor 残留 2206"
  echo '```'
  echo "${AFTER_HITS:-无}"
  echo '```'
  echo ""
  echo "## vendor 中 2206 参考（仅定位，未改）"
  echo '```'
  echo "${VENDOR_HITS:-无}"
  echo '```'
  if [ -f lint.log ]; then
    echo ""
    echo "## PHP 语法校验"
    echo '```'
    cat lint.log
    echo '```'
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
