<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\controller;

use app\support\DevLoginGate;
use plugin\sandadmin\app\model\system\SystemOperLog;
use plugin\sandadmin\app\model\system\SystemUser;
use plugin\sandadmin\basic\OpenController;
use plugin\sandadmin\utils\ForcedPasswordChange;
use plugin\sandadmin\utils\JwtSecretGuard;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Http\DevPrincipal;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use support\exception\PageNotFoundException;
use support\Request;
use support\Response;
use Tinywan\Jwt\JwtToken;
use Webman\Event\Event;

/**
 * 开发模式本机一键登录：SAND_DEV_LOGIN=1 且真实对端 IP 为回环地址时，
 * 免口令给开发账号签发与正常登录同构的令牌。任一条件不满足抛
 * PageNotFoundException，与路由不存在响应逐字节一致，消除可探测指纹；
 * 生产环境不得开启 SAND_DEV_LOGIN。
 * 放行判定只认 TCP 对端（DevLoginGate 内 getRemoteIp()），不信代理头；
 * 请求出现 X-Forwarded-For / X-Real-IP / Forwarded 时一律拒绝，
 * 因为此时回环地址可能是伪造的代理终点。审计字段经 ClientIpResolver
 * 取值，此门禁下解析结果恒等于对端。
 */
final class DevLoginController extends OpenController
{
    /**
     * 与插件 LoginController 同机制：插件全局中间件按该属性放行本方法。
     */
    protected array $noNeedLogin = ['devLogin', 'available'];

    /** 1.x 前端开发登录 /api/auth/dev-login（亦挂 /api/admin/v1/auth/dev-login） */
    public function devLogin(Request $request): Response
    {
        if (!DevLoginGate::allowed($request)) {
            throw new PageNotFoundException();
        }
        try {
            return $this->issueToken($request);
        } catch (PageNotFoundException $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->note('开发登录旧账号表不可用，改发本机令牌 ' . $error::class);

            return $this->localToken($request);
        }
    }

    /**
     * 开发登录可用性探测：不满足条件时回 available=false，
     * 前端据此隐藏一键进入入口；不发牌所以不抛 404。
     */
    public function available(Request $request): Response
    {
        return $this->success([
            'available' => DevLoginGate::allowed($request),
            'username' => DevLoginGate::DEV_USERNAME,
        ]);
    }

    /** 与 SystemUserLogic::login 校验密码通过后的发牌流程保持一致 */
    private function issueToken(Request $request): Response
    {
        try {
            JwtSecretGuard::assertRuntimeConfig();
        } catch (\RuntimeException $exception) {
            return $this->fail($exception->getMessage());
        }
        $user = SystemUser::where('username', DevLoginGate::DEV_USERNAME)->findOrEmpty();
        if ($user->isEmpty()) {
            return $this->localToken($request);
        }
        if ($user->status === 2) {
            return $this->fail('您已被禁止登录!');
        }
        $user->login_time = date('Y-m-d H:i:s');
        $user->login_ip = ClientIpResolver::clientIp($request);
        $user->save();

        $accessExp = config('plugin.sandadmin.saithink.access_exp', 3 * 3600);
        $token = JwtToken::generateToken([
            'access_exp' => $accessExp,
            'id' => $user->id,
            'username' => $user->username,
            'type' => $request->post('type', 'pc'),
            'plat' => 'sandadmin',
        ]);
        $accessToken = $token['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new \RuntimeException('开发登录令牌签发失败');
        }
        $this->principal()->register($accessToken, ClientIpResolver::clientIp($request), $this->device($request));

        // 与正常登录同一事件、同一负载键；message 记「开发本机登录」供审计区分
        Event::emit('user.login', [
            'username' => $user->username,
            'status' => 1,
            'message' => '开发本机登录',
            'admin_id' => $user->id,
        ]);
        $this->recordOperLog($request, (string) $user->username);

        // 旧库没有该列时视为未置位；前端据此跳转强制改密页
        $token['must_change_password'] =
            (int) ($user->toArray()[ForcedPasswordChange::COLUMN] ?? 0) === 1;

        return $this->success($token);
    }

    /**
     * 纯 1.x 库没有旧账号表时，仍发一枚本机令牌。审计文案与正常开发登录相同。
     * 响应形状与 issueToken 一致（snake_case），本机令牌无 expires_in/refresh_token。
     */
    private function localToken(Request $request): Response
    {
        try {
            Event::emit('user.login', [
                'username' => DevLoginGate::DEV_USERNAME,
                'status' => 1,
                'message' => '开发本机登录',
                'admin_id' => 0,
            ]);
        } catch (\Throwable $error) {
            $this->note('开发本机登录事件失败 ' . $error::class);
        }
        try {
            $issued = $this->principal()->issue(ClientIpResolver::clientIp($request), $this->device($request));
        } catch (\Throwable $error) {
            $this->note('开发本机令牌落库失败 ' . $error::class);

            return $this->fail('开发账号不可用');
        }

        return $this->success([
            'token_type' => 'Bearer',
            'access_token' => $issued['token'],
            'must_change_password' => false,
        ]);
    }

    private function principal(): DevPrincipal
    {
        $registry = ConnectionRegistry::fromWebman();
        if (!$registry instanceof ConnectionRegistry) {
            throw new \RuntimeException('数据库配置不可用');
        }

        return new DevPrincipal($registry->host());
    }

    private function device(Request $request): ?string
    {
        $agent = $request->header('user-agent');

        return is_string($agent) ? mb_substr($agent, 0, 64) : null;
    }

    /** 写到运行日志。error_log 在这个进程里会混进正在返回的响应。 */
    private function note(string $message): void
    {
        $dir = runtime_path() . '/logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/dev-login.log', $message . PHP_EOL, FILE_APPEND);
    }

    /** 操作日志表缺失（纯 1.x 库未装 0.x 插件表）时不阻断发牌，仅记录后端日志 */
    private function recordOperLog(Request $request, string $username): void
    {
        try {
            SystemOperLog::create([
                'username' => $username,
                'app' => 'sandadmin',
                'method' => $request->method(),
                'router' => $request->uri(),
                'service_name' => '开发本机登录',
                'ip' => ClientIpResolver::clientIp($request),
                'request_data' => '开发本机一键登录',
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $error) {
            $this->note('开发登录审计写入失败 ' . $error::class);
        }
    }
}
