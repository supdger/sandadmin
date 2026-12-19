<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

[$script, $port, $taskId, $actorId, $requestKey, $startAt] = $argv;
while (microtime(true) < (float) $startAt) {
    usleep(2000);
}
$curl = curl_init('http://127.0.0.1:' . $port . '/api/admin/v1/plugin/sand-workflow/tasks/' . $taskId . '/approvals');
if ($curl === false) {
    echo "init-failed\n";
    exit(1);
}
curl_setopt_array($curl, [
    CURLOPT_CUSTOMREQUEST => 'POST',
    CURLOPT_POSTFIELDS => '{"comment":"同意"}',
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-Org-Id: 10',
        'X-Actor-Id: ' . $actorId,
        'Idempotency-Key: ' . $requestKey,
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
]);
$result = curl_exec($curl);
$status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
curl_close($curl);
echo is_string($result) ? $status . "\n" : "curl-failed\n";
