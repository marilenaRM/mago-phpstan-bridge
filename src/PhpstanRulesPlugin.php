<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use Mago\Sdk\Analyzer\AfterFileAnalysisContext;
use Mago\Sdk\Analyzer\AfterFileAnalysisHook;
use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Span;
use MagoPhpstanBridge\Node\ReturnStatementsNodeFactory;
use MagoPhpstanBridge\Scope\ExpressionTypes;
use MagoPhpstanBridge\Scope\FunctionReflectionFactory;
use MagoPhpstanBridge\Scope\MagoScope;
use MagoPhpstanBridge\Scope\PhpVersionGuards;
use MagoPhpstanBridge\Type\TypeMapper;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\NodeTraverser;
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
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\LineRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Type\Type;

/**
 * Runs PHPStan rules on every file Mago analyses, after Mago has inferred its types.
 *
 * The file is re-parsed with PHPStan's own parser, so rules get the AST they were written
 * for: names resolved and every parser visitor run, the extensions' included. Each
 * expression's type is looked up in Mago's results by byte span.
 */
final class PhpstanRulesPlugin implements Plugin, AfterFileAnalysisHook
{
    public const UNSUPPORTED_CODE = 'MagoBridgeUnsupported';

    /** Whether a rule listens to the ReturnStatementsNode or ExecutionEndNode the bridge builds, which costs a flow analysis. */
    private readonly bool $buildsReturnStatements;

    /**
     * @param list<Rule<Node>> $rules
     */
    public function __construct(
        private readonly array $rules,
        private readonly Parser $parser,
        private readonly ReflectionProvider $reflectionProvider,
        private readonly FunctionReflectionFactory $functionReflectionFactory,
        private readonly TraitUsers $traitUsers,
        private readonly ReturnStatementsNodeFactory $returnStatementsNodeFactory,
        private readonly PhpVersionGuards $phpVersions,
        private readonly TypeMapper $mapper,
    ) {
        $this->buildsReturnStatements = [] !== array_filter(
            $rules,
            static fn (Rule $rule): bool => is_a(MethodReturnStatementsNode::class, $rule->getNodeType(), true)
                || is_a(FunctionReturnStatementsNode::class, $rule->getNodeType(), true)
                || is_a(ClosureReturnStatementsNode::class, $rule->getNodeType(), true)
                || is_a(ExecutionEndNode::class, $rule->getNodeType(), true),
        );
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition(
            identifier: 'phpstan-bridge',
            name: 'PHPStan rules bridge',
            description: 'Runs PHPStan rules against Mago-inferred types.',
            aliases: [],
            defaultEnabled: true,
        );
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerAfterFileAnalysisHook($this);
    }

    public function getRequirements(): array
    {
        return [FileAnalysisRequirement::ExpressionTypes, FileAnalysisRequirement::SourceText];
    }

    public function afterFileAnalysis(AfterFileAnalysisContext $context): void
    {
        $source = $context->analysis->getSourceFile();
        $file = self::absolutePath($source->path);
        if (!is_file($file)) {
            // PHPStan's reflection reads the file from disk: the rules cannot run on it.
            $context->report(Level::Warning, self::UNSUPPORTED_CODE, Issue::new(
                sprintf('%s not found from the worker\'s directory %s: if mago.toml is not at the workspace root, set the extension host\'s working-directory to the workspace.', $source->path, getcwd()),
                new Span(0, 0),
            ));

            return;
        }
        $ast = $this->parser->parseString($source->contents);
        $ignores = LocalIgnores::fromAst($ast);
        if (str_contains($source->contents, 'PHP_VERSION_ID')) {
            $this->phpVersions->annotate($ast);
        }

        $types = ExpressionTypes::fromAnalysis($context->analysis);
        $scopeFor = fn (?string $namespace, ?string $className, ?string $traitName, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null $function, Node\Expr\Closure|Node\Expr\ArrowFunction|null $anonymousFunction = null): MagoScope => new MagoScope(
            $file,
            $types,
            $this->mapper,
            $this->reflectionProvider,
            $namespace,
            $className,
            $traitName,
            $function,
            $this->functionReflectionFactory,
            $this->phpVersions->getDefault(),
            $anonymousFunction,
        );
        $onNode = function (Node $node, ?string $namespace, ?string $className, ?string $traitName, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null $function, Node\Expr\Closure|Node\Expr\ArrowFunction|null $anonymousFunction) use ($context, $source, $scopeFor, $ignores): void {
            $this->dispatch($node, $context, $source->contents, $ignores, $scopeFor($namespace, $className, $traitName, $function, $anonymousFunction)->withPhpVersionAt($node));

            // What PHPStan's ClassMethodHandler, FunctionHandler and ClosureProcessor emit after the body;
            // the order is not a rule's concern. Inside a closure, getFunction() stays the enclosing one.
            if ($this->buildsReturnStatements && ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Expr\Closure)) {
                $bodyScope = $node instanceof Node\Expr\Closure
                    ? $scopeFor($namespace, $className, $traitName, $function, $node)
                    : $scopeFor($namespace, $className, $traitName, $node);
                try {
                    [$executionEnds, $returnStatements] = $this->returnStatementsNodeFactory->create($node, $bodyScope);
                } catch (\Throwable $e) {
                    $this->reportUnsupported($context, $node, sprintf('%s could not be built', ReturnStatementsNode::class), $e);
                    [$executionEnds, $returnStatements] = [[], null];
                }
                foreach ($executionEnds as $executionEnd) {
                    $this->runRules($executionEnd, $context, $source->contents, $ignores, $bodyScope);
                }
                if (null !== $returnStatements) {
                    $this->runRules($returnStatements, $context, $source->contents, $ignores, $bodyScope);
                }
            }
        };
        $nameAnonymousClass = function (Node\Stmt\Class_ $node, ?string $namespace, ?string $className, ?string $traitName, Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\PropertyHook|null $function) use ($scopeFor): ?string {
            try {
                return $this->reflectionProvider->getAnonymousClassReflection($node, $scopeFor($namespace, $className, $traitName, $function))->getName();
            } catch (\Throwable) {
                // Without it the class body has no class reflection, as before PHPStan named it.
                return null;
            }
        };

        // Rules on PHPStan's FileNode get the whole file as one node.
        $this->runRules(new FileNode($ast), $context, $source->contents, $ignores, $scopeFor(null, null, null, null));

        $visitor = new ContextVisitor($onNode, $nameAnonymousClass);
        (new NodeTraverser($visitor))->traverse($ast);

        // Like PHPStan's TraitUseHandler: a trait's body is analysed once per analysed class
        // that uses it, in that class's context, and never on its own.
        foreach ($visitor->getTraits() as $trait) {
            $traitName = $trait->namespacedName?->toString();
            if (null === $traitName) {
                continue;
            }

            foreach ($this->traitUsers->usingClasses($context->codebase, $traitName) as $className) {
                $takesMethod = fn (string $method): bool => $this->traitUsers->takesMethodFromTrait($className, $traitName, $method);
                (new NodeTraverser(ContextVisitor::inTrait($onNode, $nameAnonymousClass, $traitName, $className, $takesMethod)))->traverse(
                    self::withAdaptations($trait->stmts, $this->traitUsers->aliasAdaptations($className, $traitName)),
                );
            }
        }

        // Mago keeps worker stderr only for failures, so diagnostics go to a file.
        $debugLog = getenv('MAGO_PHPSTAN_BRIDGE_DEBUG');
        if (\is_string($debugLog) && '' !== $debugLog) {
            file_put_contents($debugLog, sprintf(
                "%s: %d lookup(s) without a Mago type (of %d typed expressions); unmapped: %s\n",
                $file,
                $types->getMisses(),
                $types->count(),
                json_encode($this->mapper->getUnmapped()),
            ), \FILE_APPEND | \LOCK_EX);
        }
    }

    private function dispatch(Node $node, AfterFileAnalysisContext $context, string $contents, LocalIgnores $ignores, MagoScope $scope): void
    {
        // NodeScopeResolver: a first-class callable reaches the rules as its *CallableNode, not as the call.
        if ($node instanceof Node\Expr\CallLike && !$node instanceof Node\Expr\NullsafeMethodCall && $node->isFirstClassCallable()) {
            $node = match (true) {
                $node instanceof Node\Expr\FuncCall => new FunctionCallableNode($node->name, $node),
                $node instanceof Node\Expr\MethodCall => new MethodCallableNode($node->var, $node->name, $node),
                $node instanceof Node\Expr\StaticCall => new StaticMethodCallableNode($node->class, $node->name, $node),
                $node instanceof Node\Expr\New_ && !$node->class instanceof Node\Stmt\Class_ => new InstantiationCallableNode($node->class, $node),
                default => $node,
            };
        }
        $this->runRules($node, $context, $contents, $ignores, $scope);

        // Like PHPStan's NodeScopeResolver: `$a?->b()` also reaches MethodCall rules
        // (and `$a?->b` PropertyFetch rules), with `$a` no longer nullable.
        $nonNullScope = null;
        if ($node instanceof Node\Expr\NullsafeMethodCall) {
            $nonNullScope = $scope->withNonNullExpression($node->var);
            $node = new Node\Expr\MethodCall($node->var, $node->name, $node->args, $node->getAttributes());
        } elseif ($node instanceof Node\Expr\NullsafePropertyFetch) {
            $nonNullScope = $scope->withNonNullExpression($node->var);
            $node = new Node\Expr\PropertyFetch($node->var, $node->name, $node->getAttributes());
        }

        if (null !== $nonNullScope) {
            $this->runRules($node, $context, $contents, $ignores, $nonNullScope);
        }
    }

    private function runRules(Node $node, AfterFileAnalysisContext $context, string $contents, LocalIgnores $ignores, MagoScope $scope): void
    {
        foreach ($this->rules as $rule) {
            if (!is_a($node, $rule->getNodeType())) {
                continue;
            }

            try {
                $errors = $rule->processNode($node, $scope);
            } catch (\Throwable $e) {
                $this->reportUnsupported($context, $node, sprintf('%s could not run', $rule::class), $e);

                continue;
            }

            foreach ($errors as $error) {
                $line = $error instanceof LineRuleError && -1 !== $error->getLine() ? $error->getLine() : $node->getStartLine();
                if ($ignores->ignores($error, $line, $scope->isInTrait() ? (string) $scope->getClassReflection()?->getName() : '')) {
                    continue;
                }
                $span = $line !== $node->getStartLine()
                    ? self::lineSpan($contents, $line)
                    : new Span($node->getStartFilePos(), $node->getEndFilePos() + 1);

                $context->report(Level::Error, $error->getIdentifier(), Issue::new($error->getMessage(), $span));
            }
        }
    }

    private function reportUnsupported(AfterFileAnalysisContext $context, Node $node, string $what, \Throwable $e): void
    {
        $context->report(Level::Warning, self::UNSUPPORTED_CODE, Issue::new(
            sprintf('%s: %s', $what, $e->getMessage()),
            new Span($node->getStartFilePos(), $node->getEndFilePos() + 1),
        ));
    }

    /**
     * TraitUseHandler: a method a `use` adaptation changes is cloned, with the visibility it
     * sets (`foo as protected`) and under the alias it gives (`foo as bar`); the last
     * adaptation of a method wins for each.
     *
     * @param array<Node\Stmt>                            $stmts
     * @param list<Node\Stmt\TraitUseAdaptation\Alias> $adaptations
     *
     * @return array<Node\Stmt>
     */
    private static function withAdaptations(array $stmts, array $adaptations): array
    {
        $modifiers = [];
        $names = [];
        foreach ($adaptations as $adaptation) {
            $method = $adaptation->method->toLowerString();
            if (null !== $adaptation->newModifier) {
                $modifiers[$method] = $adaptation->newModifier;
            }
            if (null !== $adaptation->newName) {
                $names[$method] = $adaptation->newName;
            }
        }

        foreach ($stmts as $i => $stmt) {
            if (!$stmt instanceof Node\Stmt\ClassMethod) {
                continue;
            }
            $name = $stmt->name->toLowerString();
            if (!isset($modifiers[$name]) && !isset($names[$name])) {
                continue;
            }
            $method = clone $stmt;
            if (isset($modifiers[$name])) {
                $method->flags = $method->flags & ~Modifiers::VISIBILITY_MASK | $modifiers[$name];
            }
            if (isset($names[$name])) {
                $method->setAttribute('originalTraitMethodName', $name);
                $method->name = new Node\Identifier($names[$name]->toString(), $stmt->name->getAttributes());
            }
            $stmts[$i] = $method;
        }

        return $stmts;
    }

    /**
     * The span of a whole line, trimmed: where an error lands when a rule moved it off the node.
     */
    private static function lineSpan(string $contents, int $line): Span
    {
        $start = 0;
        for ($i = 1; $i < $line; ++$i) {
            $next = strpos($contents, "\n", $start);
            if (false === $next) {
                break;
            }
            $start = $next + 1;
        }
        $end = strpos($contents, "\n", $start);
        $end = false === $end ? \strlen($contents) : $end;
        $text = substr($contents, $start, $end - $start);
        $start += \strlen($text) - \strlen(ltrim($text));

        return new Span($start, max($start, $start + \strlen(trim($text))));
    }

    /**
     * PHPStan hands rules absolute paths. Mago sends paths relative to its workspace, which
     * only resolve when the worker runs there. Joined, not realpath()'d: like PHPStan, links stay.
     */
    private static function absolutePath(string $path): string
    {
        if (str_starts_with($path, '/') || 1 === preg_match('~^[A-Za-z]:[\\\\/]~', $path)) {
            return $path;
        }

        return getcwd().'/'.$path;
    }
}
