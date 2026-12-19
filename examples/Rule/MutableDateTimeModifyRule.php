<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;

/**
 * Reports `->modify()` on a receiver that is always a mutable \DateTime
 * (or a subclass), nullable receivers included.
 *
 * Exercises object types: TypeCombinator::removeNull(),
 * getObjectClassReflections(), ClassReflection::is(), and nullsafe calls.
 *
 * @implements Rule<MethodCall>
 */
final class MutableDateTimeModifyRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Node\Identifier || 'modify' !== $node->name->toLowerString()) {
            return [];
        }

        $classes = TypeCombinator::removeNull($scope->getType($node->var))->getObjectClassReflections();
        if ([] === $classes) {
            return [];
        }

        foreach ($classes as $class) {
            if (!$class->is(\DateTime::class)) {
                return [];
            }
        }

        return [
            RuleErrorBuilder::message('DateTime::modify() changes the instance in place; use DateTimeImmutable.')
                ->identifier('example.mutableDateTimeModify')
                ->line($node->name->getStartLine())
                ->build(),
        ];
    }
}
