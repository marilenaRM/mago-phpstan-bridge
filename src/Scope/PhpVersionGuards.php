<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ConstantResolver;
use PHPStan\Php\PhpVersionFactory;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * What `getPhpVersion()` answers inside `PHP_VERSION_ID` guards. PHPStan narrows the constant
 * like any expression and MutatingScope::resolvePhpVersion() reads it back; the bridge has no
 * narrowing of its own, so it walks the guards PHPStan's TypeSpecifier understands most often:
 * `PHP_VERSION_ID` compared with an integer literal, combined with `!`, `&&` and `||`, in
 * `if`/`elseif`/`else`, ternaries, the right side of `&&`/`||`, and the statements after an
 * `if` whose branches all end. The type is computed with PHPStan's own type operations.
 *
 * @internal
 */
final class PhpVersionGuards
{
    private const ATTRIBUTE = 'magoBridgePhpVersionId';

    private const CONDITION = 'magoBridgePhpVersionCondition';

    /**
     * @param Type      $default         the version outside guards: the configured range, else the analysed version
     * @param Type      $constantType    PHP_VERSION_ID's type before any guard, as ConstantResolver gives it
     * @param Type|null $configuredRange the configured range, null when a single version is analysed
     */
    public function __construct(
        private readonly Type $default,
        private readonly Type $constantType,
        private readonly ?Type $configuredRange,
        private readonly int $phpVersionId,
    ) {
    }

    public function getDefault(): Type
    {
        return $this->default;
    }

    /**
     * The version a node is analysed under: what its innermost guards leave, or the default.
     */
    public static function at(Node $node, Type $default): Type
    {
        $type = $node->getAttribute(self::ATTRIBUTE);

        return $type instanceof Type ? $type : $default;
    }

    /**
     * The value of a guard the analysed versions decide (`PHP_VERSION_ID < 80000` when 8.3 is
     * the lowest), as PHPStan types it; null for any other expression.
     */
    public static function conditionValue(Node $node): ?bool
    {
        $value = $node->getAttribute(self::CONDITION);

        return \is_bool($value) ? $value : null;
    }

    /**
     * Records on each node inside a guard the version it is analysed under.
     *
     * @param array<Node> $ast
     */
    public function annotate(array $ast): void
    {
        $this->statements($ast, null);
    }

    /**
     * @param array<Node> $stmts
     */
    private function statements(array $stmts, ?Type $narrowed): void
    {
        foreach ($stmts as $stmt) {
            $after = $this->node($stmt, $narrowed);
            if ($after instanceof NeverType) {
                // Every branch ended: what follows is not reached under these guards.
                return;
            }
            $narrowed = $after;
        }
    }

    /**
     * @return Type|null what PHP_VERSION_ID is after the node: changed only by an `if` some of
     *                   whose branches end; a never type when they all do
     */
    private function node(Node $node, ?Type $narrowed): ?Type
    {
        if (null !== $narrowed) {
            $node->setAttribute(self::ATTRIBUTE, $this->resolve($narrowed));
        }
        if ($node instanceof Expr && self::readsVersion($node)) {
            $ifTrue = $this->when($node, true, $narrowed);
            $ifFalse = $this->when($node, false, $narrowed);
            if ($ifTrue instanceof NeverType xor $ifFalse instanceof NeverType) {
                $node->setAttribute(self::CONDITION, $ifFalse instanceof NeverType);
            }
        }

        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod || $node instanceof Stmt\ClassLike || $node instanceof Node\PropertyHook) {
            // A function or class body starts from a fresh scope.
            $this->children($node, null);

            return $narrowed;
        }

        if ($node instanceof Stmt\If_) {
            return $this->if($node, $narrowed);
        }

        if ($node instanceof Expr\Ternary) {
            $this->node($node->cond, $narrowed);
            if (null !== $node->if) {
                $this->node($node->if, $this->when($node->cond, true, $narrowed));
            }
            $this->node($node->else, $this->when($node->cond, false, $narrowed));

            return $narrowed;
        }

        if ($node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\LogicalAnd
            || $node instanceof Expr\BinaryOp\BooleanOr || $node instanceof Expr\BinaryOp\LogicalOr) {
            $this->node($node->left, $narrowed);
            $isAnd = $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\LogicalAnd;
            $this->node($node->right, $this->when($node->left, $isAnd, $narrowed));

            return $narrowed;
        }

        $this->children($node, $narrowed);

        return $narrowed;
    }

    private function children(Node $node, ?Type $narrowed): void
    {
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            if ($child instanceof Node) {
                $this->node($child, $narrowed);
            } elseif (\is_array($child)) {
                $nodes = array_filter($child, static fn (mixed $item): bool => $item instanceof Node);
                $stmts = array_filter($nodes, static fn (Node $item): bool => $item instanceof Stmt);
                if ([] !== $nodes && \count($stmts) === \count($nodes)) {
                    $this->statements($nodes, $narrowed);
                } else {
                    foreach ($nodes as $item) {
                        $this->node($item, $narrowed);
                    }
                }
            }
        }
    }

    private function if(Stmt\If_ $if, ?Type $narrowed): ?Type
    {
        $this->node($if->cond, $narrowed);
        $branches = [[$if->stmts, $this->when($if->cond, true, $narrowed)]];
        $rest = $this->when($if->cond, false, $narrowed);
        foreach ($if->elseifs as $elseif) {
            if (null !== $rest) {
                $elseif->setAttribute(self::ATTRIBUTE, $this->resolve($rest));
            }
            $this->node($elseif->cond, $rest);
            $branches[] = [$elseif->stmts, $this->when($elseif->cond, true, $rest)];
            $rest = $this->when($elseif->cond, false, $rest);
        }
        if (null !== $if->else) {
            if (null !== $rest) {
                $if->else->setAttribute(self::ATTRIBUTE, $this->resolve($rest));
            }
            $branches[] = [$if->else->stmts, $rest];
        }

        $continuing = [];
        foreach ($branches as [$stmts, $branchNarrowed]) {
            $this->statements($stmts, $branchNarrowed);
            if (!self::ends($stmts)) {
                $continuing[] = $branchNarrowed;
            }
        }
        if (null === $if->else) {
            $continuing[] = $rest;
        }

        if ([] === $continuing) {
            return new NeverType();
        }
        $after = TypeCombinator::union(...array_map(fn (?Type $type): Type => $type ?? $this->constantType, $continuing));

        return null === $narrowed && $after->equals($this->constantType) ? null : $after;
    }

    /**
     * What PHP_VERSION_ID is where a condition is true (or false), or null when the
     * condition says nothing about it.
     */
    private function when(Expr $cond, bool $truthy, ?Type $narrowed): ?Type
    {
        $current = $narrowed ?? $this->constantType;

        if ($cond instanceof Expr\BooleanNot) {
            return $this->when($cond->expr, !$truthy, $narrowed);
        }

        $isAnd = $cond instanceof Expr\BinaryOp\BooleanAnd || $cond instanceof Expr\BinaryOp\LogicalAnd;
        $isOr = $cond instanceof Expr\BinaryOp\BooleanOr || $cond instanceof Expr\BinaryOp\LogicalOr;
        if ($cond instanceof Expr\BinaryOp && ($isAnd || $isOr)) {
            $left = $this->when($cond->left, $truthy, $narrowed);
            if ($isAnd === $truthy) {
                // Both sides hold (or both fail).
                return $this->when($cond->right, $truthy, $left);
            }

            // Either the left side decides, or the right one does once the left did not.
            $right = $this->when($cond->right, $truthy, $this->when($cond->left, !$truthy, $narrowed));

            return TypeCombinator::union($left ?? $this->constantType, $right ?? $this->constantType);
        }

        $comparison = self::comparison($cond);
        if (null === $comparison) {
            return $narrowed;
        }
        [$operator, $value] = $comparison;
        if (!$truthy) {
            $operator = ['>' => '<=', '>=' => '<', '<' => '>=', '<=' => '>', '===' => '!==', '!==' => '==='][$operator];
        }

        return match ($operator) {
            '>' => TypeCombinator::intersect($current, IntegerRangeType::fromInterval($value + 1, null)),
            '>=' => TypeCombinator::intersect($current, IntegerRangeType::fromInterval($value, null)),
            '<' => TypeCombinator::intersect($current, IntegerRangeType::fromInterval(null, $value - 1)),
            '<=' => TypeCombinator::intersect($current, IntegerRangeType::fromInterval(null, $value)),
            '===' => TypeCombinator::intersect($current, new ConstantIntegerType($value)),
            '!==' => TypeCombinator::remove($current, new ConstantIntegerType($value)),
        };
    }

    /**
     * `PHP_VERSION_ID <op> 80400`, either way round, as an operator on PHP_VERSION_ID.
     *
     * @return array{'>'|'>='|'<'|'<='|'==='|'!==', int}|null
     */
    private static function comparison(Expr $cond): ?array
    {
        if (!$cond instanceof Expr\BinaryOp) {
            return null;
        }
        $operator = match (true) {
            $cond instanceof Expr\BinaryOp\Greater => '>',
            $cond instanceof Expr\BinaryOp\GreaterOrEqual => '>=',
            $cond instanceof Expr\BinaryOp\Smaller => '<',
            $cond instanceof Expr\BinaryOp\SmallerOrEqual => '<=',
            $cond instanceof Expr\BinaryOp\Identical, $cond instanceof Expr\BinaryOp\Equal => '===',
            $cond instanceof Expr\BinaryOp\NotIdentical, $cond instanceof Expr\BinaryOp\NotEqual => '!==',
            default => null,
        };
        if (null === $operator) {
            return null;
        }

        if (self::isVersionConstant($cond->left) && $cond->right instanceof Node\Scalar\Int_) {
            return [$operator, $cond->right->value];
        }
        if (self::isVersionConstant($cond->right) && $cond->left instanceof Node\Scalar\Int_) {
            $flipped = ['>' => '<', '>=' => '<=', '<' => '>', '<=' => '>=', '===' => '===', '!==' => '!=='][$operator];

            return [$flipped, $cond->left->value];
        }

        return null;
    }

    /**
     * Whether a condition is a version comparison, possibly negated or combined.
     */
    private static function readsVersion(Expr $expr): bool
    {
        if ($expr instanceof Expr\BooleanNot) {
            return self::readsVersion($expr->expr);
        }
        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd
            || $expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr) {
            return self::readsVersion($expr->left) || self::readsVersion($expr->right);
        }

        return null !== self::comparison($expr);
    }

    private static function isVersionConstant(Expr $expr): bool
    {
        return $expr instanceof Expr\ConstFetch && 'PHP_VERSION_ID' === $expr->name->toString();
    }

    /**
     * Whether a statement list syntactically ends: its last statement returns, throws, exits,
     * breaks or continues, or is an `if` with an `else` whose branches all end.
     *
     * @param array<Node> $stmts
     */
    private static function ends(array $stmts): bool
    {
        $last = end($stmts);
        if ($last instanceof Stmt\If_) {
            return null !== $last->else && self::ends($last->stmts) && self::ends($last->else->stmts)
                && array_reduce($last->elseifs, static fn (bool $carry, Stmt\ElseIf_ $elseif): bool => $carry && self::ends($elseif->stmts), true);
        }

        return $last instanceof Stmt\Return_ || $last instanceof Stmt\Break_ || $last instanceof Stmt\Continue_
            || ($last instanceof Stmt\Expression && ($last->expr instanceof Expr\Throw_ || $last->expr instanceof Expr\Exit_));
    }

    /**
     * MutatingScope::resolvePhpVersion() for a narrowed PHP_VERSION_ID.
     */
    private function resolve(Type $narrowed): Type
    {
        if ($narrowed instanceof IntegerRangeType && ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID === $narrowed->getMin()
            && (null === $narrowed->getMax() || PhpVersionFactory::MAX_PHP_VERSION === $narrowed->getMax())) {
            // Spans everything PHPStan analyses: says nothing about the version.
            return $this->default;
        }
        if ($narrowed instanceof IntegerRangeType && ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID === $narrowed->getMin()
            && null !== $narrowed->getMax() && null === $this->configuredRange) {
            // Only an upper bound: the lower one stays at the analysed version, as far as the guard allows.
            $max = $narrowed->getMax();

            return IntegerRangeType::fromInterval(min($this->phpVersionId, $max), $max);
        }

        return $narrowed;
    }
}
