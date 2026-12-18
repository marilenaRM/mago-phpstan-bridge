<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Node;

use MagoPhpstanBridge\Scope\FunctionReflectionFactory;
use MagoPhpstanBridge\Scope\MagoScope;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Analyser\StatementResult;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\ReturnStatement;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Node\YieldStatement;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\Php\PhpMethodFromParserNodeReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Builds the ReturnStatementsNode PHPStan emits once it has analysed a function, method or closure body.
 *
 * PHPStan fills it from its flow analysis, which Mago does not expose. This rebuilds the part
 * a syntax walk can: the return and yield statements and the impure points of calls whose
 * callee is known, each with the purity PHPStan's reflection gives it. Execution ends, returns
 * after `finally`, whether the body always terminates and the other impure points
 * (assignments, echo, `new`...) are left empty.
 *
 * @internal
 */
final readonly class ReturnStatementsNodeFactory
{
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private FunctionReflectionFactory $functionReflectionFactory,
    ) {
    }

    /**
     * @param MagoScope $scope the scope inside $function's body
     */
    public function create(Function_|ClassMethod|Expr\Closure $function, MagoScope $scope): ?ReturnStatementsNode
    {
        if (null === $function->stmts) {
            return null;
        }

        $returns = [];
        $yields = [];
        $impurePoints = [];
        $collect = function (Node $node) use ($scope, &$returns, &$yields, &$impurePoints): void {
            if ($node instanceof Node\Stmt\Return_) {
                $returns[] = new ReturnStatement($scope, $node);
            } elseif ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
                $yields[] = $node;
            } elseif ($node instanceof Expr\CallLike) {
                $impurePoint = $this->impurePoint($node, $scope);
                if (null !== $impurePoint) {
                    $impurePoints[] = $impurePoint;
                }
            }
        };
        (new NodeTraverser(new class($collect) extends NodeVisitorAbstract {
            /** @param \Closure(Node): void $collect */
            public function __construct(private readonly \Closure $collect)
            {
            }

            public function enterNode(Node $node): ?int
            {
                // Like PHPStan, what a closure or a nested declaration does is not this body's.
                if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                ($this->collect)($node);

                return null;
            }
        }))->traverse($function->stmts);

        $statementResult = new StatementResult($scope, [] !== $yields, false, [], [], $impurePoints);
        if ($function instanceof Expr\Closure) {
            return new ClosureReturnStatementsNode($function, $returns, [], $yields, $statementResult, [], $impurePoints);
        }

        $yields = array_map(static fn (Expr\Yield_|Expr\YieldFrom $yield): YieldStatement => new YieldStatement($scope, $yield), $yields);

        $reflection = $this->functionReflectionFactory->create($function, $scope);

        if ($function instanceof Function_) {
            return new FunctionReturnStatementsNode($function, $returns, [], $yields, $statementResult, [], $impurePoints, $reflection);
        }

        $classReflection = $scope->getClassReflection();
        if (null === $classReflection || !$reflection instanceof PhpMethodFromParserNodeReflection) {
            return null;
        }

        return new MethodReturnStatementsNode($function, $returns, [], $yields, $statementResult, [], $impurePoints, $classReflection, $reflection);
    }

    private function impurePoint(Expr\CallLike $call, MagoScope $scope): ?ImpurePoint
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $callee = match (true) {
            $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall => $call->name instanceof Node\Identifier
                ? $this->method($scope->getType($call->var), $call->name->toString())
                : null,
            $call instanceof Expr\StaticCall => $call->class instanceof Node\Name && $call->name instanceof Node\Identifier
                ? $this->method(new ObjectType($scope->resolveName($call->class)), $call->name->toString())
                : null,
            $call instanceof Expr\FuncCall => $call->name instanceof Node\Name && $this->reflectionProvider->hasFunction($call->name, $scope)
                ? $this->reflectionProvider->getFunction($call->name, $scope)
                : null,
            default => null,
        };

        if (null === $callee) {
            // What PHPStan's MethodCallHandler records for a method it cannot find.
            return $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall
                ? new ImpurePoint($scope, $call, 'methodCall', 'call to unknown method', false)
                : null;
        }

        $variants = $callee->getVariants();
        $point = SimpleImpurePoint::createFromVariant($callee, 1 === \count($variants) ? $variants[0] : null, $scope, $call->getArgs());

        return null === $point
            ? null
            : new ImpurePoint($scope, $call, $point->getIdentifier(), $point->getDescription(), $point->isCertain(), $point->getSideEffects());
    }

    private function method(Type $type, string $name): ?ExtendedMethodReflection
    {
        return $type->hasMethod($name)->yes() ? $type->getMethod($name, new OutOfClassScope()) : null;
    }
}
