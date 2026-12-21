<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Security\PathGuard;
use Sandadmin\CrudMcp\Security\PathPolicy;
use SplFileInfo;

final class PathGuardTest extends TestCase
{
    private string $sandboxRoot;
    private string $outsideDir;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $this->sandboxRoot = sys_get_temp_dir() . '/crud-mcp-sec-repo-' . $suffix;
        $this->outsideDir = sys_get_temp_dir() . '/crud-mcp-sec-out-' . $suffix;
        mkdir($this->sandboxRoot . '/server/plugin/sandadmin/src/Demo', 0755, true);
        mkdir($this->outsideDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->sandboxRoot);
        $this->removeDir($this->outsideDir);
    }

    /**
     * @return array<string, array{string, ErrorCode}>
     */
    public static function provideRejectedPaths(): array
    {
        return [
            'empty_path' => ['', ErrorCode::SECURITY_PATH_DENIED],
            'unix_absolute' => ['/etc/passwd', ErrorCode::SECURITY_PATH_DENIED],
            'windows_drive' => ['C:\\Windows\\System32\\hosts', ErrorCode::SECURITY_PATH_DENIED],
            'unc_path' => ['\\\\server\\share\\file.php', ErrorCode::SECURITY_PATH_DENIED],
            'dotdot_prefix' => ['../outside.php', ErrorCode::SECURITY_PATH_DENIED],
            'dotdot_middle' => ['server/../../outside.php', ErrorCode::SECURITY_PATH_DENIED],
            'dot_segment' => ['server/./app/Demo.php', ErrorCode::SECURITY_PATH_DENIED],
            'nul_byte' => ["server/app/Demo.php\0.txt", ErrorCode::SECURITY_PATH_DENIED],
            'root_vendor' => ['vendor/autoload.php', ErrorCode::SECURITY_PATH_DENIED],
            'server_vendor' => ['server/vendor/autoload.php', ErrorCode::SECURITY_PATH_DENIED],
            'root_env' => ['.env', ErrorCode::SECURITY_PATH_DENIED],
            'server_env_local' => ['server/.env.local', ErrorCode::SECURITY_PATH_DENIED],
            'tools_dir' => ['tools/crud-mcp/src/Contract/ErrorCode.php', ErrorCode::SECURITY_PATH_DENIED],
            'agents_md' => ['AGENTS.md', ErrorCode::SECURITY_PATH_DENIED],
            'agents_dir' => ['.agents/skills/demo/SKILL.md', ErrorCode::SECURITY_PATH_DENIED],
            'git_dir' => ['.git/config', ErrorCode::SECURITY_PATH_DENIED],
            'other_plugin' => ['server/plugin/third_party/src/A.php', ErrorCode::TX_PLUGIN_CHANGE_DENIED],
            'published_migration' => [
                'server/plugin/sandadmin/database/migrations/20260101_init.sql',
                ErrorCode::TX_MIGRATION_IMMUTABLE,
            ],
        ];
    }

    #[DataProvider('provideRejectedPaths')]
    public function testRejectsForbiddenAndTraversalPaths(string $path, ErrorCode $expected): void
    {
        $guard = $this->createGuard();

        try {
            $guard->resolveForWrite($path);
            self::fail('Expected CrudMcpException for path: ' . $path);
        } catch (CrudMcpException $error) {
            self::assertSame($expected, $error->errorCode);
        }
    }

    public function testEnforcesPerFileWhitelist(): void
    {
        $guard = $this->createGuard();
        $allowed = ['server/plugin/sandadmin/src/Demo/Item.php'];

        $resolved = $guard->resolveForWrite('server/plugin/sandadmin/src/Demo/Item.php', $allowed);
        self::assertStringEndsWith('/server/plugin/sandadmin/src/Demo/Item.php', $resolved);

        try {
            $guard->resolveForWrite('server/plugin/sandadmin/src/Demo/Other.php', $allowed);
            self::fail('Expected whitelist denial');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::SECURITY_WHITELIST_DENIED, $error->errorCode);
        }
    }

    public function testRejectsSymlinkEscape(): void
    {
        $secret = $this->outsideDir . '/secret.txt';
        file_put_contents($secret, "top-secret\n");

        $linkDir = $this->sandboxRoot . '/server/plugin/sandadmin/src/Demo/escape_dir';
        symlink($this->outsideDir, $linkDir);

        $guard = $this->createGuard();

        try {
            $guard->resolveForWrite('server/plugin/sandadmin/src/Demo/escape_dir/secret.txt');
            self::fail('Expected symlink escape rejection');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::SECURITY_SYMLINK_ESCAPE, $error->errorCode);
        }
    }

    public function testRejectsHardlinkTarget(): void
    {
        $outsideFile = $this->outsideDir . '/linked.php';
        file_put_contents($outsideFile, "<?php\n");

        $hardlink = $this->sandboxRoot . '/server/plugin/sandadmin/src/Demo/Linked.php';
        link($outsideFile, $hardlink);

        $guard = $this->createGuard();

        try {
            $guard->resolveForWrite('server/plugin/sandadmin/src/Demo/Linked.php');
            self::fail('Expected hardlink rejection');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::SECURITY_HARDLINK_DENIED, $error->errorCode);
        }
    }

    public function testRejectsDiskAndBatchCaseCollision(): void
    {
        $existing = $this->sandboxRoot . '/server/plugin/sandadmin/src/Demo/OrderService.php';
        file_put_contents($existing, "<?php\n");

        $guard = $this->createGuard();

        try {
            $guard->resolveForWrite('server/plugin/sandadmin/src/Demo/orderservice.php');
            self::fail('Expected disk case collision rejection');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::SECURITY_CASE_COLLISION, $error->errorCode);
        }

        try {
            $guard->assertNoCaseCollisions([
                'server/plugin/sandadmin/src/Demo/Alpha.php',
                'server/plugin/sandadmin/src/Demo/alpha.php',
            ]);
            self::fail('Expected batch case collision rejection');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::SECURITY_CASE_COLLISION, $error->errorCode);
        }
    }

    public function testFsGuardPythonScriptMatchesPolicy(): void
    {
        $script = dirname(__DIR__, 2) . '/bin/fs-guard.py';
        self::assertFileExists($script);

        $passOut = $this->runPythonGuard([
            'check',
            '--root',
            $this->sandboxRoot,
            '--path',
            'server/plugin/sandadmin/src/Demo/Clean.php',
            '--allow',
            'server/plugin/sandadmin/src/Demo/Clean.php',
        ]);
        self::assertSame(0, $passOut['exit_code']);
        self::assertTrue($passOut['json']['ok'] ?? false);

        $denyOut = $this->runPythonGuard([
            'check',
            '--root',
            $this->sandboxRoot,
            '--path',
            '../escape.php',
        ]);
        self::assertSame(2, $denyOut['exit_code']);
        self::assertSame('SECURITY_PATH_DENIED', $denyOut['json']['code'] ?? null);
    }

    private function createGuard(): PathGuard
    {
        $policy = new PathPolicy(
            repoRoot: $this->sandboxRoot,
            publishedMigrations: ['server/plugin/sandadmin/database/migrations/20260101_init.sql'],
        );
        return new PathGuard($policy);
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit_code: int, json: array<string, mixed>}
     */
    private function runPythonGuard(array $args): array
    {
        $script = dirname(__DIR__, 2) . '/bin/fs-guard.py';
        $command = array_merge(['python3', $script], $args);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($command, $descriptors, $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $decoded = json_decode(is_string($stdout) ? $stdout : '', true);
        /** @var array<string, mixed> $json */
        $json = is_array($decoded) ? $decoded : [];

        return ['exit_code' => $code, 'json' => $json];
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
