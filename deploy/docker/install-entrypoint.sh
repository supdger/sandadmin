#!/bin/sh
# Docker 首装入口：把 Compose 注入的部署差异项落成安装器可复用的 .env，
# 再调用仓库统一 sand:install。密码只经环境变量传递，不写进命令行。
set -eu

cd /var/www/html
umask 077

if [ -f runtime/install.lock ]; then
  echo "SandAdmin 已安装，跳过重复初始化。"
  exit 0
fi

: "${DB_TYPE:?missing DB_TYPE}"
: "${DB_HOST:?missing DB_HOST}"
: "${DB_PORT:?missing DB_PORT}"
: "${DB_NAME:?missing DB_NAME}"
: "${DB_USER:?missing DB_USER}"
: "${DB_PASSWORD:?missing DB_PASSWORD}"
: "${SAND_SITE_ORIGIN:?missing SAND_SITE_ORIGIN}"
: "${DB_CURSOR_HMAC_KEY:?missing DB_CURSOR_HMAC_KEY}"
: "${SAND_CRYPTO_KEY:?missing SAND_CRYPTO_KEY}"
: "${SAND_INSTALL_DB_PASSWORD:?missing SAND_INSTALL_DB_PASSWORD}"
: "${SAND_INSTALL_ADMIN_PASSWORD:?missing SAND_INSTALL_ADMIN_PASSWORD}"

cat > .env <<EOF
APP_ENV=${APP_ENV:-local}
APP_DEBUG=${APP_DEBUG:-false}
DB_TYPE=${DB_TYPE}
DB_HOST=${DB_HOST}
DB_PORT=${DB_PORT}
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASSWORD=${DB_PASSWORD}
DB_TLS_MODE=${DB_TLS_MODE:-disable}
DB_ALLOW_INSECURE_TRANSPORT=${DB_ALLOW_INSECURE_TRANSPORT:-true}
DB_INSECURE_TRANSPORT_REF=${DB_INSECURE_TRANSPORT_REF:-docker-compose-private-network}
SANDADMIN_SERVER_PORT=8791
SANDADMIN_INSTANCES=${SANDADMIN_INSTANCES:-1}
SAND_IDGEN_ALLOCATION_MODE=${SAND_IDGEN_ALLOCATION_MODE:-standalone}
SAND_SITE_ORIGIN=${SAND_SITE_ORIGIN}
DB_CURSOR_HMAC_KEY=${DB_CURSOR_HMAC_KEY}
SAND_CRYPTO_KEY=${SAND_CRYPTO_KEY}
EOF

exec php webman sand:install \
  --admin-username="${SANDADMIN_ADMIN_USERNAME:-admin}" \
  --admin-phone="${SANDADMIN_ADMIN_PHONE:-13900001111}" \
  --admin-nickname="${SANDADMIN_ADMIN_NICKNAME:-系统管理员}"
