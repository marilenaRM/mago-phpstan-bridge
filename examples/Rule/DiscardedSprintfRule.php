<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use MagoPhpstanBridge\Example\Visitor\DiscardedResultVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a `sprintf()` call whose result is thrown away.
 *
 * Exercises parser visitors: the rule reads an attribute that `DiscardedResultVisitor`, a
 * `phpstan.parser.richParserNodeVisitor` service, sets while the file is parsed.
 *
 * @implements Rule<FuncCall>
 */
final class DiscardedSprintfRule implements Rule
{
    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Name
            || 'sprintf' !== $node->name->toLowerString()
            || true !== $node->getAttribute(DiscardedResultVisitor::ATTRIBUTE)
        ) {
            return [];
        }

        return [
            RuleErrorBuilder::message('The result of sprintf() is unused: did you mean printf()?')
                ->identifier('example.discardedSprintf')
                ->build(),
        ];
    }
}
