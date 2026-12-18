<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;

/**
 * Reports what a function or method may throw beyond its `@throws`: every explicit throw
 * point whose type the tag does not cover, and, under `@throws void`, every implicit one too.
 *
 * Exercises the throw points of PHPStan's statement result, after try/catch has filtered them.
 *
 * @implements Rule<ReturnStatementsNode>
 */
final class UndeclaredThrowRule implements Rule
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

        $declared = $scope->getFunction()?->getThrowType();
        $errors = [];
        foreach ($node->getStatementResult()->getThrowPoints() as $throwPoint) {
            if ($throwPoint->isExplicit()) {
                if (null !== $declared && $declared->isSuperTypeOf($throwPoint->getType())->yes()) {
                    continue;
                }
                $message = sprintf('May throw %s, not declared in @throws.', $throwPoint->getType()->describe(VerbosityLevel::typeOnly()));
            } elseif (null !== $declared && $declared->isVoid()->yes()) {
                $message = 'May throw implicitly despite @throws void.';
            } else {
                continue;
            }

            $errors[] = RuleErrorBuilder::message($message)
                ->identifier('example.undeclaredThrow')
                ->line($throwPoint->getNode()->getStartLine())
                ->build();
        }

        return $errors;
    }
}
