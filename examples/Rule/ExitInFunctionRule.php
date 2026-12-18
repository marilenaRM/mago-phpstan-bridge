<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\Exit_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports `exit`/`die` inside a function or method (closures included), unless that
 * function is deprecated. A script's top level may exit.
 *
 * Exercises the enclosing function: Scope::getFunction(), its name, declaring class
 * and deprecation (phpDoc `@deprecated` or `#[\Deprecated]`).
 *
 * @implements Rule<Exit_>
 */
final class ExitInFunctionRule implements Rule
{
    public function getNodeType(): string
    {
        return Exit_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $function = $scope->getFunction();
        if (null === $function || $function->isDeprecated()->yes()) {
            return [];
        }

        $name = $function instanceof MethodReflection
            ? $function->getDeclaringClass()->getName().'::'.$function->getName()
            : $function->getName();

        return [
            RuleErrorBuilder::message(sprintf('%s() exits the process: throw an exception instead.', $name))
                ->identifier('example.exitInFunction')
                ->build(),
        ];
    }
}
