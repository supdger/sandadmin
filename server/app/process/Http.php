<?php

declare(strict_types=1);

namespace app\process;

use Sandadmin\Application\Audit\AuditConfig;
use Sandadmin\Infra\Audit\AuditRuntime;
use Sandadmin\Infra\Runtime\WorkerDrain;
use support\Container;
use Webman\App;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

class Http extends App
{
    /** 父类签名未声明类型，子类保持宽签名；运行入口实际只传 Workerman Worker。 */
    public function onWorkerStart($worker): void
    {
        parent::onWorkerStart($worker);
        if (!$worker instanceof Worker) {
            throw new \RuntimeException('web worker 类型非法');
        }
        $this->auditRuntime()?->start($worker);
    }

    public function onWorkerReload(Worker $worker): void
    {
        $this->auditRuntime()?->beginShutdown();
        $this->startDrainSafely($worker);
    }

    public function onWorkerStop(Worker $worker): void
    {
        $this->auditRuntime()?->beginShutdown();
        $this->startDrainSafely($worker);
    }

    /** 装配失败直接让 worker 启动/停机链路报错：安全审计不允许静默缺席。 */
    private function auditRuntime(): ?AuditRuntime
    {
        if (!AuditConfig::fromConfig()->enabled) {
            return null;
        }
        $runtime = Container::get(AuditRuntime::class);
        if (!$runtime instanceof AuditRuntime) {
            throw new \RuntimeException('AuditRuntime 容器实例类型非法');
        }

        return $runtime;
    }

    /** drain 装配失败时不能让 graceful 进程永不退出，只能直接强清当前连接。 */
    private function startDrainSafely(Worker $worker): void
    {
        try {
            $drain = Container::get(WorkerDrain::class);
            if (!$drain instanceof WorkerDrain) {
                throw new \RuntimeException('WorkerDrain 容器实例类型非法');
            }
            $drain->beginDrain($worker);
        } catch (\Throwable $error) {
            Worker::log(sprintf(
                'worker drain failed pid=%d error=%s',
                self::pid(),
                $error::class,
            ));
            $this->destroyConnections($worker);
        }
    }

    private function destroyConnections(Worker $worker): void
    {
        foreach ($worker->connections as $connection) {
            if ($connection instanceof TcpConnection && $connection->getStatus() !== TcpConnection::STATUS_CLOSED) {
                $connection->destroy();
            }
        }
    }

    private static function pid(): int
    {
        $pid = getmypid();

        return is_int($pid) ? $pid : 0;
    }
}
