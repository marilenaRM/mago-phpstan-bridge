<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use PhpParser\Node;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\MultipleNodeTypesRule;
use PHPStan\Rules\Registry;
use PHPStan\Rules\Rule;
use PHPStan\Type\ExtensionClassHelper;

/**
 * PHPStan's rule registry restricted to the rules the bridge runs, so that PHPStan and
 * Mago + bridge can be compared on the same rules. Loaded by parity.neon; dispatches as
 * PHPStan's LazyRegistry does.
 */
final class ParityRegistry implements Registry
{
    /** @var array<string, list<Rule<Node>>>|null */
    private ?array $rulesByNodeType = null;

    /** @var array<string, list<Rule<Node>>> */
    private array $cache = [];

    public function __construct(
        private readonly Container $container,
    ) {
    }

    /**
     * @template TNodeType of Node
     *
     * @param class-string<TNodeType> $nodeType
     *
     * @return array<Rule<TNodeType>>
     */
    public function getRules(string $nodeType): array
    {
        if (!isset($this->cache[$nodeType])) {
            $rulesByNodeType = $this->rulesByNodeType();
            $rules = [];
            foreach (ExtensionClassHelper::getExtensionClassNamesByRuntimeReflection($nodeType) as $type) {
                foreach ($rulesByNodeType[$type] ?? [] as $rule) {
                    // A rule naming two ancestors of the node class is still called once.
                    $rules[spl_object_id($rule)] = $rule;
                }
            }
            $this->cache[$nodeType] = array_values($rules);
        }

        /** @var array<Rule<TNodeType>> */
        return $this->cache[$nodeType];
    }

    /**
     * @return array<string, list<Rule<Node>>>
     */
    private function rulesByNodeType(): array
    {
        if (null !== $this->rulesByNodeType) {
            return $this->rulesByNodeType;
        }

        $rules = [];
        foreach (BridgedRules::select($this->container->getServicesByTag('phpstan.rules.rule'))->bridged as $rule) {
            foreach ($rule instanceof MultipleNodeTypesRule ? $rule->getNodeTypes() : [$rule->getNodeType()] as $nodeType) {
                $rules[$nodeType][] = $rule;
            }
        }

        return $this->rulesByNodeType = $rules;
    }
}
