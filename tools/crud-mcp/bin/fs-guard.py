#!/usr/bin/env python3
"""跨平台路径与链接安全守卫辅助脚本（SandAdmin CRUD MCP）。

用法：
  python3 tools/crud-mcp/bin/fs-guard.py check --root <repo_root> --path <rel_path> [--allow <p1,p2>] [--published <m1,m2>]
  python3 tools/crud-mcp/bin/fs-guard.py batch --root <repo_root> --paths <p1,p2,...> [--allow <p1,p2>] [--published <m1,m2>]

退出码：
  0: 全部安全校验通过
  2: 安全校验拒绝（stdout 输出 JSON 错误码与详情）
  1: 参数或运行错误
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
from pathlib import Path
from typing import Dict, List, Optional, Tuple

FORBIDDEN_PREFIXES = (
    "vendor/",
    "server/vendor/",
    "node_modules/",
    ".git/",
    "tools/",
    ".agents/",
)
FORBIDDEN_EXACT = {
    ".env",
    "agents.md",
    "composer.json",
    "composer.lock",
    "server/composer.json",
    "server/composer.lock",
}
CTRL_RE = re.compile(r"[\x00-\x1f\x7f]")
WIN_DRIVE_RE = re.compile(r"^[A-Za-z]:")


def fail(code: str, message: str, context: Optional[Dict[str, object]] = None) -> int:
    payload = {"ok": False, "code": code, "message": message, "context": context or {}}
    print(json.dumps(payload, ensure_ascii=False))
    return 2


def normalize_relative(raw_path: str) -> Tuple[Optional[str], Optional[Tuple[str, str]]]:
    if not raw_path or not raw_path.strip():
        return None, ("SECURITY_PATH_DENIED", "路径不能为空")
    if CTRL_RE.search(raw_path):
        return None, ("SECURITY_PATH_DENIED", "路径包含非法控制字符")

    unified = raw_path.replace("\\", "/")
    if unified.startswith("/") or WIN_DRIVE_RE.match(unified):
        return None, ("SECURITY_PATH_DENIED", "禁止使用绝对路径")

    parts = unified.split("/")
    for part in parts:
        if part in ("", "."):
            return None, ("SECURITY_PATH_DENIED", "路径包含非法空段或当前目录段")
        if part == "..":
            return None, ("SECURITY_PATH_DENIED", "禁止包含上级目录穿越段 (..)")

    return "/".join(parts), None


def is_forbidden_plugin(relative: str) -> bool:
    lower = relative.lower()
    if not lower.startswith("server/plugin/"):
        return False
    rest = lower[len("server/plugin/"):]
    if rest in ("", "readme.md"):
        return True
    return not rest.startswith("sandadmin/")


def is_forbidden_path(relative: str) -> bool:
    lower = relative.lower()
    if lower in FORBIDDEN_EXACT:
        return True
    for prefix in FORBIDDEN_PREFIXES:
        if lower == prefix.rstrip("/") or lower.startswith(prefix):
            return True
    for seg in lower.split("/"):
        if seg == ".env" or seg.startswith(".env.") or seg in ("vendor", ".git"):
            return True
    return False


def check_one(
    repo_root: str,
    raw_path: str,
    allow_set: Optional[set[str]],
    published_lower: set[str],
) -> Optional[Tuple[str, str, Dict[str, object]]]:
    relative, err = normalize_relative(raw_path)
    if err is not None or relative is None:
        code, msg = err or ("SECURITY_PATH_DENIED", "路径非法")
        return code, msg, {"path": raw_path}

    if relative.lower() in published_lower:
        return "TX_MIGRATION_IMMUTABLE", "禁止修改或删除已发布迁移文件", {"path": relative}

    if is_forbidden_plugin(relative):
        return "TX_PLUGIN_CHANGE_DENIED", "禁止修改非宿主插件目录文件", {"path": relative}

    if is_forbidden_path(relative):
        return "SECURITY_PATH_DENIED", "目标路径命中安全禁止名单", {"path": relative}

    if allow_set is not None and relative not in allow_set:
        return "SECURITY_WHITELIST_DENIED", "目标路径不在逐文件写入白名单内", {"path": relative}

    current = repo_root
    for segment in relative.split("/"):
        if os.path.isdir(current):
            try:
                entries = os.listdir(current)
            except OSError:
                entries = []
            seg_lower = segment.lower()
            for entry in entries:
                if entry != segment and entry.lower() == seg_lower:
                    return (
                        "SECURITY_CASE_COLLISION",
                        "目录中存在仅大小写不同的碰撞文件或目录",
                        {"path": relative, "existing": entry, "requested": segment},
                    )

        candidate = os.path.join(current, segment)
        if os.path.islink(candidate):
            return "SECURITY_SYMLINK_ESCAPE", "路径链路包含符号链接", {"path": relative, "link": candidate}

        if os.path.exists(candidate):
            resolved = os.path.realpath(candidate)
            root_norm = os.path.realpath(repo_root)
            if resolved != root_norm and not resolved.startswith(root_norm + os.sep):
                return (
                    "SECURITY_SYMLINK_ESCAPE",
                    "解析后的真实路径逃逸出可信仓库根目录",
                    {"path": relative, "resolved": resolved},
                )
        current = candidate

    if os.path.isfile(current):
        st = os.lstat(current)
        if st.st_nlink > 1:
            return (
                "SECURITY_HARDLINK_DENIED",
                "检测到硬链接文件，禁止写入或覆盖",
                {"path": relative, "nlink": st.st_nlink},
            )

    return None


def parse_csv(raw: Optional[str]) -> List[str]:
    if not raw:
        return []
    return [item.strip() for item in raw.split(",") if item.strip()]


def main() -> int:
    parser = argparse.ArgumentParser(description="SandAdmin CRUD MCP 路径与链接安全守卫")
    sub = parser.add_subparsers(dest="cmd", required=True)

    p_check = sub.add_parser("check")
    p_check.add_argument("--root", required=True)
    p_check.add_argument("--path", required=True)
    p_check.add_argument("--allow")
    p_check.add_argument("--published")

    p_batch = sub.add_parser("batch")
    p_batch.add_argument("--root", required=True)
    p_batch.add_argument("--paths", required=True)
    p_batch.add_argument("--allow")
    p_batch.add_argument("--published")

    args = parser.parse_args()
    root_real = os.path.realpath(args.root)
    if not os.path.isdir(root_real):
        return fail("INVALID_ARGUMENT", "可信仓库根目录不存在", {"root": args.root})

    allow_list = parse_csv(args.allow) if args.allow is not None else None
    allow_set: Optional[set[str]] = None
    if allow_list is not None:
        allow_set = set()
        for item in allow_list:
            norm, err = normalize_relative(item)
            if err is not None or norm is None:
                return fail(err[0], err[1], {"path": item})
            allow_set.add(norm)

    published_lower = {p.replace("\\", "/").lstrip("/").lower() for p in parse_csv(args.published)}

    paths = [args.path] if args.cmd == "check" else parse_csv(args.paths)

    seen_lower: Dict[str, str] = {}
    checked: List[str] = []
    for raw in paths:
        norm, err = normalize_relative(raw)
        if err is not None or norm is None:
            return fail(err[0], err[1], {"path": raw})
        low = norm.lower()
        if low in seen_lower and seen_lower[low] != norm:
            return fail(
                "SECURITY_CASE_COLLISION",
                "写入集合内部存在大小写碰撞路径",
                {"first": seen_lower[low], "second": norm},
            )
        seen_lower[low] = norm

        problem = check_one(root_real, norm, allow_set, published_lower)
        if problem is not None:
            return fail(problem[0], problem[1], problem[2])
        checked.append(str(Path(root_real) / norm))

    print(json.dumps({"ok": True, "resolved": checked}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
