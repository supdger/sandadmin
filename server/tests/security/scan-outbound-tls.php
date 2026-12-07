<?php
// 用法：php tests/security/scan-outbound-tls.php  （在 server/ 下）
// R61 静态门禁：verify=false、CURLOPT_SSL_VERIFYPEER=0/false、VERIFYHOST=0/1/false 零命中。
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Sandadmin\Infra\Http\TlsVerificationScanner;

$report = TlsVerificationScanner::scan(dirname(__DIR__, 2));
if ($report['files'] === 0) {
    fwrite(STDERR, "FAIL 未找到可扫描的宿主 PHP 源码\n");
    exit(1);
}
if ($report['findings'] !== []) {
    $lines = [];
    foreach ($report['findings'] as $finding) {
        $lines[] = '  ' . $finding['file'] . ':' . $finding['line'] . ' ' . $finding['rule'] . '（' . $finding['detail'] . '）';
    }
    fwrite(STDERR, "FAIL 出网 TLS 校验禁用写法命中：\n" . implode("\n", $lines) . "\n");
    exit(1);
}
echo 'PASS 出网 TLS 校验禁用写法 0 命中（扫描 ' . $report['files'] . ' 个 PHP 文件）' . PHP_EOL;
exit(0);
