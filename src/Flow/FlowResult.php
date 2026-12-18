<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Flow;

use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt;
use PHPStan\Analyser\ImpurePoint;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\StatementExitPoint;
use PHPStan\Analyser\StatementResult;
use PHPStan\Analyser\ThrowPoint;

/**
 * What PHPStan's InternalStatementResult (or an expression's ExpressionResult) records about a
 * statement or expression, without the scope: Mago answers types by position instead.
 *
 * @internal
 */
final readonly class FlowResult
{
    /**
     * @param list<StatementExitPoint>      $exitPoints
     * @param list<ThrowPoint>              $throwPoints
     * @param list<ImpurePoint>             $impurePoints
     * @param list<array{Stmt, FlowResult}> $endStatements the statements an `if` may end on, as IfHandler records them
     */
    public function __construct(
        public bool $hasYield,
        public bool $alwaysTerminating,
        public array $exitPoints = [],
        public array $throwPoints = [],
        public array $impurePoints = [],
        public array $endStatements = [],
    ) {
    }

    public static function none(): self
    {
        return new self(false, false);
    }

    /**
     * @param list<FlowResult> $results
     */
    public static function sequence(array $results, bool $alwaysTerminating): self
    {
        return new self(
            [] !== array_filter($results, static fn (self $result): bool => $result->hasYield),
            $alwaysTerminating,
            array_merge(...array_map(static fn (self $result): array => $result->exitPoints, $results)),
            array_merge(...array_map(static fn (self $result): array => $result->throwPoints, $results)),
            array_merge(...array_map(static fn (self $result): array => $result->impurePoints, $results)),
        );
    }

    public function toStatementResult(Scope $scope, ?bool $hasYield = null): StatementResult
    {
        return new StatementResult($scope, $hasYield ?? $this->hasYield, $this->alwaysTerminating, $this->exitPoints, $this->throwPoints, $this->impurePoints);
    }

    /**
     * InternalStatementResult::getExitPointsByType(): a `break`/`continue` of the loop or
     * switch at hand, not `break 2`.
     *
     * @param class-string<Stmt\Break_|Stmt\Continue_> $type
     */
    public function hasExitPointOfType(string $type): bool
    {
        return [] !== array_filter($this->exitPoints, static function (StatementExitPoint $exitPoint) use ($type): bool {
            $statement = $exitPoint->getStatement();

            return $statement instanceof $type && (!$statement->num instanceof Int_ || 1 === $statement->num->value);
        });
    }

    /**
     * InternalStatementResult::filterOutLoopExitPoints(): a body left by `break`/`continue`
     * does not terminate the loop around it.
     */
    public function filterOutLoopExitPoints(): self
    {
        if (!$this->alwaysTerminating) {
            return $this;
        }

        foreach ($this->exitPoints as $exitPoint) {
            $statement = $exitPoint->getStatement();
            if (!$statement instanceof Stmt\Break_ && !$statement instanceof Stmt\Continue_) {
                continue;
            }

            if (!$statement->num instanceof Int_ || 1 === $statement->num->value) {
                return new self($this->hasYield, false, $this->exitPoints, $this->throwPoints, $this->impurePoints);
            }
        }

        return $this;
    }

    /**
     * InternalStatementResult::getExitPointsForOuterLoop(): `break 2` becomes `break` outside.
     *
     * @return list<StatementExitPoint>
     */
    public function exitPointsForOuterLoop(): array
    {
        $exitPoints = [];
        foreach ($this->exitPoints as $exitPoint) {
            $statement = $exitPoint->getStatement();
            if (!$statement instanceof Stmt\Continue_ && !$statement instanceof Stmt\Break_) {
                $exitPoints[] = $exitPoint;

                continue;
            }

            if (!$statement->num instanceof Int_ || 1 === $statement->num->value) {
                continue;
            }

            $num = $statement->num->value > 2 ? new Int_($statement->num->value - 1) : null;
            $exitPoints[] = new StatementExitPoint($statement instanceof Stmt\Continue_ ? new Stmt\Continue_($num) : new Stmt\Break_($num), $exitPoint->getScope());
        }

        return $exitPoints;
    }
}
