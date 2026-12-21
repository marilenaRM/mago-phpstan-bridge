<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

use MagoPhpstanBridge\Type\TypeMapper;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Php\PhpVersions;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\Php\PhpFunctionFromParserNodeReflection;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;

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

    private ?Node $versionNode = null;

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
        private readonly Type $phpVersionId,
        private readonly Closure|ArrowFunction|null $anonymousFunction = null,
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

    /**
     * The scope a node sees for `getPhpVersion()`: the `PHP_VERSION_ID` guards around it narrow it.
     */
    public function withPhpVersionAt(Node $node): self
    {
        $scope = clone $this;
        $scope->versionNode = $node;

        return $scope;
    }

    /**
     * The configured version range, else the analysed version, as the `PHP_VERSION_ID` guards
     * around the node leave it.
     */
    public function getPhpVersion(): PhpVersions
    {
        return new PhpVersions(null === $this->versionNode ? $this->phpVersionId : PhpVersionGuards::at($this->versionNode, $this->phpVersionId));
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

    /**
     * Inside a closure or an arrow function's body; its parameters and uses are outside it.
     */
    public function isInAnonymousFunction(): bool
    {
        return null !== $this->anonymousFunction;
    }

    /**
     * The native return type of the closure or arrow function around the node; mixed without
     * one, where PHPStan infers it from the body.
     */
    public function getAnonymousFunctionReturnType(): ?Type
    {
        if (null === $this->anonymousFunction) {
            return null;
        }

        return null === $this->anonymousFunction->returnType
            ? new MixedType()
            : $this->getFunctionType($this->anonymousFunction->returnType, false, false);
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

    /**
     * MutatingScope::getIterableKeyType(): the iterable members of a union, if any.
     */
    public function getIterableKeyType(Type $iteratee): Type
    {
        return self::iterableMembers($iteratee)->getIterableKeyType();
    }

    /**
     * MutatingScope::getIterableValueType(): the iterable members of a union, if any.
     */
    public function getIterableValueType(Type $iteratee): Type
    {
        return self::iterableMembers($iteratee)->getIterableValueType();
    }

    private static function iterableMembers(Type $iteratee): Type
    {
        if (!$iteratee instanceof UnionType) {
            return $iteratee;
        }
        $filtered = $iteratee->filterTypes(static fn (Type $member): bool => $member->isIterable()->yes());

        return $filtered instanceof NeverType ? $iteratee : $filtered;
    }

    public function getType(Expr $node): Type
    {
        if ($node instanceof TypeExpr) {
            return $node->getExprType();
        }
        $versionCondition = PhpVersionGuards::conditionValue($node);
        if (null !== $versionCondition) {
            return new ConstantBooleanType($versionCondition);
        }

        $type = $this->types->at($node->getStartFilePos(), $node->getEndFilePos() + 1);

        if ($node instanceof Variable && 'this' === $node->name && null !== $classReflection = $this->getClassReflection()) {
            // As PHPStan types it; Mago types `$this` in a trait as the trait itself, and does
            // not always type it as the holder of a property fetch.
            $type = new ThisType($classReflection);
        } elseif (null === $type && $node instanceof Expr\New_ && $node->class instanceof Name && !\in_array($node->class->toLowerString(), ['static', 'parent'], true)) {
            // Mago records no type for an instantiation in a `match` arm that throws it.
            $type = new ObjectType($this->resolveName($node->class));
        } elseif (null === $type) {
            $type = $this->typeOfMiss($node);
        } else {
            $type = $this->mapper->toPhpstan($type);
        }

        return isset($this->nonNull[spl_object_id($node)]) ? TypeCombinator::removeNull($type) : $type;
    }

    /**
     * The type of an expression Mago recorded none for, where it follows from the expression
     * alone: a string operation, or a declared property.
     */
    private function typeOfMiss(Expr $node): Type
    {
        if ($node instanceof Expr\BinaryOp\Concat || $node instanceof Expr\Cast\String_ || $node instanceof Node\Scalar\InterpolatedString) {
            return new StringType();
        }
        if ($node instanceof Expr\PropertyFetch && $node->name instanceof Node\Identifier) {
            $holder = $this->getType($node->var);
            $name = $node->name->toString();
            if ($holder->hasInstanceProperty($name)->yes()) {
                return $holder->getInstanceProperty($name, $this)->getReadableType();
            }
        }

        return new MixedType();
    }

    public function canCallMethod(MethodReflection $methodReflection): bool
    {
        return $this->canAccessClassMember($methodReflection) || $this->canAccessClassMember($methodReflection->getPrototype());
    }

    public function canAccessConstant(ClassConstantReflection $constantReflection): bool
    {
        return $this->canAccessClassMember($constantReflection);
    }

    public function canAccessProperty(PropertyReflection $propertyReflection): bool
    {
        return $this->canAccessClassMember($propertyReflection);
    }

    public function canReadProperty(ExtendedPropertyReflection $propertyReflection): bool
    {
        return $this->canAccessClassMember($propertyReflection);
    }

    /**
     * MutatingScope::canAccessClassMember(), from the class the code is in; a closure bound to
     * another class with Closure::bind() is not known here.
     */
    private function canAccessClassMember(ClassMemberReflection $member): bool
    {
        if ($member->isPublic()) {
            return true;
        }
        $class = $this->getClassReflection();
        if (null === $class) {
            return false;
        }
        $declaringClass = $member->getDeclaringClass();
        if ($member->isPrivate()) {
            return $class->getName() === $declaringClass->getName();
        }

        return $class->getName() === $declaringClass->getName()
            || $class->isSubclassOfClass($declaringClass->removeFinalKeywordOverride())
            || $declaringClass->isSubclassOfClass($class);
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
