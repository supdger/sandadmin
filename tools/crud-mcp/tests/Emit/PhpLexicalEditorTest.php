<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Emit;

use PHPUnit\Framework\TestCase;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Emit\PhpLexicalEditor;

final class PhpLexicalEditorTest extends TestCase
{
    private function source(): string
    {
        return <<<'PHP'
<?php
final class PostService
{
    public function index(): array
    {
        $user_count = 1;
        $method = 'POST';
        $path = '/data/notice';
        $permission = 'system:post:index';
        return ['user_count' => $user_count, 'method' => $method, 'path' => $path, 'permission' => $permission];
    }

    public function indexAgain(): int
    {
        return 1;
    }
}
PHP;
    }

    public function testExactIdentifierReplacementDoesNotTouchHttpPostOrPermissionText(): void
    {
        $output = new PhpLexicalEditor()->replaceOnce($this->source(), 'indexAgain', 'showAgain');

        self::assertStringContainsString('function showAgain()', $output);
        self::assertStringContainsString("'POST'", $output);
        self::assertStringContainsString("'system:post:index'", $output);
        self::assertStringContainsString('function index()', $output);
    }

    public function testLowercasePostDoesNotBlindlyHitLongerSymbolsOrStrings(): void
    {
        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('未找到');
        new PhpLexicalEditor()->replaceOnce($this->source(), 'post', 'article');
    }

    public function testNoticeDoesNotHitCrossNameNoticePath(): void
    {
        $this->expectException(CrudMcpException::class);
        $this->expectExceptionMessage('未找到');
        new PhpLexicalEditor()->replaceOnce($this->source(), 'notice', 'announcement');
    }

    public function testVariableReplacementKeepsUserCountAssociationIntact(): void
    {
        $editor = new PhpLexicalEditor();
        $output = $editor->replaceAt($this->source(), '$user_count', '$member_count', 1);
        $output = $editor->replaceOnce($output, '$user_count', '$member_count');

        self::assertStringContainsString('$member_count = 1;', $output);
        self::assertStringContainsString("'user_count' => \$member_count", $output);
        self::assertStringContainsString("'user_count'", $output);
        self::assertStringNotContainsString('$user_count', $output);
    }

    public function testRepeatedSymbolRequiresExplicitOccurrence(): void
    {
        $source = "<?php\nfunction alpha() {}\nalpha();\nalpha();\n";
        $editor = new PhpLexicalEditor();

        try {
            $editor->replaceOnce($source, 'alpha', 'beta');
            self::fail('重复符号必须被拒绝');
        } catch (CrudMcpException $error) {
            self::assertStringContainsString('出现多次', $error->getMessage());
        }

        $output = $editor->replaceAt($source, 'alpha', 'beta', 2);
        self::assertStringContainsString("function alpha() {}\nbeta();\nalpha();", $output);
    }

    public function testGuardInsideCommentDoesNotSuppressInsertion(): void
    {
        $source = <<<'PHP'
<?php
final class SystemController
{
    // function mcpServersIndex(array $query): array 只是注释
    public function postsIndex(): array
    {
        return [];
    }
}
PHP;
        $method = "
    public function mcpServersIndex(array \$query): array
    {
        return \$query;
    }
";
        $output = new PhpLexicalEditor()->insertIntoClass($source, 'SystemController', $method, 'function mcpServersIndex(');

        self::assertSame(1, substr_count($output, 'public function mcpServersIndex('));
    }

    public function testClassInsertionUsesTokenBoundaryAndKeepsManualBody(): void
    {
        $source = <<<'PHP'
<?php
final class SystemController
{
    public function postsIndex(): array
    {
        return ['method' => 'POST'];
    }
}
PHP;
        $method = "
    public function mcpServersIndex(array \$query): array
    {
        return \$query;
    }
";
        $output = new PhpLexicalEditor()->insertIntoClass($source, 'SystemController', $method, 'function mcpServersIndex(');

        self::assertStringContainsString('function mcpServersIndex(', $output);
        self::assertStringContainsString("return ['method' => 'POST'];", $output);
        self::assertLessThan(strpos($output, 'function mcpServersIndex('), strpos($output, 'function postsIndex('));
    }

}
