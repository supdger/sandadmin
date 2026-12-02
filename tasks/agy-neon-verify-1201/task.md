# agy-neon-verify-1201 只读验证：老板加规则后 Neon 调用是否走专线

你本身就是执行这项任务的会话，不许再开下级会话，不派任何子代理。不使用 Cursor。只用默认免费模型，不用 Claude。十分钟以内的只读验证，不照任何全局规则去做别的事。

老板 2026-12-01 22:53 原话：
> 我加进去了，你可以测测neon调用。

## 背景

前一项诊断（~/agent-work/assistant/agy-proxy-diag-1201/RESULT.md）查实：agy 请求 `daily-cloudcode-pa.googleapis.com` 和 `aicode.googleapis.com`，上午被谷歌识别为 CN 出口拒绝。老板刚在代理规则里加了三条，都指向策略组“Claude专线”：`PROCESS-NAME,agy`、`DOMAIN,daily-cloudcode-pa.googleapis.com`、`DOMAIN,aicode.googleapis.com`。

## 约束

- 只读。只允许在本任务工作目录写 RESULT.md。不改任何配置、规则、脚本、仓库，不重启或重载代理软件，不调代理软件的控制接口。
- 不输出密码、token、Key、订阅链接、代理账号、节点服务器地址。线路只写策略组名。
- agy 最多调用两次，都用最低档，提示词只让它回答 ok。

## 要做的事

1. 读 Clash Verge/mihomo 当前生效的运行配置文件（前一项诊断找到过它的位置），确认 rules 里有没有上述三条、各自指向哪个策略组、排在泛 google 规则之前还是之后。只写这三条规则原文和先后关系。再看该运行配置文件的修改时间，判断新规则是否已经重载生效（文件比 22:40 新才算）。
2. 在当前环境原样执行一次（不加任何代理变量）：
   `~/.local/bin/agy --print="只回答 ok" --model gemini-4-neon-low --print-timeout 45s`
   记录退出码、stdout、错误原文。
3. 读这次调用对应的 `~/.gemini/antigravity-cli/log/cli-*.log`（最新一份）：`aicode.googleapis.com` 的 fetchConfig / fetchLicenses 返回什么（成功、超时、还是 403 及 Detected location 的值）；`daily-cloudcode-pa.googleapis.com` 的 streamGenerateContent 是否成功；日志里有没有出现 detected_location，值是什么。原样摘录相关行，隐去任何密钥。
4. 第 2 步失败才允许再调一次，同样的命令，记录同样的内容。
5. 和 21:49 那次成功调用的日志对比：aicode.googleapis.com 那一步当时是什么结果，现在是什么结果。

## RESULT.md

第一段两三句大白话：三条规则是否已在生效配置里、Neon 调用通没通、谷歌这次识别的地区是什么（日志没写就说没写）。然后按 1 到 5 分节。写明哪些查不到（例如代理软件没有连接日志，无法直接证明这次命中了哪条规则）。

最后一行输出：
=== RUN COMPLETE ===
