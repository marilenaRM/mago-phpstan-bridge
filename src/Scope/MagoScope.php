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
use PhpParser\NodeFinder;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Php\PhpVersions;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\Php\PhpFunctionFromParserNodeReflection;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\StringType;
use PHPStan\Type\ThisType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeWithClassName;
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

    private ?Node $node = null;

    /** @var \WeakMap<Expr, Type|false> what phpstanCallType() found, false for none */
    private \WeakMap $callTypes;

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
        $this->callTypes = new \WeakMap();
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
        $scope->callTypes = new \WeakMap();

        return $scope;
    }

    /**
     * The scope a node sees: the `PHP_VERSION_ID` guards around it narrow `getPhpVersion()`, and
     * `getVariableType()` answers for the variables it reads.
     */
    public function at(Node $node): self
    {
        $scope = clone $this;
        $scope->node = $node;

        return $scope;
    }

    /**
     * The configured version range, else the analysed version, as the `PHP_VERSION_ID` guards
     * around the node leave it.
     */
    public function getPhpVersion(): PhpVersions
    {
        return new PhpVersions(null === $this->node ? $this->phpVersionId : PhpVersionGuards::at($this->node, $this->phpVersionId));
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
     * MutatingScope::resolveTypeByName(): `static` and the ancestors of the class the code is in
     * keep the late static binding; a closure bound to another class is not known here.
     */
    public function resolveTypeByName(Name $name): TypeWithClassName
    {
        $class = $this->getClassReflection();
        if (null !== $class && 'static' === $name->toLowerString()) {
            return new StaticType($class);
        }

        $className = $this->resolveName($name);

        return (null === $class ? null : (new ThisType($class))->getAncestorWithClassName($className)) ?? new ObjectType($className);
    }

    /**
     * The type of the variable where the node the rule receives reads it: Mago types expressions,
     * not variables. A variable the node does not read is only known when it is a parameter.
     */
    public function getVariableType(string $variableName): Type
    {
        $read = null === $this->node ? null : (new NodeFinder())->findFirst(
            $this->node,
            static fn (Node $node): bool => $node instanceof Variable && $node->name === $variableName,
        );
        if ($read instanceof Variable) {
            return $this->getType($read);
        }

        return $this->parameterType($variableName) ?? throw UnsupportedScopeMethod::named(__FUNCTION__);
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
            $type = $this->phpstanCallType($node) ?? $this->mapper->toPhpstan($type);
        }

        return isset($this->nonNull[spl_object_id($node)]) ? TypeCombinator::removeNull($type) : $type;
    }

    /**
     * MethodCallHandler, where PHPStan's types disagree with Mago's on a method call. A call none
     * of whose receiver's members has the method is an error type
     * (MutatingScope::filterTypeWithMethod()), and a call on that, or on what follows from it,
     * is mixed: Mago resolves the call on the members of the union it keeps that have the
     * method, where PHPStan's union merged them into a supertype without it (Symfony Config's
     * `NodeDefinition::end()`, `NodeParentInterface|null`). A call PHPStan resolves to an
     * implicit never (a non-generic class given type arguments in `@return`) is never, null past
     * a `?->` on a nullable receiver; a call on that never is an error type again. Null
     * when Mago's type stands; a receiver Mago's type maps to mixed keeps it too, the mapping
     * may have lost what Mago knew.
     */
    private function phpstanCallType(Expr $node): ?Type
    {
        if (!($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) || !$node->name instanceof Node\Identifier) {
            return null;
        }
        if (isset($this->callTypes[$node])) {
            return $this->callTypes[$node] ?: null;
        }

        $type = null;
        $derived = $this->phpstanCallType($node->var);
        if (null !== $derived) {
            $type = $derived instanceof NeverType ? new ErrorType() : new MixedType();
        } else {
            $receiver = $this->getType($node->var);
            $shortCircuits = $node instanceof Expr\NullsafeMethodCall && TypeCombinator::containsNull($receiver);
            if ($node instanceof Expr\NullsafeMethodCall) {
                $receiver = TypeCombinator::removeNull($receiver);
            }
            $name = $node->name->toString();
            if ($receiver instanceof UnionType) {
                $receiver = $receiver->filterTypes(static fn (Type $member): bool => $member->hasMethod($name)->yes());
            }
            if ($receiver instanceof MixedType) {
                $type = null;
            } elseif ($receiver instanceof NeverType || !$receiver->hasMethod($name)->yes()) {
                $type = new ErrorType();
            } elseif (!$node->isFirstClassCallable()) {
                $method = $receiver->getMethod($name, $this);
                $returnType = ParametersAcceptorSelector::selectFromArgs($this, $node->getArgs(), $method->getVariants(), $method->getNamedArgumentsVariants())->getReturnType();
                $type = $returnType instanceof NeverType && !$returnType->isExplicit() ? ($shortCircuits ? new NullType() : $returnType) : null;
            }
        }
        $this->callTypes[$node] = $type ?? false;

        return $type;
    }

    /**
     * The type of an expression Mago recorded none for, where it follows from the expression
     * alone: a literal, a string operation, a parameter, a declared property or a method's
     * return type. Mago records no type in code it deems unreachable, such as a `match` arm
     * PHPStan still walks.
     */
    private function typeOfMiss(Expr $node): Type
    {
        if ($node instanceof Node\Scalar\String_) {
            return new ConstantStringType($node->value);
        }
        if ($node instanceof Node\Scalar\Int_) {
            return new ConstantIntegerType($node->value);
        }
        if ($node instanceof Node\Scalar\Float_) {
            return new ConstantFloatType($node->value);
        }
        if ($node instanceof Expr\BinaryOp\Concat || $node instanceof Expr\Cast\String_ || $node instanceof Node\Scalar\InterpolatedString) {
            return new StringType();
        }
        if ($node instanceof Variable && \is_string($node->name)) {
            return $this->parameterType($node->name) ?? new MixedType();
        }
        if ($node instanceof Expr\PropertyFetch && $node->name instanceof Node\Identifier) {
            $holder = $this->getType($node->var);
            $name = $node->name->toString();
            if ($holder->hasInstanceProperty($name)->yes()) {
                return $holder->getInstanceProperty($name, $this)->getReadableType();
            }
        }
        if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && !$node->isFirstClassCallable()) {
            $holder = $this->getType($node->var);
            $name = $node->name->toString();
            if ($holder->hasMethod($name)->yes()) {
                $method = $holder->getMethod($name, $this);

                return ParametersAcceptorSelector::selectFromArgs($this, $node->getArgs(), $method->getVariants(), $method->getNamedArgumentsVariants())->getReturnType();
            }
        }

        return new MixedType();
    }

    /**
     * The declared type of the enclosing function's parameter of that name: the closure's own
     * (native), else, captured by an arrow function or a closure's `use`, the function's or
     * method's (phpDoc included).
     */
    private function parameterType(string $name): ?Type
    {
        if (null !== $this->anonymousFunction) {
            foreach ($this->anonymousFunction->params as $param) {
                if ($param->var instanceof Variable && $param->var->name === $name) {
                    return $this->getFunctionType($param->type, false, $param->variadic);
                }
            }
            $captured = $this->anonymousFunction instanceof ArrowFunction
                || [] !== array_filter($this->anonymousFunction->uses, static fn (Node\ClosureUse $use): bool => !$use->byRef && $use->var->name === $name);
            if (!$captured) {
                return null;
            }
        }
        if (!$this->function instanceof Function_ && !$this->function instanceof ClassMethod) {
            return null;
        }
        foreach ($this->getFunction()?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === $name) {
                return $parameter->isVariadic() ? new ArrayType(new IntegerType(), $parameter->getType()) : $parameter->getType();
            }
        }

        return null;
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
