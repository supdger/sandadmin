# SandAdmin 1.x 生产运行时基础镜像。
# 镜像只提供 PHP 运行扩展；SandAdmin 编译制品由 docker-compose.prod.yml
# 在启动时以只读方式挂到 /opt/sandadmin，不把源码复制进镜像层。
FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates libpq5 libonig5 libjpeg62-turbo libpng16-16 libfreetype6 \
        libpq-dev libonig-dev libjpeg-dev libpng-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" fileinfo gd mbstring opcache pcntl posix sockets pdo_mysql pdo_pgsql \
    && pecl install redis-6.3.0 \
    && docker-php-ext-enable redis \
    && apt-get purge -y libpq-dev libonig-dev libjpeg-dev libpng-dev libfreetype6-dev \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/sandadmin/server
CMD ["php", "start.php", "start"]
