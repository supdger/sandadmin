# 第 110 批：根治 main 上 nesbot/carbon (<3.17.0) 12月26日新漏洞导致的全局 dependency-audit 红灯

目标：升级 server/composer.lock 中 nesbot/carbon 到 >=3.17.0，跑 composer audit --locked 通过后提 PR、等 CI 全绿并合入 main，彻底消除所有 PR 的 dependency-audit 拦截。
