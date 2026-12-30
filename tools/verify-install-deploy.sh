#!/usr/bin/env bash
# 全新目录开箱安装交付自检：静态核对部署模板、.env 边界、文档命令一致性。
# 不启动数据库、不改系统配置；有 Docker 时只做 `docker compose config` 语法渲染。
set -euo pipefail

cd "$(dirname "$0")/.."
FAILED=0

step() { printf '\n== %s ==\n' "$1"; }
fail() { printf 'FAIL: %s\n' "$1" >&2; FAILED=1; }

step "部署静态测试"
if bash tests/Deploy/deploy-static-test.sh; then
  echo "PASS: tests/Deploy/deploy-static-test.sh"
else
  fail "tests/Deploy/deploy-static-test.sh"
fi

step "脚本语法检查"
for script in \
  tools/verify-install-deploy.sh \
  tests/Deploy/deploy-static-test.sh \
  deploy/docker/init-env.sh \
  deploy/docker/install-entrypoint.sh \
  deploy/docker/bootstrap-pg-role.sh \
  deploy/docker/build-assembly.sh \
  deploy/release-artifact.sh \
  tests/Deploy/postgres-role-bootstrap-test.sh \
  tests/Deploy/release-artifact-test.sh \
  tests/Deploy/docker-install-entrypoint-test.sh \
  tests/Deploy/health-ready-test.sh \
  tests/Deploy/compose-assembly-e2e.sh \
  tests/Deploy/plugin-upgrade-e2e.sh \
  deploy/bt-panel/check-environment.sh; do
  if bash -n "$script"; then
    echo "PASS: bash -n $script"
  else
    fail "bash -n $script"
  fi
done

step "Docker Compose 语法渲染"
if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
  TMP_ENV=$(mktemp)
  trap 'rm -f "$TMP_ENV"' EXIT
  cat > "$TMP_ENV" <<'EOF'
SAND_SITE_ORIGIN=http://localhost:8080
POSTGRES_PASSWORD=verify-only
POSTGRES_APP_PASSWORD=verify-only
MYSQL_ROOT_PASSWORD=verify-only
MYSQL_PASSWORD=verify-only
REDIS_PASSWORD=verify-only
DB_CURSOR_HMAC_KEY=verify-only
SAND_CRYPTO_KEY=verify-only
SAND_INSTALL_ADMIN_PASSWORD=verify-only
EOF
  for compose_file in deploy/docker/docker-compose.pg.yml deploy/docker/docker-compose.mysql.yml; do
    if docker compose -f "$compose_file" --env-file "$TMP_ENV" config --quiet >/dev/null 2>&1; then
      echo "PASS: docker compose config $compose_file"
    else
      echo "-- docker compose config $compose_file 原始错误 --" >&2
      docker compose -f "$compose_file" --env-file "$TMP_ENV" config --quiet >/dev/null || true
      fail "docker compose config $compose_file"
    fi
  done
  rm -f "$TMP_ENV"
  trap - EXIT
else
  echo "SKIP: 未找到 Docker Compose，已完成 YAML 结构静态校验"
fi

step "Dockerfile 生产剔除核对"
if grep -q 'tools/strip-dev.php /src --verify' deploy/docker/Dockerfile.server \
  && grep -qx 'rm server/plugin/sandadmin/tests' tools/dev-only-paths.txt; then
  echo "PASS: 生产镜像按统一清单剔除测试目录"
else
  fail "Dockerfile.server 未按统一清单剔除测试目录"
fi
if grep -q -- '--no-dev' deploy/docker/Dockerfile.server; then
  echo "PASS: Composer 生产依赖安装使用 --no-dev"
else
  fail "Dockerfile.server 缺少 composer --no-dev"
fi

step "文档与模板端口核对"
old_port='87''87'
if grep -R "$old_port" deploy docs/install server/.env.example admin-web/.env.example >/dev/null 2>&1; then
  grep -R -n "$old_port" deploy docs/install server/.env.example admin-web/.env.example >&2 || true
  fail "发现旧端口 $old_port"
else
  echo "PASS: 未发现旧端口 $old_port"
fi
for file in deploy/nginx/sandadmin.conf deploy/bt-panel/nginx-bt.conf; do
  if grep -q 'proxy_pass http://127.0.0.1:8791;' "$file"; then
    echo "PASS: $file 反代 127.0.0.1:8791"
  else
    fail "$file 反代目标错误"
  fi
done

step "结果"
if [ "$FAILED" -ne 0 ]; then
  echo "FAIL: 安装部署交付自检未通过" >&2
  exit 1
fi

echo "PASS: 安装部署交付自检通过"
