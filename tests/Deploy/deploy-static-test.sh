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
  deploy/docker/bootstrap-pg-role.sh \
  deploy/docker/build-assembly.sh \
  deploy/release-artifact.sh \
  deploy/health-ready.php \
  tools/check-production-routes.php \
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
require_grep 'build-assembly\.sh /src' deploy/docker/Dockerfile.server '后端镜像构建阶段生成签名装配'
require_grep 'chmod -R a-w "\$ASSEMBLY"' deploy/docker/build-assembly.sh '镜像装配激活后整体只读'
require_grep 'SAND_ASSEMBLY_MANAGED_PLUGINS' deploy/docker/compose.env.example 'Compose 模板可声明随镜像插件'
require_grep 'assembly-check\.php' deploy/docker/install-entrypoint.sh 'Docker 存量升级先预检装配与插件账本'
require_grep 'assembly-check\.php' deploy/release-artifact.sh '裸机升级停服前预检装配与插件账本'
require_grep 'pecl install redis' deploy/docker/Dockerfile.server '后端镜像安装 Redis 扩展'
require_grep 'tools/strip-dev.php' deploy/docker/Dockerfile.web '前端镜像复用开发代码剔除清单'
require_grep '127\.0\.0\.1:8791' deploy/nginx/sandadmin.conf '通用 Nginx 反代 8791'
require_grep '127\.0\.0\.1:8791' deploy/bt-panel/nginx-bt.conf '宝塔 Nginx 反代 8791'
require_grep 'listen 443 ssl;' deploy/bt-panel/nginx-bt.conf '宝塔默认 HTTPS 反代入口'
require_grep 'return 301 https://' deploy/bt-panel/nginx-bt.conf '宝塔 80 端口只跳转 HTTPS'
require_grep '证书没签发成功就不要合并 HTTPS 模板' docs/install/bt-panel.md '宝塔证书先于 HTTPS 配置'
require_grep 'listen 8080;' deploy/nginx/docker.conf 'Docker Nginx 容器内监听 8080'
require_grep 'proxy_pass http://127\.0\.0\.1:8791;' deploy/nginx/docker.conf 'Docker Nginx 只回环反代后端 8791'
reject_grep 'server:8791|resolver 127\.0\.0\.11|sandadmin_api' deploy/nginx/docker.conf 'Docker Nginx 不再依赖可直连后端容器'
require_grep 'sandadmin-bootstrap-pg-role' deploy/docker/docker-compose.pg.yml 'PG 编排包含最小权限角色初始化'
require_grep 'POSTGRES_APP_PASSWORD' deploy/docker/docker-compose.pg.yml 'PG 常驻业务账号口令独立'
require_grep 'pg_isready -h 127\.0\.0\.1' deploy/docker/docker-compose.pg.yml 'PostgreSQL 健康检查使用 TCP'
require_grep 'pick_subnet' deploy/docker/init-env.sh 'Docker 初始化自动选择空闲内网段'
require_grep 'SAND_DOCKER_PG_SUBNET' deploy/docker/init-env.sh 'Docker 初始化写入 PG 内网段'
require_grep 'SAND_DOCKER_EXTRA_TRUSTED_PROXIES' deploy/docker/compose.env.example 'Docker 模板支持外部受控代理'

# 在临时目录真实执行初始化脚本，确认能生成权限 0600 的环境文件与两套不同内网段。
TMP_INIT_ENV_DIR=$(mktemp -d)
cp deploy/docker/init-env.sh "$TMP_INIT_ENV_DIR/init-env.sh"
if bash "$TMP_INIT_ENV_DIR/init-env.sh" >/dev/null 2>&1   && [ -f "$TMP_INIT_ENV_DIR/.env" ]   && [ "$(stat -c '%a' "$TMP_INIT_ENV_DIR/.env" 2>/dev/null || stat -f '%Lp' "$TMP_INIT_ENV_DIR/.env")" = "600" ]   && grep -q '^SAND_DOCKER_PG_SUBNET=' "$TMP_INIT_ENV_DIR/.env"   && grep -q '^SAND_DOCKER_MYSQL_SUBNET=' "$TMP_INIT_ENV_DIR/.env"   && [ "$(grep '^SAND_DOCKER_PG_SUBNET=' "$TMP_INIT_ENV_DIR/.env")" != "$(grep '^SAND_DOCKER_MYSQL_SUBNET=' "$TMP_INIT_ENV_DIR/.env" | sed 's/MYSQL/PG/')" ]; then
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
for file,db_service,db_image,env_prefix,default_base,app_pw in [
 ('deploy/docker/docker-compose.pg.yml','postgres','postgres:17-alpine','PG','172.31.250','POSTGRES_APP_PASSWORD'),
 ('deploy/docker/docker-compose.mysql.yml','mysql','mysql:8.4','MYSQL','172.31.251','MYSQL_PASSWORD'),
]:
    raw=Path(file).read_text()
    data=yaml.safe_load(raw)
    services=data.get('services') or {}
    required=['server','installer','web',db_service,'redis-cache','redis-session']
    if db_service == 'postgres':
        required.append('pg-role-bootstrap')
    for name in required:
        if name not in services:
            errors.append(f'{file} 缺少服务 {name}')
    if '0.0.0.0' in raw:
        errors.append(f'{file} 仍出现 0.0.0.0 监听或绑定')
    installer=services.get('installer',{})
    if 'sandadmin-docker-install' not in ''.join(map(str,installer.get('command') or [])):
        errors.append(f'{file} installer 未执行 sandadmin-docker-install')
    if installer.get('network_mode') != f'service:{db_service}':
        errors.append(f'{file} installer 必须与数据库共用回环网络命名空间')
    build_args=(services.get('server',{}).get('build') or {}).get('args') or {}
    if build_args.get('SAND_ASSEMBLY_MANAGED_PLUGINS') != '${SAND_ASSEMBLY_MANAGED_PLUGINS:-}':
        errors.append(f'{file} server 构建未传入随镜像插件清单')
    if services.get(db_service,{}).get('image') != db_image:
        errors.append(f'{file} {db_service} 镜像不是 {db_image}')
    env=services.get('server',{}).get('environment') or {}
    if str(env.get('SANDADMIN_SERVER_PORT')) != '8791':
        errors.append(f'{file} server 端口不是 8791')
    if env.get('SANDADMIN_SERVER_LISTEN') != 'http://127.0.0.1:8791':
        errors.append(f'{file} server 默认必须只监听回环 8791')
    if str(env.get('DB_PASSWORD') or '') != '${'+app_pw+':?'+app_pw+' must be set}':
        errors.append(f'{file} server 未注入常驻业务账号口令 {app_pw}')
    if db_service == 'postgres':
        pg_env=services.get('postgres',{}).get('environment') or {}
        boot_env=services.get('pg-role-bootstrap',{}).get('environment') or {}
        if pg_env.get('POSTGRES_USER') != 'sandadmin_admin':
            errors.append(f'{file} PostgreSQL 初始化账号必须分离为 sandadmin_admin')
        if env.get('DB_USER') != 'sandadmin' or str(env.get('DB_PASSWORD') or '') == str(pg_env.get('POSTGRES_PASSWORD') or ''):
            errors.append(f'{file} 常驻业务账号不能与初始化管理账号同凭据')
        if 'POSTGRES_APP_PASSWORD' not in str(boot_env):
            errors.append(f'{file} pg-role-bootstrap 缺少业务账号口令')
    web=services.get('web',{})
    if web.get('network_mode') != 'service:server' or web.get('ports') or web.get('networks'):
        errors.append(f'{file} web 必须只共享 server 网络命名空间，不能独立发布端口')
    server=services.get('server',{})
    if server.get('ports') != ['127.0.0.1:8080:8080']:
        errors.append(f'{file} 唯一 HTTP 入口必须绑定 127.0.0.1:8080:8080')
    trusted=str(env.get('SAND_TRUSTED_PROXIES') or '')
    expected_proxy='127.0.0.1/32,${SAND_DOCKER_'+env_prefix+'_GATEWAY_IP:-'+default_base+'.1}/32,${SAND_DOCKER_EXTRA_TRUSTED_PROXIES:-}'
    if trusted != expected_proxy:
        errors.append(f'{file} server 应精确信任回环、宿主机网关和显式受控代理')
    if env.get('DB_TLS_MODE') != 'disable' or env.get('DB_INSECURE_TRANSPORT_REF') != 'docker-compose-private-network':
        errors.append(f'{file} server 缺少 Compose 私网数据库传输例外')
    for name in ['server',db_service,'redis-cache','redis-session']:
        if 'healthcheck' not in services.get(name,{}):
            errors.append(f'{file} {name} 缺少健康检查')
    if 'sandadmin-health-ready' not in str(server.get('healthcheck') or {}):
        errors.append(f'{file} server 健康检查必须使用 /health/ready 脚本')
if errors:
    print('not ok - Docker Compose 结构', file=sys.stderr)
    for e in errors:
        print('  '+e, file=sys.stderr)
    sys.exit(1)
print('ok - Docker Compose 结构、最小权限、回环绑定与就绪检查')
PY

# 文档必须指向真实交付文件，避免文档和模板漂移。
for doc in docs/install/quickstart.md docs/install/docker.md docs/install/bt-panel.md docs/install/upgrade-rollback.md; do
  reject_grep "$old_port" "$doc" "$doc 无旧端口"
done
require_grep 'docker-compose\.pg\.yml' docs/install/quickstart.md 'quickstart 引用 PG 编排'
require_grep 'docker-compose\.mysql\.yml' docs/install/docker.md 'Docker 文档引用 MySQL 编排'
require_grep 'deploy/bt-panel/nginx-bt\.conf' docs/install/bt-panel.md '宝塔文档引用宝塔模板'
require_grep 'deploy/systemd/sandadmin\.service' docs/install/bt-panel.md '宝塔文档引用 systemd 模板'
require_grep 'release-artifact\.sh install' docs/install/bt-panel.md '宝塔安装消费生产发行制品'
require_grep 'release-artifact\.sh upgrade' docs/install/upgrade-rollback.md '裸机升级消费生产发行制品'
reject_grep 'pnpm build' docs/install/bt-panel.md '宝塔安装不在生产机构建前端'
require_grep 'migrate\.php up --recovery-point' docs/install/upgrade-rollback.md '升级文档迁移先于接流量'
require_grep 'SAND_UPGRADE_RECOVERY_POINT' docs/install/upgrade-rollback.md 'Docker 升级文档要求真实恢复点'
require_grep 'bash deploy/docker/init-env.sh' docs/install/upgrade-rollback.md 'Docker 升级前补齐新增环境键'
require_grep '/health/ready' docs/install/upgrade-rollback.md '升级文档要求就绪探针'
require_grep '外部 witness' docs/install/docker.md 'Docker 文档写明 witness 阻塞说明'
require_grep '^APP_ENV=local$' deploy/docker/compose.env.example 'Compose 默认单机开箱模式'
require_grep '^\.env$' deploy/docker/.gitignore 'Docker 生成密钥文件被 Git 忽略'

if [ "$fail" -ne 0 ]; then
  echo "deploy static tests failed" >&2
  exit 1
fi

echo "deploy static tests passed"
