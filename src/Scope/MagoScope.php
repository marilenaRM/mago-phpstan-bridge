<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

use MagoPhpstanBridge\Type\TypeMapper;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\MixedType;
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
        private readonly bool $inTrait,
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
        return $this->inTrait;
    }

    public function getClassReflection(): ?ClassReflection
    {
        if (null === $this->className || $this->inTrait || !$this->reflectionProvider->hasClass($this->className)) {
            return null;
        }

        return $this->reflectionProvider->getClass($this->className);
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

        $type = null === $type ? new MixedType() : $this->mapper->toPhpstan($type);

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
