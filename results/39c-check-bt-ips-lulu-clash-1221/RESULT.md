# 宝塔面板地址与 LuLu / Clash 拦截链路实查

## 1. 本机直连 vs 代理实测
```
--- direct curl 112.6.94.40:21303 ---
HTTP/1.1 404 NOT FOUND
Content-Type: text/plain; charset=utf-8
Server: nginx
Content-Length: 0
Date: Tue, 22 Dec 2026 06:47:07 GMT

--- direct curl 27.223.31.83:19160 ---
HTTP/1.1 404 NOT FOUND
Content-Type: text/plain; charset=utf-8
Server: nginx
Connection: keep-alive
Content-Length: 0
Date: Tue, 22 Dec 2026 06:46:38 GMT

--- default curl (with env/system) 112.6.94.40:21303 ---
HTTP/1.1 404 NOT FOUND
Content-Type: text/plain; charset=utf-8
Server: nginx
Content-Length: 0
Date: Tue, 22 Dec 2026 06:47:07 GMT

--- default curl (with env/system) 27.223.31.83:19160 ---
HTTP/1.1 404 NOT FOUND
Content-Type: text/plain; charset=utf-8
Server: nginx
Connection: keep-alive
Content-Length: 0
Date: Tue, 22 Dec 2026 06:46:38 GMT

--- scutil --proxy ---
<dictionary> {
  FTPPassive : 1
  HTTPEnable : 0
  HTTPSEnable : 0
  HTTPSUser : 14ad067e0f42a
  HTTPUser : 14ad067e0f42a
  ProxyAutoConfigEnable : 0
  SOCKSEnable : 0
}
--- listening proxy ports ---
clash-ver 68530 supdger   10u  IPv4  0x38ac9f6ad3febd0      0t0  TCP 127.0.0.1:49567 (LISTEN)
```

## 2. LuLu preferences.plist（完整内容）
```
{
  "alertLastRuleDuration" => 101
  "alertLastRuleScope" => 0
  "alertShowOptions" => 0
  "allowApple" => true
  "allowDNS" => true
  "allowInstalled" => true
  "allowList" => ""
  "allowLocalHost" => true
  "allowSimulatorApps" => false
  "blockList" => ""
  "blockMode" => false
  "disabled" => false
  "installTime" => 2026-12-09 09:34:51 +0000
  "noIconMode" => false
  "noupdateMode" => false
  "noVTMode" => false
  "passiveMode" => true
  "passiveModeAction" => 0
  "passiveModeRules" => 0
  "useAllowList" => 0
  "useBlockList" => 0
}
```

## 3. LuLu rules.plist 关键拦截规则排查
```
plist type: <class 'dict'> keys: 4
KEY: $archiver
MATCH Chrome: 16 times
MATCH Safari: 1 times
MATCH mihomo: 6 times
MATCH clash: 8 times
```

## 4. Clash Verge 活跃配置与规则
```
total 74584
drwxr-xr-x@  27 supdger  staff       864 Dec 21 22:51 .
drwx------+ 125 supdger  staff      4000 Dec 21 20:59 ..
-rw-r--r--@   1 supdger  staff      6148 Oct 19 22:11 .DS_Store
drwxr-xr-x@   3 supdger  staff        96 Dec 16 21:28 .original_dns
-rw-r--r--@   1 supdger  staff         0 Sep 20 21:18 .update-interval-migrated
-rw-r--r--@   1 supdger  staff   9076527 Dec 15 04:32 ASN.mmdb
-rw-r--r--@   1 supdger  staff    131072 Sep 27 22:59 cache.db
drwxr-xr-x@  22 supdger  staff       704 Dec 18 04:47 clash-verge-rev-backup
-rw-r--r--@   1 supdger  staff     80201 Dec 21 08:16 clash-verge.yaml
-rw-r--r--@   1 supdger  staff     77447 Dec 15 08:16 clash-verge.yaml.bak-20261215
-rw-r--r--@   1 supdger  staff     78135 Dec 16 01:41 clash-verge.yaml.bak-20261216-doh
-rw-r--r--@   1 supdger  staff       669 Dec 16 21:28 config.yaml
-rw-r--r--@   1 supdger  staff       669 Nov 10 13:09 config.yaml.bak-20261216-doh
-rw-r--r--@   1 supdger  staff   7653832 Dec 15 04:32 Country.mmdb
-rw-r--r--@   1 supdger  staff      1035 Dec 15  2025 dns_config.yaml
-rw-r--r--@   1 supdger  staff      1035 Dec 15  2025 dns_config.yaml.bak-20261216-doh
-rw-r--r--@   1 supdger  staff  16644992 Dec 15 04:32 geoip.dat
-rw-r--r--@   1 supdger  staff   4375652 Dec 15 04:32 geosite.dat
drwxr-xr-x@  12 supdger  staff       384 Dec 16 21:28 logs
drwxr-xr-x@  27 supdger  staff       864 Dec 16 05:20 profiles
-rw-r--r--@   1 supdger  staff      4614 Dec 21 22:51 profiles.yaml
-rw-r--r--@   1 supdger  staff      4594 Dec 15 22:51 profiles.yaml.bak-20261215
drwxr-xr-x@   4 supdger  staff       128 Jul 26 21:23 service-logs
-rw-------@   1 supdger  staff        89 Dec 16 21:28 singleton-instance.json
-rw-------@   1 supdger  staff         0 Sep 20 21:18 singleton-instance.lock
-rw-r--r--@   1 supdger  staff      4940 Dec 16 21:28 verge.yaml
-rw-r--r--@   1 supdger  staff       434 Dec 16 21:28 window_state.json
--- verge.yaml ---
# Clash Verge Config

app_log_level: null
app_log_max_size: 128
app_log_max_count: 8
language: zh
theme_mode: system
tray_event: null
env_type: bash
start_page: /
startup_script: null
traffic_graph: true
enable_memory_usage: true
enable_group_icon: true
pause_render_traffic_stats_on_blur: null
common_tray_icon: false
tray_icon: monochrome
menu_icon: monochrome
collapse_navbar: null
sysproxy_tray_icon: false
tun_tray_icon: false
enable_tun_mode: true
enable_auto_launch: false
enable_silent_start: false
enable_system_proxy: false
enable_proxy_guard: false
enable_bypass_check: null
enable_dns_settings: false
profile_dns_settings:
  RFecp5fRvnoM:
    enabled: false
  RVVZr0Ozv3At:
    enabled: false
  Rj0kQElvHK7g:
    enabled: false
  RvOTPvvcCBGt:
    enabled: false
use_default_bypass: true
system_proxy_bypass: null
proxy_guard_duration: 30
proxy_auto_config: false
pac_file_content: |
  function FindProxyForURL(url, host) {
    return "PROXY 127.0.0.1:%mixed-port%; SOCKS5 127.0.0.1:%mixed-port%; DIRECT;";
  }
proxy_host: 127.0.0.1
theme_setting: null
web_ui_list: null
clash_core: verge-mihomo-alpha
enable_global_hotkey: true
home_cards: null
auto_close_connection: true
auto_check_update: true
default_latency_test: null
default_latency_timeout: null
enable_auto_delay_detection: null
auto_delay_detection_interval_minutes: null
enable_builtin_enhanced: true
proxy_layout_column: null
test_list:
- uid: XFL5d9cv0MAA7QHYbl30R
  name: Apple
  icon: <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="48" height="48"><path d="M16.125 1c-1.153.067-2.477.71-3.264 1.527-.71.744-1.272 1.85-1.043 2.918 1.253.033 2.511-.626 3.264-1.459.703-.779 1.236-1.866 1.043-2.986zm.068 4.443c-1.809 0-2.565 1.112-3.818 1.112-1.289 0-2.467-1.041-4.027-1.041C6.226 5.514 3 7.48 3 12.11 3 16.324 6.818 21 8.973 21c1.309.013 1.626-.823 3.402-.832 1.778-.013 2.162.843 3.473.832 1.476-.011 2.628-1.633 3.47-2.918.604-.92.853-1.39 1.32-2.43-3.472-.88-4.163-6.48 0-7.638-.785-1.341-3.08-2.57-4.445-2.57z"/></svg>
  url: https://www.apple.com
- uid: _iNN6xMASOpqfzdeZSLB4
  name: GitHub
  icon: <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 30" width="48" height="48"><path d="M15 3C8.373 3 3 8.373 3 15c0 5.623 3.872 10.328 9.092 11.63a1.751 1.751 0 0 1-.092-.583v-2.051h-1.508c-.821 0-1.551-.353-1.905-1.009-.393-.729-.461-1.844-1.435-2.526-.289-.227-.069-.486.264-.451.615.174 1.125.596 1.605 1.222.478.627.703.769 1.596.769.433 0 1.081-.025 1.691-.121.328-.833.895-1.6 1.588-1.962-3.996-.411-5.903-2.399-5.903-5.098 0-1.162.495-2.286 1.336-3.233-.276-.94-.623-2.857.106-3.587 1.798 0 2.885 1.166 3.146 1.481A8.993 8.993 0 0 1 15.495 9c1.036 0 2.024.174 2.922.483C18.675 9.17 19.763 8 21.565 8c.732.731.381 2.656.102 3.594.836.945 1.328 2.066 1.328 3.226 0 2.697-1.904 4.684-5.894 5.097C18.199 20.49 19 22.1 19 23.313v2.734c0 .104-.023.179-.035.268C23.641 24.676 27 20.236 27 15c0-6.627-5.373-12-12-12z"/></svg>
  url: https://www.github.com
- uid: 3EII5zqlrbjZVZX9f0Ls7
  name: Google
  icon: <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="48" height="48"><path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 12.955 4 4 12.955 4 24s8.955 20 20 20 20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z"/><path fill="#FF3D00" d="M6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 16.318 4 9.656 8.337 6.306 14.691z"/><path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.202 0-9.619-3.317-11.283-7.946l-6.522 5.025C9.505 39.556 16.227 44 24 44z"/><path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002 6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z"/></svg>
  url: https://www.google.com
- uid: jj9kerdbadK0L5m5kB8j3
  name: Youtube
  icon: <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" width="48" height="48"><path fill="#FF3D00" d="M43.2 33.9c-.4 2.1-2.1 3.7-4.2 4-3.3.5-8.8 1.1-15 1.1-6.1 0-11.6-.6-15-1.1-2.1-.3-3.8-1.9-4.2-4-.4-2.3-.8-5.7-.8-9.9s.4-7.6.8-9.9c.4-2.1 2.1-3.7 4.2-4C12.3 9.6 17.8 9 24 9c6.2 0 11.6.6 15 1.1 2.1.3 3.8 1.9 4.2 4 .4 2.3.9 5.7.9 9.9-.1 4.2-.5 7.6-.9 9.9z"/><path fill="#FFF" d="M20 31V17l12 7z"/></svg>
  url: https://www.youtube.com
auto_log_clean: 2
enable_auto_backup_schedule: null
auto_backup_interval_hours: null
auto_backup_on_change: null
--- clash-verge.yaml rules/tun/dns ---
3:mode: rule
4:mixed-port: 7897
19:  enable: true
20:  enhanced-mode: fake-ip
131:  enable: true
156:tun:
161:  enable: true
173:  username: brd-customer-hl_0b95c0c3-zone-isp_proxy1-route_err-block-dns-remote
1544:- AND,((NETWORK,UDP),(DST-PORT,3478)),REJECT
1545:- AND,((NETWORK,UDP),(DST-PORT,3479)),REJECT
1546:- AND,((NETWORK,UDP),(DST-PORT,5349)),REJECT
1547:- AND,((NETWORK,UDP),(DST-PORT,19302)),REJECT
1548:- AND,((NETWORK,UDP),(DST-PORT,19305)),REJECT
1549:- AND,((NETWORK,UDP),(DOMAIN-KEYWORD,stun)),REJECT
1550:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,chatgpt.com)),REJECT
1551:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,openai.com)),REJECT
1552:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,oaistatic.com)),REJECT
1553:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,oaiusercontent.com)),REJECT
1554:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,claude.ai)),REJECT
1555:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,anthropic.com)),REJECT
1556:- AND,((NETWORK,UDP),(PROCESS-NAME,Gemini)),REJECT
1557:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,cloudflare.com)),REJECT
1558:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,factory.com)),REJECT
1559:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,net.coffee)),REJECT
1560:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,ipify.org)),REJECT
1561:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,ipinfo.io)),REJECT
1562:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,scamalytics.com)),REJECT
1563:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,ip.sb)),REJECT
1564:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,ip138.com)),REJECT
1565:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,ip.cn)),REJECT
1566:- AND,((NETWORK,UDP),(DOMAIN-SUFFIX,tello.com)),REJECT
1567:- AND,((NETWORK,UDP),(IP-CIDR,1.1.1.1/32)),REJECT
1568:- AND,((NETWORK,UDP),(IP-CIDR,1.0.0.1/32)),REJECT
1768:- DOMAIN-KEYWORD,baidu,DIRECT
1920:- DOMAIN-KEYWORD,admarvel,REJECT
1921:- DOMAIN-KEYWORD,admaster,REJECT
1922:- DOMAIN-KEYWORD,adsage,REJECT
1923:- DOMAIN-KEYWORD,adsmogo,REJECT
1924:- DOMAIN-KEYWORD,adsrvmedia,REJECT
1925:- DOMAIN-KEYWORD,adwords,REJECT
1926:- DOMAIN-KEYWORD,adservice,REJECT
1927:- DOMAIN-SUFFIX,appsflyer.com,REJECT
1928:- DOMAIN-KEYWORD,domob,REJECT
1929:- DOMAIN-SUFFIX,doubleclick.net,REJECT
1930:- DOMAIN-KEYWORD,duomeng,REJECT
1931:- DOMAIN-KEYWORD,dwtrack,REJECT
1932:- DOMAIN-KEYWORD,guanggao,REJECT
1933:- DOMAIN-KEYWORD,lianmeng,REJECT
1934:- DOMAIN-SUFFIX,mmstat.com,REJECT
1935:- DOMAIN-KEYWORD,mopub,REJECT
1936:- DOMAIN-KEYWORD,omgmta,REJECT
1937:- DOMAIN-KEYWORD,openx,REJECT
1938:- DOMAIN-KEYWORD,partnerad,REJECT
1939:- DOMAIN-KEYWORD,pingfore,REJECT
1940:- DOMAIN-KEYWORD,supersonicads,REJECT
1941:- DOMAIN-KEYWORD,uedas,REJECT
1942:- DOMAIN-KEYWORD,umeng,REJECT
1943:- DOMAIN-KEYWORD,usage,REJECT
1944:- DOMAIN-SUFFIX,vungle.com,REJECT
1945:- DOMAIN-KEYWORD,wlmonitor,REJECT
```

=== RUN COMPLETE ===
