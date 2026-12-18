<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Observability;

/**
 * worker 进程内 Prometheus 指标账本。对象可常驻，但标签键与取值必须
 * 是无身份、无租户、无凭证的低基数维度；渲染时按字典序输出，便于测试
 * 与远端抓取去重判断。多 worker 部署下本对象只代表当前进程。
 */
final class MetricsRegistry
{
    private const NAME_PATTERN = '/^[a-zA-Z_:][a-zA-Z0-9_:]*$/';

    private const LABEL_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

    /** @var list<string> 身份与租户字段永不许进标签，防止高危接口泄露 */
    private const FORBIDDEN_LABELS = [
        'tenant', 'tenant_id', 'org', 'org_id', 'user', 'user_id', 'phone',
        'email', 'token', 'session', 'cookie', 'password', 'request_id', 'trace_id',
    ];

    /** @var array<string, array{name: string, labels: array<string, string>, value: float}> */
    private array $counters = [];

    /** @var array<string, array{name: string, labels: array<string, string>, value: float}> */
    private array $gauges = [];

    /** @var array<string, array{name: string, labels: array<string, string>, buckets: array<string, int>, count: int, sum: float}> */
    private array $histograms = [];

    /** 当前 worker 进程号标签值；无 POSIX/进程号可用时用 0，绝不读请求输入。 */
    public static function resolveWorkerPid(): string
    {
        $pid = function_exists('posix_getpid') ? posix_getpid() : getmypid();

        return is_int($pid) ? (string) $pid : '0';
    }

    /** @param array<string, scalar> $labels */
    public function increment(string $name, array $labels = [], float $amount = 1.0): void
    {
        $this->assertMetric($name, $labels);
        if ($amount < 0.0) {
            throw new \InvalidArgumentException('计数器增量不能为负数');
        }
        $key = $this->seriesKey($name, $labels);
        if (!isset($this->counters[$key])) {
            $this->counters[$key] = ['name' => $name, 'labels' => $this->normalizeLabels($labels), 'value' => 0.0];
        }
        $this->counters[$key]['value'] += $amount;
    }

    /**
     * 用持久账本回放累计计数时直接设绝对值；普通进程内增量仍走 increment()。
     * @param array<string, scalar> $labels
     */
    public function setCounter(string $name, array $labels, float $value): void
    {
        $this->assertMetric($name, $labels);
        if ($value < 0.0) {
            throw new \InvalidArgumentException('counter value must not be negative');
        }
        $key = $this->seriesKey($name, $labels);
        $this->counters[$key] = ['name' => $name, 'labels' => $this->normalizeLabels($labels), 'value' => $value];
    }

    /** @param array<string, scalar> $labels */
    public function setGauge(string $name, array $labels, float $value): void
    {
        $this->assertMetric($name, $labels);
        $key = $this->seriesKey($name, $labels);
        $this->gauges[$key] = ['name' => $name, 'labels' => $this->normalizeLabels($labels), 'value' => $value];
    }

    /**
     * @param list<float> $buckets 秒或调用方约定的同一单位，必须递增
     * @param array<string, scalar> $labels
     */
    public function observe(string $name, float $value, array $buckets, array $labels = []): void
    {
        $this->assertMetric($name, $labels);
        if ($buckets === []) {
            throw new \InvalidArgumentException('直方图分桶不能为空');
        }
        $normalized = [];
        foreach ($buckets as $bucket) {
            if ($bucket <= 0.0 || in_array($bucket, $normalized, true)) {
                throw new \InvalidArgumentException('直方图分桶必须是递增正数');
            }
            $normalized[] = $bucket;
        }
        sort($normalized);
        $key = $this->seriesKey($name, $labels);
        if (!isset($this->histograms[$key])) {
            $counts = [];
            foreach ($normalized as $bucket) {
                $counts[$this->formatNumber($bucket)] = 0;
            }
            $this->histograms[$key] = [
                'name' => $name,
                'labels' => $this->normalizeLabels($labels),
                'buckets' => $counts,
                'count' => 0,
                'sum' => 0.0,
            ];
        }
        foreach ($this->histograms[$key]['buckets'] as $bucket => $count) {
            if ($value <= (float) $bucket) {
                $this->histograms[$key]['buckets'][$bucket] = $count + 1;
            }
        }
        $this->histograms[$key]['count']++;
        $this->histograms[$key]['sum'] += $value;
    }

    /** Prometheus 0.0.4 文本格式；同一 metric family 的样本必须连续，尾部必须带换行。 */
    public function render(): string
    {
        $types = [];
        foreach ($this->counters as $series) {
            $types[$series['name']] = 'counter';
        }
        foreach ($this->gauges as $series) {
            $types[$series['name']] = 'gauge';
        }
        foreach ($this->histograms as $series) {
            $types[$series['name']] = 'histogram';
        }
        ksort($types);

        $output = [];
        foreach ($types as $name => $type) {
            $output[] = '# TYPE ' . $name . ' ' . $type;
            foreach ($this->counters as $series) {
                if ($series['name'] === $name) {
                    $output[] = $series['name'] . $this->formatLabels($series['labels']) . ' ' . $this->formatNumber($series['value']);
                }
            }
            foreach ($this->gauges as $series) {
                if ($series['name'] === $name) {
                    $output[] = $series['name'] . $this->formatLabels($series['labels']) . ' ' . $this->formatNumber($series['value']);
                }
            }
            foreach ($this->histograms as $series) {
                if ($series['name'] !== $name) {
                    continue;
                }
                foreach ($series['buckets'] as $bucket => $count) {
                    $labels = $series['labels'] + ['le' => $bucket];
                    $output[] = $series['name'] . '_bucket' . $this->formatLabels($labels) . ' ' . $count;
                }
                $labels = $series['labels'] + ['le' => '+Inf'];
                $output[] = $series['name'] . '_bucket' . $this->formatLabels($labels) . ' ' . $series['count'];
                $output[] = $series['name'] . '_sum' . $this->formatLabels($series['labels']) . ' ' . $this->formatNumber($series['sum']);
                $output[] = $series['name'] . '_count' . $this->formatLabels($series['labels']) . ' ' . $series['count'];
            }
        }

        return implode("\n", $output) . "\n";
    }

    /** @param array<array-key, scalar> $labels */
    private function assertMetric(string $name, array $labels): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException('指标名非法');
        }
        foreach ($labels as $label => $value) {
            if (!is_string($label) || preg_match(self::LABEL_PATTERN, $label) !== 1) {
                throw new \InvalidArgumentException('指标标签名非法');
            }
            if (in_array(strtolower($label), self::FORBIDDEN_LABELS, true)) {
                throw new \InvalidArgumentException('指标标签不得携带身份或租户字段');
            }
        }
    }

    /**
     * @param array<string, scalar> $labels
     * @return array<string, string>
     */
    private function normalizeLabels(array $labels): array
    {
        $normalized = [];
        foreach ($labels as $label => $value) {
            $normalized[$label] = (string) $value;
        }
        ksort($normalized);

        return $normalized;
    }

    /** @param array<string, scalar> $labels */
    private function seriesKey(string $name, array $labels): string
    {
        $json = json_encode($this->normalizeLabels($labels), JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \InvalidArgumentException('指标标签无法序列化');
        }

        return $name . "\0" . $json;
    }

    /** @param array<string, string> $labels */
    private function formatLabels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }
        ksort($labels);
        $pairs = [];
        foreach ($labels as $label => $value) {
            $escaped = str_replace(['\\', "\n", '"'], ['\\\\', '\\n', '\\"'], (string) $value);
            $pairs[] = (string) $label . '="' . $escaped . '"';
        }

        return '{' . implode(',', $pairs) . '}';
    }

    private function formatNumber(float $value): string
    {
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') ?: '0';
    }
}
