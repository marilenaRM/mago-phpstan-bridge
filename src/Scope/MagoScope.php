<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

use MagoPhpstanBridge\Type\TypeMapper;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\Php\PhpFunctionFromParserNodeReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\MixedType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * The PHPStan Scope a rule receives, answered from Mago's analysis of the file.
 *
 * Expression types come from Mago (keyed by byte span); class reflection comes from
 * PHPStan's own ReflectionProvider. Every method not overridden here throws.
 */
final class MagoScope extends UnsupportedScope
{
    /** @var array<int, true> spl_object_id of expressions known not to be null here */
    private array $nonNull = [];

    /** @var non-empty-string|null */
    private readonly ?string $namespace;

    /** @var non-empty-string|null */
    private readonly ?string $className;

    public function __construct(
        private readonly string $file,
        private readonly ExpressionTypes $types,
        private readonly TypeMapper $mapper,
        private readonly ReflectionProvider $reflectionProvider,
        ?string $namespace,
        ?string $className,
        private readonly ?string $traitName,
        private readonly Function_|ClassMethod|PropertyHook|null $function,
        private readonly FunctionReflectionFactory $functionReflectionFactory,
    ) {
        $this->namespace = '' === $namespace ? null : $namespace;
        $this->className = '' === $className ? null : $className;
    }

    /**
     * The scope PHPStan uses past a nullsafe operator: the receiver is no longer null.
     */
    public function withNonNullExpression(Expr $expr): self
    {
        $scope = clone $this;
        $scope->nonNull[spl_object_id($expr)] = true;

        return $scope;
    }

    public function getFile(): string
    {
        return $this->file;
    }

    public function getFileDescription(): string
    {
        return $this->file;
    }

    public function getNamespace(): ?string
    {
        return $this->namespace;
    }

    public function isInClass(): bool
    {
        return null !== $this->className;
    }

    public function isInTrait(): bool
    {
        return null !== $this->traitName;
    }

    /**
     * In a trait, the class using it: PHPStan analyses a trait once per using class.
     */
    public function getClassReflection(): ?ClassReflection
    {
        if (null === $this->className || !$this->reflectionProvider->hasClass($this->className)) {
            return null;
        }

        return $this->reflectionProvider->getClass($this->className);
    }

    public function getTraitReflection(): ?ClassReflection
    {
        if (null === $this->traitName || !$this->reflectionProvider->hasClass($this->traitName)) {
            return null;
        }

        return $this->reflectionProvider->getClass($this->traitName);
    }

    /**
     * The function or method whose body encloses the node, closures included; null in a class
     * body or at file scope. Its own declaration, parameters and return type are outside it.
     */
    public function getFunction(): ?PhpFunctionFromParserNodeReflection
    {
        if ($this->function instanceof PropertyHook) {
            throw UnsupportedScopeMethod::named(__FUNCTION__);
        }

        return null === $this->function ? null : $this->functionReflectionFactory->create($this->function, $this);
    }

    /**
     * @param Name|\PhpParser\Node\Identifier|\PhpParser\Node\ComplexType|null $type
     */
    public function getFunctionType($type, bool $isNullable, bool $isVariadic): Type
    {
        return $this->functionReflectionFactory->functionType($type, $isNullable, $isVariadic, $this->className, $this->file);
    }

    public function resolveName(Name $name): string
    {
        $lower = $name->toLowerString();

        if (\in_array($lower, ['self', 'static'], true) && null !== $this->className) {
            return $this->className;
        }

        if ('parent' === $lower) {
            return $this->getClassReflection()?->getParentClass()?->getName() ?? $name->toString();
        }

        return $name->toString();
    }

    public function getType(Expr $node): Type
    {
        $type = $this->types->at($node->getStartFilePos(), $node->getEndFilePos() + 1);

        if (null === $type) {
            $type = new MixedType();
        } elseif ($node instanceof Variable && 'this' === $node->name && null !== $classReflection = $this->getClassReflection()) {
            // As PHPStan types it; Mago types `$this` in a trait as the trait itself.
            $type = new ThisType($classReflection);
        } else {
            $type = $this->mapper->toPhpstan($type);
        }

        return isset($this->nonNull[spl_object_id($node)]) ? TypeCombinator::removeNull($type) : $type;
    }

    /**
     * Mago does not keep declared and inferred types apart: the native type is the inferred one.
     */
    public function getNativeType(Expr $expr): Type
    {
        return $this->getType($expr);
    }

    public function getScopeType(Expr $expr): Type
    {
        return $this->getType($expr);
    }

    // Dependency tracking feeds PHPStan's result cache, which does not exist here.

    public function trackClassDependency(string $className): void
    {
    }

    public function trackDirectoryDependency(string $directory, string $pattern = '*'): void
    {
    }

    public function trackFileDependency(string $file): void
    {
    }

    public function trackValueDependency(string $extensionClass, string $key): void
    {
    }
}
