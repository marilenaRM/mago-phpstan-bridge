<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports `$container->get('id')` with a constant id on a PSR-11 container,
 * except inside a container implementation itself.
 *
 * Exercises class context and constants: Scope::getClassReflection(),
 * getConstantStrings(), and literal class-strings (`Foo::class`).
 *
 * @implements Rule<MethodCall>
 */
final class ContainerServiceLookupRule implements Rule
{
    private const CONTAINER = 'Psr\Container\ContainerInterface';

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Node\Identifier || 'get' !== $node->name->toLowerString()) {
            return [];
        }

        if (true === $scope->getClassReflection()?->is(self::CONTAINER)) {
            return [];
        }

        $args = $node->getArgs();
        if ([] === $args || [] === $scope->getType($args[0]->value)->getConstantStrings()) {
            return [];
        }

        foreach ($scope->getType($node->var)->getObjectClassReflections() as $class) {
            if ($class->is(self::CONTAINER)) {
                return [
                    RuleErrorBuilder::message('Inject the service instead of fetching it from the container.')
                        ->identifier('example.containerServiceLookup')
                        ->build(),
                ];
            }
        }

        return [];
    }
}
