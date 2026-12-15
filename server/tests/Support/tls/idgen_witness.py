#!/usr/bin/env python3
"""只供隔离集成测试使用的并发内存发号窗口见证端。"""
import argparse
import hashlib
import json
import ssl
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import unquote, urlparse

STATE_LOCK = threading.Lock()


def as_int(value):
    if value is None:
        return None
    if isinstance(value, str) and value.isdigit():
        return int(value)
    raise ValueError('integer field')


def decimal(value):
    return None if value is None else str(value)


class WitnessHTTPServer(ThreadingHTTPServer):
    request_queue_size = 128
    daemon_threads = True


class WitnessState:
    def __init__(self, domain, target):
        self.domain = domain
        self.target = target
        self.generation = 1
        self.state = 'active'
        self.deployments = {}
        self.nodes = {}
        self.registration_authorizations = {}
        self.reserve_log = {}

    def deployment_for(self, node_id):
        for key, deployment in self.deployments.items():
            if deployment['range_start'] <= node_id <= deployment['range_end']:
                return key, deployment['allocation_mode']
        raise KeyError(node_id)


def conflict():
    return 409, {'error': 'conflict'}


def make_handler(state):
    class Handler(BaseHTTPRequestHandler):
        protocol_version = 'HTTP/1.1'

        def log_message(self, fmt, *args):
            return

        def do_GET(self):
            self.route('GET')

        def do_POST(self):
            self.route('POST')

        def route(self, method):
            try:
                length = int(self.headers.get('content-length') or '0')
                raw = self.rfile.read(length) if length else b'{}'
                body = json.loads(raw.decode('utf-8') or '{}')
                if not isinstance(body, dict):
                    raise ValueError('body')
                status, payload = self.dispatch(method, urlparse(self.path).path, body)
            except Exception:
                status, payload = 500, {'error': 'witness_internal'}
            data = json.dumps(payload, separators=(',', ':')).encode('utf-8')
            self.send_response(status)
            self.send_header('content-type', 'application/json')
            self.send_header('content-length', str(len(data)))
            self.send_header('connection', 'close')
            self.end_headers()
            self.wfile.write(data)

        def dispatch(self, method, path, body):
            prefix = '/v1/idgen/domains/' + state.domain
            with STATE_LOCK:
                if method == 'GET' and path == prefix:
                    return 200, {
                        'domain_key': state.domain,
                        'generation': str(state.generation),
                        'state': state.state,
                        'target': state.target,
                        'deployments': {
                            key: {
                                'allocation_mode': deployment['allocation_mode'],
                                'range_start': str(deployment['range_start']),
                                'range_end': str(deployment['range_end']),
                            }
                            for key, deployment in state.deployments.items()
                        },
                    }
                if path.startswith(prefix + '/nodes/'):
                    rest = path[len(prefix + '/nodes/'):]
                    parts = rest.split('/')
                    if not parts[0].isdigit():
                        return conflict()
                    node_id = int(parts[0])
                    action = parts[1] if len(parts) > 1 else ''
                    if method == 'GET' and action == '':
                        return self.read_node(node_id)
                    if method == 'POST' and action == 'reserve':
                        return self.reserve(node_id, body)
                    if method == 'POST' and action == 'seal':
                        return self.seal(node_id, body)
                    return conflict()
                if method == 'POST' and path in {
                    prefix + '/authorize-register',
                    prefix + '/register',
                    prefix + '/production-attestation',
                }:
                    return self.registration(path, body)
                if method == 'POST' and path == prefix + '/freeze':
                    if int(body.get('expected_generation', '0')) != state.generation:
                        return conflict()
                    state.state = 'frozen'
                    state.generation += 1
                    return 200, {'generation': str(state.generation), 'target': state.target}
                return conflict()

        def read_node(self, node_id):
            node = state.nodes.get(node_id)
            if node is None:
                return conflict()
            try:
                deployment_key, allocation_mode = state.deployment_for(node_id)
            except KeyError:
                return conflict()
            pending = node.get('pending')
            return 200, {
                'node_id': str(node_id),
                'generation': str(state.generation),
                'state': state.state,
                'target': state.target,
                'deployment_key': deployment_key,
                'allocation_mode': allocation_mode,
                'confirmed_until_ms': decimal(node.get('confirmed')),
                'reserved_until_ms': decimal(node.get('reserved')),
                'pending': None if pending is None else {
                    'operation_id': pending['operation_id'],
                    'new_until_ms': str(pending['new_until_ms']),
                    'deadline_mono_ms': str(pending['deadline_mono_ms']),
                },
            }

        def reserve(self, node_id, body):
            try:
                generation = as_int(body.get('generation'))
                expected = as_int(body.get('expected_until_ms'))
                new_until = as_int(body.get('new_until_ms'))
                operation_id = body.get('operation_id')
            except (TypeError, ValueError):
                return conflict()
            if generation != state.generation or state.state != 'active' or node_id not in state.nodes:
                return conflict()
            prior = state.reserve_log.get(operation_id)
            if prior is not None:
                if prior == body:
                    return 200, self.echo(body)
                return conflict()
            node = state.nodes[node_id]
            if node.get('pending') is not None or node.get('confirmed') != expected or node.get('reserved') != expected or (expected is not None and new_until <= expected):
                return conflict()
            node['reserved'] = new_until
            node['pending'] = {
                'operation_id': operation_id,
                'new_until_ms': new_until,
                'deadline_mono_ms': int(time.monotonic() * 1000) + 2000,
            }
            state.reserve_log[operation_id] = dict(body)
            return 200, self.echo(body)

        def seal(self, node_id, body):
            try:
                generation = as_int(body.get('generation'))
                new_until = as_int(body.get('new_until_ms'))
                operation_id = body.get('operation_id')
            except (TypeError, ValueError):
                return conflict()
            if generation != state.generation or state.state != 'active' or node_id not in state.nodes:
                return conflict()
            node = state.nodes[node_id]
            pending = node.get('pending')
            sealed = node.setdefault('sealed', {})
            if pending is None or pending['operation_id'] != operation_id or pending['new_until_ms'] != new_until:
                if sealed.get(operation_id) == [node_id, new_until]:
                    return 200, self.echo(body)
                return conflict()
            node['confirmed'] = node.get('reserved')
            node['pending'] = None
            sealed[operation_id] = [node_id, new_until]
            return 200, self.echo(body)

        def registration(self, path, body):
            deployment_key = body.get('deployment_key')
            allocation_mode = body.get('allocation_mode')
            try:
                range_start = as_int(body.get('range_start'))
                range_end = as_int(body.get('range_end'))
                expected_generation = as_int(body.get('expected_generation'))
            except (TypeError, ValueError):
                return conflict()
            if expected_generation != state.generation or state.state != 'active':
                return conflict()
            if path.endswith('/authorize-register'):
                token = hashlib.sha256((body.get('evidence', '') + '|' + deployment_key).encode()).hexdigest()
                state.registration_authorizations[token] = dict(body)
                return 200, {'generation': str(state.generation), 'target': state.target, 'authorization_token': token}
            if path.endswith('/production-attestation'):
                return 200, {'generation': str(state.generation), 'target': state.target}
            token = body.get('authorization_token') or ''
            if token not in state.registration_authorizations:
                return conflict()
            del state.registration_authorizations[token]
            for start, end, existing in [(d['range_start'], d['range_end'], key) for key, d in state.deployments.items()]:
                if range_start <= end and start <= range_end:
                    return conflict()
            state.deployments[deployment_key] = {
                'allocation_mode': allocation_mode,
                'range_start': range_start,
                'range_end': range_end,
            }
            for node_id in range(range_start, range_end + 1):
                state.nodes[node_id] = {'confirmed': None, 'reserved': None, 'pending': None, 'sealed': {}}
            return 200, {'generation': str(state.generation), 'target': state.target}

        @staticmethod
        def echo(body):
            return {
                'operation_id': body.get('operation_id'),
                'new_until_ms': body.get('new_until_ms'),
                'generation': body.get('generation'),
                'target': body.get('target'),
            }

    return Handler


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--witness-port', type=int, required=True)
    parser.add_argument('--cert', required=True)
    parser.add_argument('--key', required=True)
    parser.add_argument('--domain', required=True)
    parser.add_argument('--target-dialect', required=True)
    parser.add_argument('--target-server-id', required=True)
    parser.add_argument('--target-database', required=True)
    parser.add_argument('--target-schema', required=True)
    parser.add_argument('--target-host', required=True)
    parser.add_argument('--target-port', type=int, required=True)
    args = parser.parse_args()
    target = {
        'dialect': args.target_dialect,
        'server_id': args.target_server_id,
        'database': args.target_database,
        'schema': args.target_schema,
        'host': args.target_host,
        'port': args.target_port,
    }
    state = WitnessState(args.domain, target)
    server = WitnessHTTPServer(('127.0.0.1', args.witness_port), make_handler(state))
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.load_cert_chain(args.cert, args.key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.serve_forever()


if __name__ == '__main__':
    main()
