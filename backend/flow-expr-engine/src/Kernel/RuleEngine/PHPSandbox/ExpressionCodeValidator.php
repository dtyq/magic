<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox;

use Dtyq\FlowExprEngine\Exception\FlowExprEngineException;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\ExecutableCode\ExecutableCode;
use PhpParser\Node;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionFunction;

/** 将 Flow 表达式限制为数据计算，禁止通过 PHP 语法和回调触达宿主类。 */
class ExpressionCodeValidator
{
    private const TAIL_CALLBACKS = [
        'array_udiff_uassoc' => 2,
        'array_uintersect_uassoc' => 2,
        'array_udiff' => 1,
        'array_udiff_assoc' => 1,
        'array_diff_uassoc' => 1,
        'array_diff_ukey' => 1,
        'array_uintersect' => 1,
        'array_uintersect_assoc' => 1,
        'array_intersect_uassoc' => 1,
        'array_intersect_ukey' => 1,
    ];

    private Parser $parser;

    /** 复用现有沙箱依赖中的解析器，不引入新的执行器或依赖。 */
    public function __construct()
    {
        $this->parser = (new ParserFactory())->create(ParserFactory::PREFER_PHP7);
    }

    /** 检查完整表达式；检查和执行均须在进入规则引擎前调用。 */
    public function validate(string $code): void
    {
        if (trim($code) === '') {
            return;
        }
        try {
            $statements = $this->parser->parse('<?php return (' . $code . ');');
        } catch (\PhpParser\Error $error) {
            throw new FlowExprEngineException('Invalid expression syntax.', 0, $error);
        }
        if (count($statements ?? []) !== 1 || ! $statements[0] instanceof Node\Stmt\Return_) {
            throw new FlowExprEngineException('Only a single expression is allowed.');
        }
        $methods = [];
        foreach (ExecutableCode::getMethods() as $method) {
            $methods[strtolower($method->getCode())] = $method;
        }
        $this->validateNode($statements[0]->expr, $methods);
    }

    /** 数据只允许标量、空值和数组，避免字段运算触发对象魔术方法。 */
    public function validateData(mixed $value, int $depth = 0): void
    {
        if ($depth > 64) {
            throw new FlowExprEngineException('Expression data nesting is too deep.');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->validateData($item, $depth + 1);
            }
        } elseif ($value !== null && ! is_scalar($value)) {
            throw new FlowExprEngineException('Expression data must contain only scalar values and arrays.');
        }
    }

    /** 采用允许列表遍历原始 AST，不接触沙箱生成的内部调用。 */
    private function validateNode(?Node $node, array $methods): void
    {
        if ($node === null) {
            return;
        }
        $allowed = $node instanceof Node\Scalar\LNumber || $node instanceof Node\Scalar\DNumber
            || $node instanceof Node\Scalar\String_ || $node instanceof Node\Expr\Array_
            || $node instanceof Node\Expr\ArrayItem || $node instanceof Node\Expr\ArrayDimFetch
            || $node instanceof Node\Expr\BinaryOp || $node instanceof Node\Expr\UnaryMinus
            || $node instanceof Node\Expr\UnaryPlus || $node instanceof Node\Expr\BooleanNot
            || $node instanceof Node\Expr\BitwiseNot || $node instanceof Node\Expr\Ternary
            || $node instanceof Node\Expr\Isset_ || $node instanceof Node\Expr\Empty_
            || $node instanceof Node\Expr\ConstFetch || $node instanceof Node\Expr\Variable
            || $node instanceof Node\Expr\FuncCall || $node instanceof Node\Arg
            || $node instanceof Node\Name || $node instanceof Node\Identifier
            || ($node instanceof Node\Expr\Cast && ! $node instanceof Node\Expr\Cast\Object_);
        if (! $allowed) {
            throw new FlowExprEngineException('Unsupported expression syntax.');
        }
        if ($node instanceof Node\Expr\Variable && $node->name !== 'data') {
            throw new FlowExprEngineException('Only expression data variables are allowed.');
        }
        // 当前规则引擎会移除参数名，拒绝命名参数以免校验位置与实际调用位置不同。
        if ($node instanceof Node\Arg && ($node->byRef || $node->unpack || $node->name !== null)) {
            throw new FlowExprEngineException('Expression arguments must be positional without references or unpacking.');
        }
        if ($node instanceof Node\Expr\ArrayItem && ($node->byRef || $node->unpack)) {
            throw new FlowExprEngineException('Expression arrays cannot use references or unpacking.');
        }
        if ($node instanceof Node\Expr\FuncCall) {
            $this->validateFunction($node, $methods);
        }
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            if ($child instanceof Node) {
                $this->validateNode($child, $methods);
            } elseif (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->validateNode($item, $methods);
                    }
                }
            }
        }
    }

    /** 函数及回调必须来自已注册能力，回调只接受明确的函数名或空值。 */
    private function validateFunction(Node\Expr\FuncCall $call, array $methods): void
    {
        if (! $call->name instanceof Node\Name) {
            throw new FlowExprEngineException('Dynamic expression calls are not allowed.');
        }
        $name = strtolower($call->name->toString());
        if (! isset($methods[$name])) {
            throw new FlowExprEngineException('Expression function is not registered.');
        }
        $function = $methods[$name]->getFunction();
        $reflection = function_exists($name) ? new ReflectionFunction($name)
            : ($function !== null ? new ReflectionFunction(\Closure::fromCallable($function)) : null);
        $callbacks = [];
        foreach ($reflection?->getParameters() ?? [] as $position => $parameter) {
            if (str_contains((string) $parameter->getType(), 'callable')) {
                $callbacks[$position] = $parameter->getName();
            }
        }
        // 这些旧接口通过无类型的可变参数接收尾部比较函数，反射无法识别其角色。
        $tail = self::TAIL_CALLBACKS[$name] ?? 0;
        for ($index = max(0, count($call->args) - $tail); $index < count($call->args); ++$index) {
            $callbacks[$index] = '';
        }
        if ($name === 'unserialize') {
            $this->validateUnserialize($call);
        }
        foreach ($call->args as $position => $argument) {
            if (! $argument instanceof Node\Arg) {
                throw new FlowExprEngineException('First-class expression callables are not allowed.');
            }
            if ($name === 'preg_replace_callback_array' && ($position === 0 || $argument->name?->toString() === 'pattern')) {
                if (! $argument->value instanceof Node\Expr\Array_) {
                    throw new FlowExprEngineException('Callback maps must be explicit expression arrays.');
                }
                foreach ($argument->value->items as $item) {
                    if ($item !== null) {
                        $this->validateCallback($item->value, $methods);
                    }
                }
            }
            foreach ($callbacks as $index => $parameter) {
                if (($argument->name === null && $position === $index) || ($argument->name !== null && $argument->name->toString() === $parameter)) {
                    $this->validateCallback($argument->value, $methods);
                }
            }
        }
    }

    /** 反序列化仅允许数据，不允许借函数白名单恢复任意宿主类。 */
    private function validateUnserialize(Node\Expr\FuncCall $call): void
    {
        $options = $call->args[1]->value ?? null;
        $safe = false;
        foreach ($options instanceof Node\Expr\Array_ ? $options->items : [] as $item) {
            if (! $item?->key instanceof Node\Scalar\String_) {
                throw new FlowExprEngineException('Expression unserialize options must have explicit keys.');
            }
            if ($item->key->value === 'allowed_classes') {
                $safe = $item->value instanceof Node\Expr\ConstFetch && strtolower($item->value->name->toString()) === 'false';
            }
        }
        if (! $safe) {
            throw new FlowExprEngineException('Expression unserialize must explicitly disable classes.');
        }
    }

    /** 阻止数组、对象和动态回调，字符串回调仍须属于表达式函数白名单。 */
    private function validateCallback(Node $value, array $methods): void
    {
        if ($value instanceof Node\Expr\ConstFetch && strtolower($value->name->toString()) === 'null') {
            return;
        }
        if (! $value instanceof Node\Scalar\String_ || ! isset($methods[strtolower($value->value)])) {
            throw new FlowExprEngineException('Expression callbacks must name a registered function.');
        }
        $name = strtolower($value->value);
        if (isset(self::TAIL_CALLBACKS[$name]) || in_array($name, ['preg_replace_callback_array', 'unserialize'], true)) {
            throw new FlowExprEngineException('Nested callback dispatch is not allowed.');
        }
        $function = $methods[$name]->getFunction();
        $reflection = function_exists($name) ? new ReflectionFunction($name)
            : ($function !== null ? new ReflectionFunction(\Closure::fromCallable($function)) : null);
        foreach ($reflection?->getParameters() ?? [] as $parameter) {
            if (str_contains((string) $parameter->getType(), 'callable')) {
                throw new FlowExprEngineException('Nested callback dispatch is not allowed.');
            }
        }
    }
}
