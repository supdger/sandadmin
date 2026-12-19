<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\service;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Task\Clock;

/** 律序案件表读写；显式列清单、参数绑定、软删过滤，不走模型或动态 SQL 拼接。 */
final readonly class CaseStore
{
    private const COLUMNS = [
        'id', 'org_id', 'docket_no', 'title', 'party_name', 'cause', 'stage',
        'evidence_due_date', 'hearing_date', 'appeal_due_date', 'owner_name', 'state', 'note',
        'version', 'created_by', 'updated_by', 'create_time', 'update_time', 'delete_time',
    ];
    private const STAGES = ['accepted', 'evidence', 'hearing', 'judgment', 'execution'];
    private const STATES = ['active', 'archived'];

    public function __construct(
        private Connection $connection,
        private AiIdSource $ids,
        private Clock $clock,
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{items:list<array<string,mixed>>,total:int,page:int,page_size:int}
     */
    public function search(int $orgId, array $query): array
    {
        $page = self::positiveInt($query['page'] ?? 1, 'page', 1, 100000);
        $pageSize = self::positiveInt($query['page_size'] ?? 20, 'page_size', 1, 100);
        $builder = $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from('sand_lvxu_case')
            ->where('org_id = :org_id')
            ->andWhere('delete_time IS NULL')
            ->setParameter('org_id', $orgId)
            ->orderBy('create_time', 'DESC')
            ->addOrderBy('id', 'DESC')
            ->setMaxResults($pageSize)
            ->setFirstResult(($page - 1) * $pageSize);
        self::filter($builder, $query);
        $rows = $builder->executeQuery()->fetchAllAssociative();

        $countBuilder = $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from('sand_lvxu_case')
            ->where('org_id = :org_id')
            ->andWhere('delete_time IS NULL')
            ->setParameter('org_id', $orgId);
        self::filter($countBuilder, $query);
        $total = $countBuilder->executeQuery()->fetchOne();

        return [
            'items' => array_map(self::row(...), $rows),
            'total' => is_numeric($total) ? (int) $total : 0,
            'page' => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function create(int $orgId, int $actorId, array $body): array
    {
        $data = self::input($body, true);
        if ($this->findByDocketNo($orgId, self::stringValue($data, 'docket_no')) !== null) {
            throw LvxuException::invalid(['docket_no' => ['这个案号已经存在']]);
        }
        $now = $this->nowText();
        $id = $this->ids->next();
        $this->connection->insert('sand_lvxu_case', [
            'id' => $id,
            'org_id' => $orgId,
            'docket_no' => $data['docket_no'],
            'title' => $data['title'],
            'party_name' => $data['party_name'],
            'cause' => $data['cause'],
            'stage' => $data['stage'],
            'evidence_due_date' => $data['evidence_due_date'],
            'hearing_date' => $data['hearing_date'],
            'appeal_due_date' => $data['appeal_due_date'],
            'owner_name' => $data['owner_name'],
            'state' => $data['state'],
            'note' => $data['note'],
            'version' => 1,
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'create_time' => $now,
            'update_time' => $now,
            'delete_time' => null,
        ]);

        return $this->require($orgId, (string) $id);
    }

    /** @return array<string,mixed>|null */
    public function findByDocketNo(int $orgId, string $docketNo): ?array
    {
        $row = $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from('sand_lvxu_case')
            ->where('org_id = :org_id')
            ->andWhere('docket_no = :docket_no')
            ->andWhere('delete_time IS NULL')
            ->setParameter('org_id', $orgId)
            ->setParameter('docket_no', trim($docketNo))
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return is_array($row) ? self::row($row) : null;
    }

    /** @return array<string,mixed> */
    public function require(int $orgId, string $caseId): array
    {
        $id = self::snowflake($caseId, 'case_id');
        $row = $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from('sand_lvxu_case')
            ->where('org_id = :org_id')
            ->andWhere('id = :id')
            ->andWhere('delete_time IS NULL')
            ->setParameter('org_id', $orgId)
            ->setParameter('id', $id)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        if (!is_array($row)) {
            throw LvxuException::notFound('案件不存在或已经归档删除');
        }

        return self::row($row);
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function update(int $orgId, int $actorId, string $caseId, array $body): array
    {
        $expectedVersion = self::expectedVersion($body);
        unset($body['version']);
        $current = $this->require($orgId, $caseId);
        $data = self::input($body, false);
        if (self::intValue($current, 'version') !== $expectedVersion) {
            throw new LvxuException(409, 'STALE_VERSION', '这条刚被别人改过，刷新后再改');
        }
        if ($data === []) {
            return $current;
        }
        if (isset($data['docket_no']) && $data['docket_no'] !== $current['docket_no']) {
            $other = $this->findByDocketNo($orgId, self::stringValue($data, 'docket_no'));
            if ($other !== null && $other['id'] !== $current['id']) {
                throw LvxuException::invalid(['docket_no' => ['这个案号已经存在']]);
            }
        }
        $data['updated_by'] = $actorId;
        $data['update_time'] = $this->nowText();
        $data['version'] = $expectedVersion + 1;
        $changed = $this->connection->update('sand_lvxu_case', $data, [
            'id' => self::snowflake($caseId, 'case_id'),
            'org_id' => $orgId,
            'version' => $expectedVersion,
        ]);
        if ($changed !== 1) {
            throw new LvxuException(409, 'STALE_VERSION', '这条刚被别人改过，刷新后再改');
        }

        return $this->require($orgId, $caseId);
    }

    /**
     * @param array<string,mixed> $body
     *
     * @return array<string,mixed>
     */
    public function archive(int $orgId, int $actorId, string $caseId, array $body = []): array
    {
        $expectedVersion = self::expectedVersion($body);
        $current = $this->require($orgId, $caseId);
        if (self::intValue($current, 'version') !== $expectedVersion) {
            throw new LvxuException(409, 'STALE_VERSION', '这条刚被别人改过，刷新后再改');
        }
        if ($current['state'] === 'archived') {
            return $current;
        }
        $changed = $this->connection->update('sand_lvxu_case', [
            'state' => 'archived',
            'updated_by' => $actorId,
            'update_time' => $this->nowText(),
            'version' => $expectedVersion + 1,
        ], [
            'id' => self::snowflake($caseId, 'case_id'),
            'org_id' => $orgId,
            'version' => $expectedVersion,
        ]);
        if ($changed !== 1) {
            throw new LvxuException(409, 'STALE_VERSION', '这条刚被别人改过，刷新后再改');
        }

        return $this->require($orgId, $caseId);
    }

    /** @return list<array<string,mixed>> */
    public function upcoming(int $orgId, int $days, ?string $docketNo = null): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get() ?: 'Asia/Shanghai');
        $localNow = $this->clock->now()->setTimezone($zone);
        $today = $localNow->format('Y-m-d');
        $end = $localNow->modify('+' . $days . ' days')->format('Y-m-d');
        $builder = $this->connection->createQueryBuilder()
            ->select(...self::COLUMNS)
            ->from('sand_lvxu_case')
            ->where('org_id = :org_id')
            ->andWhere('delete_time IS NULL')
            ->andWhere("state = 'active'")
            ->andWhere('(evidence_due_date BETWEEN :today AND :end_day OR hearing_date BETWEEN :today AND :end_day OR appeal_due_date BETWEEN :today AND :end_day)')
            ->setParameter('org_id', $orgId)
            ->setParameter('today', $today)
            ->setParameter('end_day', $end)
            ->orderBy('evidence_due_date', 'ASC')
            ->addOrderBy('hearing_date', 'ASC')
            ->addOrderBy('appeal_due_date', 'ASC');
        if (is_string($docketNo) && trim($docketNo) !== '') {
            $builder->andWhere('docket_no = :docket_no')->setParameter('docket_no', trim($docketNo));
        }
        $rows = $builder->executeQuery()->fetchAllAssociative();
        $items = [];
        foreach ($rows as $row) {
            $case = self::row($row);
            foreach ([
                'evidence' => $case['evidence_due_date'],
                'hearing' => $case['hearing_date'],
                'appeal' => $case['appeal_due_date'],
            ] as $type => $date) {
                if (!is_string($date) || $date === '' || $date < $today || $date > $end) {
                    continue;
                }
                $items[] = [
                    'case_id' => $case['id'],
                    'docket_no' => $case['docket_no'],
                    'title' => $case['title'],
                    'party_name' => $case['party_name'],
                    'deadline_type' => $type,
                    'due_date' => $date,
                    'days_left' => self::daysBetween($today, $date),
                    'stage' => $case['stage'],
                    'state' => $case['state'],
                ];
            }
        }
        usort($items, static fn (array $a, array $b): int => [$a['due_date'], $a['deadline_type'], $a['docket_no']] <=> [$b['due_date'], $b['deadline_type'], $b['docket_no']]);

        return $items;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private static function input(array $input, bool $create): array
    {
        $allowed = ['docket_no', 'title', 'party_name', 'cause', 'owner_name', 'note', 'stage', 'evidence_due_date', 'hearing_date', 'appeal_due_date'];
        $fields = [];
        foreach (array_keys($input) as $key) {
            if (!in_array($key, $allowed, true)) {
                $fields[$key] = ['不支持这个字段'];
            }
        }
        $data = [];
        foreach ([
            'docket_no' => 64,
            'title' => 120,
            'party_name' => 160,
            'cause' => 160,
            'owner_name' => 64,
            'note' => 2000,
        ] as $key => $max) {
            $present = array_key_exists($key, $input);
            if (!$present && !$create) {
                continue;
            }
            $value = $input[$key] ?? '';
            if (!is_string($value) || mb_strlen(trim($value)) > $max || ($key !== 'note' && trim($value) === '')) {
                $fields[$key] = ['请正确填写，长度不能超过 ' . $max . ' 字'];
                continue;
            }
            $data[$key] = trim($value);
        }
        $present = array_key_exists('stage', $input);
        if ($present || $create) {
            $value = $input['stage'] ?? '';
            if (!is_string($value) || !in_array($value, self::STAGES, true)) {
                $fields['stage'] = ['取值不正确'];
            } else {
                $data['stage'] = $value;
            }
        }
        if ($create) {
            $data['state'] = 'active';
        }
        foreach (['evidence_due_date', 'hearing_date', 'appeal_due_date'] as $key) {
            if (!array_key_exists($key, $input)) {
                if ($create) {
                    $data[$key] = null;
                }
                continue;
            }
            $value = $input[$key];
            if ($value === null || $value === '') {
                $data[$key] = null;
                continue;
            }
            if (!is_string($value) || !self::validDate($value)) {
                $fields[$key] = ['日期格式必须是 YYYY-MM-DD'];
                continue;
            }
            $data[$key] = $value;
        }
        if ($fields !== []) {
            throw LvxuException::invalid($fields);
        }

        return $data;
    }

    /** @param array<string,mixed> $query */
    private static function filter(\Doctrine\DBAL\Query\QueryBuilder $builder, array $query): void
    {
        foreach (['docket_no', 'title', 'party_name', 'cause', 'owner_name'] as $key) {
            $value = $query[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                throw LvxuException::invalid([$key => ['筛选格式不正确']]);
            }
            if (is_string($value) && trim($value) !== '') {
                $builder->andWhere($key . " LIKE :" . $key . " ESCAPE '!'")
                    ->setParameter($key, '%' . self::likeText(trim($value)) . '%');
            }
        }
        foreach (['stage' => self::STAGES, 'state' => self::STATES] as $key => $allowed) {
            $value = $query[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                throw LvxuException::invalid([$key => ['筛选格式不正确']]);
            }
            if (is_string($value) && $value !== '') {
                if (!in_array($value, $allowed, true)) {
                    throw LvxuException::invalid([$key => ['取值不正确']]);
                }
                $builder->andWhere($key . ' = :' . $key)->setParameter($key, $value);
            }
        }
        $keyword = $query['keyword'] ?? null;
        if ($keyword !== null && !is_string($keyword)) {
            throw LvxuException::invalid(['keyword' => ['筛选格式不正确']]);
        }
        if (is_string($keyword) && trim($keyword) !== '') {
            $like = '%' . self::likeText(trim($keyword)) . '%';
            $builder->andWhere("(docket_no LIKE :keyword ESCAPE '!' OR title LIKE :keyword ESCAPE '!' OR party_name LIKE :keyword ESCAPE '!' OR cause LIKE :keyword ESCAPE '!')")
                ->setParameter('keyword', $like);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function row(array $row): array
    {
        $out = [];
        foreach (self::COLUMNS as $column) {
            $value = $row[$column] ?? null;
            if (in_array($column, ['id', 'org_id', 'created_by', 'updated_by'], true) && $value !== null) {
                $value = is_scalar($value) ? (string) $value : '';
            } elseif ($column === 'version' && $value !== null) {
                $value = is_numeric($value) ? (int) $value : 1;
            } elseif (is_object($value) && method_exists($value, 'format')) {
                $value = str_ends_with($column, '_date') ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s');
            }
            if (is_string($value) && in_array($column, ['evidence_due_date', 'hearing_date', 'appeal_due_date'], true)) {
                $value = substr($value, 0, 10);
            }
            if (is_string($value) && str_ends_with($column, '_time')) {
                $value = substr($value, 0, 19);
            }
            $out[$column] = $value;
        }

        return $out;
    }

    private static function validDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value;
    }

    private static function likeText(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private static function daysBetween(string $start, string $end): int
    {
        $startDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $endDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        if (!$startDay instanceof \DateTimeImmutable || !$endDay instanceof \DateTimeImmutable) {
            return 0;
        }

        return (int) $startDay->diff($endDay)->format('%r%a');
    }

    /** @param array<string,mixed> $data */
    private static function stringValue(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @param array<string,mixed> $data */
    private static function intValue(array $data, string $key): int
    {
        $value = $data[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }


    /** @param array<string,mixed> $body */
    private static function expectedVersion(array $body): int
    {
        $value = $body['version'] ?? null;
        if (!(is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1))) {
            throw LvxuException::invalid(['version' => ['请带上当前版本号']]);
        }
        $version = (int) $value;
        if ($version < 1) {
            throw LvxuException::invalid(['version' => ['请带上当前版本号']]);
        }

        return $version;
    }

    private static function snowflake(string $value, string $field): int
    {
        if (preg_match('/^\d{1,19}$/', $value) !== 1 || (int) $value < 1) {
            throw LvxuException::invalid([$field => ['编号不正确']]);
        }

        return (int) $value;
    }

    private static function positiveInt(mixed $value, string $field, int $min, int $max): int
    {
        if (!(is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1))) {
            throw LvxuException::invalid([$field => ["数值要在 {$min} 到 {$max} 之间"]]);
        }
        $number = (int) $value;
        if ($number < $min || $number > $max) {
            throw LvxuException::invalid([$field => ["数值要在 {$min} 到 {$max} 之间"]]);
        }

        return $number;
    }

    private function nowText(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
