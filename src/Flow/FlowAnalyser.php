<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Flow;

use MagoPhpstanBridge\Scope\MagoScope;
use MagoPhpstanBridge\Scope\UnsupportedScopeMethod;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\ConditionalTypeResolver;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\OutOfClassScope;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\StatementExitPoint;
use PHPStan\Analyser\ThrowPoint;
use PHPStan\DependencyInjection\Container;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Node\PropertyAssignNode;
use PHPStan\Reflection\Callables\CallableParametersAcceptor;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\SideEffects;
use PHPStan\Reflection\Php\PhpPropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Type\DynamicSideEffectsExtensionRegistry;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\DynamicFunctionThrowTypeExtension;
use PHPStan\Type\DynamicMethodThrowTypeExtension;
use PHPStan\Type\DynamicStaticMethodThrowTypeExtension;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;

/**
 * Rebuilds, from the syntax and Mago's types, what PHPStan's statement and expression
 * handlers record while walking a function body: whether it always terminates, its exit,
 * throw and impure points, the statements it may end on, and the return and yield
 * statements it reaches.
 *
 * Each statement follows the PHPStan handler named in its method. The scope is the body's
 * for every point: Mago answers types by position, not by flow.
 *
 * @internal
 */
final class FlowAnalyser
{
    private MagoScope $scope;

    /** @var list<Stmt\Return_> */
    private array $returns = [];

    /** @var list<Stmt\Return_> */
    private array $returnsAfterFinally = [];

    /**
     * The calls walked in this body that never return, by object id, so that an expression
     * statement does not compute its call a second time.
     *
     * @var array<int, true>
     */
    private array $neverReturningCalls = [];

    /** @var list<Expr\Yield_|Expr\YieldFrom> */
    private array $yields = [];

    /** @var list<ExecutionEndNode> */
    private array $executionEnds = [];

    /** @var list<ImpurePoint> */
    private array $propertyAssigns = [];

    private Stmt\Function_|Stmt\ClassMethod|Expr\Closure $function;

    /**
     * The walks of the callbacks passed where they are called at once, which the call's
     * purity and its points both need; shared by the clones that walk them, reset per body.
     *
     * @var \WeakMap<Expr\Closure|Expr\ArrowFunction, FlowResult>
     */
    private \WeakMap $callbackFlows;

    /**
     * @param list<DynamicFunctionThrowTypeExtension>     $functionThrowTypeExtensions
     * @param list<DynamicMethodThrowTypeExtension>       $methodThrowTypeExtensions
     * @param list<DynamicStaticMethodThrowTypeExtension> $staticMethodThrowTypeExtensions
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly bool $implicitThrows,
        private readonly array $functionThrowTypeExtensions,
        private readonly array $methodThrowTypeExtensions,
        private readonly array $staticMethodThrowTypeExtensions,
        private readonly FileTypeMapper $fileTypeMapper,
        private readonly bool $checkWholePhpVersionRange,
        private readonly DynamicSideEffectsExtensionRegistry $sideEffectsExtensions,
    ) {
        $this->callbackFlows = new \WeakMap();
    }

    public static function fromContainer(Container $container): self
    {
        $exceptions = $container->getParameter('exceptions');
        \assert(\is_array($exceptions));
        $featureToggles = $container->getParameter('featureToggles');
        \assert(\is_array($featureToggles));

        return new self(
            $container->getByType(ReflectionProvider::class),
            true === ($exceptions['implicitThrows'] ?? true),
            $container->getExtensionsCollection(DynamicFunctionThrowTypeExtension::class)->getAll(),
            $container->getExtensionsCollection(DynamicMethodThrowTypeExtension::class)->getAll(),
            $container->getExtensionsCollection(DynamicStaticMethodThrowTypeExtension::class)->getAll(),
            $container->getByType(FileTypeMapper::class),
            true === ($featureToggles['checkWholePhpVersionRange'] ?? false),
            $container->getByType(DynamicSideEffectsExtensionRegistry::class),
        );
    }

    public function analyseBody(Stmt\Function_|Stmt\ClassMethod|Expr\Closure $function, MagoScope $scope): BodyFlow
    {
        // A trait's body is analysed once per using class: its callbacks' points may differ.
        $this->callbackFlows = new \WeakMap();

        return $this->walkBody($function, $scope);
    }

    private function walkBody(Stmt\Function_|Stmt\ClassMethod|Expr\Closure $function, MagoScope $scope): BodyFlow
    {
        $this->scope = $scope;
        $this->function = $function;
        $this->returns = [];
        $this->returnsAfterFinally = [];
        $this->neverReturningCalls = [];
        $this->yields = [];
        $this->executionEnds = [];
        $this->propertyAssigns = [];

        $result = $this->statements($function->stmts ?? [], $function);

        return new BodyFlow($result, $this->returns, $this->returnsAfterFinally, $this->yields, $this->executionEnds, $this->propertyAssigns);
    }

    /**
     * StatementsHandler::processStatementStep(): statements after one that always terminates
     * are not walked, until a label a `goto` before it jumps to; a body's last statement is an
     * execution end.
     *
     * @param array<Node> $nodes
     */
    private function statements(array $nodes, Node $parent): FlowResult
    {
        $isBody = $parent === $this->function;
        $stmts = array_values(array_filter($nodes, static fn (Node $node): bool => $node instanceof Stmt));
        $terminated = false;
        $hasYield = false;
        $exitPoints = [];
        $throwPoints = [];
        $impurePoints = [];

        foreach ($stmts as $i => $stmt) {
            if ($terminated && !($stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\ClassLike || $stmt instanceof Stmt\Label)) {
                continue;
            }

            $result = $this->statement($stmt);
            $hasYield = $hasYield || $result->hasYield;

            if ($stmt instanceof Stmt\Label) {
                // mergeForwardGotoExitPoints(): a goto to this label is no exit any more,
                // and the statements after it are reached through it.
                $remaining = [];
                foreach ($exitPoints as $exitPoint) {
                    $exit = $exitPoint->getStatement();
                    if ($exit instanceof Stmt\Goto_ && $exit->name->name === $stmt->name->name) {
                        $terminated = false;
                    } else {
                        $remaining[] = $exitPoint;
                    }
                }
                $exitPoints = $remaining;
                if ($terminated) {
                    continue;
                }
            }

            if ($isBody && $i === \count($stmts) - 1) {
                $this->executionEnd($stmt, $result, $hasYield);
            }

            $exitPoints = [...$exitPoints, ...$result->exitPoints];
            $throwPoints = [...$throwPoints, ...$result->throwPoints];
            $impurePoints = [...$impurePoints, ...$result->impurePoints];
            if (!$terminated && $result->alwaysTerminating) {
                $terminated = true;
            }
        }

        $list = new FlowResult($hasYield, $terminated, $exitPoints, $throwPoints, $impurePoints);

        if ($isBody && [] === $stmts) {
            $node = $this->function instanceof Expr\Closure ? new Stmt\Expression($this->function, $this->function->getAttributes()) : $this->function;
            $this->executionEnds[] = new ExecutionEndNode($node, $list->toStatementResult($this->scope), null !== $this->function->getReturnType());
        }

        return $list;
    }

    private function executionEnd(Stmt $stmt, FlowResult $result, bool $hasYield): void
    {
        $hasReturnType = null !== $this->function->getReturnType();
        $ends = [] === $result->endStatements ? [[$stmt, $result]] : $result->endStatements;
        foreach ($ends as [$endStatement, $endResult]) {
            $this->executionEnds[] = new ExecutionEndNode($endStatement, $endResult->toStatementResult($this->scope, $hasYield), $hasReturnType);
        }
    }

    /**
     * NodeScopeResolver::processStmtNode(): a @throws tag on the statement replaces the throw
     * points of what it does.
     */
    private function statement(Stmt $stmt): FlowResult
    {
        $result = $this->statementResult($stmt);
        $overriding = $this->overridingThrowPoints($stmt);

        return null === $overriding ? $result : new FlowResult($result->hasYield, $result->alwaysTerminating, $result->exitPoints, $overriding, $result->impurePoints, $result->endStatements);
    }

    /**
     * StatementsHandler::getOverridingThrowPoints().
     *
     * @return list<ThrowPoint>|null
     */
    private function overridingThrowPoints(Stmt $stmt): ?array
    {
        if ($stmt instanceof Stmt\Static_ || $stmt instanceof Stmt\Global_ || $stmt instanceof Stmt\Property || $stmt instanceof Stmt\ClassConst
            || $stmt instanceof Stmt\Const_ || $stmt instanceof Stmt\ClassLike || $stmt instanceof Stmt\Function_ || $stmt instanceof Stmt\ClassMethod) {
            return null;
        }

        foreach ($stmt->getComments() as $comment) {
            if (!$comment instanceof Doc) {
                continue;
            }
            try {
                $function = $this->scope->getFunction();
            } catch (UnsupportedScopeMethod) {
                // A property hook has no function reflection here; its name does not change
                // how the tag resolves.
                $function = null;
            }
            $throwsTag = $this->fileTypeMapper->getResolvedPhpDoc(
                $this->scope->getFile(),
                $this->scope->getClassReflection()?->getName(),
                $this->scope->getTraitReflection()?->getName(),
                $function?->getName(),
                $comment->getText(),
            )->getThrowsTag();
            if (null !== $throwsTag) {
                return $throwsTag->getType()->isVoid()->yes() ? [] : [ThrowPoint::createExplicit($this->scope, $throwsTag->getType(), $stmt, false)];
            }
        }

        return null;
    }

    private function statementResult(Stmt $stmt): FlowResult
    {
        return match (true) {
            $stmt instanceof Stmt\Expression => $this->expressionStatement($stmt),
            $stmt instanceof Stmt\Return_ => $this->returnStatement($stmt),
            $stmt instanceof Stmt\Break_, $stmt instanceof Stmt\Continue_ => $this->exit($stmt, null === $stmt->num ? FlowResult::none() : $this->expr($stmt->num)),
            $stmt instanceof Stmt\Goto_ => $this->exit($stmt, FlowResult::none()),
            $stmt instanceof Stmt\Echo_ => $this->echo($stmt),
            $stmt instanceof Stmt\InlineHTML => new FlowResult(false, false, [], [], [$this->impure($stmt, 'betweenPhpTags', 'output between PHP opening and closing tags', true)]),
            $stmt instanceof Stmt\Global_ => $this->withImpure($this->exprs($stmt->vars), $this->impure($stmt, 'global', 'global variable', true)),
            $stmt instanceof Stmt\Static_ => $this->withImpure($this->exprs(array_filter(array_map(static fn (Node\StaticVar $var): ?Expr => $var->default, $stmt->vars))), $this->impure($stmt, 'static', 'static variable', true)),
            $stmt instanceof Stmt\Unset_ => $this->unset($stmt),
            $stmt instanceof Stmt\If_ => $this->if($stmt),
            $stmt instanceof Stmt\Block => $this->statements($stmt->stmts, $stmt),
            $stmt instanceof Stmt\Declare_ && null !== $stmt->stmts => $this->statements($stmt->stmts, $stmt),
            $stmt instanceof Stmt\Switch_ => $this->switch($stmt),
            $stmt instanceof Stmt\While_ => $this->while($stmt),
            $stmt instanceof Stmt\Do_ => $this->doWhile($stmt),
            $stmt instanceof Stmt\For_ => $this->for($stmt),
            $stmt instanceof Stmt\Foreach_ => $this->foreach($stmt),
            $stmt instanceof Stmt\TryCatch => $this->tryCatch($stmt),
            default => FlowResult::none(),
        };
    }

    /**
     * ExpressionHandler: an expression whose type is an explicit `never` (throw, exit, a call
     * to a never-returning function) is an exit point.
     */
    private function expressionStatement(Stmt\Expression $stmt): FlowResult
    {
        $result = $this->expr($stmt->expr);

        return $this->isExplicitNever($stmt->expr)
            ? new FlowResult($result->hasYield, true, [new StatementExitPoint($stmt, $this->scope)], $result->throwPoints, $result->impurePoints)
            : $result;
    }

    private function returnStatement(Stmt\Return_ $stmt): FlowResult
    {
        $this->returns[] = $stmt;

        return $this->exit($stmt, null === $stmt->expr ? FlowResult::none() : $this->expr($stmt->expr));
    }

    private function exit(Stmt $stmt, FlowResult $result): FlowResult
    {
        return new FlowResult($result->hasYield, true, [new StatementExitPoint($stmt, $this->scope)], $result->throwPoints, $result->impurePoints);
    }

    private function echo(Stmt\Echo_ $stmt): FlowResult
    {
        $results = [];
        foreach ($stmt->exprs as $expr) {
            $results[] = $this->expr($expr);
            $results[] = $this->implicitToString($expr);
        }
        $alwaysTerminating = [] !== array_filter($results, static fn (FlowResult $result): bool => $result->alwaysTerminating);

        return $this->withImpure(FlowResult::sequence($results, $alwaysTerminating), $this->impure($stmt, 'echo', 'echo', true));
    }

    private function unset(Stmt\Unset_ $stmt): FlowResult
    {
        $results = [];
        $impurePoints = [];
        foreach ($stmt->vars as $var) {
            if ($var instanceof Expr\PropertyFetch) {
                $impurePoints[] = $this->impure($var, 'propertyUnset', 'property unset', true);
                $results[] = $this->expr($var->var);
                if ($var->name instanceof Expr) {
                    // UnsetHandler walks the target as a read: its dynamic name too.
                    $results[] = $this->expr($var->name);
                    $results[] = new FlowResult(false, false, [], $this->dynamicPropertyThrowPoints($var));
                }
            } elseif ($var instanceof Expr\ArrayDimFetch) {
                $results[] = $this->expr($var);
                // UnsetHandler: unsetting an ArrayAccess offset calls offsetUnset()
                if (null !== $var->dim && $this->mayBeArrayAccess($var->var)) {
                    $results[] = new FlowResult(false, false, [], $this->throwPointsForCallOnType($this->scope->getType($var->var), 'offsetUnset', false));
                }
            }
        }

        $result = FlowResult::sequence($results, false);

        return new FlowResult($result->hasYield, false, [], $result->throwPoints, [...$result->impurePoints, ...$impurePoints]);
    }

    /**
     * IfHandler: terminating when every branch the conditions allow terminates; the last
     * statement of each such branch is a statement the body may end on.
     */
    private function if(Stmt\If_ $stmt): FlowResult
    {
        $cond = $this->expr($stmt->cond);
        $condType = $this->scope->getType($stmt->cond)->toBoolean();
        $ifAlwaysTrue = $condType->isTrue()->yes();
        $parts = [$cond];
        $endStatements = [];
        $alwaysTerminating = true;

        $branch = $this->statements($stmt->stmts, $stmt);
        if (!$condType->isTrue()->no()) {
            $parts[] = $branch;
            $alwaysTerminating = $branch->alwaysTerminating;
            $endStatements[] = [[] === $stmt->stmts ? $stmt : $stmt->stmts[\count($stmt->stmts) - 1], $branch];
        }

        $lastElseIfConditionIsTrue = false;
        foreach ($stmt->elseifs as $elseif) {
            $elseifCond = $this->expr($elseif->cond);
            $parts[] = new FlowResult($elseifCond->hasYield, false, [], $elseifCond->throwPoints, $elseifCond->impurePoints);
            $elseifType = $this->scope->getType($elseif->cond)->toBoolean();
            $branch = $this->statements($elseif->stmts, $elseif);
            if (!$ifAlwaysTrue && !$lastElseIfConditionIsTrue && !$elseifType->isTrue()->no()) {
                $parts[] = $branch;
                $alwaysTerminating = $alwaysTerminating && $branch->alwaysTerminating;
                $endStatements[] = [[] === $elseif->stmts ? $elseif : $elseif->stmts[\count($elseif->stmts) - 1], $branch];
            }

            if ($elseifType->isTrue()->yes()) {
                $lastElseIfConditionIsTrue = true;
            }
        }

        if (null === $stmt->else) {
            if (!$ifAlwaysTrue && !$lastElseIfConditionIsTrue) {
                $alwaysTerminating = false;
            }
        } else {
            $branch = $this->statements($stmt->else->stmts, $stmt->else);
            if (!$ifAlwaysTrue && !$lastElseIfConditionIsTrue) {
                $parts[] = $branch;
                $alwaysTerminating = $alwaysTerminating && $branch->alwaysTerminating;
                $endStatements[] = [[] === $stmt->else->stmts ? $stmt->else : $stmt->else->stmts[\count($stmt->else->stmts) - 1], $branch];
            }
        }

        $result = FlowResult::sequence($parts, $alwaysTerminating);
        if (null === $stmt->else && !$ifAlwaysTrue && !$lastElseIfConditionIsTrue) {
            $endStatements[] = [$stmt, $result];
        }

        return new FlowResult($result->hasYield, $alwaysTerminating, $result->exitPoints, $result->throwPoints, $result->impurePoints, $endStatements);
    }

    /**
     * SwitchHandler: terminating when no case breaks out, a default case exists (or a case
     * always matches) and the last case terminates. `break` ends the switch, not the loop
     * around it.
     */
    private function switch(Stmt\Switch_ $stmt): FlowResult
    {
        $parts = [$this->expr($stmt->cond)];
        $condType = $this->scope->getType($stmt->cond);
        $alwaysTerminating = true;
        $hasDefaultCase = false;
        $alwaysMatchingCaseFound = false;
        $exitPoints = [];
        $lastCase = null;

        foreach ($stmt->cases as $case) {
            if (null === $case->cond) {
                $hasDefaultCase = true;
            } else {
                $parts[] = $this->expr($case->cond);
                $caseType = $this->scope->getType($case->cond);
                $alwaysMatchingCaseFound = $alwaysMatchingCaseFound
                    || ([] !== $condType->getConstantScalarValues() && $caseType->isSuperTypeOf($condType)->yes() && [] !== $caseType->getConstantScalarValues());
            }

            $branch = $this->statements($case->stmts, $case);
            $final = $branch->filterOutLoopExitPoints();
            if ($branch->hasExitPointOfType(Stmt\Break_::class)) {
                $alwaysTerminating = false;
            }

            $exitPoints = [...$exitPoints, ...$final->exitPointsForOuterLoop()];
            $parts[] = new FlowResult($final->hasYield, false, [], $final->throwPoints, $final->impurePoints);
            if ($branch->alwaysTerminating) {
                $alwaysTerminating = $alwaysTerminating && $final->alwaysTerminating;
                $lastCase = null;
            } else {
                $lastCase = $final;
            }
        }

        $caseConds = array_values(array_filter(array_map(static fn (Stmt\Case_ $case): ?Expr => $case->cond, $stmt->cases)));
        if (!$hasDefaultCase && !$alwaysMatchingCaseFound && !$this->covers($stmt->cond, $caseConds)) {
            $alwaysTerminating = false;
        }

        if (null !== $lastCase) {
            $alwaysTerminating = $alwaysTerminating && $lastCase->alwaysTerminating;
        }

        $result = FlowResult::sequence($parts, $alwaysTerminating);

        return new FlowResult($result->hasYield, $alwaysTerminating, $exitPoints, $result->throwPoints, $result->impurePoints);
    }

    /**
     * WhileHandler: a loop whose condition is always true terminates unless it breaks.
     * PHPStan's other case, a condition true on entry only, needs the type before the first
     * iteration, which Mago does not give apart from the one at the condition.
     */
    private function while(Stmt\While_ $stmt): FlowResult
    {
        $cond = $this->expr($stmt->cond);
        $condType = $this->scope->getType($stmt->cond)->toBoolean();
        $body = $this->statements($stmt->stmts, $stmt)->filterOutLoopExitPoints();

        $alwaysTerminating = match (true) {
            $condType->isTrue()->yes() => !$body->hasExitPointOfType(Stmt\Break_::class),
            default => false,
        };

        // A loop that never iterates keeps its body's yields and exits, not its points.
        if ($condType->isFalse()->yes()) {
            $body = new FlowResult($body->hasYield, $body->alwaysTerminating, $body->exitPoints);
        }

        return $this->loop($alwaysTerminating, $body, [$cond]);
    }

    /**
     * DoWhileHandler.
     */
    private function doWhile(Stmt\Do_ $stmt): FlowResult
    {
        $body = $this->statements($stmt->stmts, $stmt)->filterOutLoopExitPoints();
        $cond = $this->expr($stmt->cond);

        $alwaysTerminating = $this->scope->getType($stmt->cond)->toBoolean()->isTrue()->yes()
            ? !$body->hasExitPointOfType(Stmt\Break_::class)
            : $body->alwaysTerminating;

        return $this->loop($alwaysTerminating, $body, $body->alwaysTerminating ? [] : [$cond]);
    }

    /**
     * ForHandler: with no condition, or one always true, the loop iterates forever.
     */
    private function for(Stmt\For_ $stmt): FlowResult
    {
        $parts = $this->exprResults($stmt->init);
        $alwaysIterates = true;
        foreach ($stmt->cond as $i => $cond) {
            $parts[] = $this->expr($cond);
            if ($i === \count($stmt->cond) - 1) {
                $alwaysIterates = $this->scope->getType($cond)->toBoolean()->isTrue()->yes();
            }
        }

        $body = $this->statements($stmt->stmts, $stmt)->filterOutLoopExitPoints();
        $parts = [...$parts, ...$this->exprResults($stmt->loop)];

        return $this->loop($alwaysIterates && !$body->hasExitPointOfType(Stmt\Break_::class), $body, $parts);
    }

    /**
     * ForeachHandler: terminating when the iterable is never empty and the body terminates;
     * iterating a Traversable may throw.
     */
    private function foreach(Stmt\Foreach_ $stmt): FlowResult
    {
        $parts = [$this->expr($stmt->expr)];
        $type = $this->scope->getType($stmt->expr);
        $throwPoint = $this->iterateeThrowPoint($stmt->expr, $type);
        if (null !== $throwPoint) {
            $parts[] = new FlowResult(false, false, [], [$throwPoint]);
        }

        $body = $this->statements($stmt->stmts, $stmt)->filterOutLoopExitPoints();

        return $this->loop($type->isIterableAtLeastOnce()->yes() && $body->alwaysTerminating, $body, $parts);
    }

    /**
     * @param list<FlowResult> $parts
     */
    private function loop(bool $alwaysTerminating, FlowResult $body, array $parts): FlowResult
    {
        $result = FlowResult::sequence([...$parts, $body], $alwaysTerminating);

        return new FlowResult($result->hasYield, $alwaysTerminating, $body->exitPointsForOuterLoop(), $result->throwPoints, $result->impurePoints);
    }

    /**
     * TryCatchHandler: a catch removes the throw points it handles; a `throw` in the try or a
     * catch is not an exit point of the whole statement; a finally that terminates makes the
     * whole statement terminate.
     */
    private function tryCatch(Stmt\TryCatch $stmt): FlowResult
    {
        $try = $this->statements($stmt->stmts, $stmt);
        $alwaysTerminating = $try->alwaysTerminating;
        $hasYield = $try->hasYield;
        $exitPoints = array_values(array_filter($try->exitPoints, self::isNotThrow(...)));
        $throwPoints = $try->throwPoints;
        $impurePoints = $try->impurePoints;
        $throwPointsForLater = [];
        $pastCatchTypes = new NeverType();

        foreach ($stmt->catches as $catch) {
            $originalCatchTypes = array_values(array_map(fn (Node\Name $name): Type => new ObjectType($this->scope->resolveName($name)), $catch->types));
            $catchTypes = array_map(static fn (Type $type): Type => TypeCombinator::remove($type, $pastCatchTypes), $originalCatchTypes);
            $originalCatchType = TypeCombinator::union(...$originalCatchTypes);
            $pastCatchTypes = TypeCombinator::union($pastCatchTypes, $originalCatchType);

            if (!$this->catchMatches($originalCatchTypes, $catchTypes, $originalCatchType, $throwPoints, $try->throwPoints)) {
                // A dead catch: PHPStan still walks it, so its returns, yields and property
                // writes are gathered, but its result goes nowhere.
                $this->statements($catch->stmts, $catch);

                continue;
            }

            $remaining = [];
            foreach ($throwPoints as $throwPoint) {
                $subtracted = $throwPoint->subtractCatchType($originalCatchType);
                if ($subtracted->getType() instanceof NeverType) {
                    if (!$throwPoint->canContainAnyThrowable() || $originalCatchType->isSuperTypeOf(new ObjectType(\Throwable::class))->yes()) {
                        continue;
                    }

                    $subtracted = ThrowPoint::createImplicit($throwPoint->getScope(), $throwPoint->getNode(), $subtracted->getType());
                }
                $remaining[] = $subtracted;
            }
            $throwPoints = $remaining;

            $catchResult = $this->statements($catch->stmts, $catch);
            $alwaysTerminating = $alwaysTerminating && $catchResult->alwaysTerminating;
            $hasYield = $hasYield || $catchResult->hasYield;
            $impurePoints = [...$impurePoints, ...$catchResult->impurePoints];
            $throwPointsForLater = [...$throwPointsForLater, ...$catchResult->throwPoints];
            $exitPoints = [...$exitPoints, ...array_values(array_filter($catchResult->exitPoints, self::isNotThrow(...)))];
        }

        if (null !== $stmt->finally) {
            $finally = $this->statements($stmt->finally->stmts, $stmt->finally);
            if (!$finally->alwaysTerminating) {
                // The value a try or catch returns is returned after the finally block runs.
                foreach ($exitPoints as $exitPoint) {
                    $exit = $exitPoint->getStatement();
                    if ($exit instanceof Stmt\Return_ && null !== $exit->expr) {
                        $this->returnsAfterFinally[] = $exit;
                    }
                }
            }
            $alwaysTerminating = $alwaysTerminating || $finally->alwaysTerminating;
            $hasYield = $hasYield || $finally->hasYield;
            $throwPointsForLater = [...$throwPointsForLater, ...$finally->throwPoints];
            $impurePoints = [...$impurePoints, ...$finally->impurePoints];
            $exitPoints = [...$exitPoints, ...$finally->exitPoints];
        }

        return new FlowResult($hasYield, $alwaysTerminating, $exitPoints, [...$throwPoints, ...$throwPointsForLater], $impurePoints);
    }

    /**
     * Whether a catch handles any throw point, in TryCatchHandler's order of attempts.
     *
     * @param list<Type>       $originalCatchTypes
     * @param list<Type>       $catchTypes
     * @param list<ThrowPoint> $throwPoints        what earlier catches left
     * @param list<ThrowPoint> $tryThrowPoints     all of the try block's
     */
    private function catchMatches(array $originalCatchTypes, array $catchTypes, Type $originalCatchType, array $throwPoints, array $tryThrowPoints): bool
    {
        foreach ($originalCatchTypes as $catchType) {
            if ($catchType->isSuperTypeOf(new ObjectType(\Throwable::class))->yes() && [] !== $throwPoints) {
                return true;
            }
        }

        $matched = false;
        $onlyExplicitIsThrow = true;
        foreach ($throwPoints as $throwPoint) {
            if ($throwPoint->getType() instanceof NeverType) {
                continue;
            }
            foreach ($catchTypes as $catchType) {
                if ($catchType->isSuperTypeOf($throwPoint->getType())->no() || !$throwPoint->isExplicit()) {
                    continue;
                }
                $node = $throwPoint->getNode();
                if (!$node instanceof Expr\Throw_ && !($node instanceof Stmt\Expression && $node->expr instanceof Expr\Throw_)) {
                    $onlyExplicitIsThrow = false;
                }
                $matched = true;
            }
        }

        if (!$matched || $onlyExplicitIsThrow || $originalCatchType->isSuperTypeOf(new ObjectType(\Exception::class))->yes() || $originalCatchType->isSuperTypeOf(new ObjectType(\Error::class))->yes()) {
            foreach ($throwPoints as $throwPoint) {
                if ($throwPoint->isExplicit() || $throwPoint->getType() instanceof NeverType) {
                    continue;
                }
                foreach ($catchTypes as $catchType) {
                    if (!$catchType->isSuperTypeOf($throwPoint->getType())->no()) {
                        $matched = true;
                    }
                }
            }
        }

        if (!$matched && $originalCatchType->isSuperTypeOf(new ObjectType(\Throwable::class))->yes()) {
            foreach ($tryThrowPoints as $throwPoint) {
                if ($throwPoint->canContainAnyThrowable()) {
                    $matched = true;
                }
            }
        }

        return $matched;
    }

    private static function isNotThrow(StatementExitPoint $exitPoint): bool
    {
        $statement = $exitPoint->getStatement();

        return !($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Throw_);
    }

    /**
     * @param array<Expr> $exprs
     */
    private function exprs(array $exprs): FlowResult
    {
        $results = $this->exprResults($exprs);

        return FlowResult::sequence($results, [] !== array_filter($results, static fn (FlowResult $result): bool => $result->alwaysTerminating));
    }

    /**
     * @param array<Expr> $exprs
     *
     * @return list<FlowResult>
     */
    private function exprResults(array $exprs): array
    {
        return array_values(array_map(fn (Expr $expr): FlowResult => $this->expr($expr), $exprs));
    }

    /**
     * An expression's points and whether it always terminates. A sub-expression that may not
     * run (the right of `&&`, `??`, a ternary branch, a nullsafe call's arguments) does not
     * make it terminate. Closures and arrow functions are their own bodies.
     */
    private function expr(Expr $expr, bool $inThrow = false): FlowResult
    {
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            return FlowResult::none();
        }

        $results = [];
        $alwaysTerminating = false;
        $callbacks = $expr instanceof Expr\CallLike ? $this->immediateCallbacks($expr) : [];
        foreach ($this->children($expr) as $entry) {
            [$child, $conditional] = $entry;
            if (!isset($callbacks[spl_object_id($child)])) {
                $result = $this->expr($child, $expr instanceof Expr\Throw_);
            } elseif ($child instanceof Expr\Closure || $child instanceof Expr\ArrowFunction) {
                $result = $this->callbackFlow($child);
            } else {
                $result = $this->expr($child);
                $result = FlowResult::sequence([$result, $this->callableArgumentFlow($child)], $result->alwaysTerminating);
            }
            if ($entry[2] ?? false) {
                // AssignHandler walks an assigned offset without keeping its impure points.
                $result = new FlowResult($result->hasYield, $result->alwaysTerminating, $result->exitPoints, $result->throwPoints);
            }
            $results[] = $result;
            if ($expr instanceof Node\Scalar\InterpolatedString || $expr instanceof Expr\ShellExec || $expr instanceof Expr\Cast\String_ || $expr instanceof Expr\Print_) {
                $results[] = $this->implicitToString($child);
            }
            $alwaysTerminating = $alwaysTerminating || (!$conditional && $result->alwaysTerminating);
        }

        if ($expr instanceof Expr\Ternary) {
            $branches = array_slice($results, 1);
            $alwaysTerminating = $alwaysTerminating || (2 === \count($branches) && $branches[0]->alwaysTerminating && $branches[1]->alwaysTerminating);
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            $results[] = $this->implicitToString($expr->left);
            $results[] = $this->implicitToString($expr->right);
        }

        [$own, $terminates] = $this->own($expr, $inThrow);
        if ($expr instanceof Expr\AssignOp\Concat) {
            $own = FlowResult::sequence([$own, $this->implicitToString($expr->expr)], $own->alwaysTerminating);
        }
        // MethodCallHandler and StaticCallHandler add the call's own points before its
        // arguments'; FuncCallHandler and NewHandler after them.
        $beforeArgs = match (true) {
            $expr instanceof Expr\MethodCall, $expr instanceof Expr\NullsafeMethodCall => 1,
            $expr instanceof Expr\StaticCall => $expr->class instanceof Expr ? 1 : 0,
            default => \count($results),
        };
        array_splice($results, $beforeArgs, 0, [$own]);

        return FlowResult::sequence($results, $alwaysTerminating || $terminates);
    }

    /**
     * The closures and arrow functions passed where the callee calls them before it returns
     * (ArgumentsHandler::callCallbackImmediately()): their bodies' points are the call's.
     *
     * @return array<int, true> by object id
     */
    private function immediateCallbacks(Expr\CallLike $call): array
    {
        if ($call->isFirstClassCallable()) {
            return [];
        }
        $args = $call->getArgs();
        if ([] === $args) {
            return [];
        }

        $callee = match (true) {
            $call instanceof Expr\New_ => $call->class instanceof Node\Name && $this->reflectionProvider->hasClass($this->scope->resolveName($call->class))
                && ($class = $this->reflectionProvider->getClass($this->scope->resolveName($call->class)))->hasConstructor() ? $class->getConstructor() : null,
            $call instanceof Expr\FuncCall && $call->name instanceof Expr => null,
            $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall, $call instanceof Expr\StaticCall, $call instanceof Expr\FuncCall => $this->callee($call),
            default => null,
        };
        $parameters = null === $callee ? [] : ParametersAcceptorSelector::selectFromArgs($this->scope, $args, $callee->getVariants(), $callee->getNamedArgumentsVariants())->getParameters();

        $callbacks = [];
        foreach ($args as $i => $arg) {
            $parameter = null;
            foreach ($parameters as $j => $candidate) {
                if (null !== $arg->name ? $candidate->getName() === $arg->name->toString() : $j === $i) {
                    $parameter = $candidate;
                    break;
                }
            }
            if (null === $parameter && null === $arg->name && [] !== $parameters && $parameters[\count($parameters) - 1]->isVariadic()) {
                $parameter = $parameters[\count($parameters) - 1];
            }
            if (null === $parameter) {
                continue;
            }

            $callableType = $callee instanceof FunctionReflection ? TypeUtils::findCallableType($parameter->getType()) : null;
            $immediately = $parameter instanceof ExtendedParameterReflection && !$parameter->isImmediatelyInvokedCallable()->maybe()
                ? $parameter->isImmediatelyInvokedCallable()->yes()
                : null !== $callableType;
            if ($immediately) {
                $callbacks[spl_object_id($arg->value)] = true;
            }
        }

        return $callbacks;
    }

    /**
     * ArgumentsHandler: another callable passed to be called before the call returns brings
     * the points of its only signature.
     */
    private function callableArgumentFlow(Expr $argument): FlowResult
    {
        $type = $this->scope->getType($argument);
        if (!$type->isCallable()->yes()) {
            return FlowResult::none();
        }
        $acceptors = $type->getCallableParametersAcceptors($this->scope);
        if (1 !== \count($acceptors)) {
            return FlowResult::none();
        }

        $throwPoints = [];
        foreach ($acceptors[0]->getThrowPoints() as $point) {
            if ($point->isExplicit()) {
                $throwPoints[] = ThrowPoint::createExplicit($this->scope, $point->getType(), $argument, $point->canContainAnyThrowable());
            } elseif ($this->implicitThrows) {
                $throwPoints[] = ThrowPoint::createImplicit($this->scope, $argument);
            }
        }
        $impurePoints = array_values(array_map(
            fn (SimpleImpurePoint $point): ImpurePoint => new ImpurePoint($this->scope, $argument, $point->getIdentifier(), $point->getDescription(), $point->isCertain()),
            $acceptors[0]->getImpurePoints(),
        ));

        return new FlowResult(false, false, [], $throwPoints, $impurePoints);
    }

    /**
     * The arguments as SimpleImpurePoint reads them: a closure or arrow function typed with the
     * impure points of its body, as PHPStan's ClosureProcessor types it. Mago's closure type
     * only tells a closure declared pure.
     *
     * @param array<Node\Arg> $args
     *
     * @return array<Node\Arg>
     */
    private function argsWithCallbackPurity(array $args, ParametersAcceptor $variant): array
    {
        $conditional = array_filter(
            $variant->getParameters(),
            static fn (ParameterReflection $parameter): bool => $parameter instanceof ExtendedParameterReflection && !$parameter->isPureUnlessCallableIsImpureParameter()->no(),
        );
        if ([] === $conditional) {
            return $args;
        }
        foreach ($args as $i => $arg) {
            if (!$arg->value instanceof Expr\Closure && !$arg->value instanceof Expr\ArrowFunction) {
                continue;
            }
            $type = $this->scope->getType($arg->value);
            if (!$type instanceof ClosureType) {
                continue;
            }
            $impurePoints = array_map(
                static fn (ImpurePoint $point): SimpleImpurePoint => new SimpleImpurePoint($point->getIdentifier(), $point->getDescription(), $point->isCertain()),
                $this->callbackFlow($arg->value)->impurePoints,
            );
            $typed = new ClosureType($type->getParameters(), $type->getReturnType(), $type->isVariadic(), impurePoints: $impurePoints);
            $args[$i] = new Node\Arg(new TypeExpr($typed), $arg->byRef, $arg->unpack, $arg->getAttributes(), $arg->name);
        }

        return $args;
    }

    /**
     * A callback's body walked where it is passed; ArgumentsHandler moves its throw points
     * to the argument.
     */
    private function callbackFlow(Expr\Closure|Expr\ArrowFunction $callback): FlowResult
    {
        if (isset($this->callbackFlows[$callback])) {
            return $this->callbackFlows[$callback];
        }
        $analyser = clone $this;
        $body = $callback instanceof Expr\Closure ? $analyser->walkBody($callback, $this->scope)->result : $analyser->expr($callback->expr);
        $throwPoints = array_map(
            fn (ThrowPoint $point): ThrowPoint => $point->isExplicit()
                ? ThrowPoint::createExplicit($this->scope, $point->getType(), $callback, $point->canContainAnyThrowable())
                : ThrowPoint::createImplicit($this->scope, $callback),
            $body->throwPoints,
        );

        return $this->callbackFlows[$callback] = new FlowResult(false, false, [], $throwPoints, $body->impurePoints);
    }

    /**
     * @return list<array{0: Expr, 1: bool, 2?: true}> each sub-expression, whether it may not be
     *                                                   evaluated, and whether its impure points are dropped
     */
    private function children(Expr $expr): array
    {
        return match (true) {
            $expr instanceof Expr\BinaryOp\BooleanAnd, $expr instanceof Expr\BinaryOp\BooleanOr,
            $expr instanceof Expr\BinaryOp\LogicalAnd, $expr instanceof Expr\BinaryOp\LogicalOr,
            $expr instanceof Expr\BinaryOp\Coalesce => [[$expr->left, false], [$expr->right, true]],
            $expr instanceof Expr\AssignOp\Coalesce => [...$this->assignTarget($expr->var), [$expr->expr, true]],
            $expr instanceof Expr\Ternary => [[$expr->cond, false], ...(null === $expr->if ? [] : [[$expr->if, true]]), [$expr->else, true]],
            $expr instanceof Expr\Match_ => [[$expr->cond, false], ...array_merge(...array_map(
                static fn (Node\MatchArm $arm): array => [...array_map(static fn (Expr $cond): array => [$cond, true], $arm->conds ?? []), [$arm->body, true]],
                $expr->arms,
            ))],
            $expr instanceof Expr\NullsafeMethodCall => [[$expr->var, false], ...self::args($expr, true)],
            $expr instanceof Expr\MethodCall => [[$expr->var, false], ...self::args($expr, false)],
            $expr instanceof Expr\StaticCall => [...($expr->class instanceof Expr ? [[$expr->class, false]] : []), ...self::args($expr, false)],
            $expr instanceof Expr\FuncCall => [...($expr->name instanceof Expr ? [[$expr->name, false]] : []), ...self::args($expr, false)],
            $expr instanceof Expr\New_ => [...($expr->class instanceof Expr ? [[$expr->class, false]] : []), ...self::args($expr, false)],
            $expr instanceof Expr\Assign, $expr instanceof Expr\AssignRef, $expr instanceof Expr\AssignOp => [...$this->assignTarget($expr->var), [$expr->expr, false]],
            default => self::subExpressions($expr),
        };
    }

    /**
     * The sub-expressions of an assignment target that are evaluated: not the target itself.
     *
     * @return list<array{0: Expr, 1: bool, 2?: true}>
     */
    private function assignTarget(Expr $var): array
    {
        return match (true) {
            $var instanceof Expr\PropertyFetch => [[$var->var, false], ...($var->name instanceof Expr ? [[$var->name, false]] : [])],
            $var instanceof Expr\StaticPropertyFetch => $var->class instanceof Expr ? [[$var->class, false]] : [],
            // The array written to is read: $_SESSION['k'] = … accesses a superglobal, and
            // $this->items[] = … reads the property (AssignHandler::prepareTarget()).
            $var instanceof Expr\ArrayDimFetch => [
                ...($var->var instanceof Expr\Variable || $var->var instanceof Expr\PropertyFetch || $var->var instanceof Expr\NullsafePropertyFetch ? [[$var->var, false]] : $this->assignTarget($var->var)),
                ...(null === $var->dim ? [] : [[$var->dim, false, true]]),
            ],
            $var instanceof Expr\Variable => $var->name instanceof Expr ? [[$var->name, false]] : [],
            $var instanceof Expr\List_ => array_merge(...array_map(
                fn (?Node\ArrayItem $item): array => null === $item ? [] : [...(null === $item->key ? [] : [[$item->key, false]]), ...$this->assignTarget($item->value)],
                $var->items,
            )),
            default => [],
        };
    }

    /**
     * @return list<array{Expr, bool}>
     */
    private static function args(Expr\CallLike $call, bool $conditional): array
    {
        if ($call->isFirstClassCallable()) {
            return [];
        }

        return array_values(array_map(static fn (Node\Arg $arg): array => [$arg->value, $conditional], $call->getArgs()));
    }

    /**
     * @return list<array{Expr, bool}>
     */
    private static function subExpressions(Expr $expr): array
    {
        $children = [];
        foreach ($expr->getSubNodeNames() as $name) {
            foreach (\is_array($expr->{$name}) ? $expr->{$name} : [$expr->{$name}] as $sub) {
                if ($sub instanceof Expr) {
                    $children[] = [$sub, false];
                } elseif ($sub instanceof Node\ArrayItem) {
                    if (null !== $sub->key) {
                        $children[] = [$sub->key, false];
                    }
                    $children[] = [$sub->value, false];
                } elseif ($sub instanceof Node\Arg) {
                    $children[] = [$sub->value, false];
                } elseif ($sub instanceof Node\InterpolatedStringPart) {
                    continue;
                }
            }
        }

        return $children;
    }

    /**
     * The points an expression records itself, beyond its sub-expressions', and whether it
     * terminates by itself.
     *
     * @return array{FlowResult, bool}
     */
    private function own(Expr $expr, bool $inThrow): array
    {
        $impure = [];
        $throw = [];
        $terminates = false;
        $hasYield = false;

        switch (true) {
            case $expr instanceof Expr\MethodCall:
            case $expr instanceof Expr\NullsafeMethodCall:
            case $expr instanceof Expr\StaticCall:
            case $expr instanceof Expr\FuncCall:
            case $expr instanceof Expr\New_:
                if (!$expr->isFirstClassCallable()) {
                    [$impure, $throw, $terminates] = $this->call($expr, $inThrow);
                    if ($terminates) {
                        $this->neverReturningCalls[spl_object_id($expr)] = true;
                    }
                }
                break;
            case $expr instanceof Expr\Throw_:
                // ThrowHandler
                $throw[] = ThrowPoint::createExplicit($this->scope, $this->scope->getType($expr->expr), $expr, false);
                $terminates = true;
                break;
            case $expr instanceof Expr\Exit_:
                // ExitHandler
                $identifier = Expr\Exit_::KIND_DIE === $expr->getAttribute('kind') ? 'die' : 'exit';
                $impure[] = $this->impure($expr, $identifier, $identifier, true);
                $terminates = true;
                break;
            case $expr instanceof Expr\Print_:
                $impure[] = $this->impure($expr, 'print', 'print', true);
                break;
            case $expr instanceof Expr\Yield_:
            case $expr instanceof Expr\YieldFrom:
                $this->yields[] = $expr;
                $hasYield = true;
                $identifier = $expr instanceof Expr\Yield_ ? 'yield' : 'yieldFrom';
                $impure[] = $this->impure($expr, $identifier, $expr instanceof Expr\Yield_ ? 'yield' : 'yield from', true);
                $throw[] = ThrowPoint::createImplicit($this->scope, $expr);
                break;
            case $expr instanceof Expr\Include_:
                $identifier = \in_array($expr->type, [Expr\Include_::TYPE_INCLUDE, Expr\Include_::TYPE_INCLUDE_ONCE], true) ? 'include' : 'require';
                $impure[] = $this->impure($expr, $identifier, $identifier, true);
                $throw[] = ThrowPoint::createImplicit($this->scope, $expr);
                break;
            case $expr instanceof Expr\Eval_:
                $impure[] = $this->impure($expr, 'eval', 'eval', true);
                $throw[] = ThrowPoint::createImplicit($this->scope, $expr);
                break;
            case $expr instanceof Expr\ShellExec:
                $impure[] = $this->impure($expr, 'shellExec', 'shell execution', true);
                break;
            case $expr instanceof Expr\StaticPropertyFetch:
                $impure[] = $this->impure($expr, 'staticPropertyAccess', 'static property access', true);
                break;
            case $expr instanceof Expr\Variable:
                if (\is_string($expr->name) && \in_array($expr->name, Scope::SUPERGLOBAL_VARIABLES, true)) {
                    $impure[] = $this->impure($expr, 'superglobal', 'access to superglobal variable', true);
                }
                break;
            case $expr instanceof Expr\BinaryOp\Div:
            case $expr instanceof Expr\BinaryOp\Mod:
                // BinaryOpHandler
                if (!$this->scope->getType($expr->right)->toNumber()->isSuperTypeOf(new ConstantIntegerType(0))->no()) {
                    $throw[] = ThrowPoint::createExplicit($this->scope, new ObjectType(\DivisionByZeroError::class), $expr, false);
                }
                break;
            case $expr instanceof Expr\ArrayDimFetch:
                // ArrayDimFetchHandler: reading an ArrayAccess offset calls offsetGet()
                if ($this->mayBeArrayAccess($expr->var)) {
                    $throw = $this->throwPointsForCallOnType($this->scope->getType($expr->var), 'offsetGet', $inThrow);
                }
                break;
            case $expr instanceof Expr\Isset_:
                // IssetHandler: isset($a[…]) calls offsetExists()
                foreach ($expr->vars as $var) {
                    if (!$var instanceof Expr\ArrayDimFetch) {
                        continue;
                    }
                    if ($this->mayBeArrayAccess($var->var)) {
                        $throw = [...$throw, ...$this->throwPointsForCallOnType($this->scope->getType($var->var), 'offsetExists', $inThrow)];
                    }
                }
                break;
            case ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) && $expr->name instanceof Expr:
                // PropertyFetchHandler: a property read by a dynamic name may run a get hook
                $throw = $this->dynamicPropertyThrowPoints($expr);
                break;
            case $expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch:
                // PropertyFetchHandler: reading a declared property may run its get hook
                [$throw, $impure] = $this->propertyHookPoints($expr);
                break;
            case $expr instanceof Expr\Match_:
                // MatchHandler
                if (!$this->isExhaustive($expr)) {
                    $throw[] = ThrowPoint::createExplicit($this->scope, new ObjectType(\UnhandledMatchError::class), $expr, false);
                }
                break;
        }

        if ($expr instanceof Expr\PreInc || $expr instanceof Expr\PostInc || $expr instanceof Expr\PreDec || $expr instanceof Expr\PostDec) {
            // IncDec handlers: a virtual assignment of the variable
            $this->propertyWrite($expr->var, $expr, false);
        }

        if ($expr instanceof Expr\Assign || $expr instanceof Expr\AssignRef || $expr instanceof Expr\AssignOp) {
            $impure = [...$impure, ...$this->assign($expr)];
            $throw = [...$throw, ...($expr->var instanceof Expr\List_
                ? $this->destructure($expr->var, $this->scope->getType($expr->expr), $inThrow)
                : $this->writeThrowPoints($expr->var, $expr instanceof Expr\AssignOp ? $expr : $expr->expr, $inThrow))];
            if (($expr instanceof Expr\AssignOp\Div || $expr instanceof Expr\AssignOp\Mod) && !$this->scope->getType($expr->expr)->toNumber()->isSuperTypeOf(new ConstantIntegerType(0))->no()) {
                $throw[] = ThrowPoint::createExplicit($this->scope, new ObjectType(\DivisionByZeroError::class), $expr, false);
            }
        }

        return [new FlowResult($hasYield, false, [], $throw, $impure), $terminates];
    }

    /**
     * AssignHandler: writing a superglobal is impure; writing a property is a PropertyAssignNode,
     * which the body records apart, unless a constructor initialises its own object.
     *
     * @return list<ImpurePoint>
     */
    private function assign(Expr\Assign|Expr\AssignRef|Expr\AssignOp $expr): array
    {
        $var = $expr->var;
        if ($var instanceof Expr\Variable && \is_string($var->name) && \in_array($var->name, Scope::SUPERGLOBAL_VARIABLES, true)) {
            return [$this->impure($var, 'superglobal', 'assign to superglobal variable', true)];
        }

        $points = [];
        if ($expr instanceof Expr\AssignRef) {
            $referenced = $expr->expr;
            while ($referenced instanceof Expr\ArrayDimFetch) {
                $referenced = $referenced->var;
            }
            if ($referenced instanceof Expr\PropertyFetch || $referenced instanceof Expr\StaticPropertyFetch) {
                $points[] = $this->impure($expr, 'propertyAssignByRef', 'property assignment by reference', false);
            }
        }

        if (!$var instanceof Expr\List_) {
            $this->propertyWrite($var, $expr->expr, $expr instanceof Expr\AssignOp);
        }

        return $points;
    }

    /**
     * AssignHandler on `[…] = $value`: each item is assigned the value's offset.
     *
     * @return list<ThrowPoint> what writing the items may throw
     */
    private function destructure(Expr\List_ $list, Type $valueType, bool $inThrow): array
    {
        $throwPoints = [];
        foreach ($list->items as $i => $item) {
            if (null === $item) {
                continue;
            }
            $offsetType = $valueType->getOffsetValueType(null === $item->key ? new ConstantIntegerType($i) : $this->scope->getType($item->key));
            if ($item->value instanceof Expr\List_) {
                $throwPoints = [...$throwPoints, ...$this->destructure($item->value, $offsetType, $inThrow)];
            } else {
                $this->propertyWrite($item->value, new TypeExpr($offsetType), false);
                $throwPoints = [...$throwPoints, ...$this->writeThrowPoints($item->value, new TypeExpr($offsetType), $inThrow)];
            }
        }

        return $throwPoints;
    }

    /**
     * AssignHandler: what writing a target may throw. An ArrayAccess offset calls offsetSet(); a
     * property named dynamically may have a set hook; a property the holder does not declare
     * goes through __set().
     *
     * @return list<ThrowPoint>
     */
    private function writeThrowPoints(Expr $var, Expr $assigned, bool $inThrow): array
    {
        if ($var instanceof Expr\List_) {
            return [];
        }

        if ($var instanceof Expr\ArrayDimFetch) {
            return $this->mayBeArrayAccess($var->var) ? $this->throwPointsForCallOnType($this->scope->getType($var->var), 'offsetSet', $inThrow) : [];
        }

        if (!$var instanceof Expr\PropertyFetch) {
            return [];
        }

        $throwPoints = $var->name instanceof Expr ? $this->dynamicPropertyThrowPoints($var) : [];
        $holderType = $this->scope->getType($var->var);
        $name = $var->name instanceof Node\Identifier ? $var->name->toString() : null;
        $declared = null !== $name && $holderType->hasInstanceProperty($name)->yes();
        if (!$declared && !$holderType->hasMethod('__set')->no()) {
            $throwPoints = [...$throwPoints, ...$this->throwPointsForCallOnType($holderType, '__set', $inThrow)];
        }
        if (null === $name || !$declared) {
            return $throwPoints;
        }

        $declaringClass = $holderType->getInstanceProperty($name, new OutOfClassScope())->getDeclaringClass();
        if (!$declaringClass->hasNativeProperty($name)) {
            return $throwPoints;
        }
        $nativeProperty = $declaringClass->getNativeProperty($name);
        if (!$this->acceptsAssigned($nativeProperty->getNativeType(), $this->scope->getType($assigned))) {
            // AssignHandler: a value the property's native type may refuse is a TypeError
            $throwPoints[] = ThrowPoint::createExplicit($this->scope, new ObjectType(\TypeError::class), $assigned, false);
        }

        return [...$throwPoints, ...$this->hookThrowPoints($var, $nativeProperty, 'set')];
    }

    /**
     * AssignHandler: whether a property's native type surely takes the assigned value, without
     * coercion; a mixed value is never sure.
     */
    private function acceptsAssigned(Type $nativeType, Type $assignedType): bool
    {
        if ($nativeType->isSuperTypeOf($assignedType)->yes()) {
            return true;
        }
        if ($assignedType instanceof MixedType) {
            return false;
        }
        foreach (TypeUtils::flattenTypes($assignedType->toCoercedArgumentType(true)) as $type) {
            if (!$nativeType->accepts($type, true)->yes()) {
                return false;
            }
        }

        return true;
    }

    /**
     * PropertyFetchHandler: what reading a declared property may throw and do through its get
     * hook, when property hooks may exist.
     *
     * @return array{list<ThrowPoint>, list<ImpurePoint>}
     */
    private function propertyHookPoints(Expr\PropertyFetch|Expr\NullsafePropertyFetch $fetch): array
    {
        if (!$fetch->name instanceof Node\Identifier || !$this->mayHaveHooks($fetch)) {
            return [[], []];
        }
        $name = $fetch->name->toString();
        $holderType = $this->scope->getType($fetch->var);
        if ($fetch instanceof Expr\NullsafePropertyFetch) {
            $holderType = TypeCombinator::removeNull($holderType);
        }
        // MutatingScope::getInstancePropertyReflection()
        if ($holderType instanceof UnionType) {
            $holderType = $holderType->filterTypes(static fn (Type $type): bool => $type->hasInstanceProperty($name)->yes());
        }
        if ($holderType instanceof NeverType || !$holderType->hasInstanceProperty($name)->yes()) {
            return [[], []];
        }
        $declaringClass = $holderType->getInstanceProperty($name, new OutOfClassScope())->getDeclaringClass();
        if (!$declaringClass->hasNativeProperty($name)) {
            return [[], []];
        }
        $nativeProperty = $declaringClass->getNativeProperty($name);
        $impure = [];
        if ($nativeProperty->hasHook('get') && $nativeProperty->getHook('get')->hasSideEffects()->yes()) {
            // NodeScopeResolver::getImpurePointsFromPropertyHook()
            $impure[] = $this->impure($fetch, 'propertyHookCall', sprintf('call to get hook of property %s::$%s', $nativeProperty->getDeclaringClass()->getDisplayName(), $nativeProperty->getName()), true);
        }

        return [$this->hookThrowPoints($fetch, $nativeProperty, 'get'), $impure];
    }

    /**
     * PropertyHookThrowPointsResolver: a hook throws what it declares; a property without the
     * hook may still get one in a subclass unless it is private or final.
     *
     * @param 'get'|'set' $hookName
     *
     * @return list<ThrowPoint>
     */
    private function hookThrowPoints(Expr\PropertyFetch|Expr\NullsafePropertyFetch $fetch, PhpPropertyReflection $property, string $hookName): array
    {
        if (!$this->mayHaveHooks($fetch)) {
            return [];
        }
        if (!$property->hasHook($hookName)) {
            $declaringClass = $property->getDeclaringClass();
            if ($property->isPrivate() || $property->isFinal()->yes() || $declaringClass->isFinal() || !$this->implicitThrows) {
                return [];
            }

            return [ThrowPoint::createImplicit($this->scope, $fetch)];
        }

        $throwType = $property->getHook($hookName)->getThrowType();
        if (null !== $throwType) {
            return $throwType->isVoid()->yes() ? [] : [ThrowPoint::createExplicit($this->scope, $throwType, $fetch, true)];
        }

        return $this->implicitThrows ? [ThrowPoint::createImplicit($this->scope, $fetch)] : [];
    }

    /**
     * Whether property hooks may exist for the analysed PHP version, as the handlers ask it.
     */
    private function mayHaveHooks(Expr $at): bool
    {
        $supportsPropertyHooks = $this->scope->withPhpVersionAt($at)->getPhpVersion()->supportsPropertyHooks();

        return $this->checkWholePhpVersionRange ? !$supportsPropertyHooks->no() : $supportsPropertyHooks->yes();
    }

    /**
     * PropertyFetchHandler and AssignHandler: a property named dynamically may be hooked.
     *
     * @return list<ThrowPoint>
     */
    private function dynamicPropertyThrowPoints(Expr\PropertyFetch|Expr\NullsafePropertyFetch $fetch): array
    {
        return $this->mayHaveHooks($fetch) ? [ThrowPoint::createImplicit($this->scope, $fetch)] : [];
    }

    /**
     * ArgumentsHandler: an argument passed by reference is written back, through
     * AssignHandler::processVirtualAssign(); a property passed so is a property assignment.
     */
    private function byReferenceWrites(Expr\CallLike $call, ParametersAcceptor $variant): void
    {
        $parameters = $variant->getParameters();
        foreach ($call->getArgs() as $i => $arg) {
            if ($arg->unpack) {
                continue;
            }
            $name = $arg->name?->toString();
            $parameter = null !== $name
                ? (array_values(array_filter($parameters, static fn (ParameterReflection $p): bool => $p->getName() === $name))[0] ?? null)
                : ($parameters[$i] ?? ([] !== $parameters && $variant->isVariadic() ? $parameters[\count($parameters) - 1] : null));
            if (null === $parameter || !$parameter->passedByReference()->createsNewVariable()
                || ($arg->value instanceof Expr\Variable && 'this' === $arg->value->name)) {
                continue;
            }
            $written = $parameter instanceof ExtendedParameterReflection && null !== $parameter->getOutType() ? $parameter->getOutType() : $parameter->getType();
            $this->propertyWrite($arg->value, new TypeExpr($written), false);
        }
    }

    /**
     * FuncCallScopeEffectsHelper: the array functions that change their first argument assign it.
     */
    private function arrayFunctionWrite(Expr\FuncCall $call, FunctionReflection $function): void
    {
        $minimumArgs = match (strtolower($function->getName())) {
            'array_pop', 'array_shift', 'shuffle', 'sort', 'rsort', 'usort',
            'natcasesort', 'natsort', 'arsort', 'asort', 'ksort', 'krsort', 'uasort', 'uksort' => 1,
            'array_push', 'array_unshift', 'array_splice' => 2,
            default => null,
        };
        $args = $call->getArgs();
        if (null !== $minimumArgs && \count($args) >= $minimumArgs) {
            $this->propertyWrite($args[0]->value, new TypeExpr($this->scope->getType($args[0]->value)), false);
        }
    }

    /**
     * AssignHandler: writing a property, or an array element of one, is a PropertyAssignNode,
     * unless a constructor initialises its own object.
     */
    private function propertyWrite(Expr $var, Expr $assigned, bool $assignOp): void
    {
        while ($var instanceof Expr\ArrayDimFetch) {
            // An ArrayAccess object property is written through offsetSet(), not assigned.
            if ((new ObjectType(\ArrayAccess::class))->isSuperTypeOf($this->scope->getType($var->var))->yes() && !$this->scope->getType($var->var)->isArray()->yes()) {
                return;
            }
            $var = $var->var;
        }

        if (!$var instanceof Expr\PropertyFetch && !$var instanceof Expr\StaticPropertyFetch) {
            return;
        }

        $inOwnConstructor = $this->function instanceof Stmt\ClassMethod
            && '__construct' === $this->function->name->toLowerString()
            && $var instanceof Expr\PropertyFetch
            && $var->var instanceof Expr\Variable && 'this' === $var->var->name;
        if (!$inOwnConstructor) {
            $this->propertyAssigns[] = $this->impure(new PropertyAssignNode($var, $assigned, $assignOp), 'propertyAssign', 'property assignment', true);
        }
    }

    /**
     * The impure points and throw point of a call, and whether it never returns, as
     * MethodCallHandler, StaticCallHandler, FuncCallHandler and NewHandler compute them.
     *
     * @return array{list<ImpurePoint>, list<ThrowPoint>, bool}
     */
    private function call(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall|Expr\New_ $call, bool $inThrow): array
    {
        if ($call instanceof Expr\New_) {
            return $this->new($call, $inThrow);
        }

        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr) {
            return $this->callableCall($call, $inThrow);
        }

        $receiverThrow = $call instanceof Expr\StaticCall && $call->class instanceof Expr ? $this->staticReceiverThrowPoints($call, $inThrow) : [];
        $callee = $this->callee($call);
        if (null === $callee) {
            [$identifier, $description] = $call instanceof Expr\FuncCall ? ['functionCall', 'call to unknown function'] : ['methodCall', 'call to unknown method'];

            return [
                [$this->impure($call, $identifier, $description, false)],
                // On `$x::m()`, StaticCallHandler leaves the throw points to the receiver's walk.
                $call instanceof Expr\StaticCall && $call->class instanceof Expr
                    ? $receiverThrow
                    : ($this->implicitThrows ? [ThrowPoint::createImplicit($this->scope, $call)] : []),
                false,
            ];
        }

        $variant = ParametersAcceptorSelector::selectFromArgs($this->scope, $call->getArgs(), $callee->getVariants(), $callee->getNamedArgumentsVariants());
        $this->byReferenceWrites($call, $variant);
        if ($call instanceof Expr\FuncCall && $callee instanceof FunctionReflection) {
            $this->arrayFunctionWrite($call, $callee);
        }
        $point = SimpleImpurePoint::createFromVariant($callee, $variant, $this->scope, $this->argsWithCallbackPurity($call->getArgs(), $variant), $this->callSideEffects($callee, $variant, $call));
        $impure = null === $point ? [] : [new ImpurePoint($this->scope, $call, $point->getIdentifier(), $point->getDescription(), $point->isCertain(), $point->getSideEffects())];
        // The throw point follows the method; only termination depends on the call being made.
        $returnsNever = self::returnsExplicitNever($variant);
        $throwPoint = $this->callThrowPoint($callee, $variant, $call, $inThrow, $returnsNever);

        return [$impure, [...$receiverThrow, ...(null === $throwPoint ? [] : [$throwPoint])], $returnsNever && !$this->mayShortCircuit($call)];
    }

    /**
     * StaticCallHandler on `$x::m()`: the call is also walked on the receiver's class, without
     * arguments or position; a receiver of several classes may throw implicitly.
     *
     * @return list<ThrowPoint>
     */
    private function staticReceiverThrowPoints(Expr\StaticCall $call, bool $inThrow): array
    {
        \assert($call->class instanceof Expr);
        $classType = $this->scope->getType($call->class);
        $classNames = $classType->getObjectClassNames();
        if (1 !== \count($classNames)) {
            $classNames = $classType->getObjectTypeOrClassStringObjectType()->getObjectClassNames();
        }
        if (1 !== \count($classNames)) {
            return [ThrowPoint::createImplicit($this->scope, $call)];
        }

        return $this->call(new Expr\StaticCall(new Node\Name\FullyQualified($classNames[0]), $call->name), $inThrow)[1];
    }

    /**
     * FuncCallHandler on `$callback(…)`: an invokable object is called through __invoke();
     * otherwise the callable type's own throw and impure points, and one implicit throw point,
     * as for any call without a function reflection.
     *
     * @return array{list<ImpurePoint>, list<ThrowPoint>, bool}
     */
    private function callableCall(Expr\FuncCall $call, bool $inThrow): array
    {
        \assert($call->name instanceof Expr);
        $nameType = $this->scope->getType($call->name);
        $impure = [];
        $throw = [];
        $returnsNever = false;

        if ($nameType->isObject()->yes() && $nameType->isCallable()->yes() && (new ObjectType(\Closure::class))->isSuperTypeOf($nameType)->no()) {
            [$impure, $throw, $returnsNever] = $this->call(new Expr\MethodCall($call->name, '__invoke', $call->args, $call->getAttributes()), $inThrow);
        } elseif (!$nameType->isCallable()->no()) {
            $acceptor = ParametersAcceptorSelector::combineVariantsForNormalization($call->getArgs(), $nameType->getCallableParametersAcceptors($this->scope), null);
            if ($acceptor instanceof CallableParametersAcceptor) {
                foreach ($acceptor->getThrowPoints() as $throwPoint) {
                    if ($throwPoint->isExplicit()) {
                        $throw[] = ThrowPoint::createExplicit($this->scope, $throwPoint->getType(), $call, $throwPoint->canContainAnyThrowable());
                    } elseif ($this->implicitThrows) {
                        $throw[] = ThrowPoint::createImplicit($this->scope, $call);
                    }
                }
                foreach (SimpleImpurePoint::narrowByConditionalPurity($acceptor->getImpurePoints(), $acceptor, $this->scope, $call->getArgs()) as $impurePoint) {
                    $impure[] = new ImpurePoint($this->scope, $call, $impurePoint->getIdentifier(), $impurePoint->getDescription(), $impurePoint->isCertain());
                }
            }
            $returnsNever = self::returnsExplicitNever($acceptor);
        }
        $throw[] = ThrowPoint::createImplicit($this->scope, $call);

        $replayed = $this->replayClosureOrigins($call, $nameType, $inThrow);
        if (null !== $replayed) {
            // The callee's throw points depend on the arguments; the closure's impure points stay.
            [$throw, $replayedNever] = $replayed;
            $returnsNever = $returnsNever || $replayedNever;
        }

        return [$impure, $throw, $returnsNever];
    }

    /**
     * ClosureOriginCallReplay: calling a closure made from a function or method calls that
     * callee, so the call takes the callee's throw points, with the closure call's arguments.
     * Null when a member of the type is not such a closure.
     *
     * @return array{list<ThrowPoint>, bool}|null the throw points, and whether every callee never returns
     */
    private function replayClosureOrigins(Expr\FuncCall $call, Type $calleeType, bool $inThrow): ?array
    {
        $origins = [];
        $throw = [];
        $returnsNever = true;
        foreach ($calleeType instanceof UnionType ? $calleeType->getTypes() : [$calleeType] as $member) {
            $origin = $member instanceof ClosureType ? $member->getOrigin() : null;
            if (null === $origin) {
                return null;
            }
            foreach ($origins as $seen) {
                if ($seen->equals($origin)) {
                    continue 2;
                }
            }
            $replay = $origin->createCall($call, $member);
            if (!$replay instanceof Expr\FuncCall && !$replay instanceof Expr\MethodCall && !$replay instanceof Expr\StaticCall) {
                return null;
            }
            $origins[] = $origin;
            [, $replayThrow, $replayNever] = $this->call($replay, $inThrow);
            $throw = [...$throw, ...$replayThrow];
            $returnsNever = $returnsNever && $replayNever;
        }

        return [] === $origins ? null : [$throw, $returnsNever];
    }

    /**
     * Whether `$expr[…]` may go through ArrayAccess, as the handlers check it.
     */
    private function mayBeArrayAccess(Expr $expr): bool
    {
        $type = $this->scope->getType($expr);

        return !$type->isArray()->yes() && !(new ObjectType(\ArrayAccess::class))->isSuperTypeOf($type)->no();
    }

    /**
     * MethodThrowPointHelper::getThrowPointsForCallOnType(): what calling an implicit method
     * (offsetGet() on `$a[…]`, offsetExists() in isset()) may throw.
     *
     * @return list<ThrowPoint>
     */
    private function throwPointsForCallOnType(Type $type, string $methodName, bool $inThrow): array
    {
        // Like PHPStan's, the synthetic call has no position: a rule placing an error on it
        // gets line -1, which falls back to the node's line.
        $call = new Expr\MethodCall(new TypeExpr($type), $methodName);
        if ($type instanceof UnionType) {
            $type = $type->filterTypes(static fn (Type $member): bool => $member->hasMethod($methodName)->yes());
        }
        if ($type instanceof NeverType || !$type->hasMethod($methodName)->yes()) {
            return [ThrowPoint::createImplicit($this->scope, $call)];
        }

        $method = $type->getMethod($methodName, new OutOfClassScope());
        $variant = ParametersAcceptorSelector::combineVariantsForNormalization([], $method->getVariants(), $method->getNamedArgumentsVariants());
        $throwPoint = $this->callThrowPoint($method, $variant, $call, $inThrow, self::returnsExplicitNever($variant));

        return null === $throwPoint ? [] : [$throwPoint];
    }

    /**
     * MethodThrowPointHelper::getThrowPoint() and FuncCallHandler::getFunctionThrowPoint().
     */
    private function callThrowPoint(ExtendedMethodReflection|FunctionReflection $callee, ParametersAcceptor $variant, Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall $call, bool $inThrow, bool $returnsNever): ?ThrowPoint
    {
        $throwType = $this->dynamicThrowType($callee, $call);
        if (false !== $throwType) {
            return null === $throwType || $throwType->isVoid()->yes() ? null : ThrowPoint::createExplicit($this->scope, $throwType, $call, false);
        }

        if (($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall) && $callee instanceof ExtendedMethodReflection
            && \in_array($callee->getName(), ['invoke', 'invokeArgs'], true)
            && \in_array($callee->getDeclaringClass()->getName(), [\ReflectionMethod::class, \ReflectionFunction::class], true)) {
            return ThrowPoint::createImplicit($this->scope, $call);
        }

        $throwType = $callee->getThrowType();
        if (null !== $throwType) {
            $throwType = ConditionalTypeResolver::resolveForCall($throwType, $variant, $call->getArgs(), $this->scope);
        }
        $throwType ??= $returnsNever ? new ObjectType(\Throwable::class) : null;
        if (null !== $throwType) {
            return $throwType->isVoid()->yes() ? null : ThrowPoint::createExplicit($this->scope, $throwType, $call, true);
        }

        if (!$this->implicitThrows) {
            return null;
        }

        // A built-in function called without arguments, and with no required parameter, does not throw.
        if ($callee instanceof FunctionReflection && $callee->isBuiltin() && [] === $call->getArgs()
            && [] === array_filter($variant->getParameters(), static fn ($parameter): bool => !$parameter->isOptional())) {
            return null;
        }

        if ($inThrow && (new ObjectType(\Throwable::class))->isSuperTypeOf($variant->getReturnType())->yes()) {
            return null;
        }

        return ThrowPoint::createImplicit($this->scope, $call);
    }

    /**
     * The side effects an extension describes the call with (FuncCallHandler, MethodCallHandler,
     * StaticCallHandler), its arguments in parameter order; null when none does.
     */
    private function callSideEffects(ExtendedMethodReflection|FunctionReflection $callee, ParametersAcceptor $variant, Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall $call): ?SideEffects
    {
        if ($callee instanceof FunctionReflection) {
            $normalized = $call instanceof Expr\FuncCall ? ArgumentsNormalizer::reorderFuncArguments($variant, $call) ?? $call : null;

            return null === $normalized ? null : $this->sideEffectsExtensions->getFunctionCallSideEffects($callee, $normalized, $this->scope);
        }
        if ($call instanceof Expr\StaticCall) {
            return $this->sideEffectsExtensions->getStaticCallSideEffects($callee, ArgumentsNormalizer::reorderStaticCallArguments($variant, $call) ?? $call, $this->scope);
        }
        if ($call instanceof Expr\NullsafeMethodCall) {
            $call = new Expr\MethodCall($call->var, $call->name, $call->args, $call->getAttributes());
        }

        return $call instanceof Expr\MethodCall
            ? $this->sideEffectsExtensions->getMethodCallSideEffects($callee, ArgumentsNormalizer::reorderMethodArguments($variant, $call) ?? $call, $this->scope)
            : null;
    }

    /**
     * The throw type a dynamic throw type extension gives, null for "does not throw", false
     * when no extension supports the callee.
     */
    private function dynamicThrowType(ExtendedMethodReflection|FunctionReflection $callee, Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall $call): Type|false|null
    {
        if ($callee instanceof FunctionReflection) {
            if (!$call instanceof Expr\FuncCall) {
                return false;
            }
            foreach ($this->functionThrowTypeExtensions as $extension) {
                if ($extension->isFunctionSupported($callee)) {
                    return $extension->getThrowTypeFromFunctionCall($callee, $call, $this->scope);
                }
            }

            return false;
        }

        // Like NullsafeMethodCallHandler, extensions see `$a?->b()` as `$a->b()`.
        if ($call instanceof Expr\NullsafeMethodCall) {
            $call = new Expr\MethodCall($call->var, $call->name, $call->args, $call->getAttributes());
        }

        if ($call instanceof Expr\MethodCall) {
            foreach ($this->methodThrowTypeExtensions as $extension) {
                if ($extension->isMethodSupported($callee)) {
                    return $extension->getThrowTypeFromMethodCall($callee, $call, $this->scope);
                }
            }
        } elseif ($call instanceof Expr\StaticCall) {
            foreach ($this->staticMethodThrowTypeExtensions as $extension) {
                if ($extension->isStaticMethodSupported($callee)) {
                    return $extension->getThrowTypeFromStaticMethodCall($callee, $call, $this->scope);
                }
            }
        }

        return false;
    }

    /**
     * NewHandler: the constructor's purity and throw type; an unknown class may do anything.
     *
     * @return array{list<ImpurePoint>, list<ThrowPoint>, bool}
     */
    private function new(Expr\New_ $new, bool $inThrow): array
    {
        $className = $new->class instanceof Node\Name ? $this->scope->resolveName($new->class) : null;
        if (null === $className || !$this->reflectionProvider->hasClass($className)) {
            return [
                [$this->impure($new, 'new', 'instantiation of unknown class', false)],
                [ThrowPoint::createImplicit($this->scope, $new)],
                false,
            ];
        }

        $class = $this->reflectionProvider->getClass($className);
        if (!$class->hasConstructor()) {
            return [[], [], false];
        }

        $constructor = $class->getConstructor();
        $variant = ParametersAcceptorSelector::selectFromArgs($this->scope, $new->getArgs(), $constructor->getVariants(), $constructor->getNamedArgumentsVariants());

        $impure = [];
        if (!$constructor->hasSideEffects()->no()) {
            $impure[] = $this->impure($new, 'new', sprintf('instantiation of class %s', $constructor->getDeclaringClass()->getDisplayName()), $constructor->isPure()->no());
        }

        $throw = [];
        $throwType = $this->constructorThrowType($constructor, $variant, $new, $class->getName());
        if (false !== $throwType) {
            if (null !== $throwType && !$throwType->isVoid()->yes()) {
                $throw[] = ThrowPoint::createExplicit($this->scope, $throwType, $new, false);
            }
        } elseif (null !== ($throwType = $constructor->getThrowType())) {
            $throwType = ConditionalTypeResolver::resolveForCall($throwType, $variant, $new->getArgs(), $this->scope);
            if (!$throwType->isVoid()->yes()) {
                $throw[] = ThrowPoint::createExplicit($this->scope, $throwType, $new, true);
            }
        } elseif ($this->implicitThrows && !($inThrow && $constructor->getDeclaringClass()->is(\Throwable::class))) {
            $throw[] = ThrowPoint::createImplicit($this->scope, $new);
        }

        return [$impure, $throw, self::returnsExplicitNever($variant)];
    }

    /**
     * NewHandler::getConstructorThrowPoint(): a constructor's dynamic throw type extension sees
     * the instantiation as a static call to __construct, its arguments in parameter order.
     */
    private function constructorThrowType(ExtendedMethodReflection $constructor, ParametersAcceptor $variant, Expr\New_ $new, string $className): Type|false|null
    {
        $call = ArgumentsNormalizer::reorderStaticCallArguments($variant, new Expr\StaticCall(new Node\Name\FullyQualified($className), $constructor->getName(), $new->getArgs()));
        if (null === $call) {
            return false;
        }
        foreach ($this->staticMethodThrowTypeExtensions as $extension) {
            if ($extension->isStaticMethodSupported($constructor)) {
                return $extension->getThrowTypeFromStaticMethodCall($constructor, $call, $this->scope);
            }
        }

        return false;
    }

    private function callee(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall $call): ExtendedMethodReflection|FunctionReflection|null
    {
        if ($call instanceof Expr\FuncCall) {
            return $call->name instanceof Node\Name && $this->reflectionProvider->hasFunction($call->name, $this->scope)
                ? $this->reflectionProvider->getFunction($call->name, $this->scope)
                : null;
        }

        if (!$call->name instanceof Node\Identifier) {
            return null;
        }

        $type = match (true) {
            $call instanceof Expr\StaticCall => $call->class instanceof Node\Name
                ? new ObjectType($this->scope->resolveName($call->class))
                : $this->scope->getType($call->class)->getObjectTypeOrClassStringObjectType(),
            default => $this->scope->getType($call->var),
        };

        return self::methodOn($type, $call->name->toString());
    }

    /**
     * MutatingScope::getMethodReflection(): on a union, the members that have the method.
     */
    private static function methodOn(Type $type, string $name): ?ExtendedMethodReflection
    {
        if ($type instanceof UnionType) {
            $type = $type->filterTypes(static fn (Type $member): bool => $member->hasMethod($name)->yes());
            if ($type instanceof NeverType) {
                return null;
            }
        } elseif (!$type->hasMethod($name)->yes()) {
            return null;
        }

        return $type->getMethod($name, new OutOfClassScope());
    }

    /**
     * ImplicitToStringCallHelper: a value converted to string may call its __toString().
     */
    private function implicitToString(Expr $operand): FlowResult
    {
        $type = $this->scope->getType($operand);
        $method = $type->isObject()->no() ? null : self::methodOn($type, '__toString');
        if (null === $method) {
            return FlowResult::none();
        }

        $impure = $method->hasSideEffects()->no() ? [] : [new ImpurePoint(
            $this->scope,
            $operand,
            'methodCall',
            sprintf('call to method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
            $method->isPure()->no(),
        )];
        $throw = [];
        $throwsOnStringCast = $this->scope->getPhpVersion()->throwsOnStringCast();
        if ($this->checkWholePhpVersionRange ? !$throwsOnStringCast->no() : $throwsOnStringCast->yes()) {
            $variant = $method->getOnlyVariant();
            $throwPoint = $this->callThrowPoint($method, $variant, new Expr\MethodCall($operand, '__toString', [], $operand->getAttributes()), false, self::returnsExplicitNever($variant));
            $throw = null === $throwPoint ? [] : [$throwPoint];
        }

        return new FlowResult(false, false, [], $throw, $impure);
    }

    /**
     * $a?->m() on a nullable $a may not call m() at all: PHPStan types it null|…, not never.
     */
    private function mayShortCircuit(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\FuncCall $call): bool
    {
        return $call instanceof Expr\NullsafeMethodCall && TypeCombinator::containsNull($this->scope->getType($call->var));
    }

    private static function returnsExplicitNever(ParametersAcceptor $variant): bool
    {
        $returnType = $variant->getReturnType();

        return $returnType instanceof NeverType && $returnType->isExplicit();
    }

    /**
     * Whether an expression statement's type is an explicit never, which ExpressionHandler
     * turns into an exit point.
     */
    private function isExplicitNever(Expr $expr): bool
    {
        if ($expr instanceof Expr\Throw_ || $expr instanceof Expr\Exit_) {
            return true;
        }

        if ($expr instanceof Expr\Assign || $expr instanceof Expr\AssignRef) {
            return $this->isExplicitNever($expr->expr);
        }

        if ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall || $expr instanceof Expr\StaticCall || $expr instanceof Expr\FuncCall) {
            // expressionStatement() walked the expression first, so own() has seen this call.
            return isset($this->neverReturningCalls[spl_object_id($expr)]);
        }

        return false;
    }

    /**
     * MatchHandler: a match without a default arm throws UnhandledMatchError unless its arms
     * cover every value the subject may have.
     */
    private function isExhaustive(Expr\Match_ $match): bool
    {
        $conds = [];
        foreach ($match->arms as $arm) {
            if (null === $arm->conds) {
                return true;
            }
            $conds = [...$conds, ...$arm->conds];
        }

        return $this->covers($match->cond, $conds);
    }

    /**
     * Whether the constant and enum case values cover every value of the subject, as
     * PHPStan's narrowing of the subject to never after the last arm or case finds.
     *
     * @param list<Expr> $conds
     */
    private function covers(Expr $subject, array $conds): bool
    {
        $remaining = $this->scope->getType($subject);
        foreach ($conds as $cond) {
            $type = $this->scope->getType($cond);
            if ($type->isConstantScalarValue()->yes() || $type->isEnum()->yes()) {
                $remaining = TypeCombinator::remove($remaining, $type);
            }
        }

        return $remaining instanceof NeverType;
    }

    /**
     * ForeachHandler: iterating a Traversable may throw what its getIterator() declares.
     */
    private function iterateeThrowPoint(Expr $iteratee, Type $type): ?ThrowPoint
    {
        $traversable = new ObjectType(\Traversable::class);
        if ($traversable->isSuperTypeOf($type)->no()) {
            return null;
        }

        $traversablePart = TypeCombinator::intersect($type, $traversable);
        if ((new ObjectType(\IteratorAggregate::class))->isSuperTypeOf($traversablePart)->yes() && $traversablePart->hasMethod('getIterator')->yes()) {
            $throwType = $traversablePart->getMethod('getIterator', new OutOfClassScope())->getThrowType();
            if (null !== $throwType) {
                return $throwType->isVoid()->yes() ? null : ThrowPoint::createExplicit($this->scope, $throwType, $iteratee, true);
            }

            if (!$this->implicitThrows) {
                return null;
            }
        }

        return ThrowPoint::createImplicit($this->scope, $iteratee);
    }

    private function withImpure(FlowResult $result, ImpurePoint $impurePoint): FlowResult
    {
        return new FlowResult($result->hasYield, $result->alwaysTerminating, $result->exitPoints, $result->throwPoints, [...$result->impurePoints, $impurePoint]);
    }

    /**
     * @param 'betweenPhpTags'|'die'|'echo'|'eval'|'exit'|'functionCall'|'global'|'include'|'methodCall'|'new'|'print'|'propertyAssign'|'propertyAssignByRef'|'propertyHookCall'|'propertyUnset'|'require'|'shellExec'|'static'|'staticPropertyAccess'|'superglobal'|'yield'|'yieldFrom' $identifier
     */
    private function impure(Node $node, string $identifier, string $description, bool $certain): ImpurePoint
    {
        \assert($node instanceof Expr || $node instanceof Stmt || $node instanceof \PHPStan\Node\VirtualNode);

        return new ImpurePoint($this->scope, $node, $identifier, $description, $certain);
    }
}
