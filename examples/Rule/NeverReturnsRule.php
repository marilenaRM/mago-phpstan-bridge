<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;

/**
 * Reports a function or method that always ends by throwing or exiting, never by returning,
 * yet is not declared `never`. The message lists how each exit point leaves.
 *
 * Exercises the statement result of PHPStan's ReturnStatementsNode: isAlwaysTerminating()
 * and getExitPoints().
 *
 * @implements Rule<ReturnStatementsNode>
 */
final class NeverReturnsRule implements Rule
{
    public function getNodeType(): string
    {
        return ReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof FunctionReturnStatementsNode && !$node instanceof MethodReturnStatementsNode) {
            return [];
        }

        $result = $node->getStatementResult();
        if (!$result->isAlwaysTerminating() || $node->isGenerator() || $node->returnsByRef()) {
            return [];
        }

        $exits = [];
        foreach ($result->getExitPoints() as $exitPoint) {
            $statement = $exitPoint->getStatement();
            if ($statement instanceof Return_) {
                return [];
            }
            $exits[] = sprintf('%s@%d', $statement->getType(), $statement->getStartLine());
        }

        $function = $scope->getFunction();
        if (null === $function || (new NeverType())->isSuperTypeOf($function->getNativeReturnType())->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('%s() never returns (%s): declare it never.', $function->getName(), implode(', ', $exits)))
                ->identifier('example.neverReturns')
                ->build(),
        ];
    }
}
