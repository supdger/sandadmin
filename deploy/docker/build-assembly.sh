#!/usr/bin/env bash
# 镜像构建阶段生成随镜像的签名装配并激活，只在 Dockerfile.server 的构建阶段执行。
#   build-assembly.sh <源码树> [受管插件，逗号分隔]
#
# 签名密钥每次构建现场生成，只活在本次 RUN 的临时目录里，签完即删；镜像只留公钥，
# 用来让启动守卫发现镜像内容被改动。它不证明镜像来自谁，来源核验看镜像摘要或镜像签名。
# kid 不带 official- 前缀，因此这把公钥不能充当插件包的官方信任钥。
set -euo pipefail

SRC=${1:?缺少源码树路径}
PLUGINS=${2:-}
SERVER="$SRC/server"
ASSEMBLY="$SERVER/assembly"
TRUST_ROOT="$SERVER/plugin/sandadmin/config/package-trust-root.json"
KEY_ID="docker-image-build"

if [ -e "$ASSEMBLY" ]; then
  echo "FAIL 源码树已带 server/assembly，拒绝复用来历不明的装配" >&2
  exit 1
fi

# 启动守卫会拒绝未登记的插件配置；带了目录却没声明的镜像必然起不来，在构建时就拦下。
for plugin_dir in "$SERVER"/plugin/*/; do
  plugin=$(basename "$plugin_dir")
  if [ "$plugin" = "sandadmin" ]; then
    continue
  fi
  case ",${PLUGINS// /}," in
    *",$plugin,"*) ;;
    *)
      echo "FAIL server/plugin/$plugin 没有列入 SAND_ASSEMBLY_MANAGED_PLUGINS；要随镜像发布就补进清单，不要就移出 server/plugin/" >&2
      exit 1
      ;;
  esac
done

KEY_DIR=$(mktemp -d)
trap 'rm -rf "$KEY_DIR"' EXIT
chmod 0700 "$KEY_DIR"

mkdir -p "$SERVER/config/plugin/sandadmin"
cat > "$SERVER/config/plugin/sandadmin/assembly.php" <<'PHP'
<?php

declare(strict_types=1);

return [
    'enabled' => true,
];
PHP

php -r '
require $argv[1] . "/vendor/autoload.php";
$pair = sodium_crypto_sign_keypair();
$public = sodium_crypto_sign_publickey($pair);
$trust = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$trust["keys"][] = [
    "kid" => $argv[4],
    "alg" => "Ed25519",
    "public_key" => base64_encode($public),
    "fingerprint" => Sandadmin\Module\Package\PackageTrustKey::fingerprintFor($public),
];
$encoded = json_encode($trust, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (file_put_contents($argv[2], $encoded . "\n") === false
    || file_put_contents($argv[3], base64_encode(sodium_crypto_sign_secretkey($pair))) === false) {
    fwrite(STDERR, "FAIL 无法写入装配签名材料\n");
    exit(1);
}
' "$SERVER" "$TRUST_ROOT" "$KEY_DIR/assembly.key" "$KEY_ID"

ARGS=(--assembly "$ASSEMBLY" --build-kind compiled --trust-root "$TRUST_ROOT"
  --signing-key-file "$KEY_DIR/assembly.key" --signing-key-id "$KEY_ID"
  --refresh-host-artifacts --activate)
if [ -n "$PLUGINS" ]; then
  ARGS+=(--plugin-set-mode instance --managed-plugins "$PLUGINS")
else
  ARGS+=(--plugin-set-mode host_baseline)
fi
php "$SRC/tools/contract-build" "${ARGS[@]}"

rm -rf "$ASSEMBLY/.publish"
chmod -R a-w "$ASSEMBLY"
