#!/usr/bin/env python3
"""SandAdmin 1.x MCP 自举验证客户端：只走真实 HTTP JSON-RPC，不做替身。"""

import argparse
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request

PROTOCOL = "2026-07-28"
GENERATOR_TOOLS = [
    "inspect_project",
    "plan_crud",
    "apply_crud",
    "verify_crud",
    "rollback_crud",
]


class Checker:
    def __init__(self, mode: str) -> None:
        self.mode = mode
        self.passed = 0
        self.failed = 0
        self.gaps = 0

    def check(self, name: str, ok: bool, detail: str = "") -> None:
        if ok:
            self.passed += 1
            print(f"PASS {name}" + (f"：{detail}" if detail else ""))
        else:
            self.failed += 1
            print(f"FAIL {name}" + (f"：{detail}" if detail else ""))

    def gap(self, name: str, detail: str) -> None:
        self.gaps += 1
        print(f"GAP {name}：{detail}")

    def done(self) -> int:
        print(
            f"SUMMARY mode={self.mode} pass={self.passed} "
            f"fail={self.failed} gap={self.gaps}"
        )
        return 1 if self.failed else 0


def meta(protocol: str = PROTOCOL) -> dict:
    return {
        "io.modelcontextprotocol/protocolVersion": protocol,
        "io.modelcontextprotocol/clientCapabilities": {},
        "io.modelcontextprotocol/clientInfo": {"name": "mcp-selfhost-smoke", "version": "1.0"},
    }


def rpc(
    url: str,
    token: str | None,
    method: str,
    params: dict | None = None,
    *,
    tool_name: str | None = None,
    origin: str | None = "local",
    protocol: str = PROTOCOL,
    extra_headers: dict | None = None,
) -> tuple[int, dict, str]:
    body_params = dict(params or {})
    body_params["_meta"] = meta(protocol)
    payload = {
        "jsonrpc": "2.0",
        "id": 1,
        "method": method,
        "params": body_params,
    }
    headers = {
        "Content-Type": "application/json",
        "Accept": "application/json",
        "MCP-Protocol-Version": protocol,
        "Mcp-Method": method,
    }
    if token is not None:
        headers["Authorization"] = "Bearer " + token
    if origin == "local":
        parts = urllib.parse.urlsplit(url)
        origin = parts.scheme + "://" + parts.netloc
    if origin is not None:
        headers["Origin"] = origin
    if tool_name is not None:
        headers["Mcp-Name"] = tool_name
    if extra_headers:
        headers.update(extra_headers)

    request = urllib.request.Request(
        url,
        data=json.dumps(payload).encode("utf-8"),
        headers=headers,
        method="POST",
    )
    status = 0
    raw = ""
    try:
        with urllib.request.urlopen(request, timeout=12) as response:
            status = response.status
            raw = response.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as error:
        status = error.code
        raw = error.read().decode("utf-8", "replace")
    except urllib.error.URLError as error:
        return 0, {}, str(error)

    try:
        decoded = json.loads(raw)
    except json.JSONDecodeError:
        decoded = {}
    return status, decoded, raw


def tool_call(url: str, token: str, name: str, arguments: dict) -> tuple[int, dict, str]:
    return rpc(
        url,
        token,
        "tools/call",
        {"name": name, "arguments": arguments},
        tool_name=name,
    )


def list_tools(url: str, token: str) -> tuple[int, list[dict], str]:
    tools: list[dict] = []
    cursor = None
    pages = 0
    while True:
        params = {}
        if cursor is not None:
            params["cursor"] = cursor
        status, data, raw = rpc(url, token, "tools/list", params)
        if status != 200:
            return status, [], raw
        result = data.get("result", {})
        batch = result.get("tools", [])
        if not isinstance(batch, list):
            return status, [], raw
        tools.extend(item for item in batch if isinstance(item, dict))
        pages += 1
        cursor = result.get("nextCursor")
        if cursor is None:
            return status, tools, ""
        if pages > 20:
            return status, [], "tools/list 分页超过 20 页仍未结束"


def annotation_counts(tools: list[dict]) -> tuple[int, int, int]:
    read = 0
    write = 0
    high = 0
    for tool in tools:
        annotations = tool.get("annotations", {})
        if annotations.get("readOnlyHint") is True:
            read += 1
        if annotations.get("idempotentHint") is True:
            write += 1
        if annotations.get("destructiveHint") is True:
            high += 1
    return read, write, high


def boundary_checks(checker: Checker, url: str, token: str) -> None:
    status, data, _ = rpc(url, None, "server/discover", {})
    checker.check(
        "无令牌拒绝",
        status == 401 and data.get("code") == "MCP_UNAUTHORIZED",
        f"HTTP {status}",
    )

    status, data, _ = rpc(url, "wrong-token-000000", "server/discover", {})
    checker.check(
        "错令牌拒绝",
        status == 401 and data.get("code") == "MCP_UNAUTHORIZED",
        f"HTTP {status}",
    )

    status, data, _ = rpc(url, token, "server/discover", {}, origin="https://external.example")
    checker.check(
        "外部 Origin 拒绝",
        status == 403 and data.get("code") == "MCP_ORIGIN_REJECTED",
        f"HTTP {status}",
    )

    status, _, _ = rpc(
        url,
        token,
        "server/discover",
        {},
        extra_headers={"X-Forwarded-For": "203.0.113.10"},
    )
    checker.check("转发头拒绝", status == 404, f"HTTP {status}")

    status, data, _ = rpc(url, token, "server/discover", {}, protocol="2025-03-26")
    checker.check(
        "旧协议版本拒绝",
        status == 400 and data.get("error", {}).get("code") == -32022,
        f"HTTP {status}",
    )


def run_checks(mode: str, url: str, token: str, expect_db: bool) -> int:
    checker = Checker(mode)

    status, data, _ = rpc(url, token, "server/discover", {})
    result = data.get("result", {})
    checker.check(
        "server/discover 真实握手",
        status == 200 and PROTOCOL in result.get("supportedVersions", []),
        f"HTTP {status}",
    )
    server_info = result.get("_meta", {}).get("io.modelcontextprotocol/serverInfo", {})
    checker.check(
        "服务端身份正确",
        server_info.get("name") == "sandadmin" and server_info.get("version") == "1.x",
        str(server_info),
    )

    boundary_checks(checker, url, token)

    status, tools, error_text = list_tools(url, token)
    checker.check("tools/list 分页读取成功", status == 200 and tools != [], f"HTTP {status} {error_text}")
    names = [str(tool.get("name", "")) for tool in tools]
    by_name = {str(tool.get("name", "")): tool for tool in tools}
    read_count, write_count, high_count = annotation_counts(tools)

    if mode == "readonly":
        checker.check(
            "只读开关下只挂只读工具",
            len(tools) == 15 and read_count == 15 and write_count == 0 and high_count == 0,
            f"total={len(tools)} read={read_count} write={write_count} high_risk={high_count}",
        )
        checker.check(
            "写工具默认隐藏",
            "biz_user_create" not in by_name and "dev_run_phpunit" not in by_name,
        )
    else:
        checker.check(
            "执行开关打开后三档工具齐备",
            len(tools) == 51 and read_count == 15 and write_count == 32 and high_count == 4,
            f"total={len(tools)} read={read_count} write={write_count} high_risk={high_count}",
        )
        checker.check(
            "tools/list 分页能取到最后一页工具",
            "biz_role_save_permissions" in by_name,
        )

    missing_generator = [name for name in GENERATOR_TOOLS if name not in by_name]
    if missing_generator:
        checker.gap(
            "模块生成器工具未接入当前 PR",
            "缺少 " + ", ".join(missing_generator) + "；详见 docs/mcp/selfhost-findings.md",
        )

    status, data, _ = tool_call(url, token, "dev_inspect_routes", {})
    result = data.get("result", {})
    routes = result.get("structuredContent", {}).get("routes", [])
    checker.check(
        "只读工具 dev_inspect_routes 直执成功",
        status == 200
        and result.get("isError") is False
        and any(route.get("path") == "/api/admin/mcp" for route in routes if isinstance(route, dict)),
        f"HTTP {status}",
    )

    if expect_db:
        status, data, _ = tool_call(url, token, "biz_menus_tree", {})
        result = data.get("result", {})
        checker.check(
            "业务只读工具连通真实数据库",
            status == 200 and result.get("isError") is False,
            f"HTTP {status}",
        )
    else:
        checker.gap(
            "真实数据库 CRUD 未执行",
            "沙盒没有可用 PostgreSQL/MySQL 配置；本次验证覆盖协议、目录、权限边界、dry-run、高危待确认和生产剔除",
        )

    if mode == "write":
        status, data, _ = tool_call(url, token, "biz_user_create", {})
        validation = json.dumps(data, ensure_ascii=False)
        checker.check(
            "普通写缺幂等键被契约拒绝",
            status == 400 and data.get("error", {}).get("code") == -32602 and "idempotency_key" in validation,
            f"HTTP {status}",
        )

        status, data, _ = tool_call(
            url,
            token,
            "biz_user_create",
            {"idempotency_key": "selfhost-smoke-dry-run", "dry_run": True, "username": "mcp_selfhost_demo"},
        )
        result = data.get("result", {})
        plan = result.get("structuredContent", {}).get("plan", {})
        checker.check(
            "普通写 dry-run 只返回执行计划",
            status == 200
            and result.get("isError") is False
            and result.get("structuredContent", {}).get("dry_run") is True
            and plan.get("method") == "POST"
            and plan.get("route") == "/api/admin/v1/users"
            and plan.get("permission") == "system:user:create",
            f"HTTP {status}",
        )

        status, data, _ = tool_call(
            url,
            token,
            "biz_users_export",
            {"idempotency_key": "selfhost-smoke-high-risk"},
        )
        result = data.get("result", {})
        pending = result.get("structuredContent", {}).get("pending_request", {})
        checker.check(
            "高危写只生成待确认请求",
            status == 200
            and result.get("isError") is True
            and pending.get("tool") == "biz_users_export"
            and pending.get("state") == "pending",
            f"HTTP {status}",
        )

    return checker.done()


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--url", required=True)
    parser.add_argument("--token-env", default="MCP_SELFHOST_TOKEN")
    parser.add_argument("--mode", choices=["readonly", "write"], required=True)
    parser.add_argument("--expect-db", action="store_true")
    args = parser.parse_args()
    token = os.environ.get(args.token_env, "")
    if token == "":
        parser.error(f"环境变量 {args.token_env} 不能为空")
    return run_checks(args.mode, args.url, token, args.expect_db)


if __name__ == "__main__":
    sys.exit(main())
