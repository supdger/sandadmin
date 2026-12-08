#!/usr/bin/env python3
"""Protocol-aware TLS wrapper used only by isolated integration tests."""
import argparse
import select
import socket
import ssl
import threading


def pump(source, target, label):
    try:
        while True:
            data = source.recv(65536)
            if not data:
                break
            target.sendall(data)
    except OSError:
        pass
    finally:
        for sock in (source, target):
            try:
                sock.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass


def read_exact(sock, count):
    data = b''
    while len(data) < count:
        part = sock.recv(count - len(data))
        if not part:
            raise ConnectionError('eof')
        data += part
    return data


def read_mysql_packet(sock):
    header = read_exact(sock, 4)
    size = header[0] | (header[1] << 8) | (header[2] << 16)
    return header + read_exact(sock, size)


def wrap_server(raw, context):
    return context.wrap_socket(raw, server_side=True)


def handle_pg(client, backend, context, backend_context, backend_host):
    client.settimeout(10)
    backend.settimeout(10)
    first = read_exact(client, 8)
    if first[4:] != (80877103).to_bytes(4, 'big'):
        backend.sendall(first)
    else:
        backend.sendall(first)
        if read_exact(backend, 1) != b'S':
            raise ConnectionError('postgres backend refused tls')
        backend = backend_context.wrap_socket(backend, server_hostname=backend_host)
        client.sendall(b'S')
        client = wrap_server(client, context)
    threading.Thread(target=pump, args=(client, backend, 'c2s'), daemon=True).start()
    pump(backend, client, 's2c')


def handle_mysql(client, backend, context, backend_context, backend_host):
    client.settimeout(10)
    backend.settimeout(10)
    greeting = read_mysql_packet(backend)
    client.sendall(greeting)
    response = read_mysql_packet(client)
    payload = response[4:]
    if len(payload) < 32 or len(payload) > 36:
        raise ConnectionError('unexpected mysql ssl request')
    backend.sendall(response)
    backend = backend_context.wrap_socket(backend, server_hostname=backend_host)
    client = wrap_server(client, context)
    threading.Thread(target=pump, args=(client, backend, 'c2s'), daemon=True).start()
    pump(backend, client, 's2c')


def strip_mysql_tls_capability(packet):
    payload = bytearray(packet[4:])
    if len(payload) < 32:
        return packet
    marker = payload.index(b'\x00', 1)
    # marker 是 server version 的 null 终止符本身；其后再数 conn-id 4 + auth 8 + filler 1
    lower_pos = marker + 1 + 4 + 8 + 1
    if lower_pos + 2 > len(payload):
        return packet
    capability = payload[lower_pos] | (payload[lower_pos + 1] << 8)
    capability &= ~0x0800
    payload[lower_pos] = capability & 0xff
    payload[lower_pos + 1] = capability >> 8
    return packet[:4] + bytes(payload)


def handle_pg_plain(client, backend):
    first = read_exact(client, 8)
    if first[4:] == (80877103).to_bytes(4, 'big'):
        client.sendall(b'N')
    else:
        backend.sendall(first)
    threading.Thread(target=pump, args=(client, backend, 'c2s'), daemon=True).start()
    pump(backend, client, 's2c')


def handle_mysql_plain(client, backend):
    greeting = strip_mysql_tls_capability(read_mysql_packet(backend))
    client.sendall(greeting)
    threading.Thread(target=pump, args=(client, backend, 'c2s'), daemon=True).start()
    pump(backend, client, 's2c')


def handle(client, backend_host, backend_port, protocol, context, backend_context):
    backend = socket.create_connection((backend_host, backend_port), timeout=10)
    try:
        if protocol == 'pgsql':
            handle_pg(client, backend, context, backend_context, backend_host)
        elif protocol == 'pgsql-plain':
            handle_pg_plain(client, backend)
        elif protocol == 'mysql-plain':
            handle_mysql_plain(client, backend)
        else:
            handle_mysql(client, backend, context, backend_context, backend_host)
    except Exception:
        try:
            client.close()
        finally:
            backend.close()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--protocol', choices=['pgsql', 'pgsql-plain', 'mysql', 'mysql-plain'], required=True)
    parser.add_argument('--listen', type=int, required=True)
    parser.add_argument('--backend-host', required=True)
    parser.add_argument('--backend-port', type=int, required=True)
    parser.add_argument('--cert', required=True)
    parser.add_argument('--key', required=True)
    parser.add_argument('--ca', required=True)
    args = parser.parse_args()
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.load_cert_chain(args.cert, args.key)
    backend_context = ssl.create_default_context(cafile=args.ca)
    backend_context.minimum_version = ssl.TLSVersion.TLSv1_2
    # localhost 在双栈主机上同时解析到 ::1 与 127.0.0.1；只监听 IPv4 会让
    # libpq 先撞 ::1 的 connection refused，把环境噪声混进 TLS 负例的错误文本。
    listeners = []
    for family, address in ((socket.AF_INET, '127.0.0.1'), (socket.AF_INET6, '::1')):
        listener = socket.socket(family, socket.SOCK_STREAM)
        listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        if family == socket.AF_INET6:
            listener.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
        try:
            listener.bind((address, args.listen))
        except OSError:
            listener.close()
            if family == socket.AF_INET:
                raise
            continue
        listener.listen(32)
        listeners.append(listener)
    while True:
        readable, _, _ = select.select(listeners, [], [])
        for listener in readable:
            client, _ = listener.accept()
            threading.Thread(
                target=handle,
                args=(client, args.backend_host, args.backend_port, args.protocol, context, backend_context),
                daemon=True,
            ).start()


if __name__ == '__main__':
    main()
