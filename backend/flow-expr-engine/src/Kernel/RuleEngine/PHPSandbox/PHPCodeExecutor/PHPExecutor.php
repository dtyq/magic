<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\PHPCodeExecutor;

use Dtyq\FlowExprEngine\Exception\FlowExprEngineException;
use Dtyq\FlowExprEngine\Kernel\RuleEngine\PHPSandbox\ExpressionCodeValidator;
use Dtyq\RuleEngineCore\Standards\Exception\InvalidRuleSessionException;
use Dtyq\RuleEngineCore\Standards\RuleServiceProviderManager;
use Dtyq\RuleEngineCore\Standards\StatelessRuleSessionInterface;

class PHPExecutor
{
    private static ?ExpressionCodeValidator $codeValidator = null;

    public static function execute(string $code, array $sourceData = []): PHPExecuteResult
    {
        // 回调与动态调用须在进入规则引擎前拦截，沙箱本身无法约束交给原生高阶函数的回调。
        self::getCodeValidator()->validateScript($code);
        try {
            $input = [$code];

            $options = new CodeExecuteOption();
            $uri = $options->getUri();
            $ruleProvider = RuleServiceProviderManager::getRuleServiceProvider($uri);
            $admin = $ruleProvider->getRuleAdministrator();
            $ruleExecutionSetProvider = $admin->getRuleExecutionSetProvider($options->getInputType());

            $properties = $options->getRuleExecutionSetProperties();
            $bindUri = $properties->getName();
            $set = $ruleExecutionSetProvider->createRuleExecutionSet($input, $properties);
            $admin->registerRuleExecutionSet($bindUri, $set, $properties);
            $runtime = $ruleProvider->getRuleRuntime();
            /** @var StatelessRuleSessionInterface $ruleSession */
            $ruleSession = $runtime->createRuleSession($bindUri, $properties, $options->getRuleSessionType());

            ob_start();
            $result = $ruleSession->executeRules($sourceData)[0] ?? null;
            $debug = ob_get_clean();
            return new PHPExecuteResult($result, $debug);
        } catch (InvalidRuleSessionException $invalidRuleSessionException) {
            $limit = 5;
            $error[] = $invalidRuleSessionException->getMessage();
            $throw = $invalidRuleSessionException;
            while ($throw->getPrevious() ?? false) {
                $error[] = $throw->getPrevious()->getMessage();
                if (count($error) > $limit) {
                    break;
                }
                $throw = $throw->getPrevious();
            }
            throw new FlowExprEngineException('code_execute_failed | ' . implode(' | ', $error));
        } finally {
            if (isset($ruleSession)) {
                $ruleSession->release();
            }
        }
    }

    /** 延迟创建并复用代码校验器，校验器无状态。 */
    private static function getCodeValidator(): ExpressionCodeValidator
    {
        return self::$codeValidator ??= new ExpressionCodeValidator();
    }
}
