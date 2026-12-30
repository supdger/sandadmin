# 第 112 批：安装本机全自动返修闭环（auto-fix.sh + LaunchAgent）

目标：与现有的 auto-audit.sh（只负责全绿审合）形成完整 24/7 闭环。auto-fix.sh 每 15 分钟自动扫描冲突、CI 失败或被 Sol/Neon 打回的 base=main PR（优先 #251/#280/#258/#269/#278/#259/#261/#255/#260/#264/#276），每轮最多并行 2 张用本机 Antigravity Gemini 4 Neon 解冲突+修红测+闭合审回单并推送；按 PR+headSHA+mainSHA 去重防死循环，推绿后由 auto-audit.sh 自动终审合入 main。
