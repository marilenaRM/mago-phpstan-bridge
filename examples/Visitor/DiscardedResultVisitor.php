<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Visitor;

use PhpParser\Node;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeVisitorAbstract;

/**
 * Marks an expression used as a statement, whose result is thrown away.
 * A node does not know its parent: a rule on `FuncCall` reads this attribute instead.
 */
final class DiscardedResultVisitor extends NodeVisitorAbstract
{
    public const ATTRIBUTE = 'exampleDiscardedResult';

    public function enterNode(Node $node): null
    {
        if ($node instanceof Expression) {
            $node->expr->setAttribute(self::ATTRIBUTE, true);
        }

        return null;
    }
}
