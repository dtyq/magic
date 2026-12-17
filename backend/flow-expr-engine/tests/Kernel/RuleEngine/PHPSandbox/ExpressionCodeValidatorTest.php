<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\FlowExprEngine\Test\Kernel\RuleEngine\PHPSandbox;

use Dtyq\FlowExprEngine\Builder\ExpressionBuilder;
use Dtyq\FlowExprEngine\Exception\FlowExprEngineException;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\ExpressionCodeValidator;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\PHPCodeExecutor\PHPExecutor;
use Dtyq\FlowExprEngine\Structure\CodeRunner;
use Dtyq\FlowExprEngine\Test\BaseTestCase;
use stdClass;

/**
 * 通过真实规则引擎与未修改的沙箱验证表达式边界。
 * @group security
 * @internal
 * @coversNothing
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
        self::assertSame(['x'], CodeRunner::execute('array_values(array_filter(["", "x"], null))'));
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
        CodeRunner::execute('$data["value"]', ['value' => new stdClass()]);
    }

    /** 按漏洞输入结构构建表达式，证明类回调在执行前被拒绝。 */
    public function testExpressionBuilderRejectsClassCallbackBeforeExecution(): void
    {
        ExpressionCallbackProbe::$calls = 0;
        $expression = (new ExpressionBuilder())->build([
            [
                'type' => 'input',
                'value_type' => 'expression',
                'value' => 'array_map(["Dtyq\\\FlowExprEngine\\\Test\\\Kernel\\\RuleEngine\\\PHPSandbox\\\ExpressionCallbackProbe", "mark"], [1])',
            ],
        ]);
        try {
            $expression->getResult();
            self::fail('类回调未被拒绝');
        } catch (FlowExprEngineException $exception) {
            self::assertSame(0, ExpressionCallbackProbe::$calls);
        }
    }

    /** 代码节点中无法在执行前证明安全的调用形式，校验与执行两条路径均应拒绝且不触达宿主方法。
     * @dataProvider unsafeScripts
     */
    public function testRejectsUnsafeScripts(string $code): void
    {
        ExpressionCallbackProbe::$calls = 0;
        try {
            (new ExpressionCodeValidator())->validateScript($code);
            self::fail('代码未被校验拒绝');
        } catch (FlowExprEngineException) {
        }
        try {
            PHPExecutor::execute($code, ['value' => 1]);
            self::fail('代码执行未被拒绝');
        } catch (FlowExprEngineException) {
            self::assertSame(0, ExpressionCallbackProbe::$calls);
        }
    }

    /** 提供只指向合成探针、不读写文件也不执行命令的拒绝样例。 */
    public static function unsafeScripts(): array
    {
        $probe = '\\' . ExpressionCallbackProbe::class;
        $callback = "['" . $probe . "', 'mark']";
        return [
            'array_map 数组回调' => ['return array_map(' . $callback . ', [1]);'],
            'array_filter 数组回调' => ['return array_filter([1], ' . $callback . ');'],
            'array_reduce 数组回调' => ['return array_reduce([1], ' . $callback . ', 0);'],
            'array_walk 数组回调' => ['$a = [1]; array_walk($a, ' . $callback . '); return $a;'],
            'array_walk_recursive 数组回调' => ['$a = [[1]]; array_walk_recursive($a, ' . $callback . '); return $a;'],
            '完全限定函数名' => ['return \array_map(' . $callback . ', [1]);'],
            '静态方法字符串回调' => ["return array_map('" . $probe . "::mark', [1]);"],
            '变量中转数组回调' => ['$cb = ' . $callback . '; return array_map($cb, [1]);'],
            '变量中转箭头函数' => ['$cb = fn ($x) => $x; return array_map($cb, [1]);'],
            '数据字段回调' => ['return array_map($value, [1]);'],
            '未注册函数名回调' => ['return array_map("phpversion", [1]);'],
            '高阶函数嵌套' => ['return array_map("array_map", [' . $callback . '], [[1]]);'],
            '变量函数名' => ['$f = "array_map"; return $f(' . $callback . ', [1]);'],
            '变量调用' => ['$f = "strlen"; return $f("a");'],
            '表达式调用' => ['return ("array_map")(' . $callback . ', [1]);'],
            '一等可调用函数' => ['$f = array_map(...); return 1;'],
            '一等可调用作回调' => ['return array_map(array_map(...), [' . $callback . '], [[1]]);'],
            '一等可调用静态方法' => ['$f = ' . $probe . '::mark(...); return 1;'],
            '展开参数' => ['$args = [' . $callback . ', [1]]; return array_map(...$args);'],
            '命名参数' => ['return array_map(array: [1], callback: ' . $callback . ');'],
            '箭头函数内的数组回调' => ['$g = fn () => array_map(' . $callback . ', [1]); return 1;'],
            '带开始标签' => ['<?php return array_map(' . $callback . ', [1]);'],
        ];
    }

    /** 保留代码节点的语句、字面量回调与按引用修改数组。
     * @dataProvider safeScripts
     */
    public function testPreservesNormalScriptCapabilities(string $code, mixed $expected): void
    {
        (new ExpressionCodeValidator())->validateScript($code);
        self::assertSame($expected, PHPExecutor::execute($code)->getResult());
    }

    /** 提供不依赖外部系统的合法代码样例与期望结果。 */
    public static function safeScripts(): array
    {
        return [
            '函数名回调' => ['return array_map("strtoupper", ["a", "b"]);', ['A', 'B']],
            '箭头函数回调' => ['return array_map(fn ($x) => $x * 2, [1, 2]);', [2, 4]],
            'array_filter 默认回调' => ['return array_values(array_filter(["", "x"]));', ['x']],
            'array_map 空回调' => ['return array_map(null, ["x"], ["y"]);', [['x', 'y']]],
            'array_reduce 箭头函数回调' => ['return array_reduce([1, 2, 3], fn ($carry, $item) => $carry + $item, 0);', 6],
            'array_walk 函数名回调' => ['$a = [" a "]; array_walk($a, "trim"); return $a;', [' a ']],
            '语句与赋值' => ['$sum = 0; foreach ([1, 2, 3] as $i) { if ($i > 1) { $sum += $i; } } return $sum;', 5],
            '数据数组' => ['return ["DateTime", "createFromFormat"];', ['DateTime', 'createFromFormat']],
        ];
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
