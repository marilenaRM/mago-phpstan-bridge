<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\DeprecatedAttributeResolver;
use PHPStan\Analyser\PhpDocsResolver;
use PHPStan\Analyser\Traverser\TransformStaticTypeTraverser;
use PHPStan\DependencyInjection\Container;
use PHPStan\Reflection\AttributeReflectionFactory;
use PHPStan\Reflection\InitializerExprContext;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\Php\PhpFunctionFromParserNodeReflection;
use PHPStan\Reflection\Php\PhpMethodFromParserNodeReflection;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;

/**
 * Builds the reflection `Scope::getFunction()` returns, the way PHPStan's ClassMethodHandler and
 * FunctionHandler do: phpDocs from PHPStan's PhpDocsResolver, then the arguments of
 * `MutatingScope::enterClassMethod()` / `enterFunction()`.
 */
final class FunctionReflectionFactory
{
    /** @var \WeakMap<Function_|ClassMethod, array<string, PhpFunctionFromParserNodeReflection>> by class name: a trait method has one per using class */
    private \WeakMap $built;

    public function __construct(
        private readonly PhpDocsResolver $phpDocsResolver,
        private readonly DeprecatedAttributeResolver $deprecatedAttributeResolver,
        private readonly InitializerExprTypeResolver $initializerExprTypeResolver,
        private readonly AttributeReflectionFactory $attributeReflectionFactory,
    ) {
        $this->built = new \WeakMap();
    }

    public static function fromContainer(Container $container): self
    {
        return new self(
            $container->getByType(PhpDocsResolver::class),
            $container->getByType(DeprecatedAttributeResolver::class),
            $container->getByType(InitializerExprTypeResolver::class),
            $container->getByType(AttributeReflectionFactory::class),
        );
    }

    /**
     * A native type as declared in a signature: `Scope::getFunctionType()`.
     *
     * @param \PhpParser\Node\Name|\PhpParser\Node\Identifier|\PhpParser\Node\ComplexType|null $type
     */
    public function functionType($type, bool $isNullable, bool $isVariadic, ?string $className, string $file): Type
    {
        $context = null === $className ? InitializerExprContext::createEmpty() : InitializerExprContext::fromClass($className, $file);

        return $this->initializerExprTypeResolver->getFunctionType($type, $isNullable, $isVariadic, $context);
    }

    /**
     * @param MagoScope $scope a scope in the function's file, namespace and class: all PHPStan reads from it here
     */
    public function create(Function_|ClassMethod $node, MagoScope $scope): PhpFunctionFromParserNodeReflection
    {
        $class = $scope->getClassReflection()?->getName() ?? '';
        $built = $this->built[$node] ?? [];
        if (!isset($built[$class])) {
            $built[$class] = $node instanceof ClassMethod
                ? $this->createMethod($node, $scope)
                : $this->createFunction($node, $scope);
            $this->built[$node] = $built;
        }

        return $built[$class];
    }

    private function createFunction(Function_ $node, MagoScope $scope): PhpFunctionFromParserNodeReflection
    {
        [$templateTypeMap, $phpDocParameterTypes, $immediatelyInvokedCallableParameters, $closureThisTypeParameters, $phpDocReturnType, $throwType, $deprecatedDescription, $isDeprecated, $isInternal, , $isPure, $acceptsNamedArguments, , $phpDocComment, $asserts, , $parameterOutTypes, , , , $pureUnlessCallableIsImpureParameters, $pureUnlessParameterPassedParameters] = $this->phpDocsResolver->getPhpDocs($scope, $node);
        if (!$isDeprecated) {
            [$isDeprecated, $deprecatedDescription] = $this->deprecatedAttributeResolver->getDeprecatedAttribute($scope, $node);
        }
        $context = InitializerExprContext::fromStubParameter(null, $scope->getFile(), $node);
        $toArgument = static fn (Type $type): Type => TemplateTypeHelper::toArgument($type);

        return new PhpFunctionFromParserNodeReflection(
            $node,
            $scope->getFile(),
            $templateTypeMap,
            $this->realParameterTypes($node, $scope),
            array_map($toArgument, $phpDocParameterTypes),
            $this->realParameterDefaultValues($node, $context),
            $this->parameterAttributes($node, $context),
            $scope->getFunctionType($node->returnType, null === $node->returnType, false),
            null !== $phpDocReturnType ? $toArgument($phpDocReturnType) : null,
            $throwType,
            $deprecatedDescription,
            $isDeprecated,
            $isInternal,
            $isPure,
            $acceptsNamedArguments,
            $asserts,
            $phpDocComment,
            array_map($toArgument, $parameterOutTypes),
            $immediatelyInvokedCallableParameters,
            $closureThisTypeParameters,
            $this->attributeReflectionFactory->fromAttrGroups($node->attrGroups, $context),
            $pureUnlessCallableIsImpureParameters,
            $pureUnlessParameterPassedParameters,
        );
    }

    private function createMethod(ClassMethod $node, MagoScope $scope): PhpMethodFromParserNodeReflection
    {
        // Without a class reflection (an anonymous class PHPStan could not name), there is no method reflection.
        $classReflection = $scope->getClassReflection() ?? throw UnsupportedScopeMethod::named('getFunction');

        [$templateTypeMap, $phpDocParameterTypes, $immediatelyInvokedCallableParameters, $closureThisTypeParameters, $phpDocReturnType, $throwType, $deprecatedDescription, $isDeprecated, $isInternal, $isFinal, $isPure, $acceptsNamedArguments, , $phpDocComment, $asserts, $selfOutType, $parameterOutTypes, , , , $pureUnlessCallableIsImpureParameters, $pureUnlessParameterPassedParameters] = $this->phpDocsResolver->getPhpDocs($scope, $node);
        if (!$isDeprecated) {
            [$isDeprecated, $deprecatedDescription] = $this->deprecatedAttributeResolver->getDeprecatedAttribute($scope, $node);
        }
        $context = InitializerExprContext::fromStubParameter($classReflection->getName(), $scope->getFile(), $node);
        $transform = static fn (Type $type): Type => TypeTraverser::mapMemoized(TemplateTypeHelper::toArgument($type), new TransformStaticTypeTraverser($scope));

        return new PhpMethodFromParserNodeReflection(
            $classReflection,
            $node,
            null,
            $scope->getFile(),
            $templateTypeMap,
            $this->realParameterTypes($node, $scope),
            array_map($transform, $phpDocParameterTypes),
            $this->realParameterDefaultValues($node, $context),
            $this->parameterAttributes($node, $context),
            TypeTraverser::mapMemoized($scope->getFunctionType($node->returnType, false, false), new TransformStaticTypeTraverser($scope)),
            null !== $phpDocReturnType ? $transform($phpDocReturnType) : null,
            null !== $throwType ? $transform($throwType) : null,
            $deprecatedDescription,
            $isDeprecated,
            $isInternal,
            $isFinal,
            $isPure,
            $acceptsNamedArguments,
            $asserts,
            $selfOutType,
            $phpDocComment,
            null,
            array_map($transform, $parameterOutTypes),
            $immediatelyInvokedCallableParameters,
            array_map($transform, $closureThisTypeParameters),
            '__construct' === $node->getAttribute('originalTraitMethodName') || '__construct' === $node->name->toLowerString(),
            $this->attributeReflectionFactory->fromAttrGroups($node->attrGroups, $context),
            $pureUnlessCallableIsImpureParameters,
            $pureUnlessParameterPassedParameters,
        );
    }

    /**
     * @return array<string, Type>
     */
    private function realParameterTypes(Function_|ClassMethod $node, MagoScope $scope): array
    {
        $types = [];
        foreach ($node->params as $param) {
            $types[self::name($param)] = $scope->getFunctionType($param->type, self::defaultsToNull($param) && 0 === $param->flags, false);
        }

        return $types;
    }

    /**
     * @return array<string, Type>
     */
    private function realParameterDefaultValues(Function_|ClassMethod $node, InitializerExprContext $context): array
    {
        $types = [];
        foreach ($node->params as $param) {
            if (null !== $param->default) {
                $types[self::name($param)] = $this->initializerExprTypeResolver->getType($param->default, $context);
            }
        }

        return $types;
    }

    /**
     * @return array<string, list<\PHPStan\Reflection\AttributeReflection>>
     */
    private function parameterAttributes(Function_|ClassMethod $node, InitializerExprContext $context): array
    {
        $attributes = [];
        foreach ($node->params as $param) {
            $attributes[self::name($param)] = $this->attributeReflectionFactory->fromAttrGroups($param->attrGroups, $context);
        }

        return $attributes;
    }

    private static function name(Param $param): string
    {
        if (!$param->var instanceof Variable || !\is_string($param->var->name)) {
            throw new \LogicException('A function parameter always has a literal name.');
        }

        return $param->var->name;
    }

    private static function defaultsToNull(Param $param): bool
    {
        return $param->default instanceof ConstFetch && 'null' === $param->default->name->toLowerString();
    }
}
