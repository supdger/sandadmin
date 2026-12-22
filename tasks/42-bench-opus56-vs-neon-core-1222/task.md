# 限时可控额度同题盲测：Claude Opus 5.6 vs Gemini 4 Neon 写 SandAdmin 1.x 核心代码能力对比（GPT Sol 匿名评审）
本任务通过 run.sh 直接执行单轮限时核心编码对比测试：
1. 自动核对本机 Devin CLI / Claude CLI 中 Opus 5.6 确切模型 ID（未找到 5.6 则立即中止并回报模型列表，绝不降级跑 5.5）。
2. 让 Opus 5.6 与 Neon 各自单次生成同一份 SandAdmin 1.x 核心安全模块（多命名空间 SQL 归属守卫 + 插件 ZIP 准入与双库兼容门禁 + 租约 Fencing 状态机，纯 PHP 8.3 单文件，禁止浏览无关目录以严控耗时和额度）。
3. 运行 18 项对抗性 PHP 8.3 边界与安全实测（含多对象 DROP、注释/字面量绕过、ZipSlip、符号链接、双库 fail-closed、失权租约防写）。
4. 去标识化后交本机 GPT（gpt-6.2-sol high）匿名盲审打分，输出完整对比结论。
