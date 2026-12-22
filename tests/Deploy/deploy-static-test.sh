#!/usr/bin/env bash
# 部署交付包静态测试：不启动容器，不连接数据库。
set -euo pipefail

cd "$(dirname "$0")/../.."
ROOT=$(pwd)
fail=0

ok() { printf 'ok - %s\n' "$1"; }
bad() { printf 'not ok - %s\n' "$1" >&2; fail=1; }

require_file() {
  [ -f "$1" ] && ok "存在 $1" || bad "缺少 $1"
}

require_grep() {
  pattern=$1
  file=$2
  label=$3
  grep -Eq "$pattern" "$file" && ok "$label" || bad "$label（$file 缺少 $pattern）"
}

reject_grep() {
  pattern=$1
  file=$2
  label=$3
  if grep -Eq "$pattern" "$file"; then
    bad "$label（$file 命中 $pattern）"
  else
    ok "$label"
  fi
}

for file in \
  deploy/docker/docker-compose.pg.yml \
  deploy/docker/docker-compose.mysql.yml \
  deploy/docker/Dockerfile.server \
  deploy/docker/Dockerfile.web \
  deploy/docker/init-env.sh \
  deploy/docker/.gitignore \
  deploy/docker/install-entrypoint.sh \
  deploy/nginx/sandadmin.conf \
  deploy/nginx/docker.conf \
  deploy/systemd/sandadmin.service \
  deploy/systemd/supervisor-sandadmin.conf \
  deploy/bt-panel/nginx-bt.conf \
  deploy/bt-panel/check-environment.sh \
  docs/install/quickstart.md \
  docs/install/docker.md \
  docs/install/bt-panel.md \
  docs/install/upgrade-rollback.md \
  server/.env.example \
  admin-web/.env.example; do
  require_file "$file"
done

# 端口纪律：交付包不得出现旧端口。
old_port='87''87'
if grep -R "$old_port" deploy docs/install server/.env.example admin-web/.env.example >/dev/null 2>&1; then
  bad "交付包出现旧端口 $old_port"
else
  ok "交付包无旧端口 $old_port"
fi

# .env.example 只保留真正随环境变化的项。
python3 - <<'PY' || fail=1
from pathlib import Path
import re, sys

def keys(path):
    out=[]
    for line in Path(path).read_text().splitlines():
        line=line.strip()
        if not line or line.startswith('#') or '=' not in line:
            continue
        out.append(line.split('=',1)[0].strip())
    return out

server_allowed={
 'APP_ENV','APP_DEBUG',
 'DB_TYPE','DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASSWORD',
 'CACHE_MODE','REDIS_HOST','REDIS_PORT','REDIS_PASSWORD',
 'SANDADMIN_SERVER_PORT','SANDADMIN_SERVER_LISTEN','SAND_SITE_ORIGIN','SAND_TRUSTED_PROXIES',
 'DB_CURSOR_HMAC_KEY','SAND_CRYPTO_KEY'
}
web_allowed={'VITE_API_BASE_URL','VITE_API_PROXY'}
server_keys=set(keys('server/.env.example'))
web_keys=set(keys('admin-web/.env.example'))
errors=[]
if not server_keys <= server_allowed:
    errors.append('server/.env.example 冗余项: '+','.join(sorted(server_keys-server_allowed)))
if 'SANDADMIN_SERVER_PORT' not in server_keys:
    errors.append('server/.env.example 缺少 SANDADMIN_SERVER_PORT')
if web_keys != web_allowed:
    errors.append('admin-web/.env.example 项应严格为 '+','.join(sorted(web_allowed))+f'，实际 {sorted(web_keys)}')

secret_re=re.compile(r'^(?:[^#]*(?:PASSWORD|KEY))\s*=\s*(\S+)')
for path in ['server/.env.example','admin-web/.env.example','deploy/docker/compose.env.example']:
    for n,line in enumerate(Path(path).read_text().splitlines(),1):
        m=secret_re.match(line.strip())
        if m and m.group(1) not in {'','""',"''"}:
            errors.append(f'{path}:{n} 密钥/口令示例必须留空')

if errors:
    print('not ok - .env.example 极简收口', file=sys.stderr)
    for e in errors:
        print('  '+e, file=sys.stderr)
    sys.exit(1)
print('ok - .env.example 极简收口且无硬编码密钥')
PY

# 后端端口固定为 8791。
require_grep '^APP_ENV=local$' server/.env.example 'server/.env.example 默认单机开箱模式'
require_grep '^SANDADMIN_SERVER_PORT=8791$' server/.env.example 'server/.env.example 端口为 8791'
require_grep 'tools/strip-dev.php' deploy/docker/Dockerfile.server '后端镜像复用开发代码剔除清单'
require_grep 'build_kind.*compiled' deploy/docker/Dockerfile.server '后端镜像标记 compiled 编译制品'
require_grep 'pecl install redis' deploy/docker/Dockerfile.server '后端镜像安装 Redis 扩展'
require_grep 'tools/strip-dev.php' deploy/docker/Dockerfile.web '前端镜像复用开发代码剔除清单'
require_grep '127\.0\.0\.1:8791' deploy/nginx/sandadmin.conf '通用 Nginx 反代 8791'
require_grep '127\.0\.0\.1:8791' deploy/bt-panel/nginx-bt.conf '宝塔 Nginx 反代 8791'
require_grep 'server:8791' deploy/nginx/docker.conf 'Docker Nginx 反代后端 8791'
require_grep 'resolver 127\.0\.0\.11' deploy/nginx/docker.conf 'Docker Nginx 使用内嵌 DNS'
require_grep 'proxy_pass \$sandadmin_api;' deploy/nginx/docker.conf 'Docker Nginx 运行时再解析后端'
require_grep 'pg_isready -h 127\.0\.0\.1' deploy/docker/docker-compose.pg.yml 'PostgreSQL 健康检查使用 TCP'
require_grep 'pick_subnet' deploy/docker/init-env.sh 'Docker 初始化自动选择空闲内网段'
require_grep 'SAND_DOCKER_PG_SUBNET' deploy/docker/init-env.sh 'Docker 初始化写入 PG 内网段'
require_grep 'SAND_DOCKER_EXTRA_TRUSTED_PROXIES' deploy/docker/compose.env.example 'Docker 模板支持外部受控代理'

# 在临时目录真实执行初始化脚本，确认能生成权限 0600 的环境文件与两套不同内网段。
TMP_INIT_ENV_DIR=$(mktemp -d)
cp deploy/docker/init-env.sh "$TMP_INIT_ENV_DIR/init-env.sh"
if bash "$TMP_INIT_ENV_DIR/init-env.sh" >/dev/null 2>&1   && [ -f "$TMP_INIT_ENV_DIR/.env" ]   && [ "$(stat -c '%a' "$TMP_INIT_ENV_DIR/.env")" = "600" ]   && grep -q '^SAND_DOCKER_PG_SUBNET=' "$TMP_INIT_ENV_DIR/.env"   && grep -q '^SAND_DOCKER_MYSQL_SUBNET=' "$TMP_INIT_ENV_DIR/.env"   && [ "$(grep '^SAND_DOCKER_PG_SUBNET=' "$TMP_INIT_ENV_DIR/.env")" != "$(grep '^SAND_DOCKER_MYSQL_SUBNET=' "$TMP_INIT_ENV_DIR/.env" | sed 's/MYSQL/PG/')" ]; then
  ok 'Docker 初始化脚本真实生成环境文件'
else
  bad 'Docker 初始化脚本真实生成环境文件'
fi
rm -rf "$TMP_INIT_ENV_DIR"
require_grep 'EXPOSE 8791' deploy/docker/Dockerfile.server '后端镜像声明 8791'

# Nginx 关键指令。
for file in deploy/nginx/sandadmin.conf deploy/bt-panel/nginx-bt.conf deploy/nginx/docker.conf; do
  require_grep 'proxy_buffering off;' "$file" "$file SSE 关闭缓冲"
  require_grep 'proxy_cache off;' "$file" "$file SSE 关闭缓存"
  require_grep 'gzip off;' "$file" "$file SSE 关闭 gzip"
  require_grep 'proxy_set_header Upgrade \$http_upgrade;' "$file" "$file WebSocket Upgrade"
  require_grep 'client_max_body_size 101m;' "$file" "$file 上传大小默认"
  require_grep 'X-Content-Type-Options' "$file" "$file 安全响应头"
done

# 进程守护一致性。
require_grep '^ExecReload=.*start\.php reload' deploy/systemd/sandadmin.service 'systemd 支持 reload 平滑重载'
require_grep '^ExecStart=.*start\.php start -d' deploy/systemd/sandadmin.service 'systemd 启动命令正确'
require_grep 'start\.php start' deploy/systemd/supervisor-sandadmin.conf 'supervisor 前台启动命令正确'
require_grep 'php start\.php reload' docs/install/bt-panel.md '宝塔文档与 reload 命令一致'

# Docker Compose 结构与版本。
python3 - <<'PY' || fail=1
from pathlib import Path
import sys, yaml
errors=[]
for file,db_service,db_image,env_prefix,default_base in [
 ('deploy/docker/docker-compose.pg.yml','postgres','postgres:17-alpine','PG','172.31.250'),
 ('deploy/docker/docker-compose.mysql.yml','mysql','mysql:8.4','MYSQL','172.31.251'),
]:
    data=yaml.safe_load(Path(file).read_text())
    services=data.get('services') or {}
    for name in ['server','installer','web',db_service,'redis-cache','redis-session']:
        if name not in services:
            errors.append(f'{file} 缺少服务 {name}')
    installer=services.get('installer',{})
    if 'sandadmin-docker-install' not in ''.join(map(str,installer.get('command') or [])):
        errors.append(f'{file} installer 未执行 sandadmin-docker-install')
    if services.get(db_service,{}).get('image') != db_image:
        errors.append(f'{file} {db_service} 镜像不是 {db_image}')
    env=services.get('server',{}).get('environment') or {}
    if str(env.get('SANDADMIN_SERVER_PORT')) != '8791':
        errors.append(f'{file} server 端口不是 8791')
    web_networks=services.get('web',{}).get('networks') or {}
    web_internal=web_networks.get('internal') if isinstance(web_networks,dict) else {}
    if not isinstance(web_internal,dict) or not web_internal.get('ipv4_address'):
        errors.append(f'{file} web 缺少固定内网地址，登录限流无法精确信任反代')
    trusted=str(env.get('SAND_TRUSTED_PROXIES') or '')
    expected_proxy='${SAND_DOCKER_'+env_prefix+'_WEB_IP:-'+default_base+'.10}/32,${SAND_DOCKER_'+env_prefix+'_GATEWAY_IP:-'+default_base+'.1}/32,${SAND_DOCKER_EXTRA_TRUSTED_PROXIES:-}'
    if trusted != expected_proxy:
        errors.append(f'{file} server 应精确信任编排内反代和宿主机网关')
    if env.get('DB_TLS_MODE') != 'disable' or env.get('DB_INSECURE_TRANSPORT_REF') != 'docker-compose-private-network':
        errors.append(f'{file} server 缺少 Compose 私网数据库传输例外')
    for name in ['server',db_service,'redis-cache','redis-session']:
        if 'healthcheck' not in services.get(name,{}):
            errors.append(f'{file} {name} 缺少健康检查')
    web=services.get('web',{})
    if '80' not in ''.join(map(str,web.get('ports') or [])):
        errors.append(f'{file} web 未暴露 HTTP 入口')
if errors:
    print('not ok - Docker Compose 结构', file=sys.stderr)
    for e in errors:
        print('  '+e, file=sys.stderr)
    sys.exit(1)
print('ok - Docker Compose 结构、数据库版本与健康检查')
PY

# 文档必须指向真实交付文件，避免文档和模板漂移。
for doc in docs/install/quickstart.md docs/install/docker.md docs/install/bt-panel.md docs/install/upgrade-rollback.md; do
  reject_grep "$old_port" "$doc" "$doc 无旧端口"
done
require_grep 'docker-compose\.pg\.yml' docs/install/quickstart.md 'quickstart 引用 PG 编排'
require_grep 'docker-compose\.mysql\.yml' docs/install/docker.md 'Docker 文档引用 MySQL 编排'
require_grep 'deploy/bt-panel/nginx-bt\.conf' docs/install/bt-panel.md '宝塔文档引用宝塔模板'
require_grep 'deploy/systemd/sandadmin\.service' docs/install/bt-panel.md '宝塔文档引用 systemd 模板'
require_grep '外部 witness' docs/install/docker.md 'Docker 文档写明 witness 阻塞说明'
require_grep '^APP_ENV=local$' deploy/docker/compose.env.example 'Compose 默认单机开箱模式'
require_grep '^\.env$' deploy/docker/.gitignore 'Docker 生成密钥文件被 Git 忽略'

if [ "$fail" -ne 0 ]; then
  echo "deploy static tests failed" >&2
  exit 1
fi

echo "deploy static tests passed"
