<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Workspace;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Security\PathGuard;
use Sandadmin\CrudMcp\Security\PathPolicy;
use Sandadmin\CrudMcp\Workspace\WorkspaceBaseline;
use Sandadmin\CrudMcp\Workspace\WriteLock;
use SplFileInfo;

final class WorkspaceAndLockTest extends TestCase
{
    private string $repoDir;
    private string $stateDir;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $this->repoDir = sys_get_temp_dir() . '/crud-mcp-ws-repo-' . $suffix;
        $this->stateDir = sys_get_temp_dir() . '/crud-mcp-ws-state-' . $suffix;
        mkdir($this->repoDir . '/server/plugin/sandadmin/src/Demo', 0755, true);
        mkdir($this->stateDir, 0755, true);

        file_put_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Base.php', "<?php\n// base\n");
        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'test@sandadmin.local']);
        $this->git(['config', 'user.name', 'Test Runner']);
        $this->git(['add', 'server/plugin/sandadmin/src/Demo/Base.php']);
        $this->git(['commit', '-m', 'init']);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->repoDir);
        $this->removeDir($this->stateDir);
    }

    public function testCapturesBaselineAndDetectsDrift(): void
    {
        $guard = new PathGuard(new PathPolicy($this->repoDir));
        $baseline = new WorkspaceBaseline($guard);

        $tracked = [
            'server/plugin/sandadmin/src/Demo/Base.php',
            'server/plugin/sandadmin/src/Demo/Missing.php',
        ];
        $snapshot = $baseline->capture($tracked);

        self::assertSame('main', $snapshot->branch);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $snapshot->headCommit);
        self::assertSame([], $snapshot->dirtyFiles);
        self::assertNotNull($snapshot->fileDigests['server/plugin/sandadmin/src/Demo/Base.php']);
        self::assertNull($snapshot->fileDigests['server/plugin/sandadmin/src/Demo/Missing.php']);

        // 未变动时核验通过
        $baseline->verifyDigests($snapshot->fileDigests);

        // 外部修改文件后必须检测出漂移
        file_put_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Base.php', "<?php\n// drifted\n");

        try {
            $baseline->verifyDigests($snapshot->fileDigests);
            self::fail('Expected WORKSPACE_DRIFT_DETECTED');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::WORKSPACE_DRIFT_DETECTED, $error->errorCode);
        }
    }

    public function testConcurrentWriteLockAllowsOnlyOneHolderAcrossProcesses(): void
    {
        $lockFile = $this->stateDir . '/write.lock';
        $readyFile = $this->stateDir . '/holder.ready';
        $releaseFile = $this->stateDir . '/holder.release';

        $holderCode = <<<'PHP'
$lockFile = $argv[1];
$readyFile = $argv[2];
$releaseFile = $argv[3];
$fp = fopen($lockFile, 'c+');
if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
    exit(10);
}
fwrite($fp, "child-holder\n");
fflush($fp);
file_put_contents($readyFile, 'ok');
$deadline = microtime(true) + 5.0;
while (!is_file($releaseFile) && microtime(true) < $deadline) {
    usleep(20000);
}
flock($fp, LOCK_UN);
fclose($fp);
PHP;

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(
            [PHP_BINARY, '-r', $holderCode, $lockFile, $readyFile, $releaseFile],
            $descriptors,
            $pipes,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + 5.0;
        while (!is_file($readyFile) && microtime(true) < $deadline) {
            usleep(20000);
        }
        self::assertFileExists($readyFile);

        $contender = new WriteLock($lockFile);
        try {
            $contender->acquire('contender-1');
            self::fail('Expected WORKSPACE_LOCK_CONFLICT while child process holds lock');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::WORKSPACE_LOCK_CONFLICT, $error->errorCode);
            self::assertFalse($contender->isHeld());
        }

        // 通知子进程释放锁后，主进程必须能够成功拿锁
        file_put_contents($releaseFile, 'go');
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc));

        $contender->acquire('contender-2');
        self::assertTrue($contender->isHeld());
        $contender->release();
        self::assertFalse($contender->isHeld());
    }

    /**
     * @param list<string> $args
     */
    private function git(array $args): void
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(array_merge(['git', '-C', $this->repoDir], $args), $descriptors, $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git failed: ' . (string) $stderr);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
