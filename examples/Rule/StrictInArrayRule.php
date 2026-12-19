<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports `in_array()` without its third argument, unless needle and haystack
 * values are both integers, where loose and strict comparison agree.
 *
 * Exercises scalar types: Scope::getType(), getIterableValueType(), isInteger().
 *
 * @implements Rule<FuncCall>
 */
final class StrictInArrayRule implements Rule
{
    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Node\Name || 'in_array' !== $node->name->toLowerString()) {
            return [];
        }

        $args = $node->getArgs();
        if (\count($args) !== 2) {
            return [];
        }

        $needle = $scope->getType($args[0]->value);
        $values = $scope->getType($args[1]->value)->getIterableValueType();
        if ($needle->isInteger()->yes() && $values->isInteger()->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message('Pass true as the third argument of in_array() to compare strictly.')
                ->identifier('example.strictInArray')
                ->build(),
        ];
    }
}
