# SandAdmin 1.x 生产运行时基础镜像。
# 镜像只提供 PHP 运行扩展；SandAdmin 编译制品由 docker-compose.prod.yml
# 在启动时以只读方式挂到 /opt/sandadmin，不把源码复制进镜像层。
FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates libpq5 libonig5 libpq-dev libonig-dev \
    && docker-php-ext-install -j"$(nproc)" fileinfo mbstring opcache pcntl posix sockets pdo_mysql pdo_pgsql \
    && apt-get purge -y libpq-dev libonig-dev \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/sandadmin/server
CMD ["php", "start.php", "start"]
