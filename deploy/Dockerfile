# syntax=docker/dockerfile:1

# 生产镜像：非 root、无 shell 调试工具、只携带编译后 server 与前端产物。
# 构建上下文必须是仓库根：docker build -f deploy/Dockerfile .

FROM php:8.4-cli-bookworm AS phpbuild

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev libonig-dev \
    && docker-php-ext-install pdo_pgsql pdo_mysql pcntl mbstring fileinfo \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /src
COPY . /src
RUN php /src/tools/strip-dev.php /src \
    && cd /src/server \
    && composer install --no-dev --optimize-autoloader --no-interaction \
    && php /src/tools/strip-dev.php /src --reapply \
    && php /src/tools/strip-sand-core.php /src \
    && php /src/tools/strip-vendor-tests.php /src \
    && php /src/tools/strip-vendor-extra.php /src \
    && cd /src/server && composer dump-autoload --no-dev --optimize --no-interaction \
    && printf '%s\n' '{"build_kind":"compiled"}' > /src/server/build-manifest.json

FROM node:24-bookworm-slim AS webbuild
WORKDIR /build
RUN corepack enable
COPY web/package.json web/pnpm-lock.yaml ./
RUN pnpm install --frozen-lockfile
COPY web/ ./
COPY --from=phpbuild /src/server/plugin /server/plugin
RUN pnpm build

FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libonig-dev \
    && docker-php-ext-install pdo_pgsql pdo_mysql pcntl mbstring fileinfo \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y libpq-dev libonig-dev \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --system --gid 10001 sandadmin \
    && useradd --system --uid 10001 --gid sandadmin --home /app --shell /usr/sbin/nologin sandadmin

WORKDIR /app/server
COPY --from=phpbuild /src/server /app/server
COPY --from=webbuild /build/dist/ /app/server/public/
RUN mkdir -p /app/server/runtime \
    && chown -R sandadmin:sandadmin /app/server/runtime /app/server/public \
    && chmod 0750 /app/server/runtime

USER sandadmin
EXPOSE 8787

HEALTHCHECK --interval=10s --timeout=3s --start-period=15s --retries=6 \
  CMD php -r '$live=@file_get_contents("http://127.0.0.1:8787/health/live"); $ready=@file_get_contents("http://127.0.0.1:8787/health/ready"); exit(is_string($live) && is_string($ready) ? 0 : 1);'

CMD ["php", "start.php", "start"]
