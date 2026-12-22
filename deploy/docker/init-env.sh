#!/usr/bin/env bash
# 生成 deploy/docker/.env：只写本机随机密码和密钥，不打印、不提交。
set -euo pipefail

cd "$(dirname "$0")"
TARGET=.env

if [ -f "$TARGET" ]; then
  echo "deploy/docker/.env 已存在；为避免覆盖密码，本次未修改。" >&2
  exit 1
fi

rand_hex() {
  if command -v openssl >/dev/null 2>&1; then
    openssl rand -hex 32
  else
    php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
  fi
}

rand_base64() {
  if command -v openssl >/dev/null 2>&1; then
    openssl rand -base64 32
  else
    php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
  fi
}

POSTGRES_PASSWORD=$(rand_hex)
MYSQL_ROOT_PASSWORD=$(rand_hex)
MYSQL_PASSWORD=$(rand_hex)
REDIS_PASSWORD=$(rand_hex)
DB_CURSOR_HMAC_KEY=$(rand_base64)
SAND_CRYPTO_KEY="v1=$(rand_base64)"
ADMIN_PASSWORD="$(rand_hex)Ab9"
SITE_ORIGIN=${SAND_SITE_ORIGIN:-http://localhost:8080}

umask 077
cat > "$TARGET" <<EOF
APP_ENV=local
APP_DEBUG=false
SANDADMIN_INSTANCES=1
SAND_IDGEN_ALLOCATION_MODE=standalone
SAND_SITE_ORIGIN=${SITE_ORIGIN}
POSTGRES_PASSWORD=${POSTGRES_PASSWORD}
MYSQL_ROOT_PASSWORD=${MYSQL_ROOT_PASSWORD}
MYSQL_PASSWORD=${MYSQL_PASSWORD}
REDIS_PASSWORD=${REDIS_PASSWORD}
DB_CURSOR_HMAC_KEY=${DB_CURSOR_HMAC_KEY}
SAND_CRYPTO_KEY=${SAND_CRYPTO_KEY}
SAND_INSTALL_ADMIN_PASSWORD=${ADMIN_PASSWORD}
EOF

echo "已生成 deploy/docker/.env（权限 0600）。"
echo "下一步：docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build"
echo "初始管理员是 admin；初始密码在 deploy/docker/.env 的 SAND_INSTALL_ADMIN_PASSWORD，首次登录后请立即修改。"
