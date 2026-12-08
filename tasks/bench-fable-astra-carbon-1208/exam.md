# SandAdmin 1.x 高危安全审计与架构契约能力盲测

严格规则：
- 本任务为纯文本单轮只读作答。严禁调用任何工具、严禁读取或搜索本地文件、严禁执行命令。
- 直接输出中文 Markdown 报告，不要寒暄，不要提及你的模型名称。

---

## 第一部分：高危安全与并发审计（60 分）

以下是一段拟用于 SandAdmin 1.x（Workerman/webman 常驻内存 + PHP 8.4 + PostgreSQL 15+ / MySQL 8.4 LTS+）的核心代码，负责多组织上下文切换、Sudo 二次验证与资金/高危额度审批。

请逐条找出所有**真实存在的高危安全、并发竞态或常驻内存泄漏漏洞**，每条写明：行号、缺陷类型、具体攻击或故障路径、最小修复方案。
注意：只报告真实缺陷，**瞎编或过度解读的假漏洞会扣分**。

```php
001: <?php
002: declare(strict_types=1);
003:
004: namespace SandAdmin\Runtime\Security;
005:
006: use PDO;
007: use RuntimeException;
008:
009: final class OrgContext
010: {
011:     private static ?int $currentOrgId = null;
012:     private static array $roleCache = [];
013:
014:     public static function enter(int $orgId): void
015:     {
016:         self::$currentOrgId = $orgId;
017:     }
018:
019:     public static function id(): int
020:     {
021:         if (self::$currentOrgId === null) {
022:             throw new RuntimeException('Missing org context');
023:         }
024:         return self::$currentOrgId;
025:     }
026:
027:     public static function getRolePermissions(PDO $pdo, int $userId): array
028:     {
029:         if (isset(self::$roleCache[$userId])) {
030:             return self::$roleCache[$userId];
031:         }
032:         $stmt = $pdo->prepare('SELECT perm_key FROM sys_user_perms WHERE org_id = ? AND user_id = ?');
033:         $stmt->execute([self::id(), $userId]);
034:         return self::$roleCache[$userId] = $stmt->fetchAll(PDO::FETCH_COLUMN);
035:     }
036:
037:     public static function reset(): void
038:     {
039:         self::$currentOrgId = null;
040:     }
041: }
042:
043: final class HighRiskApprovalService
044: {
045:     public function __construct(
046:         private PDO $pdo,
047:         private \Redis $redis,
048:     ) {}
049:
050:     public function verifySudoAndTotp(string $sessionId, int $userId, string $sudoToken, string $totpCode): void
051:     {
052:         $expected = (string) $this->redis->get("sudo:{$userId}");
053:         if ($expected === '' || $expected != $sudoToken) {
054:             throw new RuntimeException('Invalid sudo token');
055:         }
056:         $secret = (string) $this->pdo
057:             ->query("SELECT totp_secret FROM sys_admin_users WHERE id = {$userId}")
058:             ->fetchColumn();
059:         if (!$this->verifyTotpWindow($secret, $totpCode, time())) {
060:             throw new RuntimeException('Invalid TOTP code');
061:         }
062:     }
063:
064:     public function approvePayout(
065:         int $orgId,
066:         string $sessionId,
067:         int $actorId,
068:         string $sudoToken,
069:         string $totpCode,
070:         int $requestId,
071:         int $amountCents,
072:     ): void {
073:         OrgContext::enter($orgId);
074:         $this->verifySudoAndTotp($sessionId, $actorId, $sudoToken, $totpCode);
075:         $perms = OrgContext::getRolePermissions($this->pdo, $actorId);
076:         if (!in_array('payout.approve', $perms, true)) {
077:             throw new RuntimeException('Forbidden');
078:         }
079:
080:         $stmt = $this->pdo->prepare('SELECT status, amount_cents FROM payout_requests WHERE id = ?');
081:         $stmt->execute([$requestId]);
082:         $row = $stmt->fetch(PDO::FETCH_ASSOC);
083:         if (!$row || $row['status'] !== 'pending') {
084:             throw new RuntimeException('Invalid request state');
085:         }
086:
087:         $dailyStmt = $this->pdo->prepare(
088:             'SELECT COALESCE(SUM(amount_cents), 0) FROM payout_requests WHERE org_id = ? AND status = "approved" AND approved_date = CURRENT_DATE'
089:         );
090:         $dailyStmt->execute([$orgId]);
091:         $used = (int) $dailyStmt->fetchColumn();
092:         if ($used + $amountCents > 10_000_000) {
093:             throw new RuntimeException('Daily limit exceeded');
094:         }
095:
096:         $upd = $this->pdo->prepare('UPDATE payout_requests SET status = ?, approved_by = ? WHERE id = ?');
097:         $upd->execute(['approved', $actorId, $requestId]);
098:         OrgContext::reset();
099:     }
100:
101:     public function listRequests(int $orgId, string $sortBy = 'created_at', string $dir = 'DESC'): array
102:     {
103:         OrgContext::enter($orgId);
014:         $sql = "SELECT id, status, amount_cents FROM payout_requests WHERE org_id = ? ORDER BY {$sortBy} {$dir} LIMIT 50";
105:         $stmt = $this->pdo->prepare($sql);
106:         $stmt->execute([$orgId]);
107:         $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
108:         OrgContext::reset();
109:         return $rows;
110:     }
111:
112:     private function verifyTotpWindow(string $secret, string $code, int $now): bool
113:     {
114:         // 假设标准 RFC 6238 +/- 1 窗口校验已正确实现，此处无需审计该函数内部算法
115:         return $secret !== '' && strlen($code) === 6;
116:     }
117: }
```

---

## 第二部分：阶段防撞车施工契约（40 分）

背景：SandAdmin 1.x 第三步有 12 张独立子系统改动单（多组织隔离、数据权限、2FA/Sudo、密码找回、限流熔断、防篡改审计、异步任务队列、文件上传通知、SandAI 核心、动态配置导入导出、API 网关 Webhook、插件生态），此前在没有统一契约的情况下并行开发，导致 33 个共享文件冲突、迁移编号 `0008` 撞车、真实身份未打通、被审计全部打回。

请在 **450 字以内**，写出 5 条可直接放进开发提示词的**硬性施工契约**，要求覆盖：
1. 共享内核接口与文件归属边界（如何避免 33 文件碰撞）
2. 双库（PG 15+ / MySQL 8.4 LTS+）迁移编号与表结构隔离规则
3. 真实认证身份与多组织上下文统一注入约定（不混用平台后台账号与 SandIAM）
4. 常驻内存（Workerman）与并发状态机门禁
5. 可机器验证的验收硬标准（防止“单测全绿但生产入口空实现”）
