<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports where a function, method or closure with a native return type other than void may
 * end without returning.
 *
 * Exercises PHPStan's ExecutionEndNode: where a body may end, and whether it terminates there.
 *
 * @implements Rule<ExecutionEndNode>
 */
final class MissingReturnRule implements Rule
{
    public function getNodeType(): string
    {
        return ExecutionEndNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->hasNativeReturnTypehint() || $node->getStatementResult()->isAlwaysTerminating() || $node->getStatementResult()->hasYield()) {
            return [];
        }

        // In a closure, getFunction() is the function around it.
        $function = $scope->getFunction();
        $returnType = $scope->isInAnonymousFunction() ? $scope->getAnonymousFunctionReturnType() : $function?->getNativeReturnType();
        if (null === $returnType) {
            return [];
        }
        if ($returnType->isVoid()->yes() || $returnType->isNull()->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('%s may end here without returning.', $scope->isInAnonymousFunction() || null === $function ? 'This closure' : $function->getName().'()'))
                ->identifier('example.missingReturn')
                ->build(),
        ];
    }
}
