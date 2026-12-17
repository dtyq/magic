<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace HyperfTest\Cases\Infrastructure\Core\PHPSandbox;

use App\Application\Flow\ExecuteManager\NodeRunner\Code\CodeExecutor\PHPExecutor;
use Dtyq\FlowExprEngine\ComponentContext;
use Dtyq\FlowExprEngine\Exception\FlowExprEngineException;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\ExecutableCode\ExecutableCode;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\PHPSandboxRuleEngineClient;
use Dtyq\FlowExprEngine\SdkInfo;
use Dtyq\FlowExprEngine\Structure\CodeRunner;
use Dtyq\RuleEngineCore\PhpScript\PlaceholderProvider;
use Dtyq\RuleEngineCore\PhpScript\PlaceholderProviderInterface;
use Dtyq\RuleEngineCore\PhpScript\Repository\DefaultExecutableCodeRepository;
use Dtyq\RuleEngineCore\PhpScript\Repository\DefaultRuleExecutionSetRepository;
use Dtyq\RuleEngineCore\PhpScript\Repository\ExecutableCodeRepositoryInterface;
use Dtyq\RuleEngineCore\PhpScript\Repository\RuleExecutionSetRepositoryInterface;
use Dtyq\SdkBase\SdkBase;
use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\TranslatorInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * 沙箱函数安全回归测试：不开放序列化函数，代码节点拒绝数组回调与动态调用。
 * 使用仓库实际配置注册函数，不启动应用、不访问数据库.
 * @internal
 */
class SandboxSerializeFunctionsTest extends TestCase
{
    private const string FORBIDDEN_PAYLOAD = 'a:0:{}';

    public static function setUpBeforeClass(): void
    {
        if (ComponentContext::hasSdkContainer()) {
            return;
        }
        $container = self::ruleEngineContainer();
        ApplicationContext::setContainer($container);
        $config = [
            'sdk_name' => SdkInfo::NAME,
            'exception_class' => FlowExprEngineException::class,
            'flow_expr_engine' => self::loadSandboxConfig(),
        ];
        ComponentContext::register(new SdkBase($container, $config));
        CodeRunner::register(new PHPSandboxRuleEngineClient());
    }

    public function testConfigShouldNotExposeSerializeFunctions(): void
    {
        $functions = self::configuredFunctionNames();

        $this->assertNotContains('serialize', $functions);
        $this->assertNotContains('unserialize', $functions);
        $this->assertContains('json_encode', $functions);
        $this->assertContains('json_decode', $functions);
    }

    public function testRegisteredMethodsShouldNotContainSerializeFunctions(): void
    {
        $methods = ExecutableCode::getMethods();

        $this->assertArrayNotHasKey('serialize', $methods);
        $this->assertArrayNotHasKey('unserialize', $methods);
        $this->assertArrayHasKey('json_decode', $methods);
    }

    public function testCodeNodeShouldRejectDirectUnserializeCall(): void
    {
        $this->assertSandboxRejects('return unserialize(\'' . self::FORBIDDEN_PAYLOAD . '\');', 'unserialize');
    }

    public function testCodeNodeShouldRejectDirectSerializeCall(): void
    {
        $this->assertSandboxRejects('return serialize([1]);', 'serialize');
    }

    public function testCodeNodeShouldRejectUnserializeAsStringCallback(): void
    {
        $this->assertSandboxRejects('return array_map(\'unserialize\', [\'' . self::FORBIDDEN_PAYLOAD . '\']);', 'unserialize');
    }

    public function testExpressionShouldRejectSerializeCall(): void
    {
        $client = new PHPSandboxRuleEngineClient();

        try {
            $client->execute('serialize([1])', []);
        } catch (Throwable $throwable) {
            $this->assertRejectedFunction(self::collectMessages($throwable), 'serialize');
            return;
        }
        $this->fail('表达式不应允许调用 serialize');
    }

    public function testAllowedFunctionsShouldStillWork(): void
    {
        $result = (new PHPExecutor())->execute('test-org', 'return json_decode($raw, true)[\'value\'];', ['raw' => '{"value":"ok"}']);
        $this->assertSame('ok', $result->getResult());

        $client = new PHPSandboxRuleEngineClient();
        $this->assertSame('yes', $client->execute('logical_if(true, \'yes\', \'no\')', []));
    }

    /**
     * 代码节点把宿主类方法作为回调交给白名单高阶函数时，须在执行前拒绝，且不触达该方法.
     * @dataProvider hostCallbackScripts
     */
    public function testCodeNodeShouldRejectHostCallbacksBeforeExecution(string $code): void
    {
        SandboxCallbackProbe::$calls = 0;
        try {
            (new PHPExecutor())->execute('test-org', $code, ['value' => 1]);
        } catch (FlowExprEngineException) {
            $this->assertSame(0, SandboxCallbackProbe::$calls);
            return;
        }
        $this->fail('代码节点不应允许宿主类回调或动态调用');
    }

    /**
     * 按漏洞报告的调用形式构造样例，回调目标为只计数的合成探针.
     */
    public static function hostCallbackScripts(): array
    {
        $callback = "['\\" . SandboxCallbackProbe::class . "', 'mark']";
        return [
            'array_map 数组回调' => ['return array_map(' . $callback . ', [1]);'],
            'array_walk 数组回调' => ['$a = [\'v\' => \'k\']; return array_walk($a, ' . $callback . ');'],
            '变量中转数组回调' => ['$cb = ' . $callback . '; return array_map($cb, [1]);'],
            '变量函数名' => ['$f = \'array_map\'; return $f(' . $callback . ', [1]);'],
            '一等可调用作回调' => ['return array_map(array_map(...), [' . $callback . '], [[1]]);'],
        ];
    }

    public function testCodeNodeShouldKeepLiteralCallbacks(): void
    {
        $executor = new PHPExecutor();
        $this->assertSame(['A'], $executor->execute('test-org', 'return array_map(\'strtoupper\', [\'a\']);')->getResult());
        $this->assertSame([2, 4], $executor->execute('test-org', 'return array_map(fn ($x) => $x * 2, [1, 2]);')->getResult());
    }

    /**
     * 断言代码节点执行被沙箱拒绝，并且错误链中包含被拒绝的函数名.
     */
    private function assertSandboxRejects(string $code, string $functionName): void
    {
        $bufferLevel = ob_get_level();
        try {
            (new PHPExecutor())->execute('test-org', $code);
        } catch (Throwable $throwable) {
            // 执行器在沙箱抛错时不会关闭自身开启的输出缓冲，这里还原，避免影响其他用例。
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            $this->assertRejectedFunction(self::collectMessages($throwable), $functionName);
            return;
        }
        $this->fail("沙箱不应允许调用 {$functionName}");
    }

    /**
     * 断言调用因函数未开放被拒绝：可能在进入沙箱前被表达式引擎的代码校验拒绝，也可能被沙箱白名单拒绝.
     */
    private function assertRejectedFunction(string $messages, string $functionName): void
    {
        if (str_contains($messages, 'non-whitelisted function')) {
            $this->assertStringContainsString($functionName, $messages);
            return;
        }
        $this->assertMatchesRegularExpression('/function is not registered|callbacks must name a registered function/', $messages);
    }

    /**
     * 拼接异常链消息，便于断言沙箱的原始校验错误.
     */
    private static function collectMessages(Throwable $throwable): string
    {
        $messages = [];
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            $messages[] = $current->getMessage();
        }
        return implode(' | ', $messages);
    }

    /**
     * 读取仓库实际的表达式引擎配置.
     */
    private static function loadSandboxConfig(): array
    {
        return require self::configDirectory() . '/flow_expr_engine.php';
    }

    /**
     * 仓库实际配置目录.
     */
    private static function configDirectory(): string
    {
        return dirname(__DIR__, 5) . '/config/autoload';
    }

    /**
     * 展开配置中按分组声明的函数名.
     * @return array<string>
     */
    private static function configuredFunctionNames(): array
    {
        $names = [];
        foreach (self::loadSandboxConfig()['php_sandbox_functions'] as $group) {
            foreach ($group['functions'] as $function) {
                $names[] = (string) $function;
            }
        }
        return $names;
    }

    /**
     * 测试用最小容器：只绑定规则引擎所需的默认仓储、占位符解析、表达式引擎与错误码配置，以及原样返回 key 的翻译器，与包内 ConfigProvider 一致.
     */
    private static function ruleEngineContainer(): Container
    {
        return new Container(new DefinitionSource([
            RuleExecutionSetRepositoryInterface::class => DefaultRuleExecutionSetRepository::class,
            ExecutableCodeRepositoryInterface::class => DefaultExecutableCodeRepository::class,
            PlaceholderProviderInterface::class => PlaceholderProvider::class,
            ConfigInterface::class => static fn () => new Config([
                'flow_expr_engine' => self::loadSandboxConfig(),
                'error_message' => require self::configDirectory() . '/error_message.php',
            ]),
            TranslatorInterface::class => static fn () => new class implements TranslatorInterface {
                private string $locale = 'zh_CN';

                public function trans(string $key, array $replace = [], ?string $locale = null): string
                {
                    return $key;
                }

                public function transChoice(string $key, $number, array $replace = [], ?string $locale = null): string
                {
                    return $key;
                }

                public function getLocale(): string
                {
                    return $this->locale;
                }

                public function setLocale(string $locale): void
                {
                    $this->locale = $locale;
                }
            },
        ]));
    }
}

/**
 * 只在本进程计数的合成回调目标，用于证明宿主类方法未被调用.
 */
class SandboxCallbackProbe
{
    public static int $calls = 0;

    /**
     * 记录是否发生未经授权的调用.
     */
    public static function mark(mixed $value): mixed
    {
        ++self::$calls;
        return $value;
    }
}
