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
use MagoPhpstanBridge\Scope\ExpressionTypes;
use MagoPhpstanBridge\Scope\MagoScope;
use MagoPhpstanBridge\Type\TypeMapper;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\LineRuleError;
use PHPStan\Rules\Rule;

/**
 * Runs PHPStan rules on every file Mago analyses, after Mago has inferred its types.
 *
 * The file is re-parsed with nikic/php-parser so rules get the AST they were written
 * for; each expression's type is looked up in Mago's results by byte span.
 */
final class PhpstanRulesPlugin implements Plugin, AfterFileAnalysisHook
{
    public const UNSUPPORTED_CODE = 'MagoBridgeUnsupported';

    private readonly TypeMapper $mapper;

    /**
     * @param list<Rule<Node>> $rules
     */
    public function __construct(
        private readonly array $rules,
        private readonly Parser $parser,
        private readonly ReflectionProvider $reflectionProvider,
    ) {
        $this->mapper = new TypeMapper();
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
        $ast = $this->parser->parse($source->contents) ?? [];

        $types = ExpressionTypes::fromAnalysis($context->analysis);
        $onNode = function (Node $node, ?string $namespace, ?string $className, bool $inTrait) use ($context, $source, $types): void {
            $this->dispatch($node, $context, $source->contents, new MagoScope(
                $source->path,
                $types,
                $this->mapper,
                $this->reflectionProvider,
                $namespace,
                $className,
                $inTrait,
            ));
        };

        // Tracks the namespace and class around each node, which PHPStan's Scope exposes.
        $dispatcher = new class($onNode) extends NodeVisitorAbstract {
            private ?string $namespace = null;
            /** @var list<array{?string, bool}> class name (null when anonymous), is trait */
            private array $classes = [];

            /**
             * @param \Closure(Node, ?string, ?string, bool): void $onNode
             */
            public function __construct(private readonly \Closure $onNode)
            {
            }

            public function enterNode(Node $node): null
            {
                if ($node instanceof Node\Stmt\Namespace_) {
                    $this->namespace = $node->name?->toString();
                }

                [$className, $inTrait] = end($this->classes) ?: [null, false];
                ($this->onNode)($node, $this->namespace, $className, $inTrait);

                if ($node instanceof Node\Stmt\ClassLike) {
                    $this->classes[] = [$node->namespacedName?->toString(), $node instanceof Node\Stmt\Trait_];
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof Node\Stmt\ClassLike) {
                    array_pop($this->classes);
                }

                return null;
            }
        };

        $traverser = new NodeTraverser(new NameResolver(), $dispatcher);
        $traverser->traverse($ast);

        // Mago keeps worker stderr only for failures, so diagnostics go to a file.
        $debugLog = getenv('MAGO_PHPSTAN_BRIDGE_DEBUG');
        if (\is_string($debugLog) && '' !== $debugLog) {
            file_put_contents($debugLog, sprintf(
                "%s: %d lookup(s) without a Mago type (of %d typed expressions); unmapped: %s\n",
                $source->path,
                $types->getMisses(),
                $types->count(),
                json_encode($this->mapper->getUnmapped()),
            ), \FILE_APPEND | \LOCK_EX);
        }
    }

    private function dispatch(Node $node, AfterFileAnalysisContext $context, string $contents, MagoScope $scope): void
    {
        $this->runRules($node, $context, $contents, $scope);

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
            $this->runRules($node, $context, $contents, $nonNullScope);
        }
    }

    private function runRules(Node $node, AfterFileAnalysisContext $context, string $contents, MagoScope $scope): void
    {
        foreach ($this->rules as $rule) {
            if (!is_a($node, $rule->getNodeType())) {
                continue;
            }

            try {
                $errors = $rule->processNode($node, $scope);
            } catch (\Throwable $e) {
                $context->report(Level::Warning, self::UNSUPPORTED_CODE, Issue::new(
                    sprintf('%s could not run: %s', $rule::class, $e->getMessage()),
                    new Span($node->getStartFilePos(), $node->getEndFilePos() + 1),
                ));

                continue;
            }

            foreach ($errors as $error) {
                $span = $error instanceof LineRuleError && $error->getLine() !== $node->getStartLine()
                    ? self::lineSpan($contents, $error->getLine())
                    : new Span($node->getStartFilePos(), $node->getEndFilePos() + 1);

                $context->report(Level::Error, $error->getIdentifier(), Issue::new($error->getMessage(), $span));
            }
        }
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
}
