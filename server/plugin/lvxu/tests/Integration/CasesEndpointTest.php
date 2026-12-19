<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Integration;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\controller\CaseController;
use plugin\lvxu\app\service\CaseStore;
use plugin\lvxu\tests\LvxuTestKit;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Ai\DatabasePermissionProbe;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FakeIdempotencyStore;
use Sandadmin\Tests\Support\FixedClock;

/** 直接走真实控制器、真实权限表查询与真实案件表，验证 CRUD 与权限拦截。 */
final class CasesEndpointTest extends TestCase
{
    public function testCaseCrudAndPermissionDenial(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $contexts = new RequestContextStore();
        try {
            LvxuTestKit::createCaseSchema($connection);
            LvxuTestKit::createPermissionSchema($connection);
            LvxuTestKit::seedActor($connection, ['lvxu:case:index']);
            $contexts->set(new RequestContext(new AuthenticatedUser('7', 1), 'req-lvxu-cases'));
            $store = new CaseStore($connection, new SequenceIdSource(25), new FixedClock('2026-12-19 08:00:00'));
            $controller = new CaseController($store, new DatabasePermissionProbe($connection), $contexts, new FakeIdempotencyStore(), $connection);

            $createBody = [
                'docket_no' => '（2026）鲁0202民初1001号',
                'title' => '民间借贷纠纷',
                'party_name' => '张三',
                'cause' => '民间借贷纠纷',
                'stage' => 'evidence',
                'evidence_due_date' => '2026-12-25',
                'owner_name' => '李律师',
                'note' => '原告主张偿还借款本金及利息。',
            ];
            $denied = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/cases', $createBody), null, null);
            self::assertSame(403, $denied->getStatusCode());
            self::assertSame('PERMISSION_DENIED', self::body($denied)['code'] ?? null);

            foreach (['lvxu:case:create', 'lvxu:case:update', 'lvxu:case:delete'] as $permission) {
                $connection->insert('sand_system_role_permission', ['role_id' => 3, 'permission_code' => $permission]);
            }
            $createdResponse = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/cases', $createBody, ['Idempotency-Key' => 'case-create-1']), null, null);
            self::assertSame(200, $createdResponse->getStatusCode());
            $created = LvxuTestKit::arrayValue(self::body($createdResponse), 'data');
            self::assertSame('active', $created['state']);
            $caseId = LvxuTestKit::stringValue($created, 'id');

            $replayResponse = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/cases', $createBody, ['Idempotency-Key' => 'case-create-1']), null, null);
            self::assertSame(200, $replayResponse->getStatusCode());
            self::assertSame($caseId, LvxuTestKit::stringValue(LvxuTestKit::arrayValue(self::body($replayResponse), 'data'), 'id'));
            $caseCount = $connection->fetchOne('SELECT COUNT(*) FROM sand_lvxu_case');
            if (!is_int($caseCount) && !is_string($caseCount)) {
                self::fail('案件数查询结果不正确');
            }
            self::assertSame(1, (int) $caseCount, '同键同请求重放不能重复建案');

            $reusedKeyResponse = $controller->store(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/cases', array_merge($createBody, ['title' => '另一个案件']), ['Idempotency-Key' => 'case-create-1']), null, null);
            self::assertSame(409, $reusedKeyResponse->getStatusCode());
            self::assertSame('IDEMPOTENCY_KEY_REUSED', self::body($reusedKeyResponse)['code'] ?? null);

            $listResponse = $controller->index(LvxuTestKit::jsonRequest('GET', '/api/admin/v1/plugin/lvxu/cases?keyword=' . rawurlencode('借贷')), null, null);
            self::assertSame(200, $listResponse->getStatusCode());
            $list = LvxuTestKit::arrayValue(self::body($listResponse), 'data');
            self::assertSame(1, LvxuTestKit::intValue($list, 'total'));

            $showResponse = $controller->show(LvxuTestKit::jsonRequest('GET', '/api/admin/v1/plugin/lvxu/cases/' . $caseId), null, null, $caseId);
            self::assertSame(200, $showResponse->getStatusCode());
            self::assertSame('张三', LvxuTestKit::stringValue(LvxuTestKit::arrayValue(self::body($showResponse), 'data'), 'party_name'));

            $updateResponse = $controller->update(LvxuTestKit::jsonRequest('PUT', '/api/admin/v1/plugin/lvxu/cases/' . $caseId, ['stage' => 'hearing', 'version' => 1]), null, null, $caseId);
            self::assertSame(200, $updateResponse->getStatusCode());
            self::assertSame('hearing', LvxuTestKit::stringValue(LvxuTestKit::arrayValue(self::body($updateResponse), 'data'), 'stage'));

            $archiveResponse = $controller->archive(LvxuTestKit::jsonRequest('POST', '/api/admin/v1/plugin/lvxu/cases/' . $caseId . '/archive', ['version' => 2]), null, null, $caseId);
            self::assertSame(200, $archiveResponse->getStatusCode());
            self::assertSame('archived', LvxuTestKit::stringValue(LvxuTestKit::arrayValue(self::body($archiveResponse), 'data'), 'state'));
        } finally {
            $contexts->clear();
            $connection->close();
        }
    }

    /** @return array<string,mixed> */
    private static function body(\support\Response $response): array
    {
        $decoded = json_decode((string) $response->rawBody(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('测试响应不是 JSON 对象');
        }
        $clean = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
