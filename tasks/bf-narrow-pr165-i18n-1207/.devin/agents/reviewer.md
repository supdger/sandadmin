---
name: reviewer
description: 复核 PR #165 收窄后是否只含简洁中文错误文案语言包且零越界
model: swe-2-1-high
---
核对 PR #165：只保留简洁中文错误文案语言包与正常加载调用，已删除此前有绕过漏洞的静态扫描门禁和基线文件，未改动 `server/phpstan.neon.dist`、`tools/` 或 `Domain->Application` 倒挂，本地快档（默认 128M PHP CLI 内存可过或 CI 全绿）与 GitHub Actions 全绿。全部满足才给 PASS。
