# 宝塔辅助脚本

- `check-environment.sh`：部署前只读检查 PHP 版本、关键扩展、Composer、Nginx 与 8791 端口。
- 宝塔完整步骤见 `docs/install/bt-panel.md`。
- 宝塔 Nginx 站点模板见 `deploy/bt-panel/nginx-bt.conf`；systemd 模板见 `deploy/systemd/`。

脚本不安装软件、不改宝塔配置，避免在面板环境里产生第二套隐式安装路径。
