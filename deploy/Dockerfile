# syntax=docker/dockerfile:1

# 生产镜像：非 root、无 shell 调试工具、只携带编译后 server 与前端产物。
# 构建上下文必须是仓库根：docker build -f deploy/Dockerfile .

FROM php:8.4-cli-bookworm@sha256:93a0fed307238c5645ccff9d4b87625bd5b96fdfa987e243dab531fd6140bac8 AS phpbuild

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev libonig-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_pgsql pdo_mysql pcntl mbstring fileinfo zip gd \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 /usr/bin/composer /usr/local/bin/composer
WORKDIR /src
COPY . /src
RUN mkdir -p /opt/sandadmin \
    && cp -R /src/tools /opt/sandadmin/tools \
    && php /opt/sandadmin/tools/strip-dev.php /src \
    && cd /src/server \
    && composer install --no-dev --optimize-autoloader --no-interaction \
    && php /src/deploy/patch-jwt-env.php /src/server/config/plugin/tinywan/jwt/app.php \
    && php /opt/sandadmin/tools/strip-dev.php /src --reapply \
    && php /opt/sandadmin/tools/strip-sand-core.php /src \
    && php /opt/sandadmin/tools/strip-vendor-tests.php /src \
    && php /opt/sandadmin/tools/strip-vendor-extra.php /src \
    && cd /src/server && composer dump-autoload --no-dev --optimize --no-interaction \
    && printf '%s\n' '{"build_kind":"compiled"}' > /src/server/build-manifest.json

FROM node:24-bookworm-slim@sha256:f3690d9da7fcdea20facb2f14f08cbd0f6e442164d8b4bae44f11e850597b48f AS webbuild
WORKDIR /build
RUN corepack enable
COPY web/package.json web/pnpm-lock.yaml web/pnpm-workspace.yaml ./
COPY web/patches ./patches
RUN pnpm install --frozen-lockfile
COPY web/ ./
COPY --from=phpbuild /src/server/plugin /server/plugin
RUN pnpm build

FROM php:8.4-cli-bookworm@sha256:93a0fed307238c5645ccff9d4b87625bd5b96fdfa987e243dab531fd6140bac8

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libonig-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_pgsql pdo_mysql pcntl mbstring fileinfo zip gd \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y libpq-dev libonig-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --system --gid 10001 sandadmin \
    && useradd --system --uid 10001 --gid sandadmin --home /app --shell /usr/sbin/nologin sandadmin

WORKDIR /app/server
COPY --from=phpbuild /src/server /app/server
COPY --from=phpbuild /src/contract /app/contract
COPY --from=webbuild /build/dist/ /app/server/public/
RUN mkdir -p /app/server/runtime \
    && chown -R sandadmin:sandadmin /app/server/runtime /app/server/public \
    && chmod 0750 /app/server/runtime

USER sandadmin
EXPOSE 8787

HEALTHCHECK --interval=10s --timeout=3s --start-period=15s --retries=6 \
  CMD php -r '$live=@file_get_contents("http://127.0.0.1:8787/health/live"); $ready=@file_get_contents("http://127.0.0.1:8787/health/ready"); exit(is_string($live) && is_string($ready) ? 0 : 1);'

CMD ["php", "start.php", "start"]
