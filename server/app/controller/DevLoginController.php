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
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Http\DevPrincipal;
use Sandadmin\Infra\Db\ProcessDatabase;
use support\exception\PageNotFoundException;
use support\Request;
use support\Response;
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

            return $this->localToken();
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
        $user = SystemUser::where('username', DevLoginGate::DEV_USERNAME)->findOrEmpty();
        if (!$user->isEmpty()) {
            if ($user->status === 2) {
                return $this->fail('您已被禁止登录!');
            }
            $user->login_time = date('Y-m-d H:i:s');
            $user->login_ip = ClientIpResolver::clientIp($request);
            $user->save();
            Event::emit('user.login', [
                'username' => $user->username,
                'status' => 1,
                'message' => '开发本机登录',
                'admin_id' => $user->id,
            ]);
            $this->recordOperLog($request, (string) $user->username);
        }

        // 无论旧账号表是否存在，都签发同一类数据库可验的本机令牌，
        // 业务侧只认服务端存储核验结果，不再认 Bearer 非空这个事实本身。
        return $this->localToken();
    }

    /**
     * 纯 1.x 库没有旧账号表时，仍发一枚本机令牌。审计文案与正常开发登录相同。
     * 响应形状与 issueToken 一致（snake_case），本机令牌无 expires_in/refresh_token。
     */
    private function localToken(): Response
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

        // 开发登录本身是公开端点，请求还没有绑定组织上下文；系统账号与开发令牌
        // 属于宿主控制面，使用同一进程数据库连接，而不是伪造一个业务组织。
        $database = ProcessDatabase::fromWebman();
        if (!$database instanceof ProcessDatabase) {
            throw new \RuntimeException('开发登录数据库不可用');
        }
        $connection = $database->dbal();
        $user = (new DevPrincipal($connection))->ensureDevUser();
        if (!is_array($user)) {
            throw new \RuntimeException('开发登录账号不可用');
        }
        $token = bin2hex(random_bytes(32));
        $userId = (int) ($user['id'] ?? 0);
        $version = $connection->fetchOne('SELECT authz_version FROM sand_system_user WHERE id = ?', [$userId]);
        $connection->insert('sand_system_api_token', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'name' => 'dev-login',
            'scopes' => json_encode(['DEV-LOGIN'], JSON_THROW_ON_ERROR),
            'permissions' => '[]',
            'credential_version' => is_numeric($version) ? (int) $version : 1,
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 8 * 3600),
        ]);

        return $this->success([
            'token_type' => 'Bearer',
            'access_token' => $token,
            'expires_in' => 8 * 3600,
            'must_change_password' => false,
        ]);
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
