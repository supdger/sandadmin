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
# PHP 探测自身 110 秒退出；外层 timeout 是防止驱动卡死的硬保险：
# 115 秒先发 TERM，最多再留 5 秒收尾后 KILL，总耗时不超过文档承诺的 120 秒。
set +e
timeout --kill-after=5 115 php /usr/local/bin/setup-db-wait.php
probe_code=$?
set -e
if [ "$probe_code" -ne 0 ]; then
    if [ "$probe_code" -eq 124 ]; then
        echo "database readiness probe exceeded its 120-second hard limit; install refused to start" >&2
    fi
    exit "$probe_code"
fi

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
