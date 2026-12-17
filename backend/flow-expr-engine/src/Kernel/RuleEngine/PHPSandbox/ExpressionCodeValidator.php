<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox;

use Closure;
use Dtyq\FlowExprEngine\Exception\FlowExprEngineException;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\ExecutableCode\ExecutableCode;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionFunction;

/**
 * 在进入规则引擎前检查 Flow 用户代码，禁止通过回调和动态调用触达宿主类。
 * 表达式按单一表达式的语法允许列表检查；代码节点的完整代码只检查调用形式，其余语法仍由沙箱负责。
 */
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
        } catch (Error $error) {
            throw new FlowExprEngineException('Invalid expression syntax.', 0, $error);
        }
        if (count($statements ?? []) !== 1 || ! $statements[0] instanceof Node\Stmt\Return_) {
            throw new FlowExprEngineException('Only a single expression is allowed.');
        }
        $this->validateNode($statements[0]->expr, $this->getRegisteredMethods());
    }

    /**
     * 检查代码节点的完整 PHP 代码；所有执行代码节点的入口均须在进入规则引擎前调用。
     * 沙箱只按名称校验函数，无法约束交给原生高阶函数的回调，因此这里拒绝无法在执行前证明安全的调用形式。
     */
    public function validateScript(string $code): void
    {
        if (trim($code) === '') {
            return;
        }
        // 与沙箱的解析方式保持一致，确保检查的语法树就是沙箱将执行的代码。
        $source = str_starts_with($code, '<?') ? $code : '<?php ' . $code;
        try {
            $statements = $this->parser->parse($source);
        } catch (Error $error) {
            throw new FlowExprEngineException('Invalid code syntax.', 0, $error);
        }
        $methods = $this->getRegisteredMethods();
        foreach ($statements ?? [] as $statement) {
            $this->validateScriptNode($statement, $methods);
        }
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

    /**
     * 遍历代码节点的完整语法树，只约束调用形式；语句、变量、类与函数白名单仍由沙箱校验。
     * 已注册函数的回调与表达式共用同一套检查，未注册函数交由沙箱拒绝。
     */
    private function validateScriptNode(Node $node, array $methods): void
    {
        // 一等可调用语法会得到原生函数或方法的闭包，可再作为回调绕过检查。
        if ($node instanceof Node\Expr\CallLike && $node->isFirstClassCallable()) {
            throw new FlowExprEngineException('First-class callables are not allowed in code.');
        }
        // 展开和命名参数使回调位置无法在执行前确定。
        if ($node instanceof Node\Arg && ($node->byRef || $node->unpack || $node->name !== null)) {
            throw new FlowExprEngineException('Code arguments must be positional without references or unpacking.');
        }
        if ($node instanceof Node\Expr\FuncCall) {
            // 沙箱对变量函数名只校验名称是否在白名单，字符串形式的高阶函数可借此携带任意回调。
            if (! $node->name instanceof Node\Name) {
                throw new FlowExprEngineException('Dynamic function calls are not allowed in code.');
            }
            if (isset($methods[strtolower($node->name->toString())])) {
                $this->validateFunction($node, $methods, true);
            }
        }
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            if ($child instanceof Node) {
                $this->validateScriptNode($child, $methods);
            } elseif (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof Node) {
                        $this->validateScriptNode($item, $methods);
                    }
                }
            }
        }
    }

    /** 以小写函数名索引启动时注册的函数，检查期间只读。 */
    private function getRegisteredMethods(): array
    {
        $methods = [];
        foreach (ExecutableCode::getMethods() as $method) {
            $methods[strtolower($method->getCode())] = $method;
        }
        return $methods;
    }

    /**
     * 函数及回调必须来自已注册能力，回调只接受明确的函数名或空值。
     * 代码节点额外允许闭包与箭头函数字面量，其函数体仍由沙箱逐节点校验。
     */
    private function validateFunction(Node\Expr\FuncCall $call, array $methods, bool $script = false): void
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
            : ($function !== null ? new ReflectionFunction(Closure::fromCallable($function)) : null);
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
                        $this->validateCallback($item->value, $methods, $script);
                    }
                }
            }
            foreach ($callbacks as $index => $parameter) {
                if (($argument->name === null && $position === $index) || ($argument->name !== null && $argument->name->toString() === $parameter)) {
                    $this->validateCallback($argument->value, $methods, $script);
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

    /**
     * 阻止数组、对象和动态回调，字符串回调仍须属于表达式函数白名单。
     * 代码节点的闭包与箭头函数字面量在沙箱内定义，可作为回调。
     */
    private function validateCallback(Node $value, array $methods, bool $script = false): void
    {
        if ($value instanceof Node\Expr\ConstFetch && strtolower($value->name->toString()) === 'null') {
            return;
        }
        if ($script && ($value instanceof Node\Expr\Closure || $value instanceof Node\Expr\ArrowFunction)) {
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
            : ($function !== null ? new ReflectionFunction(Closure::fromCallable($function)) : null);
        foreach ($reflection?->getParameters() ?? [] as $parameter) {
            if (str_contains((string) $parameter->getType(), 'callable')) {
                throw new FlowExprEngineException('Nested callback dispatch is not allowed.');
            }
        }
    }
}
