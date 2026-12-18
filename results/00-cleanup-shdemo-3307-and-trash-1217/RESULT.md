# 清理 3307 独立 MySQL 与 sh-demo 验收垃圾结果

## 3307 进程处理
```
FOUND_3307_PID=97649 CMD=/opt/homebrew/bin/mysqld --datadir=/Users/code/htdocs/shenghai/sh-demo/mysql8.4/data --port=3307 --bind-address=127.0.0.1 --socket=/tmp/mysql-shdemo-3307.sock
AFTER_3307: CLEAN_NOT_LISTENING
```

## 已清理项
- /Users/code/htdocs/shenghai/sh-demo/mysql8.4/data
- /tmp/mysql-shdemo-3307.log
- /tmp/shdemo-webman-8791.log
- /tmp/shdemo-vite-5174.log
- /Users/code/htdocs/shenghai/sh-demo/output
- /Users/code/htdocs/shenghai/sh-demo/install-logs
- /Users/code/htdocs/shenghai/sh-demo/RESULT.md
- /Users/code/htdocs/shenghai/sh-demo/1x-install-bugs.md
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/output
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/RESULT.md
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/web/output

## sh-demo 目录现况
```
total 832
drwxr-xr-x@  9 supdger  staff     288 Dec 17 19:02 .
drwxr-xr-x  16 supdger  staff     512 Sep  3 00:44 ..
-rw-r--r--@  1 supdger  staff   10244 Dec 17 18:51 .DS_Store
drwxr-xr-x  17 supdger  staff     544 Dec 15 16:25 .git
drwxr-xr-x@ 14 supdger  staff     448 Jul 24 00:50 .idea
-rw-r--r--   1 supdger  staff  389940 Dec 16 20:07 demo-db-backup-20261216.sql
drwxr-xr-x@  5 supdger  staff     160 Dec 17 19:02 mysql8.4
-rw-r--r--@  1 supdger  staff   16931 Dec 16 10:19 OA-剩余待做项.md
drwxr-xr-x@ 32 supdger  staff    1024 Dec 17 19:02 sandadmin
```

=== RUN COMPLETE ===
