<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\FlowExprEngine\Test\Kernel\RuleEngine\PHPSandbox;

use Dtyq\FlowExprEngine\Builder\ExpressionBuilder;
use Dtyq\FlowExprEngine\Exception\FlowExprEngineException;
use Dtyq\FlowExprEngine\Structure\CodeRunner;
use Dtyq\FlowExprEngine\Test\BaseTestCase;

/**
 * 通过真实规则引擎与未修改的沙箱验证表达式边界。
 * @group security
 */
class ExpressionCodeValidatorTest extends BaseTestCase
{
    /** 非表达式语法和非授权回调在检查及执行两条路径均应拒绝。
     * @dataProvider unsafeExpressions
     */
    public function testRejectsUnsafeExpressions(string $code): void
    {
        self::assertFalse(CodeRunner::getRuleEngineClient()->isEffective($code));
        $this->expectException(FlowExprEngineException::class);
        CodeRunner::execute($code);
    }

    /** 提供不读取文件、不执行命令、不访问外部系统的拒绝样例。 */
    public static function unsafeExpressions(): array
    {
        return [
            ['array_map(["DateTime", "createFromFormat"], ["Y-m-d"], ["2000-01-01"])'],
            ['array_map($data["callback"], [1])'],
            ['array_map("DateTime::createFromFormat", ["Y-m-d"], ["2000-01-01"])'],
            ['array_map("phpversion", [1])'],
            ['array_map("array_map", $data["callbacks"], $data["arrays"])'],
            ['unserialize($data["serialized"])'],
            ['unserialize($data["serialized"], ["allowed_classes" => false, $data["key"] => true])'],
            ['array_map(...$data["args"])'],
            ['array_map(array: [1], callback: "strtoupper")'],
            ['array_map(function ($x) { return $x; }, [1])'],
            ['($data["function"])([1])'],
            ['$data["object"]->method()'],
            ['$data["object"]?->value'],
            ['new DateTime()'],
            ['DateTime::createFromFormat("Y-m-d", "2000-01-01")'],
            ['1; return 2'],
            ['$other'],
        ];
    }

    /** 保留普通函数、字段、数据数组和合法函数回调。 */
    public function testPreservesNormalExpressionCapabilities(): void
    {
        self::assertSame(['A', 'B'], CodeRunner::execute('array_map("strtoupper", ["a", "b"])'));
        self::assertSame(["x"], CodeRunner::execute('array_values(array_filter(["", "x"], null))'));
        self::assertSame([['x', 'y']], CodeRunner::execute('array_map(null, ["x"], ["y"])'));
        self::assertTrue(CodeRunner::getRuleEngineClient()->isEffective('array_reduce([1, 2, 3], "max", 0)'));
        self::assertSame(['DateTime', 'createFromFormat'], CodeRunner::execute('["DateTime", "createFromFormat"]'));
        self::assertSame(7, CodeRunner::execute('$data["value"] * 2 + 1', ['value' => 3]));
        self::assertSame([1], CodeRunner::execute("unserialize('a:1:{i:0;i:1;}', ['allowed_classes' => false])"));
        self::assertSame(1, CodeRunner::execute('json_decode(\'{"a":1}\', true)["a"]'));
    }

    /** 只拒绝包含对象的宿主数据，标量和数组不受影响。 */
    public function testRejectsHostObjectsInExpressionData(): void
    {
        $this->expectException(FlowExprEngineException::class);
        CodeRunner::execute('$data["value"]', ['value' => new \stdClass()]);
    }

    /** 按漏洞输入结构构建表达式，证明类回调在执行前被拒绝。 */
    public function testExpressionBuilderRejectsClassCallbackBeforeExecution(): void
    {
        ExpressionCallbackProbe::$calls = 0;
        $expression = (new ExpressionBuilder())->build([
            [
                'type' => 'input',
                'value_type' => 'expression',
                'value' => 'array_map(["Dtyq\\\\FlowExprEngine\\\\Test\\\\Kernel\\\\RuleEngine\\\\PHPSandbox\\\\ExpressionCallbackProbe", "mark"], [1])',
            ],
        ]);
        try {
            $expression->getResult();
            self::fail('类回调未被拒绝');
        } catch (FlowExprEngineException $exception) {
            self::assertSame(0, ExpressionCallbackProbe::$calls);
        }
    }
}

/** 仅在本进程计数的合成回调，不包含真实数据或外部副作用。 */
class ExpressionCallbackProbe
{
    public static int $calls = 0;

    /** 记录是否发生未经授权的调用。 */
    public static function mark(mixed $value): mixed
    {
        ++self::$calls;
        return $value;
    }
}
