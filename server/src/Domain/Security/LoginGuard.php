<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 登录与敏感验证防爆破状态机。
 * 账号与 IP 各自计数并进入指数退避冷却；硬锁定只锁「账号 + IP」组合，
 * 避免攻击者用失败请求把账号或共享出口 IP 全量锁死。IP 计数不因成功登录清零，
 * 防止掌握一个正确口令的 attacker 反复重置撞库预算；账号与组合计数成功后清零。
 */
final class LoginGuard
{
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param null|\Closure(): int $clock Unix 秒时钟 */
    public function __construct(
        private readonly GuardStore $store,
        private readonly GuardPolicy $policy,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function inspect(?string $account, string $ip): GuardDecision
    {
        $now = $this->now();
        $decision = new GuardDecision(true, GuardPhase::Clear, 0, 0);
        foreach ($this->subjects($account, $ip) as $kind => $subject) {
            $state = $this->stateAt($kind, $subject, $now);
            if ($state->blockedUntil <= $now) {
                continue;
            }
            $retryAfter = $state->blockedUntil - $now;
            if (!$decision->allowed && $retryAfter <= $decision->retryAfterSeconds) {
                continue;
            }
            $decision = new GuardDecision(false, $state->phase, $retryAfter, $state->failures);
        }

        return $decision;
    }

    public function recordFailure(?string $account, string $ip): GuardDecision
    {
        $now = $this->now();
        $decision = new GuardDecision(true, GuardPhase::Clear, 0, 0);
        foreach ($this->subjects($account, $ip) as $kind => $subject) {
            $state = $this->stateAt($kind, $subject, $now);
            $state = $this->failedState($state, $kind === 'pair', $now);
            $this->store->save($kind, $subject, $state, $this->expiresAt($now));
            if ($state->blockedUntil > $now) {
                $retryAfter = $state->blockedUntil - $now;
                if (!$decision->allowed || $retryAfter > $decision->retryAfterSeconds) {
                    $decision = new GuardDecision(false, $state->phase, $retryAfter, $state->failures);
                }
            }
        }

        return $decision;
    }

    public function recordSuccess(?string $account, string $ip): void
    {
        if ($account === null) {
            return;
        }
        $this->store->clear('account', $this->key('account', $account));
        $this->store->clear('pair', $this->key('pair', $account . '|' . $ip));
    }

    /** @return array<string, string> kind 到哈希主体的映射 */
    private function subjects(?string $account, string $ip): array
    {
        $subjects = ['ip' => $this->key('ip', $ip)];
        if ($account !== null && $account !== '') {
            $subjects['account'] = $this->key('account', $account);
            $subjects['pair'] = $this->key('pair', $account . '|' . $ip);
        }

        return $subjects;
    }

    private function stateAt(string $kind, string $subject, int $now): GuardSubject
    {
        $state = $this->store->load($kind, $subject);
        $windowExpired = $state->lastFailure > 0 && $now - $state->lastFailure >= $this->policy->windowSeconds;
        if ($windowExpired && $state->blockedUntil <= $now) {
            return GuardSubject::empty();
        }

        return $state;
    }

    private function failedState(GuardSubject $state, bool $canLock, int $now): GuardSubject
    {
        $first = $state->failures === 0 ? $now : $state->firstFailure;
        $failures = $state->failures + 1;
        $phase = GuardPhase::Clear;
        $blockedUntil = 0;
        if ($canLock && $failures >= $this->policy->lockThreshold) {
            $phase = GuardPhase::Locked;
            $blockedUntil = $now + $this->policy->lockSeconds;
        } elseif ($failures >= $this->policy->failureThreshold) {
            $phase = GuardPhase::Cooling;
            $exponent = min(16, $failures - $this->policy->failureThreshold);
            $cooldown = min($this->policy->maxCooldownSeconds, $this->policy->baseCooldownSeconds * (2 ** $exponent));
            $blockedUntil = $now + $cooldown;
        }

        return new GuardSubject($failures, $first, $now, $blockedUntil, $phase);
    }

    private function expiresAt(int $now): int
    {
        return $now + $this->policy->windowSeconds + $this->policy->maxCooldownSeconds + $this->policy->lockSeconds;
    }

    private function key(string $kind, string $subject): string
    {
        return hash('sha256', 'login-guard|' . $kind . '|' . $subject);
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
