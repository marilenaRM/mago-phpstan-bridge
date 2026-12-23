<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\ExecutionEndNode;
use PHPStan\Node\FileNode;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\InstantiationCallableNode;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Rules\Rule;

/**
 * Which of a PHPStan configuration's rules the bridge runs. The worker serves these to Mago;
 * the parity registry (parity.neon) makes PHPStan run these alone, so both sides can be compared.
 *
 * @internal
 */
final readonly class BridgedRules
{
    /** The virtual nodes the bridge builds; PHPStan's NodeScopeResolver, which builds the others, does not run here. */
    private const array VIRTUAL_NODES = [
        FileNode::class,
        ExecutionEndNode::class,
        ReturnStatementsNode::class,
        FunctionReturnStatementsNode::class,
        MethodReturnStatementsNode::class,
        ClosureReturnStatementsNode::class,
        FunctionCallableNode::class,
        MethodCallableNode::class,
        StaticMethodCallableNode::class,
        InstantiationCallableNode::class,
    ];

    /**
     * @param list<Rule<\PhpParser\Node>>  $bridged
     * @param array<class-string, string> $skipped rule class => why the bridge leaves it out
     */
    private function __construct(
        public array $bridged,
        public array $skipped,
    ) {
    }

    /**
     * @param iterable<mixed> $rules the services tagged phpstan.rules.rule
     */
    public static function select(iterable $rules): self
    {
        $bridged = [];
        $skipped = [];
        foreach ($rules as $rule) {
            \assert($rule instanceof Rule);

            $reason = self::skipReason($rule);
            if (null === $reason) {
                $bridged[] = $rule;
            } else {
                $skipped[$rule::class] = $reason;
            }
        }

        return new self($bridged, $skipped);
    }

    /**
     * @param Rule<\PhpParser\Node> $rule
     */
    private static function skipReason(Rule $rule): ?string
    {
        // PHPStan's own rules, its extensions' included, need its full analyser.
        if (str_starts_with($rule::class, 'PHPStan\\')) {
            return 'a rule of PHPStan or one of its own extensions';
        }

        $nodeType = $rule->getNodeType();
        if (str_starts_with($nodeType, 'PHPStan\\Node\\') && !\in_array($nodeType, self::VIRTUAL_NODES, true)) {
            return \sprintf('virtual node %s is not supported', $nodeType);
        }

        return null;
    }
}
