<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\sandadmin\app\command;

use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Module\Auth\AdminInitializer;
use Sandadmin\Module\Setup\LockedSessionProvider;
use Sandadmin\Module\Setup\SetupCoordinator;
use Sandadmin\Module\Setup\SetupLock;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Question\Question;

#[AsCommand('sand:install', '单机最小化一键初始化')]
final class SandInstallCommand extends Command
{
    /**
     * 数据库连接、初始化锁与安装态探测收口为可注入步骤；生产不传，命令级测试
     * 用替身覆盖重配置分支，不依赖真实数据库。
     *
     * @param (\Closure(array<string, string>): \PDO)|null $databaseConnector
     * @param (\Closure(\PDO): bool)|null $initLockProbe
     * @param (\Closure(\PDO): ?bool)|null $installationProbe
     */
    public function __construct(
        private readonly ?\Closure $databaseConnector = null,
        private readonly ?\Closure $initLockProbe = null,
        private readonly ?\Closure $installationProbe = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('db-type', null, InputOption::VALUE_REQUIRED, 'pgsql 或 mysql')
            ->addOption('db-host', null, InputOption::VALUE_REQUIRED, '数据库主机')
            ->addOption('db-port', null, InputOption::VALUE_REQUIRED, '数据库端口')
            ->addOption('db-name', null, InputOption::VALUE_REQUIRED, '数据库名')
            ->addOption('db-user', null, InputOption::VALUE_REQUIRED, '数据库账号')
            ->addOption('db-tls-mode', null, InputOption::VALUE_REQUIRED, '数据库 TLS：verify-full 或 disable')
            ->addOption('db-tls-ca', null, InputOption::VALUE_REQUIRED, '数据库 TLS CA 绝对路径')
            ->addOption('db-tls-cert', null, InputOption::VALUE_REQUIRED, '数据库 TLS 客户端证书绝对路径')
            ->addOption('db-tls-key', null, InputOption::VALUE_REQUIRED, '数据库 TLS 客户端私钥绝对路径')
            ->addOption('admin-username', null, InputOption::VALUE_REQUIRED, '初始管理员账号')
            ->addOption('admin-phone', null, InputOption::VALUE_REQUIRED, '初始管理员手机号')
            ->addOption('admin-nickname', null, InputOption::VALUE_REQUIRED, '初始管理员姓名')
            ->addOption('recovery-point', null, InputOption::VALUE_REQUIRED, '迁移前恢复点引用；空库安装可省略')
            ->addOption('reconfigure', null, InputOption::VALUE_NONE, '重写 server/.env')
            ->setHelp('密码不要放命令行参数；非交互安装必须提供非空且非纯空白的 SAND_INSTALL_DB_PASSWORD / SAND_INSTALL_ADMIN_PASSWORD 环境变量。密码逐字节透传，不裁剪、不回显。');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<info>SandAdmin 单机最小化安装：命令行用于自动化，网页向导与这里共用密钥和安装锁。</info>');
        if (!$this->basicPreflight($output)) {
            return Command::FAILURE;
        }

        try {
            $installing = SetupLock::acquireInstalling(InstallEnvironment::serverRoot());
        } catch (\Throwable $error) {
            $output->writeln('<error>FAIL 安装互斥锁创建失败：' . $error->getMessage() . '</error>');
            return Command::FAILURE;
        }
        if (!$installing instanceof \SplFileObject) {
            $output->writeln('<error>FAIL 另一个安装正在执行；等它结束后再重跑，不要并发安装。</error>');
            return Command::FAILURE;
        }

        $databaseLockPdo = null;
        try {
            $envFile = InstallEnvironment::envPath();
            $reconfigure = (bool) $input->getOption('reconfigure');
            $writeEnv = false;
            $existingEnv = [];
            if (is_file($envFile) && !$reconfigure) {
                $output->writeln('PASS 发现现有 server/.env，原样使用；要重写请加 --reconfigure');
                $env = InstallEnvironment::parseEnvFile($envFile);
            } else {
                try {
                    $database = $this->databaseAnswers($input, $output);
                } catch (\RuntimeException $error) {
                    $output->writeln('<error>FAIL 数据库密码不可用：' . $error->getMessage() . '</error>');
                    return Command::FAILURE;
                }
                try {
                    $existingEnv = is_file($envFile) ? InstallEnvironment::parseEnvFile($envFile) : [];
                    $env = InstallEnvironment::reconfigureEnv($envFile, $database);
                } catch (\Throwable $error) {
                    $output->writeln('<error>FAIL 读取现有 server/.env 失败：' . $error->getMessage() . '。为避免覆盖既有密钥，已中止重配置。</error>');
                    return Command::FAILURE;
                }
                $writeEnv = true;
            }

            $generatedSecrets = [];
            $envWithSecrets = InstallEnvironment::fillMissingSecrets($env);
            if ($envWithSecrets !== $env) {
                foreach (['DB_CURSOR_HMAC_KEY', 'SAND_CRYPTO_KEY'] as $key) {
                    if (($env[$key] ?? null) !== ($envWithSecrets[$key] ?? null)) {
                        $generatedSecrets[$key] = $envWithSecrets[$key];
                    }
                }
                $env = $envWithSecrets;
            }

            try {
                self::assertUrlConsistent($env);
            } catch (\InvalidArgumentException $error) {
                $output->writeln('<error>FAIL .env 数据库配置冲突：' . $error->getMessage() . '</error>');
                $output->writeln('处理：让 DB_URL 与 DB_* 分项指向同一目标，或只保留一种写法后重跑。');
                return Command::FAILURE;
            }
            $env = self::effectiveDatabaseEnv($env);
            try {
                self::assertUsablePassword($env['DB_PASSWORD'] ?? '', 'DB_PASSWORD');
            } catch (\RuntimeException $error) {
                $output->writeln('<error>FAIL 数据库密码不可用：' . $error->getMessage() . '</error>');
                return Command::FAILURE;
            }

            $problems = InstallEnvironment::envProblems($env);
            if ($problems !== []) {
                $output->writeln('<error>FAIL .env 关键项不完整：' . implode('；', $problems) . '</error>');
                $output->writeln('处理：编辑 server/.env 后重新执行 php webman sand:install。');
                return Command::FAILURE;
            }

            try {
                $pdo = $this->connectTarget($env);
                $pdo->query('SELECT 1');
                if (!$this->acquireInitLock($pdo)) {
                    $output->writeln('<error>FAIL 另一个实例正在初始化这套数据库；等它结束后再重跑。</error>');
                    return Command::FAILURE;
                }
                $databaseLockPdo = $pdo;
                $targetInstalled = $this->probeInstallation($pdo);
                if ($targetInstalled === true) {
                    // 同库换账号：连接、锁与安装态都已确认，只原子重写配置，
                    // 不跑迁移、不建管理员、不动 install.lock 与 setup token。
                    if ($reconfigure && self::isSameDatabase($existingEnv, $env)) {
                        try {
                            InstallEnvironment::writeEnvFile($env);
                        } catch (\Throwable $error) {
                            $output->writeln('<error>FAIL 写 server/.env 失败：' . $error->getMessage() . '。请检查配置卷写权限；原来的 .env 没被覆盖。</error>');
                            return Command::FAILURE;
                        }
                        $output->writeln('PASS 配置已更新：server/.env 已按新数据库账号重写；目标库已完成安装，未跑迁移、未动管理员与安装锁。');
                        return Command::SUCCESS;
                    }
                    $output->writeln('<error>FAIL 目标数据库已经有完成安装的管理员或安装记录，禁止重装。</error>');
                    return Command::FAILURE;
                }
                if ($targetInstalled === null) {
                    $output->writeln('<error>FAIL 目标数据库安装状态不确定，已按安全口径停止；请先检查表权限和连接稳定性。</error>');
                    return Command::FAILURE;
                }
                $output->writeln('PASS 数据库连接成功，已取得跨实例初始化锁');
            } catch (\Throwable $error) {
                $message = self::redactSecret($error->getMessage(), $env['DB_PASSWORD'] ?? '');
                $output->writeln('<error>FAIL 数据库连接失败：' . $message . '</error>');
                $output->writeln('处理：核对刚才输入的数据库项；已有 server/.env 时也核对这些 DB_* 值。确认数据库已启动、库已建好、账号能登录；TLS-only 数据库请用 --db-tls-mode/--db-tls-ca 等参数重跑；这里 2 秒内报错，不会挂死。');
                return Command::FAILURE;
            }

            // 先完成全部凭据读取和校验，再写配置和迁移；口令问题不能让原配置指向空库。
            try {
                $admin = $this->adminAnswers($input, $output);
            } catch (\RuntimeException $error) {
                $output->writeln('<error>FAIL 初始管理员密码不可用：' . $error->getMessage() . '</error>');
                return Command::FAILURE;
            }

            try {
                SetupService::validateRuntimeBundledPlugins($env, InstallEnvironment::serverRoot(), $databaseLockPdo);
                $output->writeln('PASS 随包插件安装条件检查完成');
            } catch (\Throwable $error) {
                $message = self::redactSecret($error->getMessage(), $env['DB_PASSWORD'] ?? '');
                $output->writeln('<error>FAIL 随包插件安装条件检查失败：' . $message . '</error>');
                $output->writeln('处理：不要启动服务；修好签名制品或插件安装条件后重跑同一条命令。本次检查失败，未开始新的迁移写入。');
                return Command::FAILURE;
            }

            if (!$writeEnv && $generatedSecrets !== []) {
                try {
                    InstallEnvironment::writeSecretValues(InstallEnvironment::envPath(), $generatedSecrets);
                } catch (\Throwable $error) {
                    $output->writeln('<error>FAIL 自动写入本机密钥失败：' . $error->getMessage() . '。请检查配置卷写权限；密钥明文不会显示在日志里。</error>');
                    return Command::FAILURE;
                }
                $output->writeln('PASS 已自动生成并写入缺失的本机密钥（不回显明文）');
            }

            if ($writeEnv) {
                try {
                    InstallEnvironment::writeEnvFile($env);
                } catch (\Throwable $error) {
                    $output->writeln('<error>FAIL 写 server/.env 失败：' . $error->getMessage() . '。请检查 server/ 目录写权限；原来的 .env 没被覆盖。</error>');
                    return Command::FAILURE;
                }
                $output->writeln('PASS 已生成精简 server/.env（权限 0600）');
            }

            $recoveryPoint = $this->stringOption($input, 'recovery-point');
            if ($recoveryPoint === '') {
                $recoveryPoint = 'initial-install-' . gmdate('Ymd-His');
            }
            $output->writeln('== 执行数据库迁移（空库安装的恢复点引用：' . $recoveryPoint . '）');
            $migrationCode = MigrationCommand::execute(
                [
                    'migrate.php',
                    'up',
                    '--dsn=' . InstallEnvironment::databaseUrl($env),
                    '--recovery-point=' . $recoveryPoint,
                ],
                InstallEnvironment::serverRoot(),
                new LockedSessionProvider($databaseLockPdo),
                [
                    'APP_ENV' => $env['APP_ENV'] ?? 'local',
                    'DB_TYPE' => $env['DB_TYPE'] ?? '',
                    'DB_HOST' => $env['DB_HOST'] ?? '',
                    'DB_PORT' => $env['DB_PORT'] ?? '',
                    'DB_NAME' => $env['DB_NAME'] ?? '',
                    'DB_USER' => $env['DB_USER'] ?? '',
                    'DB_PASSWORD' => $env['DB_PASSWORD'] ?? '',
                ],
            );
            if ($migrationCode !== 0) {
                $output->writeln('<error>FAIL 数据库迁移未完成，退出码 ' . $migrationCode . '。不要重复乱试；先按上面的迁移错误修好。</error>');
                return Command::FAILURE;
            }
            $output->writeln('PASS 数据库迁移完成');

            try {
                SetupService::bootstrapRuntimeBundledPlugins($env, InstallEnvironment::serverRoot(), $databaseLockPdo);
                $output->writeln('PASS 随包插件初始化检查完成');
            } catch (\Throwable $error) {
                $message = self::redactSecret($error->getMessage(), $env['DB_PASSWORD'] ?? '');
                $output->writeln('<error>FAIL 随包插件初始化失败：' . $message . '</error>');
                $output->writeln('处理：不要启动服务；修好签名制品或插件安装条件后重跑同一条命令。安装锁不会落下。');
                return Command::FAILURE;
            }

            try {
                $dbal = (new LockedSessionProvider($databaseLockPdo))->connect(InstallEnvironment::databaseUrl($env));
                $result = (new AdminInitializer($dbal))->initialize(
                    $admin['username'],
                    $admin['password'],
                    $admin['phone'],
                    $admin['nickname'],
                );
                $userId = $result['user_id'];
                if (!is_int($userId) || $userId < 1) {
                    throw new \RuntimeException('初始管理员编号缺失，安装落锁失败');
                }
                SetupCoordinator::assertHeld($databaseLockPdo);
                SetupLock::writeCompletion(InstallEnvironment::serverRoot(), $userId);
            } catch (\Throwable $error) {
                $message = self::redactSecret($error->getMessage(), $admin['password']);
                $message = self::redactSecret($message, $env['DB_PASSWORD'] ?? '');
                $output->writeln('<error>FAIL 初始管理员创建或安装落锁失败：' . $message . '</error>');
                $output->writeln('处理：修正参数后重跑同一条命令；已有管理员时命令会跳过，不会覆盖密码。');
                return Command::FAILURE;
            }

            if (!$result['created']) {
                $existing = $result['existing_username'];
                $label = is_string($existing) && $existing !== '' ? $existing : (string) ($result['user_id'] ?? '已有账号');
                $output->writeln('PASS 初始管理员已存在，按要求跳过且不覆盖密码（' . $label . '）');
            } else {
                $output->writeln('PASS 初始管理员已创建（用户编号 ' . ($result['user_id'] ?? 0) . '）');
            }

            SetupToken::destroy(InstallEnvironment::serverRoot());

            $port = (int) ($env['SANDADMIN_SERVER_PORT'] ?? InstallEnvironment::DEFAULT_PORT);
            $output->writeln('<info>安装完成。启动：cd server && php start.php start -d；后台入口：http://127.0.0.1:' . $port . '</info>');
            $output->writeln('注意：单机最小配置使用 APP_ENV=local 和本机文件存储；要严格生产模式，还需按 DEPLOYMENT.md 配数据库 TLS、站点源和独立发号见证。');

            return Command::SUCCESS;
        } finally {
            if ($databaseLockPdo instanceof \PDO) {
                try {
                    SetupCoordinator::release($databaseLockPdo);
                } catch (\Throwable) {
                    // 数据库会话关闭会自动释放会话锁，收尾失败不覆盖安装结果。
                }
            }
            SetupLock::releaseInstalling($installing);
        }
    }

    /** @param array<string, string> $env */
    private function connectTarget(#[\SensitiveParameter] array $env): \PDO
    {
        if ($this->databaseConnector instanceof \Closure) {
            return ($this->databaseConnector)($env);
        }

        return InstallEnvironment::connectDatabase($env);
    }

    private function acquireInitLock(\PDO $pdo): bool
    {
        if ($this->initLockProbe instanceof \Closure) {
            return ($this->initLockProbe)($pdo);
        }

        return SetupCoordinator::tryAcquire($pdo);
    }

    private function probeInstallation(\PDO $pdo): ?bool
    {
        if ($this->installationProbe instanceof \Closure) {
            return ($this->installationProbe)($pdo);
        }

        return SetupCoordinator::installationCompleted($pdo);
    }

    /**
     * 同库判定只比解决定物理目标的四个分项；账号与密码允许不同，换账号正是本分支用途。
     * 任一侧缺值或值不一致都按异库处理，宁可拒绝也不误判。
     *
     * @param array<string, string> $existing
     * @param array<string, string> $incoming
     */
    private static function isSameDatabase(array $existing, #[\SensitiveParameter] array $incoming): bool
    {
        foreach (['DB_TYPE', 'DB_HOST', 'DB_PORT', 'DB_NAME'] as $key) {
            $before = trim($existing[$key] ?? '');
            $after = trim($incoming[$key] ?? '');
            if ($before === '' || $after === '') {
                return false;
            }
            if ($key === 'DB_TYPE') {
                if (InstallEnvironment::normalizeDbType($before) !== InstallEnvironment::normalizeDbType($after)) {
                    return false;
                }
                continue;
            }
            if ($before !== $after) {
                return false;
            }
        }

        return true;
    }

    private function basicPreflight(OutputInterface $output): bool
    {
        $problems = [];
        if (!version_compare(PHP_VERSION, '8.4.0', '>=')) {
            $problems[] = 'PHP 版本太低（当前 ' . PHP_VERSION . '，要 8.4+）';
        }
        foreach (['fileinfo', 'mbstring', 'pdo', 'openssl'] as $extension) {
            if (!extension_loaded($extension)) {
                $problems[] = '缺少 PHP 扩展 ' . $extension;
            }
        }
        if (!extension_loaded('pdo_pgsql') && !extension_loaded('pdo_mysql')) {
            $problems[] = '缺少 pdo_pgsql 或 pdo_mysql';
        }
        $runtime = InstallEnvironment::runtimePath();
        if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
            $problems[] = '不能创建运行目录 ' . $runtime;
        } elseif (!is_writable($runtime)) {
            $problems[] = '运行目录不可写 ' . $runtime;
        }
        if ($problems === []) {
            $output->writeln('PASS 基础环境预检通过');
            return true;
        }
        foreach ($problems as $problem) {
            $output->writeln('<error>FAIL ' . $problem . '</error>');
        }
        $output->writeln('处理：先修好这些基础项；也可以运行 php webman sand:doctor 看完整排查。');
        return false;
    }

    /** @return array<string, string> */
    private function databaseAnswers(InputInterface $input, OutputInterface $output): array
    {
        $type = $this->stringOption($input, 'db-type');
        if ($type === '') {
            $type = $this->ask($input, $output, '数据库类型 pgsql/mysql', 'pgsql');
        }
        $type = InstallEnvironment::normalizeDbType($type);
        $defaultPort = $type === 'mysql' ? '3306' : '5432';

        return [
            'DB_TYPE' => $type,
            'DB_HOST' => $this->value($input, $output, 'db-host', '数据库主机', '127.0.0.1'),
            'DB_PORT' => $this->value($input, $output, 'db-port', '数据库端口', $defaultPort),
            'DB_NAME' => $this->value($input, $output, 'db-name', '数据库名', 'sandadmin'),
            'DB_USER' => $this->value($input, $output, 'db-user', '数据库账号', 'sandadmin'),
            'DB_PASSWORD' => $this->passwordValue($input, $output),
            'DB_TLS_MODE' => $this->stringOption($input, 'db-tls-mode'),
            'DB_TLS_CA' => $this->stringOption($input, 'db-tls-ca'),
            'DB_TLS_CERT' => $this->stringOption($input, 'db-tls-cert'),
            'DB_TLS_KEY' => $this->stringOption($input, 'db-tls-key'),
        ];
    }

    /** @return array{username:string,phone:string,nickname:string,password:string} */
    private function adminAnswers(InputInterface $input, OutputInterface $output): array
    {
        $password = getenv('SAND_INSTALL_ADMIN_PASSWORD');
        if (is_string($password)) {
            self::assertUsablePassword($password, 'SAND_INSTALL_ADMIN_PASSWORD');
        } elseif (!$input->isInteractive()) {
            throw new \RuntimeException('非交互安装缺少 SAND_INSTALL_ADMIN_PASSWORD；密码不能由安装器打印到日志或终端输出');
        } else {
            $password = $this->hiddenAnswer($input, $output, '初始管理员密码（输入时不显示，不能为空）: ');
        }

        return [
            'username' => $this->value($input, $output, 'admin-username', '初始管理员账号', 'admin'),
            'phone' => $this->value($input, $output, 'admin-phone', '初始管理员手机号', '13900001111'),
            'nickname' => $this->value($input, $output, 'admin-nickname', '初始管理员姓名', '系统管理员'),
            'password' => $password,
        ];
    }

    private function value(InputInterface $input, OutputInterface $output, string $option, string $label, string $default): string
    {
        $value = $this->stringOption($input, $option);
        if ($value !== '') {
            return $value;
        }

        return $this->ask($input, $output, $label, $default);
    }

    private function passwordValue(InputInterface $input, OutputInterface $output): string
    {
        $value = getenv('SAND_INSTALL_DB_PASSWORD');
        if (is_string($value)) {
            self::assertUsablePassword($value, 'SAND_INSTALL_DB_PASSWORD');

            return $value;
        }
        if (!$input->isInteractive()) {
            throw new \RuntimeException('非交互安装缺少 SAND_INSTALL_DB_PASSWORD；密码只能经环境变量隐藏传入');
        }

        return $this->hiddenAnswer($input, $output, '数据库密码（输入时不显示，不能为空）: ');
    }

    private function hiddenAnswer(InputInterface $input, OutputInterface $output, string $label): string
    {
        $helper = $this->getHelper('question');
        if (!$helper instanceof QuestionHelper) {
            throw new \RuntimeException('问题交互助手不可用');
        }
        $question = new Question($label);
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $question->setTrimmable(false);
        $question->setMaxAttempts(3);
        $question->setValidator(static function (mixed $answer): string {
            if ($answer === null) {
                $answer = '';
            }
            if (!is_string($answer)) {
                throw new \RuntimeException('密码输入不可用');
            }
            $answer = self::removeTerminalLineEnding($answer);
            self::assertUsablePassword($answer, '密码');

            return $answer;
        });
        $answer = $helper->ask($input, $output, $question);
        if (!is_string($answer)) {
            throw new \RuntimeException('密码输入不可用');
        }

        return $answer;
    }

    /**
     * 既有部署常只写 DB_URL；口令校验、脱敏、迁移环境都用同一份归一化结果。
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function effectiveDatabaseEnv(#[\SensitiveParameter] array $values): array
    {
        return InstallEnvironment::databaseValues($values);
    }

    /**
     * 补齐缺省值前按后端同一规则比对 DB_URL 与分项，避免装进后端拒绝连接的目标。
     *
     * @param array<string, string> $values
     */
    private static function assertUrlConsistent(#[\SensitiveParameter] array $values): void
    {
        $url = trim($values['DB_URL'] ?? '');
        if ($url === '') {
            return;
        }
        DatabaseConfig::normalize([
            'url' => $url,
            'driver' => $values['DB_TYPE'] ?? '',
            'host' => $values['DB_HOST'] ?? '',
            'port' => $values['DB_PORT'] ?? '',
            'database' => $values['DB_NAME'] ?? '',
            'username' => $values['DB_USER'] ?? '',
            'password' => $values['DB_PASSWORD'] ?? '',
        ]);
    }

    private static function removeTerminalLineEnding(string $answer): string
    {
        if (str_ends_with($answer, "\r\n")) {
            return substr($answer, 0, -2);
        }
        if (str_ends_with($answer, "\n")) {
            return substr($answer, 0, -1);
        }

        return $answer;
    }

    private static function redactSecret(string $message, #[\SensitiveParameter] string $secret): string
    {
        return $secret === '' ? $message : str_replace($secret, '[redacted]', $message);
    }

    /** 只校验、不裁剪：口令首尾空白也是口令内容，改动它会造成数据库初始化与应用连接不一致。 */
    private static function assertUsablePassword(#[\SensitiveParameter] string $password, string $label): void
    {
        $unicodeWhitespaceOnly = preg_match('/\A\s*\z/u', $password) === 1;
        $asciiWhitespaceOnly = preg_match('/\A[\x00-\x20]+\z/', $password) === 1;
        if ($password === '' || $unicodeWhitespaceOnly || $asciiWhitespaceOnly) {
            throw new \RuntimeException($label . ' 不能为空或纯空白；不会自动裁剪口令');
        }
    }

    private function ask(InputInterface $input, OutputInterface $output, string $label, string $default): string
    {
        if (!$input->isInteractive()) {
            return $default;
        }
        $helper = $this->getHelper('question');
        if (!$helper instanceof QuestionHelper) {
            throw new \RuntimeException('问题交互助手不可用');
        }
        $answer = $helper->ask($input, $output, new Question($label . ' [' . $default . ']: ', $default));

        return is_string($answer) && trim($answer) !== '' ? trim($answer) : $default;
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? trim($value) : '';
    }
}
