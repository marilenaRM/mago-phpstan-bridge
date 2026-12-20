<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a get*() or is*() method with side effects, listing each impure point by identifier.
 *
 * Exercises every kind of impure point of a method body, certain or not.
 *
 * @implements Rule<MethodReturnStatementsNode>
 */
final class ImpureGetterRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        // Only a public getter is someone else's to call without expecting side effects.
        if (!$node->getClassMethod()->isPublic() || 1 !== preg_match('/^(get|is)[A-Z]/', $node->getMethodName())) {
            return [];
        }

        $points = [];
        foreach ($node->getImpurePoints() as $impurePoint) {
            $points[] = sprintf('%s%s@%d', $impurePoint->getIdentifier(), $impurePoint->isCertain() ? '' : '?', $impurePoint->getNode()->getStartLine());
        }

        if ([] === $points) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('%s() has side effects: %s.', $node->getMethodName(), implode(', ', $points)))
                ->identifier('example.impureGetter')
                ->build(),
        ];
    }
}
