# 查找 3307 MySQL 并导出 SQL 结果

## 导出输出
```
STATUS=OK
MYSQL_VERSION=8.4.13
DATABASE=sandadmin
TABLES=72
ROWS=612
SIZE_BYTES=389940
DUMP_FILE=/Users/code/htdocs/shenghai/sh-demo/demo-db-backup-20261216.sql
```

## 启动尝试
 LAUNCHING_MYSQLD=/opt/homebrew/bin/mysqld DATADIR=/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data

## 进程与监听
```
_mysql             885   0.1  0.0 489290528   4208   ??  Ss   10:58AM   1:13.61 /usr/local/mysql/bin/mysqld --user=_mysql --basedir=/usr/local/mysql --datadir=/usr/local/mysql/data --plugin-dir=/usr/local/mysql/lib/plugin --log-error=/usr/local/mysql/data/mysqld.local.err --pid-file=/usr/local/mysql/data/mysqld.local.pid --keyring-file-data=/usr/local/mysql/keyring/keyring --early-plugin-load=keyring_file=keyring_file.so
supdger          97265   0.0  0.0 488781504   2064   ??  S     8:07PM   0:00.00 bash /Users/supdger/agent-work/assistant/runjob.sh 00-find-and-dump-mysql3307-1216
--- LISTEN ---

```

## 数据目录与 mysqld 路径
```
DATADIR_HITS:
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/sandadmin
/Users/code/htdocs/shenghai/sh-demo/sandadmin
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin
/Users/supdger/agent-work/assistant/1c-contract-m05-1119/repo/sandadmin
/Users/supdger/agent-work/assistant/goal-step2-line2-replica-plugin-1207/sandadmin
/Users/supdger/agent-work/assistant/goal-step2-line6-version-cursor-1207/sandadmin
/Users/supdger/agent-work/assistant/goal-approval-1202/sandadmin
/Users/supdger/agent-work/assistant/local-live-bench-drill-1208/sandadmin
/Users/supdger/agent-work/assistant/local-accept-pr197-web-1208/sandadmin
/Users/supdger/agent-work/assistant/goal-step2-line4-idgen-compat-1207/sandadmin
/Users/supdger/agent-work/assistant/fe-batch1b-b1-1130/sandadmin
/Users/supdger/agent-work/assistant/10b-rebase-pr110-1119/sandadmin
/Users/supdger/agent-work/assistant/3a-http-security-mw-1119/sandadmin
/Users/supdger/agent-work/assistant/upload-1119/sandadmin
/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207/sandadmin
/Users/supdger/agent-work/assistant/fix-pr194-astra-r3-1208/sandadmin
/Users/supdger/agent-work/assistant/rebase-pr113-main-1128/sandadmin
/Users/supdger/agent-work/assistant/goal-step2-line1-tls-conn-1207/sandadmin
/Users/supdger/agent-work/assistant/2e-id-generator-1119/sandadmin
/Users/supdger/agent-work/assistant/goal-expand-leftovers-124-1201/sandadmin
/Users/supdger/agent-work/assistant/goal-perf-free-1206b/sandadmin
/Users/supdger/agent-work/assistant/fix-pr197-astra-r2-1209/sandadmin
/Users/supdger/agent-work/assistant/rebase-pr115-main-1128/sandadmin
/Users/supdger/agent-work/assistant/goal-step2-line3-cache-lock-1207/sandadmin
/Users/supdger/agent-work/assistant/fix-pr190-astra-r2-1208/sandadmin
/Users/supdger/agent-work/assistant/rebase-pr118-main-1128/sandadmin
/Users/supdger/agent-work/assistant/fix-pr194-astra-r2-1208/sandadmin
/Users/supdger/agent-work/assistant/fe-batch1b-b4-1130/sandadmin
/Users/supdger/agent-work/assistant/fix-pr196-astra-r3-1209/sandadmin
/Users/supdger/agent-work/assistant/slow-pg-15-17-fix-1128/sandadmin
/Users/supdger/agent-work/assistant/rebase-pr113-after-116-1128/sandadmin
/Users/supdger/agent-work/assistant/11b-threat-model-1119/sandadmin
/Users/supdger/agent-work/assistant/goal-step1-i18n-1206/sandadmin
/Users/supdger/agent-work/assistant/1x-skills-1119/sandadmin
/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/sandadmin
/Users/supdger/agent-work/assistant/fix-pr189-astra-r7-1208/sandadmin
/Users/supdger/agent-work/assistant/11d-ops-standards-1119/sandadmin
/Users/supdger/agent-work/assistant/2d-security-docs-1119/sandadmin
/Users/supdger/agent-work/assistant/12g-observability-base-1119/repo/sandadmin
/Users/supdger/agent-work/assistant/fix-pr189-ci-1208/sandadmin
/Users/supdger/agent-work/assistant/6d-fix-pr107-secmw-1119/sandadmin
/Users/supdger/agent-work/assistant/dep-audit-fix-1206/sandadmin
/Users/supdger/agent-work/assistant/2a-pkgops-m1m4-1119/sandadmin
/Users/supdger/agent-work/assistant/goal-batch1a-finish-1202/sandadmin
/Users/supdger/agent-work/assistant/goal-step2-b2-runtime-1207/sandadmin
/Users/supdger/agent-work/assistant/goal-pilot-plan-1201/sandadmin
/Users/supdger/agent-work/assistant/fe-batch1a-complete-1130/sandadmin
/Users/supdger/agent-work/assistant/fe-batch1b-b2-1130/sandadmin
/Users/supdger/agent-work/assistant/12b-route-perm-gate-1119/repo/sandadmin
/Users/supdger/agent-work/assistant/goal-fix-sol-pr169-pr173-1207/sandadmin
/Users/supdger/agent-work/assistant/3j-design-standard-1119/sandadmin
/Users/supdger/agent-work/assistant/fe-batch1b-b3-1130/sandadmin
/Users/supdger/agent-work/assistant/audit-step1-neon-step2-sol-1207/sandadmin
/Users/supdger/agent-work/assistant/goal-fix-pr168-migrator-1207b/sandadmin
/Users/supdger/agent-work/assistant/12a-runtime-context-1119/repo/sandadmin
/Users/supdger/agent-work/assistant/infra-dev-only-specs-1201/sandadmin
/Users/supdger/agent-work/grokbot/env-iso-1117/sandadmin
/Users/supdger/agent-work/grokbot/wf-align-1117/sandadmin
/Users/supdger/agent-work/grokbot/license-scan-1115/repos/sandadmin
/Users/supdger/agent-work/grokbot/1x-devlogin-1111/sandadmin
/Users/supdger/agent-work/grokbot/sandai-050-phase2-1111/wt/sandadmin
/Users/supdger/agent-work/grokbot/smoke-prod-1118/sandadmin
/Users/supdger/agent-work/grokbot/license-a-1109/repos/sandadmin
/Users/supdger/agent-work/grokbot/sandai-0410-p2/repos/sandadmin
/Users/supdger/agent-work/grokbot/1x-biz-a-check-1111/sandadmin
/Users/supdger/agent-work/grokbot/1x-biz-a-1111/sandadmin
/Users/supdger/agent-work/grokbot/pkg-sync-0225-1111/sandadmin
/Users/supdger/agent-work/grokbot/pkgops-1118/sandadmin
/Users/supdger/agent-work/grokbot/sandai-050-phase2b-1111/wt/sandadmin
/Users/supdger/agent-work/grokbot/sandai-050-b2-1111/repos/sandadmin
/Users/supdger/agent-work/grokbot/sandai-0410-uxfix/deploy-backup/sandadmin
/Users/supdger/agent-work/grokbot/1x-backend-align-1110/repos/sandadmin
/Users/supdger/agent-work/grokbot/fe-1x/sandadmin
/Users/supdger/agent-work/grokbot/1x-design-rev-1109/src/sandadmin
/Users/supdger/agent-work/grokbot/contract2-1117/repo/sandadmin
/Users/supdger/agent-work/grokbot/pkgops-reverify-1118/sandadmin
/Users/supdger/agent-work/grokbot/j1-iface-1118/sandadmin
/Users/supdger/agent-work/grokbot/sandai-0410/repos/sandadmin
/Users/supdger/agent-work/grokbot/seclog-warn-8809904-1118/sandadmin
/Users/supdger/agent-work/grokbot/patches-in/sandadmin-security-p0/sandadmin
/Users/supdger/agent-work/grokbot/logrot-8809904-1118/sandadmin
/Users/supdger/agent-work/grokbot/pkg-sync-0225-check3-1111/sandadmin
/Users/supdger/agent-work/grokbot/pkgops-accept-1118/sandadmin
/Users/supdger/agent-work/grokbot/env-accept-1118/sandadmin
/Users/supdger/agent-work/grokbot/pkgops-probe-1118/sandadmin
/Users/supdger/agent-work/grokbot/sandai-050-devlogin-1111/work/sandadmin
/Users/supdger/agent-work/grokbot/1x-table-audit-1109/src/sandadmin
/Users/supdger/agent-work/grokbot/pkg-sync-0225-check2-1111/sandadmin
/Users/supdger/agent-work/grokbot/1x-ddl-tidy-1111/sandadmin
/Users/supdger/agent-work/grokbot/sec-release-1116/repos/sandadmin
/Users/supdger/agent-work/grokbot/main-fix-1111/sandadmin
/Users/supdger/agent-work/grokbot/pkg-sync-0225-fix-1111/sandadmin
/Users/supdger/agent-work/grokbot/sec-followup-1116/repos/sandadmin
/Users/supdger/agent-work/grokbot/sandai-050-b1/repos/sandadmin
/Users/supdger/agent-work/grokbot/pkgops-8809904-reverify-1118/sandadmin
/Users/supdger/agent-work/grokbot/env-iso2-1117/sandadmin
/Users/supdger/agent-work/grokbot/agents-md-1110/repos/sandadmin
/Users/supdger/agent-work/grokbot/pkg-sync-0225-check-1111/sandadmin
/Users/supdger/agent-work/pub-sandadmin/server/plugin/sandadmin
MYSQLD_PATHS:
/opt/homebrew/bin/mysqld
/opt/homebrew/opt/mysql@8.4/bin/mysqld
/usr/local/mysql/bin/mysqld
/usr/local/mysql/bin/mysqld
/usr/local/mysql-8.0.41-macos15-arm64/bin/mysqld
DEMO_FILES:
/Users/code/htdocs/shenghai/sh-demo/mysql8.4
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/log/mysqld.out
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/log/mysqld-error.log
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/#innodb_temp
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/#innodb_redo
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/mysql.ibd
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/mysql
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/mysql_upgrade_history
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/#ib_16384_1.dblwr
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/#ib_16384_0.dblwr
/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data/auto.cnf
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/assert-security-headers.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/skill-sync.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/check-strict-types.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/check-baseline-shrink.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/check-db-schema.php
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/rollback-release.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/pre-merge.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/check-db-change.php
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tools/build-release.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/deploy/compose.fullstack.mysql.yml
/Users/code/htdocs/shenghai/sh-demo/sandadmin/deploy/compose.mysql.yaml
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tests/pre-merge-db-config-test.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tests/pre-merge-baseline-test.sh
/Users/code/htdocs/shenghai/sh-demo/sandadmin/tests/rollback-release-test.sh
/Users/code/htdocs/shenghai/sh-demo/.git/objects/db
/Users/code/htdocs/shenghai/sh-demo/install-logs/spatial-smoke-db-proof-20261215091934.log
/Users/code/htdocs/shenghai/sh-demo/install-logs/db-counts-final.log
TMP_MYSQL:
srwxrwxrwx  1 _mysql  wheel  0 Dec 16 10:58 /tmp/mysql.sock
-rw-------  1 _mysql  wheel  4 Dec 16 10:58 /tmp/mysql.sock.lock
srwxrwxrwx  1 _mysql  wheel  0 Dec 16 10:58 /tmp/mysqlx.sock
-rw-------  1 _mysql  wheel  4 Dec 16 10:58 /tmp/mysqlx.sock.lock
ENV_SAFE:
DB_TYPE=mysql
DB_HOST=127.0.0.1
DB_PORT=3307
DB_CONNECT_TIMEOUT=2
DB_NAME=sandadmin
DB_USER=sandadmin
DB_PASSWORD=***REDACTED***
DB_PREFIX=
DB_CURSOR_HMAC_KEY=v0H0JHvF1W2b3yniHRSUXeJMpk9MWXyzfc4QTS3iBcE=
DB_REQUIRE_DEPT_VERSION=false
DB_CHARSET=utf8mb4
DB_COLLATION=utf8mb4_0900_ai_ci
DB_CONNECTION_MODE=direct
DB_ALLOW_INSECURE_TRANSPORT=false
DB_SLOW_QUERY_MS=1000
```

=== RUN COMPLETE ===
