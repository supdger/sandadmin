#!/bin/sh
# 为 docker-compose.prod.yml 的内置数据库 profile 生成一次性本地 CA 与服务端证书。
# CA 私钥只存在于临时目录，脚本结束即删除；不能把该脚本当成长期 CA 服务。
set -eu

out=/tls-out
complete=yes
any=no
for file in \
    app/ca.crt \
    postgres/ca.crt postgres/server.crt postgres/server.key \
    mysql/ca.crt mysql/server.crt mysql/server.key
do
    if [ -f "$out/$file" ]; then
        any=yes
    else
        complete=no
    fi
done

if [ "$complete" = yes ]; then
    echo "db tls assets already exist; nothing to do"
    exit 0
fi
if [ "$any" = yes ]; then
    echo "refusing to overwrite mixed or external db tls assets under /tls-out; restore the full generated set or use an empty directory" >&2
    exit 1
fi

tmp=$(mktemp -d /tmp/sand-db-tls.XXXXXX)
trap 'rm -rf "$tmp"' EXIT HUP INT TERM

cat > "$tmp/openssl.cnf" <<'EOF'
[req]
distinguished_name=dn
req_extensions=server_ext
prompt=no

[dn]
CN=postgres17

[server_ext]
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=DNS:postgres17,DNS:postgres15,DNS:mysql84
EOF

openssl req -x509 -newkey rsa:3072 -nodes \
    -keyout "$tmp/ca.key" \
    -out "$tmp/ca.crt" \
    -days 3650 \
    -subj "/CN=SandAdmin-Docker-DB-CA" \
    -addext "basicConstraints=critical,CA:TRUE" \
    -addext "keyUsage=critical,keyCertSign,cRLSign" >/dev/null 2>&1

openssl req -newkey rsa:3072 -nodes \
    -keyout "$tmp/server.key" \
    -out "$tmp/server.csr" \
    -config "$tmp/openssl.cnf" >/dev/null 2>&1

openssl x509 -req \
    -in "$tmp/server.csr" \
    -CA "$tmp/ca.crt" \
    -CAkey "$tmp/ca.key" \
    -CAcreateserial \
    -out "$tmp/server.crt" \
    -days 3650 \
    -extensions server_ext \
    -extfile "$tmp/openssl.cnf" >/dev/null 2>&1

install -d -m 0755 "$out/app" "$out/postgres" "$out/mysql"
install -m 0644 "$tmp/ca.crt" "$out/app/ca.crt"

for target in postgres mysql; do
    install -m 0644 "$tmp/ca.crt" "$out/$target/ca.crt"
    install -m 0644 "$tmp/server.crt" "$out/$target/server.crt"
done

# postgres:17-alpine/15-alpine 的 postgres 是 70:70；mysql:8.4 的 mysql 是 999:999。
install -m 0600 -o 70 -g 70 "$tmp/server.key" "$out/postgres/server.key"
install -m 0600 -o 999 -g 999 "$tmp/server.key" "$out/mysql/server.key"

echo "db tls assets generated under /tls-out"
