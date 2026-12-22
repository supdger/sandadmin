# 本机 LuLu 与代理规则排查结果（百度 / 宝塔）

## 1. 实测网络连通性（当前环境）
```
--- curl baidu.com ---
HTTP/1.1 200 OK
Cache-Control: private, no-cache, no-store, proxy-revalidate, no-transform
Content-Length: 0
Content-Type: text/html
Pragma: no-cache
Server: bfe
Date: Tue, 22 Dec 2026 06:27:58 GMT

--- curl bt.cn ---
HTTP/2 302 
server: openresty
date: Tue, 22 Dec 2026 06:27:58 GMT
content-type: text/html
location: https://www.bt.cn/new/index.html
set-cookie: server_session_138a2749=80a72f1da9c84e7be153964104d42fbe; Max-Age=864000; HttpOnly; path=/; Secure; SameSite=Lax
strict-transport-security: max-age=31536000; includeSubdomains; preload
strict-transport-security: max-age=31536000
strict-transport-security: max-age=31536000

--- env proxy ---
```

## 2. LuLu 偏好设置与黑名单配置
```
{
    NSNavPanelExpandedSizeForOpenMode = "{880, 448}";
    NSOSPLastRootDirectory = {length = 676, bytes = 0x626f6f6b a4020000 00000510 40000000 ... 04000000 00000000 };
}
total 72
drwxr-xr-x@ 4 root  wheel    128 Dec 21 22:02 .
drwxr-xr-x@ 3 root  wheel     96 Dec  9 01:34 ..
-rw-r--r--@ 1 root  wheel   1058 Dec 21 22:02 preferences.plist
-rw-r--r--@ 1 root  wheel  32255 Dec  9 02:13 rules.plist
```

## 3. LuLu 规则文件排查（搜索 baidu / bt.cn / block / 浏览器）
```
/Library/Objective-See/LuLu/rules.plist: Invalid object in plist for JSON format
```

## 4. 代理规则（Clash/Mihomo/FlClash）排查是否误杀 baidu / bt.cn
```
Found proxy dir: /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_01-49-56-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_19-08-59-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_23-06-23-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_23-04-42-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_22-55-32-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_21-56-11-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_23-15-32-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_23-09-21-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_20-29-54-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_05-54-56-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_23-43-11-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_01-20-53-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-18_01-47-25-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_01-43-56-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-15_20-46-45-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-13_23-12-51-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-15_20-44-58-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_01-15-11-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-10_01-24-05-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/clash-verge-rev-backup/macos-backup-2026-12-15_20-43-13-auto-script.zip matches
Binary file /Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/ASN.mmdb matches
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:760:doudou.commarscode.cnmcbaas.workmcdemo.showmchost.guru	mcprev.cntcwqqdy.guruyuanqi.tencent.comyuanbao.tencent.comhunyuan.tencent.commarscode.com.cntrae.com.cnchatterfly.tencent.comxinghuo.xfyun.cnyiyan.baidu.comtongyi.aliyun.comqianwen.aliyun.com
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:835:zattoo.combaidu.jp
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:1734:aiqicha.cnqichamao.comqcc.comqichacha.com	qixin.comjindidata.comtianyancha.comaiqicha.baidu.com
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:2621:115cdn.net	123pan.cn	wss.emailc-t.work	cowcs.comcowtransfer.combaidupan.comilanzou.comlanosso.com
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:2626:wss.ccyunpan.aliyun.comyun.139.compan.xunlei.compan.quark.cnpan.baidu.comcloud.189.cn
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:2907:aiqicha.cnaiqicha.comaiqicha.baidu.com
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:3501:	telemetryadscdn.baidu.com
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:3503:adsafd.baidu.com
/Users/supdger/Library/Application Support/io.github.clash-verge-rev.clash-verge-rev/geosite.dat:3504:adsafdconf.baidu.com
```

## 5. 队列中 37 / 39 当前状态
```
=== 37-swe-oa-03b051-03b053-project-preliminary-1221 ===
[Mon Dec 21 19:31:20 PST 2026] start 37-swe-oa-03b051-03b053-project-preliminary-1221
我先按任务原话收口边界：本次只做 OA 模块 1 最后三条——项目前期档案、前期资料补录、项目角色管理；包含真实表、真实接口、真实页面、权限隔离、附件能力和测试，不做无关重构，也不碰宿主其他仓库。现在先建立临时仓库基线，再按后端、前端、验收拆分派发。=== 39-fix-mac-lulu-baidu-bt-1221 ===
[Mon Dec 21 21:52:37 PST 2026] start 39-fix-mac-lulu-baidu-bt-1221
我会按“只查网络过滤、不用 sudo、不碰仓库”的边界并行排查 LuLu 与代理分流；能安全直接改的用户配置会先备份再改，root 保护项只精确定位。

两个排查代理仍在扫描本机配置；这一步主要在追踪 plist、规则提供器和历史改动引用，我继续等它们返回可复核证据。

后台扫描耗时异常，我先做一次只读进程/产物核查，确认它们是否卡在大范围递归扫描或已经产生备份/修改。```

=== RUN COMPLETE ===
