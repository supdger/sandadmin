#!/usr/bin/env python3
"""升级验收专用一次性发号 witness；只服务临时回环 HTTPS，不进发布包。"""

import argparse
import json
import re
import ssl
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path


class WitnessState:
    def __init__(self, config):
        self.lock = threading.Lock()
        self.domain_key = config["domain_key"]
        self.deployment_key = config["deployment_key"]
        self.allocation_mode = config["allocation_mode"]
        self.range_start = int(config["range_start"])
        self.range_end = int(config["range_end"])
        self.target = config["target"]
        self.generation = 1
        self.state = "active"
        self.nodes = {
            node: {"confirmed": None, "reserved": None, "pending": None, "sealed": {}}
            for node in range(self.range_start, self.range_end + 1)
        }

    @staticmethod
    def integer(value):
        if isinstance(value, str) and re.fullmatch(r"\d+", value):
            return int(value)
        raise ValueError("integer")

    def target_matches(self, target):
        return target == self.target

    def domain_payload(self):
        return {
            "domain_key": self.domain_key,
            "generation": str(self.generation),
            "state": self.state,
            "target": self.target,
            "deployments": {
                self.deployment_key: {
                    "allocation_mode": self.allocation_mode,
                    "range_start": str(self.range_start),
                    "range_end": str(self.range_end),
                }
            },
        }

    @staticmethod
    def expire_pending(node):
        pending = node["pending"]
        if pending is not None and time.monotonic_ns() // 1_000_000 > pending["deadline_mono_ms"]:
            node["reserved"] = node["confirmed"]
            node["pending"] = None

    def node_payload(self, node_id):
        with self.lock:
            node = self.nodes.get(node_id)
            if node is None:
                raise KeyError(node_id)
            self.expire_pending(node)
            pending = node["pending"]
            return {
                "node_id": str(node_id),
                "generation": str(self.generation),
                "state": self.state,
                "target": self.target,
                "deployment_key": self.deployment_key,
                "allocation_mode": self.allocation_mode,
                "confirmed_until_ms": None if node["confirmed"] is None else str(node["confirmed"]),
                "reserved_until_ms": None if node["reserved"] is None else str(node["reserved"]),
                "pending": None if pending is None else {
                    "operation_id": pending["operation_id"],
                    "new_until_ms": str(pending["new_until_ms"]),
                    "deadline_mono_ms": str(pending["deadline_mono_ms"]),
                },
            }

    def reserve(self, node_id, body):
        operation_id = body.get("operation_id", "")
        generation = self.integer(body.get("generation"))
        expected_raw = body.get("expected_until_ms")
        expected = None if expected_raw is None else self.integer(expected_raw)
        new_until = self.integer(body.get("new_until_ms"))
        target = body.get("target")
        if not isinstance(target, dict) or not re.fullmatch(r"[0-9a-f]{32}", operation_id):
            raise ValueError("shape")
        with self.lock:
            if self.state != "active":
                return 423, {"error": "frozen"}
            if generation != self.generation or not self.target_matches(target) or self.integer(body.get("node_id")) != node_id:
                return 409, {"error": "binding"}
            node = self.nodes.get(node_id)
            if node is None:
                return 409, {"error": "node"}
            self.expire_pending(node)
            prior = node["sealed"].get(operation_id)
            if prior == new_until:
                return 200, self.operation_echo(body, generation)
            pending = node["pending"]
            if pending and pending["operation_id"] == operation_id and pending["new_until_ms"] == new_until:
                return 200, self.operation_echo(body, generation)
            if pending or node["confirmed"] != expected or node["reserved"] != expected or new_until <= (expected or 0):
                return 409, {"error": "conflict"}
            node["reserved"] = new_until
            node["pending"] = {
                "operation_id": operation_id,
                "new_until_ms": new_until,
                "deadline_mono_ms": time.monotonic_ns() // 1_000_000 + 2000,
            }
            return 200, self.operation_echo(body, generation)

    def seal(self, node_id, body):
        operation_id = body.get("operation_id", "")
        generation = self.integer(body.get("generation"))
        new_until = self.integer(body.get("new_until_ms"))
        target = body.get("target")
        if not isinstance(target, dict) or not re.fullmatch(r"[0-9a-f]{32}", operation_id):
            raise ValueError("shape")
        with self.lock:
            if self.state != "active":
                return 423, {"error": "frozen"}
            if generation != self.generation or not self.target_matches(target) or self.integer(body.get("node_id")) != node_id:
                return 409, {"error": "binding"}
            node = self.nodes.get(node_id)
            if node is None:
                return 409, {"error": "node"}
            self.expire_pending(node)
            pending = node["pending"]
            if not pending or pending["operation_id"] != operation_id or pending["new_until_ms"] != new_until:
                if node["sealed"].get(operation_id) == new_until:
                    return 200, self.operation_echo(body, generation)
                return 409, {"error": "conflict"}
            node["confirmed"] = node["reserved"]
            node["pending"] = None
            node["sealed"][operation_id] = new_until
            return 200, self.operation_echo(body, generation)

    def operation_echo(self, body, generation):
        return {
            "operation_id": body["operation_id"],
            "new_until_ms": body["new_until_ms"],
            "generation": str(generation),
            "target": self.target,
        }


class WitnessHandler(BaseHTTPRequestHandler):
    server_version = "SandVerifyWitness/1.0"
    protocol_version = "HTTP/1.1"

    def setup(self):
        self.request.settimeout(2)
        self.request.do_handshake()
        super().setup()

    def log_message(self, fmt, *args):
        return

    def send_json(self, status, payload):
        body = json.dumps(payload, separators=(",", ":")).encode()
        self.send_response(status)
        self.send_header("content-type", "application/json")
        self.send_header("content-length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def route(self, method):
        prefix = "/v1/idgen/domains/" + self.server.state.domain_key
        if not self.path.startswith(prefix):
            self.send_json(404, {"error": "not_found"})
            return
        suffix = self.path[len(prefix):]
        state = self.server.state
        try:
            if method == "GET" and suffix == "":
                self.send_json(200, state.domain_payload())
                return
            match = re.fullmatch(r"/nodes/(\d+)", suffix)
            if method == "GET" and match:
                self.send_json(200, state.node_payload(int(match.group(1))))
                return
            match = re.fullmatch(r"/nodes/(\d+)/(reserve|seal)", suffix)
            if method == "POST" and match:
                length = int(self.headers.get("content-length", "0"))
                body = json.loads(self.rfile.read(length).decode() or "{}")
                node_id = int(match.group(1))
                if match.group(2) == "reserve":
                    status, payload = state.reserve(node_id, body)
                else:
                    status, payload = state.seal(node_id, body)
                self.send_json(status, payload)
                return
        except (KeyError, ValueError, json.JSONDecodeError):
            self.send_json(409, {"error": "conflict"})
            return
        self.send_json(404, {"error": "not_found"})

    def do_GET(self):
        self.route("GET")

    def do_POST(self):
        self.route("POST")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--config", required=True)
    parser.add_argument("--ca", required=True)
    parser.add_argument("--cert", required=True)
    parser.add_argument("--key", required=True)
    parser.add_argument("--port-file", required=True)
    args = parser.parse_args()

    config = json.loads(Path(args.config).read_text(encoding="utf-8"))
    server = ThreadingHTTPServer(("127.0.0.1", 0), WitnessHandler)
    server.state = WitnessState(config)
    context = ssl.create_default_context(ssl.Purpose.CLIENT_AUTH)
    context.load_cert_chain(certfile=args.cert, keyfile=args.key)
    context.load_verify_locations(cafile=args.ca)
    context.verify_mode = ssl.CERT_REQUIRED
    # 握手移入连接线程并限时，空连接不能卡住 accept 循环。
    server.socket = context.wrap_socket(server.socket, server_side=True, do_handshake_on_connect=False)
    Path(args.port_file).write_text(str(server.server_address[1]), encoding="ascii")
    try:
        server.serve_forever(poll_interval=0.2)
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
