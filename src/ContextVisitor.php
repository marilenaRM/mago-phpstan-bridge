<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use PhpParser\Node;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * Hands every node to a callback with the namespace, class, trait and function around it,
 * which PHPStan's Scope exposes.
 *
 * Like PHPStan, a trait's body is not visited where it is declared: the trait node is
 * collected in getTraits(), and its statements are visited again, once per using class,
 * by a visitor created with inTrait().
 *
 * @internal
 */
final class ContextVisitor extends NodeVisitorAbstract
{
    private const BODY_OF = 'magoBridgeBodyOf';

    private const BODY_OF_CLOSURE = 'magoBridgeBodyOfClosure';

    private const SEEN = 'magoBridgeSeen';

    /** @var list<array{?string, ?string}> class name, trait name; innermost last */
    private array $classes = [];

    /** @var list<Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null> innermost last; a class body pushes null */
    private array $functions = [];

    /** @var list<Node\Expr\Closure|Node\Expr\ArrowFunction|null> the closure or arrow function whose body encloses the node, innermost last; a class body pushes null */
    private array $anonymousFunctions = [];

    /** @var list<Node\Stmt\Trait_> */
    private array $traits = [];

    /** @var (\Closure(string): bool)|null in a trait visitor: whether the using class takes this method from the trait */
    private ?\Closure $takesMethod = null;

    /**
     * @param \Closure(Node, ?string, ?string, ?string, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null, Node\Expr\Closure|Node\Expr\ArrowFunction|null): void $onNode node, namespace, class name, trait name, enclosing function, enclosing closure or arrow function
     * @param \Closure(Node\Stmt\Class_, ?string, ?string, ?string, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null): ?string $nameAnonymousClass the name PHPStan gives an anonymous class, in the same context
     */
    public function __construct(
        private readonly \Closure $onNode,
        private readonly \Closure $nameAnonymousClass,
        private ?string $namespace = null,
    ) {
    }

    /**
     * A visitor for the statements of $trait, analysed as part of $className.
     *
     * @param \Closure(Node, ?string, ?string, ?string, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null, Node\Expr\Closure|Node\Expr\ArrowFunction|null): void $onNode
     * @param \Closure(Node\Stmt\Class_, ?string, ?string, ?string, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null): ?string $nameAnonymousClass
     * @param \Closure(string): bool                                                                                                     $takesMethod        whether the class takes the named method from the trait
     */
    public static function inTrait(\Closure $onNode, \Closure $nameAnonymousClass, string $traitName, string $className, \Closure $takesMethod): self
    {
        $separator = strrpos($traitName, '\\');
        $visitor = new self($onNode, $nameAnonymousClass, false === $separator ? null : substr($traitName, 0, $separator));
        $visitor->classes[] = [$className, $traitName];
        $visitor->functions[] = null;
        $visitor->takesMethod = $takesMethod;

        return $visitor;
    }

    /**
     * @return list<Node\Stmt\Trait_> traits declared in the traversed file, whose bodies were skipped
     */
    public function getTraits(): array
    {
        return $this->traits;
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = $node->name?->toString();
        }

        // Like PHPStan, a function's own declaration, parameters and return type are seen
        // from outside it: only its body statements enter it.
        $bodyOf = $node->getAttribute(self::BODY_OF);
        if ($bodyOf instanceof Node\Stmt\Function_ || $bodyOf instanceof Node\Stmt\ClassMethod || $bodyOf instanceof Node\PropertyHook) {
            $this->functions[] = $bodyOf;
        }

        [$className, $traitName] = end($this->classes) ?: [null, null];

        // Like PHPStan, a trait method the using class does not take from the trait is not analysed at all.
        if (null !== $traitName && null !== $this->takesMethod && $node instanceof Node\Stmt\ClassMethod && !($this->takesMethod)($node->name->name)) {
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        $bodyOfClosure = $node->getAttribute(self::BODY_OF_CLOSURE);
        if ($bodyOfClosure instanceof Node\Expr\Closure || $bodyOfClosure instanceof Node\Expr\ArrowFunction) {
            $this->anonymousFunctions[] = $bodyOfClosure;
        }

        foreach (self::namesSeenIn($node) as $name) {
            $name?->setAttribute(self::SEEN, true);
        }

        $function = end($this->functions) ?: null;
        if (($node instanceof Node\Name || $node instanceof Node\Identifier || $node instanceof Node\ComplexType) && !$node->hasAttribute(self::SEEN)) {
            return null;
        }
        ($this->onNode)($node, $this->namespace, $className, $traitName, $function, end($this->anonymousFunctions) ?: null);

        if ($node instanceof Node\Stmt\Trait_) {
            $this->traits[] = $node;

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof Node\Stmt\ClassLike) {
            // PHPStan's AnonymousClassNode leaves namespacedName uninitialised.
            $this->classes[] = [
                $node instanceof Node\Stmt\Class_ && $node->isAnonymous()
                    ? ($this->nameAnonymousClass)($node, $this->namespace, $className, $traitName, $function)
                    : ($node->namespacedName ?? null)?->toString(),
                null,
            ];
            $this->functions[] = null;
            $this->anonymousFunctions[] = null;
        }

        // Like PHPStan, a closure's parameters and uses are seen from outside it.
        if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            foreach ($node instanceof Node\Expr\Closure ? $node->stmts : [$node->expr] as $part) {
                $part->setAttribute(self::BODY_OF_CLOSURE, $node);
            }
        }

        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\PropertyHook) {
            $body = $node instanceof Node\PropertyHook ? $node->body : $node->stmts;
            foreach ($body instanceof Node\Expr ? [$body] : $body ?? [] as $stmt) {
                $stmt->setAttribute(self::BODY_OF, $node);
            }
        }

        return null;
    }

    /**
     * The names, identifiers and types PHPStan's handlers hand to the rules as nodes of their own.
     * The others (the class of a `new`, of a static call or of an `instanceof`, the parent and
     * interfaces of a class, the traits it uses, the members of a union type…) are only seen
     * through the node that holds them.
     *
     * @return list<Node|null>
     */
    private static function namesSeenIn(Node $node): array
    {
        return match (true) {
            $node instanceof Node\Expr\ClassConstFetch => [$node->class, $node->name],
            $node instanceof Node\Expr\ConstFetch => [$node->name],
            $node instanceof Node\Param, $node instanceof Node\Stmt\Property => [$node->type],
            $node instanceof Node\Stmt\Function_, $node instanceof Node\Stmt\ClassMethod, $node instanceof Node\Expr\Closure, $node instanceof Node\Expr\ArrowFunction => [$node->returnType],
            default => [],
        };
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\ClassLike && !$node instanceof Node\Stmt\Trait_) {
            array_pop($this->classes);
            array_pop($this->functions);
            array_pop($this->anonymousFunctions);
        }

        if ($node->hasAttribute(self::BODY_OF_CLOSURE)) {
            array_pop($this->anonymousFunctions);
        }

        if ($node->hasAttribute(self::BODY_OF)) {
            array_pop($this->functions);
        }

        return null;
    }
}
