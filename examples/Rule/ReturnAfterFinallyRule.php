<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a return statement whose value is returned only after a finally block has run.
 *
 * Exercises ReturnStatementsNode::getReturnStatementsAfterFinally().
 *
 * @implements Rule<ReturnStatementsNode>
 */
final class ReturnAfterFinallyRule implements Rule
{
    public function getNodeType(): string
    {
        return ReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $errors = [];
        foreach ($node->getReturnStatementsAfterFinally() as $return) {
            $errors[] = RuleErrorBuilder::message('This value is returned after a finally block runs.')
                ->identifier('example.returnAfterFinally')
                ->line($return->getReturnNode()->getStartLine())
                ->build();
        }

        return $errors;
    }
}
