<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Plan;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlanSchemaTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed}>
     */
    public static function scalarDefaults(): array
    {
        return [
            'string' => ['safe'],
            'integer' => [0],
            'float' => [12.5],
            'boolean' => [false],
            'null' => [null],
        ];
    }

    #[DataProvider('scalarDefaults')]
    public function testScalarDefaultIsAccepted(mixed $default): void
    {
        self::assertTrue($this->validate($default)->isValid());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function nonScalarDefaults(): array
    {
        return [
            'array' => [['CURRENT_TIMESTAMP']],
            'object' => [['sql' => 'now()']],
        ];
    }

    #[DataProvider('nonScalarDefaults')]
    public function testNonScalarDefaultIsRejected(mixed $default): void
    {
        self::assertFalse($this->validate($default)->isValid());
    }

    private function validate(mixed $default): \Opis\JsonSchema\ValidationResult
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/schema/plan_crud.schema.json');
        self::assertIsString($raw);
        $schema = json_decode($raw);
        self::assertIsObject($schema);
        $input = [
            'input' => [
                'repo_root' => '/repo',
                'module' => 'system',
                'resource' => 'post',
                'fields' => [[
                    'name' => 'sort',
                    'type' => 'integer',
                    'nullable' => true,
                    'default' => $default,
                ]],
            ],
            'output' => ['ok' => true],
        ];
        $json = json_encode($input);
        self::assertIsString($json);
        $data = json_decode($json);
        self::assertIsObject($data);

        return new Validator()->validate($data, $schema);
    }
}
