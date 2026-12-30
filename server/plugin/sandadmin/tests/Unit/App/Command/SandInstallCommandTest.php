<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App\Command;

use PHPUnit\Framework\TestCase;
use plugin\sandadmin\app\command\SandInstallCommand;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Setup\SetupEnvironment;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/** 首装口令边界：纯空白拒收，合法口令逐字节透传，输出绝不回显口令。 */
final class SandInstallCommandTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnv = [];

    private bool $originalQuestionStty = true;

    protected function setUp(): void
    {
        foreach (['SAND_INSTALL_ADMIN_PASSWORD', 'SAND_INSTALL_DB_PASSWORD'] as $key) {
            $this->originalEnv[$key] = getenv($key);
            putenv($key);
        }
        $questionStty = new \ReflectionProperty(QuestionHelper::class, 'stty');
        $this->originalQuestionStty = (bool) $questionStty->getValue();
        $questionStty->setValue(null, false);
    }

    protected function tearDown(): void
    {
        $questionStty = new \ReflectionProperty(QuestionHelper::class, 'stty');
        $questionStty->setValue(null, $this->originalQuestionStty);
        foreach ($this->originalEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }

    public function testAdminPasswordIsPassedThroughByteForByteWithoutTrimming(): void
    {
        $password = "  Aa1 密码 with spaces  ";
        putenv('SAND_INSTALL_ADMIN_PASSWORD=' . $password);

        $answers = $this->invokePrivate('adminAnswers', [$this->input(), new NullOutput()]);

        self::assertIsArray($answers);
        self::assertSame($password, $answers['password'] ?? null);
    }

    public function testDatabasePasswordIsPassedThroughByteForByteWithoutTrimming(): void
    {
        $password = "  db/pass with spaces\t";
        putenv('SAND_INSTALL_DB_PASSWORD=' . $password);

        $value = $this->invokePrivate('passwordValue', [$this->input(), new NullOutput()]);

        self::assertSame($password, $value);
    }

    public function testInteractiveHiddenPasswordKeepsSurroundingSpaces(): void
    {
        $password = '  ValidPassword42  ';

        $answer = $this->invokePrivate('hiddenAnswer', [
            $this->interactiveInput($password . "\n"),
            new NullOutput(),
            '密码: ',
        ]);

        self::assertSame($password, $answer);
    }

    public function testInteractiveHiddenPasswordRejectsEmptyInput(): void
    {
        try {
            $this->invokePrivate('hiddenAnswer', [
                $this->interactiveInput("\n\n\n"),
                new NullOutput(),
                '密码: ',
            ]);
            self::fail('空密码必须拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('不能为空或纯空白', $error->getMessage());
        }
    }

    public function testEffectiveDatabaseEnvUsesPasswordFromDatabaseUrl(): void
    {
        $method = new \ReflectionMethod(SandInstallCommand::class, 'effectiveDatabaseEnv');
        $values = $method->invoke(null, [
            'DB_URL' => 'pgsql://dbuser:urlpass@db.example:5544/appdb',
        ]);

        self::assertIsArray($values);
        self::assertSame('urlpass', $values['DB_PASSWORD'] ?? null);
    }

    public function testInstallerNormalizesDatabaseUrlBeforePasswordCheck(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/app/command/SandInstallCommand.php');
        self::assertIsString($source);
        self::assertStringContainsString('$env = self::effectiveDatabaseEnv($env);', $source);
    }

    public function testDatabasePasswordRoundTripsThroughMigrationAndDbalUrlsByteForByte(): void
    {
        $password = "  db/pass %2F+ x\t";
        $values = [
            'APP_ENV' => 'local',
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => $password,
            'DB_TLS_MODE' => 'disable',
        ];

        $params = DatabaseUrlParser::parse(SetupEnvironment::databaseUrl($values));

        self::assertSame($password, $params['password'] ?? null);
    }

    public function testWhitespaceOnlyAdminPasswordIsRejected(): void
    {
        putenv('SAND_INSTALL_ADMIN_PASSWORD=' . " \t\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('不能为空或纯空白');
        $this->invokePrivate('adminAnswers', [$this->input(), new NullOutput()]);
    }

    public function testWhitespaceOnlyDatabasePasswordIsRejected(): void
    {
        putenv('SAND_INSTALL_DB_PASSWORD=' . " \t\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('不能为空或纯空白');
        $this->invokePrivate('passwordValue', [$this->input(), new NullOutput()]);
    }

    public function testMissingPasswordsAreRejectedInNonInteractiveInstall(): void
    {
        try {
            $this->invokePrivate('adminAnswers', [$this->input(), new NullOutput()]);
            self::fail('缺少管理员密码必须拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SAND_INSTALL_ADMIN_PASSWORD', $error->getMessage());
        }
        try {
            $this->invokePrivate('passwordValue', [$this->input(), new NullOutput()]);
            self::fail('缺少数据库密码必须拒绝');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SAND_INSTALL_DB_PASSWORD', $error->getMessage());
        }
    }

    public function testInstallerOutputNeverPrintsInitialAdminPassword(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/app/command/SandInstallCommand.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('初始密码只显示', $source);
        self::assertDoesNotMatchRegularExpression(
            '/writeln\s*\([^;]*\$admin\[\'password\'\]/s',
            $source,
            '安装器输出不得拼接初始管理员口令',
        );
    }

    public function testSecretRedactionMasksExactPasswordInErrorText(): void
    {
        $method = new \ReflectionMethod(SandInstallCommand::class, 'redactSecret');

        self::assertSame(
            'database failed with [redacted] and [redacted]',
            $method->invoke(null, 'database failed with secret-value and secret-value', 'secret-value'),
        );
    }

    /** @param list<mixed> $arguments */
    private function invokePrivate(string $method, array $arguments): mixed
    {
        $reflection = new \ReflectionMethod(SandInstallCommand::class, $method);
        $command = new SandInstallCommand();
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        foreach ($arguments as $argument) {
            if ($argument instanceof ArrayInput) {
                $argument->bind($command->getDefinition());
            }
        }

        return $reflection->invoke($command, ...$arguments);
    }

    private function input(): ArrayInput
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);

        return $input;
    }

    private function interactiveInput(string $contents): ArrayInput
    {
        $stream = fopen('php://memory', 'r+');
        if (!is_resource($stream)) {
            self::fail('无法创建内存输入流');
        }
        fwrite($stream, $contents);
        rewind($stream);
        $input = new ArrayInput([]);
        $input->setStream($stream);
        $input->setInteractive(true);

        return $input;
    }
}
