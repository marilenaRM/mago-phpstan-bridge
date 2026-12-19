<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Flow;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Node\ExecutionEndNode;

/**
 * What PHPStan gathers while walking one function, method or closure body.
 *
 * @internal
 */
final readonly class BodyFlow
{
    /**
     * @param list<Stmt\Return_>               $returns         the return statements reached
     * @param list<Stmt\Return_>               $returnsAfterFinally the ones whose value is returned after a finally block
     * @param list<Expr\Yield_|Expr\YieldFrom> $yields          the yields reached
     * @param list<ExecutionEndNode>           $executionEnds   where the body may end without returning
     * @param list<ImpurePoint>                $propertyAssigns property assignments, which a body records apart
     */
    public function __construct(
        public FlowResult $result,
        public array $returns,
        public array $returnsAfterFinally,
        public array $yields,
        public array $executionEnds,
        public array $propertyAssigns,
    ) {
    }
}
