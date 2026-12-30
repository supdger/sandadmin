<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App\Command;

use plugin\sandadmin\app\command\InstallEnvironment;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;

final class InstallEnvironmentTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/sand-env-' . bin2hex(random_bytes(6)) . '.env';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testParseEnvFileReadsQuotedValuesAndComments(): void
    {
        file_put_contents($this->file, "# comment\nDB_HOST = \"local\\\"host\" # tail\nDB_PASSWORD='a b'\nexport DB_PORT=5432\n");

        self::assertSame(
            ['DB_HOST' => 'local"host', 'DB_PASSWORD' => 'a b', 'DB_PORT' => '5432'],
            InstallEnvironment::parseEnvFile($this->file),
        );
    }

    public function testParseEnvFileMatchesDotenvUnquotedCommentCutoff(): void
    {
        file_put_contents($this->file, "DB_PASSWORD=abc#def\nDB_HOST=host # tail\n");

        self::assertSame(
            ['DB_PASSWORD' => 'abc', 'DB_HOST' => 'host'],
            InstallEnvironment::parseEnvFile($this->file),
        );
    }

    public function testDefaultEnvPassesOwnKeyChecks(): void
    {
        $env = InstallEnvironment::defaultEnv([
            'DB_TYPE' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'secret',
        ]);

        self::assertSame('8791', $env['SANDADMIN_SERVER_PORT']);
        self::assertSame('mysql', $env['DB_TYPE']);
        self::assertSame('1', $env['SANDADMIN_INSTANCES']);
        self::assertSame('standalone', $env['SAND_IDGEN_ALLOCATION_MODE']);
        self::assertArrayNotHasKey('DB_CONNECT_TIMEOUT', $env);
        self::assertArrayNotHasKey('SAND_RATE_LIMIT_DRIVER', $env);
        self::assertSame([], InstallEnvironment::envProblems($env));
        self::assertStringContainsString('DB_PASSWORD="secret"', InstallEnvironment::renderEnv($env));
    }

    public function testEnvExampleOnlyExposesDeploymentVaryingKeys(): void
    {
        $example = file_get_contents(dirname(__DIR__, 6) . '/.env.example');
        self::assertIsString($example);
        preg_match_all('/^([A-Z][A-Z0-9_]*)\s*=/m', $example, $matches);

        self::assertSame([
            'APP_ENV',
            'APP_DEBUG',
            'DB_TYPE',
            'DB_HOST',
            'DB_PORT',
            'DB_NAME',
            'DB_USER',
            'DB_PASSWORD',
            'CACHE_MODE',
            'REDIS_HOST',
            'REDIS_PORT',
            'REDIS_PASSWORD',
            'SANDADMIN_SERVER_PORT',
            'SAND_SITE_ORIGIN',
            'DB_CURSOR_HMAC_KEY',
            'SAND_CRYPTO_KEY',
        ], $matches[1]);
    }

    public function testFillMissingSecretsGeneratesValidKeysOnce(): void
    {
        $filled = InstallEnvironment::fillMissingSecrets([
            'DB_CURSOR_HMAC_KEY' => '',
            'SAND_CRYPTO_KEY' => ' ',
        ]);

        $cursor = base64_decode($filled['DB_CURSOR_HMAC_KEY'], true);
        self::assertIsString($cursor);
        self::assertSame(32, strlen($cursor));
        self::assertStringStartsWith('v1=', $filled['SAND_CRYPTO_KEY']);
        $crypto = base64_decode(substr($filled['SAND_CRYPTO_KEY'], 3), true);
        self::assertIsString($crypto);
        self::assertSame(32, strlen($crypto));
        self::assertSame($filled, InstallEnvironment::fillMissingSecrets($filled));
    }

    public function testFillMissingSecretsNeverOverwritesExistingValues(): void
    {
        $existing = [
            'DB_CURSOR_HMAC_KEY' => 'operator-value',
            'SAND_CRYPTO_KEY' => 'bad-but-present',
        ];

        self::assertSame($existing, InstallEnvironment::fillMissingSecrets($existing));
    }

    public function testWriteSecretValuesPreservesUnrelatedLinesAndPermissions(): void
    {
        file_put_contents(
            $this->file,
            "# keep\nSAND_SITE_ORIGIN=https://\${PUBLIC_HOST}\nDB_CURSOR_HMAC_KEY = # fill me\nCUSTOM=\"(echo keep)\"\nSAND_CRYPTO_KEY=\n",
        );
        chmod($this->file, 0640);
        $cursor = base64_encode(random_bytes(32));
        $crypto = 'v1=' . base64_encode(random_bytes(32));

        InstallEnvironment::writeSecretValues($this->file, [
            'DB_CURSOR_HMAC_KEY' => $cursor,
            'SAND_CRYPTO_KEY' => $crypto,
        ]);

        $written = file_get_contents($this->file);
        self::assertIsString($written);
        self::assertStringContainsString("# keep\nSAND_SITE_ORIGIN=https://\${PUBLIC_HOST}\n", $written);
        self::assertStringContainsString("CUSTOM=\"(echo keep)\"\n", $written);
        self::assertStringNotContainsString('DB_CURSOR_HMAC_KEY = # fill me', $written);
        self::assertSame(0640, fileperms($this->file) & 0777);
        $parsed = InstallEnvironment::parseEnvFile($this->file);
        self::assertSame($cursor, $parsed['DB_CURSOR_HMAC_KEY']);
        self::assertSame($crypto, $parsed['SAND_CRYPTO_KEY']);
    }

    public function testWriteSecretValuesAppendsMissingKeyWithoutTouchingExistingLine(): void
    {
        file_put_contents($this->file, "DB_CURSOR_HMAC_KEY=existing-value\n# tail");
        $crypto = 'v1=' . base64_encode(random_bytes(32));

        InstallEnvironment::writeSecretValues($this->file, ['SAND_CRYPTO_KEY' => $crypto]);

        $written = file_get_contents($this->file);
        self::assertIsString($written);
        self::assertStringContainsString("DB_CURSOR_HMAC_KEY=existing-value\n# tail\n", $written);
        self::assertStringContainsString('SAND_CRYPTO_KEY="' . $crypto . '"', $written);
    }

    public function testWriteSecretValuesDropsOtherReadButKeepsGroupRead(): void
    {
        file_put_contents($this->file, "SAND_CRYPTO_KEY=\n");
        chmod($this->file, 0644);

        InstallEnvironment::writeSecretValues($this->file, ['SAND_CRYPTO_KEY' => 'v1=' . base64_encode(random_bytes(32))]);

        self::assertSame(0640, fileperms($this->file) & 0777);
    }

    public function testEnvProblemsCatchMissingAndBadKeys(): void
    {
        $problems = InstallEnvironment::envProblems([
            'DB_TYPE' => 'sqlite',
            'DB_PORT' => '0',
            'SAND_CRYPTO_KEY' => 'bad',
        ]);

        self::assertContains('DB_TYPE 只支持 pgsql 或 mysql', $problems);
        self::assertContains('DB_PORT 不是合法端口', $problems);
        self::assertContains('SAND_CRYPTO_KEY 必须使用 v1= 前缀', $problems);
        self::assertContains('缺少 DB_HOST', $problems);
        self::assertContains('缺少 SAND_IDGEN_ALLOCATION_MODE', $problems);
    }

    public function testEnvProblemsEnforceConsistentIdgenRules(): void
    {
        $base = InstallEnvironment::defaultEnv([
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'secret',
        ]);

        $prodStandalone = $base;
        $prodStandalone['APP_ENV'] = 'production';
        self::assertContains(
            '生产环境禁止使用 SAND_IDGEN_ALLOCATION_MODE=standalone，请改配 fixed 或 lease 并接入独立见证',
            InstallEnvironment::envProblems($prodStandalone),
        );

        $multiInstance = $base;
        $multiInstance['SANDADMIN_INSTANCES'] = '2';
        self::assertContains(
            'SAND_IDGEN_ALLOCATION_MODE=standalone 要求 SANDADMIN_INSTANCES=1',
            InstallEnvironment::envProblems($multiInstance),
        );

        $mixed = $base;
        $mixed['SAND_IDGEN_DOMAIN_KEY'] = 'cluster-a';
        self::assertContains(
            'SAND_IDGEN_ALLOCATION_MODE=standalone 禁止混配 SAND_IDGEN_DOMAIN_KEY',
            InstallEnvironment::envProblems($mixed),
        );

        $fixedIncomplete = $base;
        $fixedIncomplete['SAND_IDGEN_ALLOCATION_MODE'] = 'fixed';
        self::assertContains('fixed 发号模式缺少 SAND_IDGEN_NODE_ID', InstallEnvironment::envProblems($fixedIncomplete));
    }

    public function testDatabaseUrlEscapesCredentials(): void
    {
        $url = InstallEnvironment::databaseUrl([
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sand@example',
            'DB_PASSWORD' => 'p@ss/w ord',
        ]);

        self::assertSame('pgsql://sand%40example:p%40ss%2Fw%20ord@127.0.0.1:5432/sandadmin?sslmode=disable&gssencmode=disable', $url);
    }

    public function testDatabaseUrlCarriesPgsqlTlsSettings(): void
    {
        $ca = sys_get_temp_dir() . '/sand-ca-' . bin2hex(random_bytes(4)) . '.pem';
        file_put_contents($ca, 'test-ca');
        try {
            $url = InstallEnvironment::databaseUrl([
                'APP_ENV' => 'production',
                'DB_TYPE' => 'pgsql',
                'DB_HOST' => 'db.example.com',
                'DB_PORT' => '5432',
                'DB_NAME' => 'sandadmin',
                'DB_USER' => 'sandadmin',
                'DB_PASSWORD' => 'secret',
                'DB_TLS_MODE' => 'verify-full',
                'DB_TLS_CA' => $ca,
            ]);

            self::assertStringContainsString('sslmode=verify-full', $url);
            self::assertSame($ca, DatabaseUrlParser::parse($url)['sslrootcert'] ?? null);
        } finally {
            unlink($ca);
        }
    }

    public function testDatabaseUrlCarriesMysqlTlsSettingsInAcceptedQueryKeys(): void
    {
        $ca = sys_get_temp_dir() . '/sand+mysql+ca-' . bin2hex(random_bytes(4)) . '.pem';
        file_put_contents($ca, 'test-ca');
        try {
            $url = InstallEnvironment::databaseUrl([
                'APP_ENV' => 'production',
                'DB_TYPE' => 'mysql',
                'DB_HOST' => 'db.example.com',
                'DB_PORT' => '3306',
                'DB_NAME' => 'sandadmin',
                'DB_USER' => 'sandadmin',
                'DB_PASSWORD' => 'secret',
                'DB_TLS_MODE' => 'verify-full',
                'DB_TLS_CA' => $ca,
            ]);

            self::assertStringContainsString('ssl_verify_server_cert=1', $url);
            self::assertSame($ca, DatabaseUrlParser::parse($url)['ssl_ca'] ?? null);
            self::assertStringNotContainsString('driverOptions', $url);
        } finally {
            unlink($ca);
        }
    }

    public function testDbalConnectionCarriesMysqlTlsPdoOptions(): void
    {
        if (!class_exists(\Pdo\Mysql::class)) {
            self::markTestSkipped('需要 PHP 8.4 pdo_mysql 驱动类');
        }
        $ca = tempnam(sys_get_temp_dir(), 'sand-mysql-ca-');
        if (!is_string($ca)) {
            self::fail('无法创建临时 CA 文件');
        }
        file_put_contents($ca, 'test-ca');
        try {
            $connection = InstallEnvironment::connectDbal([
                'APP_ENV' => 'production',
                'DB_TYPE' => 'mysql',
                'DB_HOST' => 'db.example.com',
                'DB_PORT' => '3306',
                'DB_NAME' => 'sandadmin',
                'DB_USER' => 'sandadmin',
                'DB_PASSWORD' => 'secret',
                'DB_TLS_MODE' => 'verify-full',
                'DB_TLS_CA' => $ca,
            ]);
            $driverOptions = $connection->getParams()['driverOptions'] ?? null;

            self::assertIsArray($driverOptions);
            self::assertSame($ca, $driverOptions[\Pdo\Mysql::ATTR_SSL_CA] ?? null);
            self::assertTrue($driverOptions[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? false);
        } finally {
            unlink($ca);
        }
    }

    public function testRenderEnvKeepsLiteralDotenvSubstitutionText(): void
    {
        $rendered = InstallEnvironment::renderEnv(['DB_PASSWORD' => 'pre${APP_ENV}-x']);

        self::assertStringContainsString('DB_PASSWORD="pre\\${APP_ENV}-x"', $rendered);
        file_put_contents($this->file, $rendered);
        self::assertSame('pre${APP_ENV}-x', InstallEnvironment::parseEnvFile($this->file)['DB_PASSWORD']);
    }

    public function testGeneratedPasswordMeetsInstallerRule(): void
    {
        $password = InstallEnvironment::generatePassword();

        self::assertGreaterThanOrEqual(12, strlen($password));
        self::assertMatchesRegularExpression('/[A-Za-z]/', $password);
        self::assertMatchesRegularExpression('/[0-9]/', $password);
    }

    public function testReconfigureEnvPreservesExistingSecretsAndDeploymentKeys(): void
    {
        $crypto = 'v2=' . base64_encode(str_repeat('c', 32));
        $hmac = base64_encode(str_repeat('h', 32));
        file_put_contents($this->file, implode("\n", [
            'APP_ENV=staging',
            'SANDADMIN_SERVER_PORT=9876',
            'SAND_SITE_ORIGIN=https://admin.example.com',
            'REDIS_HOST=10.1.2.3',
            'SAND_CRYPTO_KEY="' . $crypto . '"',
            'DB_CURSOR_HMAC_KEY="' . $hmac . '"',
            'SAND_CRYPTO_PREVIOUS_KEYS="v1=' . base64_encode(str_repeat('o', 32)) . '"',
            'DB_HOST=127.0.0.1',
            'DB_NAME=old_db',
        ]) . "\n");

        $env = InstallEnvironment::reconfigureEnv($this->file, [
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '10.0.0.5',
            'DB_PORT' => '5432',
            'DB_NAME' => 'new_db',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'new-secret',
        ]);

        self::assertSame($crypto, $env['SAND_CRYPTO_KEY'] ?? null);
        self::assertSame($hmac, $env['DB_CURSOR_HMAC_KEY'] ?? null);
        self::assertSame('staging', $env['APP_ENV'] ?? null);
        self::assertSame('9876', $env['SANDADMIN_SERVER_PORT'] ?? null);
        self::assertSame('https://admin.example.com', $env['SAND_SITE_ORIGIN'] ?? null);
        self::assertSame('10.1.2.3', $env['REDIS_HOST'] ?? null);
        self::assertArrayHasKey('SAND_CRYPTO_PREVIOUS_KEYS', $env);
        self::assertSame('10.0.0.5', $env['DB_HOST'] ?? null);
        self::assertSame('new_db', $env['DB_NAME'] ?? null);
    }

    public function testReconfigureEnvExpandsDotenvSecretReferencesWithoutRotating(): void
    {
        $crypto = 'v1=' . base64_encode(str_repeat('d', 32));
        $hmac = base64_encode(str_repeat('m', 32));
        file_put_contents($this->file, implode("\n", [
            'LOCAL_CRYPTO_KEY="' . $crypto . '"',
            'LOCAL_HMAC_KEY="' . $hmac . '"',
            'SAND_CRYPTO_KEY=${LOCAL_CRYPTO_KEY}',
            'DB_CURSOR_HMAC_KEY="${LOCAL_HMAC_KEY}"',
            'DB_HOST=127.0.0.1',
        ]) . "\n");

        $env = InstallEnvironment::reconfigureEnv($this->file, [
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '10.0.0.9',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'secret',
        ]);

        self::assertSame($crypto, $env['SAND_CRYPTO_KEY'] ?? null);
        self::assertSame($hmac, $env['DB_CURSOR_HMAC_KEY'] ?? null);
        self::assertSame('10.0.0.9', $env['DB_HOST'] ?? null);
    }

    public function testReconfigureEnvAbortsWhenDotenvSecretReferenceExpandsEmpty(): void
    {
        foreach (['SAND_CRYPTO_KEY', 'DB_CURSOR_HMAC_KEY'] as $secretKey) {
            file_put_contents($this->file, implode("\n", [
                'LOCAL_KEY=""',
                $secretKey . '=${LOCAL_KEY}',
                'DB_HOST=127.0.0.1',
            ]) . "\n");

            try {
                InstallEnvironment::reconfigureEnv($this->file, ['DB_HOST' => '10.0.0.9']);
                self::fail($secretKey . ' 引用展开为空必须中止重配置，不得静默换钥');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString($secretKey, $error->getMessage());
            }
        }
    }

    public function testReconfigureEnvAbortsOnUndefinedOrSingleQuotedSecretReference(): void
    {
        $crypto = 'v1=' . base64_encode(str_repeat('e', 32));
        file_put_contents($this->file, implode("\n", [
            'SAND_CRYPTO_KEY=${MISSING_LOCAL_KEY}',
            'DB_HOST=127.0.0.1',
        ]) . "\n");

        try {
            InstallEnvironment::reconfigureEnv($this->file, ['DB_HOST' => '10.0.0.9']);
            self::fail('未定义变量引用必须中止重配置，不得静默换钥');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SAND_CRYPTO_KEY', $error->getMessage());
        }

        // 单引号在 Dotenv 语义下不展开变量，属于无效密钥，同样必须中止而不能静默换钥。
        file_put_contents($this->file, implode("\n", [
            'LOCAL_CRYPTO_KEY="' . $crypto . '"',
            "SAND_CRYPTO_KEY='\${LOCAL_CRYPTO_KEY}'",
            'DB_HOST=127.0.0.1',
        ]) . "\n");

        try {
            InstallEnvironment::reconfigureEnv($this->file, ['DB_HOST' => '10.0.0.9']);
            self::fail('单引号字面量引用在 Dotenv 下不会展开，必须中止重配置');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SAND_CRYPTO_KEY', $error->getMessage());
        }
    }
}
