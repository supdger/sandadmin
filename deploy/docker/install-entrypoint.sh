#!/bin/sh
# Docker 首装入口：把 Compose 注入的部署差异项落成安装器可复用的 .env，
# 再调用仓库统一 sand:install。密码只经环境变量传递，不写进命令行。
set -eu

cd /var/www/html
umask 077

run_admin_reconcile() {
  set +e
  php webman sand:reconcile-admin
  reconcile_code=$?
  set -e
  if [ "$reconcile_code" -ne 0 ]; then
    echo "FAIL 内置管理角色权限对账未完成（退出码 $reconcile_code）；已阻断新版后端启动。修好数据库后重跑 Compose 升级。" >&2
    exit "$reconcile_code"
  fi
}

if [ -f runtime/install.lock ]; then
  echo "发现已有安装锁：先预检镜像内的签名装配与插件账本，再检查待执行迁移；未完成前 server 不会启动。"
  if ! php plugin/sandadmin/bin/assembly-check.php; then
    echo "FAIL 镜像与当前实例不匹配；未执行迁移，已阻断新版后端启动。" >&2
    echo "实例装过插件时：把全部已装插件目录放进 server/plugin/，在 deploy/docker/.env 写 SAND_ASSEMBLY_MANAGED_PLUGINS=<插件1,插件2>，再重跑 up -d --build。" >&2
    exit 1
  fi
  set +e
  migration_status=$(php plugin/sandadmin/bin/migrate.php status 2>&1)
  status_code=$?
  set -e
  if [ "$status_code" -ne 0 ]; then
    printf '%s
' "$migration_status" >&2
    echo "FAIL 迁移状态检查未完成（退出码 $status_code）；已阻断新版后端启动。修好数据库或按迁移诊断结案后重跑 Compose 升级。" >&2
    exit "$status_code"
  fi
  if ! printf '%s
' "$migration_status" | grep -q '^待执行：'; then
    run_admin_reconcile
    echo "PASS 无待执行迁移，内置管理角色权限已按当前制品对账，允许 server 启动并等待 /health/ready。"
    exit 0
  fi
  if [ -z "${SAND_UPGRADE_RECOVERY_POINT:-}" ]; then
    echo "FAIL 存量升级必须先做数据库备份，并用 SAND_UPGRADE_RECOVERY_POINT=<备份或快照编号> 重跑 Compose 升级；不会虚构恢复点。" >&2
    exit 2
  fi
  recovery_point=$SAND_UPGRADE_RECOVERY_POINT
  set +e
  php plugin/sandadmin/bin/migrate.php up --recovery-point="$recovery_point"
  migration_code=$?
  set -e
  if [ "$migration_code" -ne 0 ]; then
    echo "FAIL 升级迁移未完成（退出码 $migration_code）；已阻断新版后端启动。修好数据库或按迁移诊断结案后重跑 Compose 升级，不要跳过迁移。" >&2
    exit "$migration_code"
  fi
  run_admin_reconcile
  echo "PASS 升级增量迁移与内置管理角色权限对账完成，允许 server 启动并等待 /health/ready。"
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
