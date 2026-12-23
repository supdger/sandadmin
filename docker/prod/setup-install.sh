#!/bin/sh
# docker-compose.prod.yml 的一次性首装入口：先在容器内检查必需变量，再执行 CLI 安装。
# 密码只经环境变量传给安装器，不写进命令行；缺失时直接失败，绝不让安装器随机生成并打印到日志。
set -eu

missing=""
need() {
    eval "value=\${$1:-}"
    # 只检查、不裁剪：空白字符可以是口令内容，但纯空白口令必须拒绝；
    # 任何 trim 都会让应用拿到的口令和数据库容器初始化口令不一致。
    if [ -z "$value" ] || [ -z "$(printf '%s' "$value" | tr -d '[:space:]')" ]; then
        missing="$missing $1"
    fi
}

need SAND_DB_TYPE
need SAND_DB_HOST
need SAND_DB_PORT
need SAND_DB_NAME
need SAND_DB_USER
need SAND_INSTALL_DB_PASSWORD
need SAND_INSTALL_ADMIN_PASSWORD
need SAND_ADMIN_USERNAME
need SAND_ADMIN_PHONE
need SAND_ADMIN_NICKNAME

if [ -n "$missing" ]; then
    echo "missing required setup variables:$missing" >&2
    exit 2
fi
if [ ! -r /run/db-tls/ca.crt ]; then
    echo "missing readable database CA at /run/db-tls/ca.crt" >&2
    exit 2
fi

# 数据库容器健康检查只代表进程活着；首装前必须用同一账号和 verify-full TLS
# 完成一次真实 SELECT 1，避免数据库初始化窗口里让安装器半截失败。
php /usr/local/bin/setup-db-wait.php

exec php webman sand:install \
    --db-type="$SAND_DB_TYPE" \
    --db-host="$SAND_DB_HOST" \
    --db-port="$SAND_DB_PORT" \
    --db-name="$SAND_DB_NAME" \
    --db-user="$SAND_DB_USER" \
    --db-tls-mode=verify-full \
    --db-tls-ca=/run/db-tls/ca.crt \
    --admin-username="$SAND_ADMIN_USERNAME" \
    --admin-phone="$SAND_ADMIN_PHONE" \
    --admin-nickname="$SAND_ADMIN_NICKNAME" \
    --no-interaction
