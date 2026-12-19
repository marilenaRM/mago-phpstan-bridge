<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Node;

use MagoPhpstanBridge\Flow\FlowAnalyser;
use MagoPhpstanBridge\Scope\FunctionReflectionFactory;
use MagoPhpstanBridge\Scope\MagoScope;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\ReturnStatement;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Node\YieldStatement;
use PHPStan\Reflection\Php\PhpMethodFromParserNodeReflection;

/**
 * Builds the ExecutionEndNode and ReturnStatementsNode PHPStan emits once it has analysed a
 * function, method or closure body, from the FlowAnalyser's walk of that body.
 *
 * @internal
 */
final readonly class ReturnStatementsNodeFactory
{
    public function __construct(
        private FlowAnalyser $flowAnalyser,
        private FunctionReflectionFactory $functionReflectionFactory,
    ) {
    }

    /**
     * @param MagoScope $scope the scope inside $function's body
     *
     * @return array{list<ExecutionEndNode>, ?ReturnStatementsNode} null when PHPStan would not emit one
     */
    public function create(Function_|ClassMethod|Expr\Closure $function, MagoScope $scope): array
    {
        if (null === $function->stmts) {
            return [[], null];
        }

        $flow = $this->flowAnalyser->analyseBody($function, $scope);
        $statementResult = $flow->result->toStatementResult($scope);
        $returns = array_map(static fn ($return): ReturnStatement => new ReturnStatement($scope, $return), $flow->returns);
        $returnsAfterFinally = array_map(static fn ($return): ReturnStatement => new ReturnStatement($scope, $return), $flow->returnsAfterFinally);
        $impurePoints = [...$flow->result->impurePoints, ...$flow->propertyAssigns];

        if ($function instanceof Expr\Closure) {
            return [$flow->executionEnds, new ClosureReturnStatementsNode($function, $returns, $returnsAfterFinally, $flow->yields, $statementResult, $flow->executionEnds, $impurePoints)];
        }

        $yields = array_map(static fn (Expr\Yield_|Expr\YieldFrom $yield): YieldStatement => new YieldStatement($scope, $yield), $flow->yields);
        $reflection = $this->functionReflectionFactory->create($function, $scope);

        if ($function instanceof Function_) {
            return [$flow->executionEnds, new FunctionReturnStatementsNode($function, $returns, $returnsAfterFinally, $yields, $statementResult, $flow->executionEnds, $impurePoints, $reflection)];
        }

        $classReflection = $scope->getClassReflection();
        if (null === $classReflection || !$reflection instanceof PhpMethodFromParserNodeReflection) {
            return [$flow->executionEnds, null];
        }

        return [$flow->executionEnds, new MethodReturnStatementsNode($function, $returns, $returnsAfterFinally, $yields, $statementResult, $flow->executionEnds, $impurePoints, $classReflection, $reflection)];
    }
}
