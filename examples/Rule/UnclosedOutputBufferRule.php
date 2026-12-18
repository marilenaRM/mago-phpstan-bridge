<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports ob_start() in a function, method or closure that never closes the buffer it opened.
 *
 * Exercises PHPStan's virtual ReturnStatementsNode: the impure points of a whole body.
 *
 * @implements Rule<ReturnStatementsNode>
 */
final class UnclosedOutputBufferRule implements Rule
{
    private const CLOSING = ['ob_end_clean', 'ob_end_flush', 'ob_get_clean', 'ob_get_flush'];

    public function getNodeType(): string
    {
        return ReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $starts = [];
        foreach ($node->getImpurePoints() as $impurePoint) {
            $call = $impurePoint->getNode();
            if (!$call instanceof FuncCall || !$call->name instanceof Node\Name) {
                continue;
            }

            $name = $call->name->toLowerString();
            if (\in_array($name, self::CLOSING, true)) {
                return [];
            }

            if ('ob_start' === $name) {
                $starts[] = $call->getStartLine();
            }
        }

        return array_map(
            static fn (int $line) => RuleErrorBuilder::message('ob_start() without closing the buffer in the same body.')
                ->identifier('example.unclosedOutputBuffer')
                ->line($line)
                ->build(),
            $starts,
        );
    }
}
