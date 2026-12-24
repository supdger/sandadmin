#!/usr/bin/env bash
# 生产 Compose 模板回归：shell 语法、纯空白口令拒收、模板可渲染、
# 首装数据库就绪等待与 MySQL 健康检查必须同时存在。
set -euo pipefail

cd "$(dirname "$0")/.."

bash -n docker/prod/setup-install.sh
bash -n docker/prod/init-db-tls.sh
php -l docker/prod/setup-db-wait.php >/dev/null

set +e
blank_output=$(env \
  SAND_DB_TYPE=mysql \
  SAND_DB_HOST=mysql84 \
  SAND_DB_PORT=3306 \
  SAND_DB_NAME=sandadmin \
  SAND_DB_USER=sandadmin \
  SAND_INSTALL_DB_PASSWORD=$' \t' \
  SAND_INSTALL_ADMIN_PASSWORD='valid admin password' \
  SAND_ADMIN_USERNAME=admin \
  SAND_ADMIN_PHONE=13900001111 \
  SAND_ADMIN_NICKNAME=管理员 \
  sh docker/prod/setup-install.sh 2>&1)
blank_code=$?
set -e
if [ "$blank_code" -eq 0 ] || ! grep -q 'SAND_INSTALL_DB_PASSWORD' <<<"$blank_output"; then
  echo "FAIL setup-install.sh 未拒绝纯空白数据库口令" >&2
  exit 1
fi
if grep -q 'valid admin password' <<<"$blank_output"; then
  echo "FAIL setup-install.sh 输出了管理员口令" >&2
  exit 1
fi

if ! grep -Fq 'timeout --kill-after=5 115 php /usr/local/bin/setup-db-wait.php' docker/prod/setup-install.sh; then
  echo "FAIL setup-install.sh 缺少数据库就绪等待的外部硬超时" >&2
  exit 1
fi

# 用同等 timeout 参数形态验证卡死的 PHP 探测会被外部计时器终止；
# 静态 grep 负责绑定生产脚本，行为冒烟负责防止把硬超时写成无效形式。
set +e
timeout --kill-after=1 1 php -r 'while (true) { usleep(100000); }' >/dev/null 2>&1
timeout_code=$?
set -e
if [ "$timeout_code" -ne 124 ]; then
  echo "FAIL timeout 硬超时无法终止卡死的 PHP 探测（退出码 $timeout_code）" >&2
  exit 1
fi

if ! command -v docker >/dev/null 2>&1 || ! docker compose version >/dev/null 2>&1; then
  echo "FAIL 需要 docker compose 渲染生产模板" >&2
  exit 1
fi

env_file=$(mktemp)
trap 'rm -f "$env_file"' EXIT HUP INT TERM
chmod 0600 "$env_file"
cat >"$env_file" <<'EOF'
SANDADMIN_RELEASE_DIR=/tmp/sandadmin-release
SANDADMIN_RUNTIME_DIR=/tmp/sandadmin-runtime
SANDADMIN_ENV_FILE=/tmp/sandadmin-env
SAND_DB_TLS_DIR=/tmp/sandadmin-db-tls
SAND_IDGEN_WITNESS_TLS_DIR=/tmp/sandadmin-witness
SAND_DB_TYPE=mysql
SAND_DB_HOST=mysql84
SAND_DB_PORT=3306
SAND_DB_NAME=sandadmin
SAND_DB_USER=sandadmin
SAND_DB_PASSWORD=db template test password
SAND_DB_ROOT_PASSWORD=db-root-template-test-password
SAND_ADMIN_USERNAME=admin
SAND_ADMIN_PHONE=13900001111
SAND_ADMIN_NICKNAME=管理员
SAND_ADMIN_PASSWORD=admin-template-test-password
EOF

docker compose --env-file "$env_file" -f docker-compose.prod.yml \
  --profile mysql84 --profile setup config --quiet
rendered=$(docker compose --env-file "$env_file" -f docker-compose.prod.yml \
  --profile mysql84 --profile setup config)

grep -q 'setup-db-wait.php' <<<"$rendered"
grep -Fq 'MYSQL_PWD="$${MYSQL_PASSWORD}"' <<<"$rendered"
grep -q 'binlog_expire_logs_seconds=604800' <<<"$rendered"
grep -q 'SAND_INSTALL_ADMIN_PASSWORD' <<<"$rendered"

echo "PASS 生产 Compose 模板：语法、空白口令拒收、硬超时、渲染、MySQL 就绪闭环齐备"
