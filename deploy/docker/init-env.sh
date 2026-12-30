#!/usr/bin/env bash
# 生成 deploy/docker/.env：只写本机随机密码、密钥和内网参数，不打印、不提交。
set -euo pipefail

cd "$(dirname "$0")"
TARGET=.env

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

valid_ipv4_cidr() {
  local cidr=$1 ip prefix octet
  [[ $cidr =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}/([0-9]|[12][0-9]|3[0-2])$ ]] || return 1
  ip=${cidr%/*}
  prefix=${cidr#*/}
  [ "$prefix" -le 32 ] || return 1
  IFS=. read -r octet _ <<<"$ip"
  [ -n "$octet" ] || return 1
  local IFS=.
  for octet in $ip; do
    [ "$octet" -le 255 ] || return 1
  done
}

ip_to_int() {
  local ip=$1 a b c d
  IFS=. read -r a b c d <<<"$ip"
  printf '%u' "$(( (10#$a << 24) + (10#$b << 16) + (10#$c << 8) + 10#$d ))"
}

cidr_overlap() {
  local first=$1 second=$2 ip1 ip2 prefix1 prefix2 int1 int2 size1 size2 start1 start2 end1 end2
  valid_ipv4_cidr "$first" || return 1
  valid_ipv4_cidr "$second" || return 1
  ip1=${first%/*}
  prefix1=${first#*/}
  ip2=${second%/*}
  prefix2=${second#*/}
  int1=$(ip_to_int "$ip1")
  int2=$(ip_to_int "$ip2")
  size1=$((1 << (32 - prefix1)))
  size2=$((1 << (32 - prefix2)))
  start1=$((int1 - int1 % size1))
  start2=$((int2 - int2 % size2))
  end1=$((start1 + size1 - 1))
  end2=$((start2 + size2 - 1))
  (( start1 <= end2 && start2 <= end1 ))
}

existing_network_cidrs() {
  local ids
  if command -v docker >/dev/null 2>&1; then
    ids=$(docker network ls -q 2>/dev/null || true)
    if [ -n "$ids" ]; then
      # shellcheck disable=SC2086
      docker network inspect $ids --format '{{range .IPAM.Config}}{{println .Subnet}}{{end}}' 2>/dev/null || true
    fi
  fi
  if command -v ip >/dev/null 2>&1; then
    ip -o -4 route 2>/dev/null | awk '$1 ~ /^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+\/[0-9]+$/ {print $1}'
  fi
}

cidr_conflicts() {
  local candidate=$1 avoid=${2:-} existing
  if [ -n "$avoid" ] && cidr_overlap "$candidate" "$avoid"; then
    return 0
  fi
  while IFS= read -r existing; do
    valid_ipv4_cidr "$existing" || continue
    if cidr_overlap "$candidate" "$existing"; then
      return 0
    fi
  done < <(existing_network_cidrs)
  return 1
}

pick_subnet() {
  local avoid=${1:-} attempt prefix candidate
  for attempt in $(seq 1 500); do
    case $((RANDOM % 3)) in
      0) prefix="10.$((RANDOM % 256)).$((RANDOM % 256))" ;;
      1) prefix="172.$((16 + RANDOM % 16)).$((RANDOM % 256))" ;;
      2) prefix="192.168.$((RANDOM % 256))" ;;
    esac
    candidate="${prefix}.0/24"
    if ! cidr_conflicts "$candidate" "$avoid"; then
      printf '%s\n' "$candidate"
      return 0
    fi
  done
  echo "无法自动找到空闲的 Docker 内网段；请检查本机 Docker 网络。" >&2
  return 1
}

subnet_base() {
  local subnet=$1
  subnet=${subnet%/*}
  printf '%s\n' "${subnet%.*}"
}


# 已有环境文件不覆盖任何既有值；只补齐新增的最小权限业务口令，支持旧部署平滑升级。
if [ -f "$TARGET" ]; then
  umask 077
  chmod 600 "$TARGET" 2>/dev/null || true
  appended=0
  if ! grep -q '^POSTGRES_APP_PASSWORD=' "$TARGET"; then
    printf 'POSTGRES_APP_PASSWORD=%s\n' "$(rand_hex)" >> "$TARGET"
    appended=1
  fi
  if [ "$appended" -eq 1 ]; then
    echo "已在 deploy/docker/.env 末尾补齐新增键；既有密码和密钥均未改动。"
  else
    echo "deploy/docker/.env 已包含本次需要的键；未修改。"
  fi
  exit 0
fi

POSTGRES_PASSWORD=$(rand_hex)
POSTGRES_APP_PASSWORD=$(rand_hex)
MYSQL_ROOT_PASSWORD=$(rand_hex)
MYSQL_PASSWORD=$(rand_hex)
REDIS_PASSWORD=$(rand_hex)
DB_CURSOR_HMAC_KEY=$(rand_base64)
SAND_CRYPTO_KEY="v1=$(rand_base64)"
ADMIN_PASSWORD="$(rand_hex)Ab9"
SITE_ORIGIN=${SAND_SITE_ORIGIN:-http://localhost:8080}

PG_SUBNET=$(pick_subnet)
MYSQL_SUBNET=$(pick_subnet "$PG_SUBNET")
PG_BASE=$(subnet_base "$PG_SUBNET")
MYSQL_BASE=$(subnet_base "$MYSQL_SUBNET")

umask 077
cat > "$TARGET" <<EOF
APP_ENV=local
APP_DEBUG=false
SANDADMIN_INSTANCES=1
SAND_IDGEN_ALLOCATION_MODE=standalone
SAND_SITE_ORIGIN=${SITE_ORIGIN}
POSTGRES_PASSWORD=${POSTGRES_PASSWORD}
POSTGRES_APP_PASSWORD=${POSTGRES_APP_PASSWORD}
MYSQL_ROOT_PASSWORD=${MYSQL_ROOT_PASSWORD}
MYSQL_PASSWORD=${MYSQL_PASSWORD}
REDIS_PASSWORD=${REDIS_PASSWORD}
DB_CURSOR_HMAC_KEY=${DB_CURSOR_HMAC_KEY}
SAND_CRYPTO_KEY=${SAND_CRYPTO_KEY}
SAND_INSTALL_ADMIN_PASSWORD=${ADMIN_PASSWORD}
SAND_DOCKER_PG_SUBNET=${PG_SUBNET}
SAND_DOCKER_PG_GATEWAY_IP=${PG_BASE}.1
SAND_DOCKER_MYSQL_SUBNET=${MYSQL_SUBNET}
SAND_DOCKER_MYSQL_GATEWAY_IP=${MYSQL_BASE}.1
SAND_DOCKER_EXTRA_TRUSTED_PROXIES=
EOF

echo "已生成 deploy/docker/.env（权限 0600）。"
echo "下一步：docker compose -f deploy/docker/docker-compose.pg.yml --env-file deploy/docker/.env up -d --build"
echo "初始管理员是 admin；初始密码在 deploy/docker/.env 的 SAND_INSTALL_ADMIN_PASSWORD，首次登录后请立即修改。"
