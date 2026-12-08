#!/bin/sh
# 生成仅寿命很短的隔离测试证书；输出目录由调用方提供且不进仓库。
set -eu
out="$1"
mkdir -p "$out"
for ca in good wrong; do
  openssl genrsa -out "$out/$ca-ca.key" 2048 2>/dev/null
  openssl req -x509 -new -nodes -key "$out/$ca-ca.key" -sha256 -days 2 \
    -subj "/CN=sand-test-$ca-ca" \
    -addext 'basicConstraints=critical,CA:true' \
    -addext 'keyUsage=critical,keyCertSign,cRLSign' \
    -out "$out/$ca-ca.crt" 2>/dev/null
done
cat > "$out/server.cnf" <<'EOF'
[req]
distinguished_name=dn
req_extensions=req_ext
[dn]
[req_ext]
subjectAltName=DNS:localhost,DNS:pg.test,IP:127.0.0.1
basicConstraints=critical,CA:false
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
[ca_ext]
subjectAltName=DNS:localhost,DNS:pg.test,IP:127.0.0.1
basicConstraints=critical,CA:false
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
EOF
make_server() {
  name="$1"
  san="$2"
  ca="$3"
  openssl genrsa -out "$out/$name.key" 2048 2>/dev/null
  sed "s/subjectAltName=.*/subjectAltName=$san/" "$out/server.cnf" > "$out/$name.cnf"
  cn="${4:-$name}"
  openssl req -new -key "$out/$name.key" -subj "/CN=$cn" -out "$out/$name.csr" -config "$out/$name.cnf" 2>/dev/null
  openssl x509 -req -in "$out/$name.csr" -CA "$out/$ca-ca.crt" -CAkey "$out/$ca-ca.key" \
    -CAcreateserial -days 2 -sha256 -out "$out/$name.crt" -extensions ca_ext -extfile "$out/$name.cnf" 2>/dev/null
}
make_server good 'IP:127.0.0.1' good 127.0.0.1
make_server wronghost 'DNS:db.invalid,IP:10.255.255.1' good
# 用 openssl ca 才能指定已过期 enddate；这是测试材料，不参与真实签发体系。
openssl genrsa -out "$out/expired.key" 2048 2>/dev/null
sed "s/subjectAltName=.*/subjectAltName=IP:127.0.0.1/" "$out/server.cnf" > "$out/expired.cnf"
openssl req -new -key "$out/expired.key" -subj "/CN=127.0.0.1" -out "$out/expired.csr" -config "$out/expired.cnf" 2>/dev/null
mkdir -p "$out/ca-db"
printf '1000\n' > "$out/ca-db/serial"
: > "$out/ca-db/index.txt"
cat > "$out/ca-rendered.cnf" <<EOF
[ca]
default_ca=testca
[testca]
database=$out/ca-db/index.txt
serial=$out/ca-db/serial
private_key=$out/good-ca.key
certificate=$out/good-ca.crt
new_certs_dir=$out/ca-db
default_md=sha256
policy=policy_any
copy_extensions=copy
[policy_any]
commonName=supplied
EOF
openssl ca -batch -config "$out/ca-rendered.cnf" -in "$out/expired.csr" \
  -startdate 20200101000000Z -enddate 20200102000000Z -out "$out/expired.crt" >/dev/null 2>&1
# Windows/平台差异下若 ca 子命令失败，用短寿命证书降级不会影响其他矩阵；这里必须存在。
test -s "$out/expired.crt"
