<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Type;

use Mago\Sdk\Analyzer\Type\AnyObjectType;
use Mago\Sdk\Analyzer\Type\ArrayKey;
use Mago\Sdk\Analyzer\Type\ArrayKeyKind;
use Mago\Sdk\Analyzer\Type as MagoType;
use Mago\Sdk\Analyzer\Type\AtomicType;
use Mago\Sdk\Analyzer\Type\CallableSignature;
use Mago\Sdk\Analyzer\Type\CallableType as MagoCallableType;
use Mago\Sdk\Analyzer\Type\ClassLikeStringType;
use Mago\Sdk\Analyzer\Type\EnumType;
use Mago\Sdk\Analyzer\Type\FloatType as MagoFloatType;
use Mago\Sdk\Analyzer\Type\FloatTypeKind;
use Mago\Sdk\Analyzer\Type\FunctionLikeKind;
use Mago\Sdk\Analyzer\Type\IntegerType as MagoIntegerType;
use Mago\Sdk\Analyzer\Type\IntegerTypeKind;
use Mago\Sdk\Analyzer\Type\IterableType as MagoIterableType;
use Mago\Sdk\Analyzer\Type\KeyedArrayType;
use Mago\Sdk\Analyzer\Type\ListType;
use Mago\Sdk\Analyzer\Type\MixedType as MagoMixedType;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Analyzer\Type\ScalarType;
use Mago\Sdk\Analyzer\Type\ScalarTypeKind;
use Mago\Sdk\Analyzer\Type\SimpleAtomicType;
use Mago\Sdk\Analyzer\Type\SimpleAtomicTypeKind;
use Mago\Sdk\Analyzer\Type\StringLiteralKind;
use Mago\Sdk\Analyzer\Type\StringType as MagoStringType;
use PhpParser\Node\Name;
use PHPStan\Reflection\Callables\SimpleImpurePoint;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\Native\NativeParameterReflection;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CallableType;
use PHPStan\Type\ClassStringType;
use PHPStan\Type\ClosureOrigin;
use PHPStan\Type\ClosureType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IterableType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VoidType;

/**
 * Converts a type inferred by Mago into the PHPStan type a rule expects from Scope::getType().
 *
 * Anything without a faithful counterpart becomes `mixed`: a rule then sees "unknown",
 * which every rule already has to handle, rather than a wrong precise type.
 */
final class TypeMapper
{
    /** @var array<string, int> */
    private array $unmapped = [];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly InitializerExprTypeResolver $initializerExprTypeResolver,
    ) {
    }

    public function toPhpstan(MagoType $type): Type
    {
        $atomics = array_map($this->mapAtomic(...), $type->atomicTypes);

        return 1 === \count($atomics) ? $atomics[0] : TypeCombinator::union(...$atomics);
    }

    /**
     * @return array<string, int> Mago atomic types mapped to `mixed`, with their count
     */
    public function getUnmapped(): array
    {
        return $this->unmapped;
    }

    private function mapAtomic(AtomicType $atomic): Type
    {
        return match (true) {
            $atomic instanceof SimpleAtomicType => match ($atomic->kind) {
                SimpleAtomicTypeKind::Null => new NullType(),
                SimpleAtomicTypeKind::Void => new VoidType(),
                SimpleAtomicTypeKind::Never => new NeverType(),
                SimpleAtomicTypeKind::Placeholder => $this->unknown($atomic),
            },
            $atomic instanceof MagoMixedType => new MixedType(),
            $atomic instanceof ScalarType => $this->mapScalar($atomic),
            $atomic instanceof NamedObjectType => $this->mapNamedObject($atomic),
            $atomic instanceof EnumType => null === $atomic->case ? new ObjectType($atomic->name) : new EnumCaseObjectType($atomic->name, $atomic->case),
            $atomic instanceof AnyObjectType => new ObjectWithoutClassType(),
            $atomic instanceof ListType => $this->mapList($atomic),
            $atomic instanceof KeyedArrayType => $this->mapKeyedArray($atomic),
            $atomic instanceof MagoIterableType => $this->mapIterable($atomic),
            $atomic instanceof MagoCallableType && null !== $atomic->signature => $this->mapCallable($atomic),
            default => $this->unknown($atomic),
        };
    }

    private function mapIterable(MagoIterableType $iterable): Type
    {
        $type = new IterableType($this->toPhpstan($iterable->keyType), $this->toPhpstan($iterable->valueType));

        return null === $iterable->intersections || [] === $iterable->intersections
            ? $type
            : TypeCombinator::intersect($type, ...array_map($this->mapAtomic(...), $iterable->intersections));
    }

    private function mapNamedObject(NamedObjectType $object): Type
    {
        $type = new ObjectType($object->name);

        // `A&B` is a named object carrying the other parts of the intersection.
        return null === $object->intersections || [] === $object->intersections
            ? $type
            : TypeCombinator::intersect($type, ...array_map($this->mapAtomic(...), $object->intersections));
    }

    private function mapScalar(ScalarType $scalar): Type
    {
        $refinement = $scalar->refinement;

        return match ($scalar->kind) {
            ScalarTypeKind::Boolean => \is_bool($refinement) ? new ConstantBooleanType($refinement) : new BooleanType(),
            ScalarTypeKind::Integer => $refinement instanceof MagoIntegerType ? $this->mapInteger($refinement) : new IntegerType(),
            ScalarTypeKind::Float => $refinement instanceof MagoFloatType && FloatTypeKind::Literal === $refinement->kind ? new ConstantFloatType((float) $refinement->value) : new FloatType(),
            ScalarTypeKind::String => $refinement instanceof MagoStringType ? $this->mapString($refinement) : new StringType(),
            ScalarTypeKind::ClassLikeString => $refinement instanceof ClassLikeStringType && null !== $refinement->literal
                ? new ConstantStringType($refinement->literal, true)
                : new ClassStringType(),
            ScalarTypeKind::ArrayKey => TypeCombinator::union(new IntegerType(), new StringType()),
            ScalarTypeKind::Numeric => TypeCombinator::union(new IntegerType(), new FloatType(), TypeCombinator::intersect(new StringType(), new AccessoryNumericStringType())),
            ScalarTypeKind::Scalar => TypeCombinator::union(new IntegerType(), new FloatType(), new StringType(), new BooleanType()),
        };
    }

    private function mapInteger(MagoIntegerType $integer): Type
    {
        return match ($integer->kind) {
            IntegerTypeKind::Literal => new ConstantIntegerType((int) $integer->minimum),
            IntegerTypeKind::From, IntegerTypeKind::To, IntegerTypeKind::Range => IntegerRangeType::fromInterval($integer->minimum, $integer->maximum),
            IntegerTypeKind::General, IntegerTypeKind::UnspecifiedLiteral => new IntegerType(),
        };
    }

    private function mapString(MagoStringType $string): Type
    {
        if (StringLiteralKind::Value === $string->literalKind) {
            return new ConstantStringType((string) $string->literalValue);
        }

        $parts = [new StringType()];
        if ($string->numeric) {
            $parts[] = new AccessoryNumericStringType();
        }
        if ($string->nonEmpty || $string->truthy) {
            $parts[] = new AccessoryNonEmptyStringType();
        }

        return TypeCombinator::intersect(...$parts);
    }

    private function mapList(ListType $list): Type
    {
        if (null !== $list->knownElements && null !== $list->knownCount) {
            $builder = ConstantArrayTypeBuilder::createEmpty();
            foreach ($list->knownElements as $element) {
                $builder->setOffsetValueType(new ConstantIntegerType($element->index), $this->toPhpstan($element->type), $element->optional);
            }

            return $builder->getArray();
        }

        $type = TypeCombinator::intersect(new ArrayType(IntegerRangeType::createAllGreaterThanOrEqualTo(0), $this->toPhpstan($list->elementType)), new AccessoryArrayListType());

        return $list->nonEmpty ? TypeCombinator::intersect($type, new NonEmptyArrayType()) : $type;
    }

    private function mapKeyedArray(KeyedArrayType $array): Type
    {
        if (null === $array->knownItems) {
            $type = new ArrayType($this->toPhpstan($array->keyType ?? MagoType::mixed()), $this->toPhpstan($array->valueType ?? MagoType::mixed()));

            return $array->nonEmpty ? TypeCombinator::intersect($type, new NonEmptyArrayType()) : $type;
        }

        if (null !== $array->keyType) {
            // A shape with a fallback (`array{a: int, ...<string, mixed>}`) has no exact PHPStan counterpart.
            return new ArrayType(new MixedType(), new MixedType());
        }

        $builder = ConstantArrayTypeBuilder::createEmpty();
        foreach ($array->knownItems as $item) {
            $builder->setOffsetValueType($this->mapKey($item->key), $this->toPhpstan($item->type), $item->optional);
        }

        return $builder->getArray();
    }

    private function mapKey(ArrayKey $key): Type
    {
        return match ($key->kind) {
            ArrayKeyKind::Integer => new ConstantIntegerType((int) $key->value),
            ArrayKeyKind::String => new ConstantStringType((string) $key->value),
            ArrayKeyKind::ClassLikeConstant => TypeCombinator::union(new IntegerType(), new StringType()),
        };
    }

    /**
     * `callable(…): …` and `Closure(…): …`, as PHPStan's TypeNodeResolver builds them from a
     * PHPDoc signature: a declared never return type is explicit.
     */
    private function mapCallable(MagoCallableType $callable): Type
    {
        $signature = $callable->signature;
        \assert(null !== $signature);

        $variadic = false;
        $parameters = [];
        foreach ($signature->parameters as $i => $parameter) {
            $variadic = $variadic || $parameter->variadic;
            $parameters[] = new NativeParameterReflection(
                null === $parameter->name ? 'p'.($i + 1) : ltrim($parameter->name, '$'),
                $parameter->hasDefault || $parameter->variadic,
                null === $parameter->type ? new MixedType() : $this->toPhpstan($parameter->type),
                $parameter->byReference ? PassedByReference::createCreatesNewVariable() : PassedByReference::createNo(),
                $parameter->variadic,
                null,
            );
        }

        $returnType = null === $signature->returnType ? new MixedType() : $this->toPhpstan($signature->returnType);
        if ($returnType instanceof NeverType) {
            $returnType = new NeverType(true);
        }

        $firstClassCallable = $signature->closure ? $this->firstClassCallable($signature, \count($parameters)) : null;
        if (null !== $firstClassCallable) {
            return $firstClassCallable;
        }

        if ($signature->pure && $returnType->isVoid()->yes()) {
            // A pure callable that returns nothing is a contradiction PHPStan resolves to an error type.
            return new ErrorType();
        }

        return $signature->closure
            ? new ClosureType($parameters, $returnType, $variadic, impurePoints: $signature->pure ? [] : [new SimpleImpurePoint('functionCall', 'call to a Closure', false)])
            : new CallableType($parameters, $returnType, $variadic, isPure: $signature->pure ? TrinaryLogic::createYes() : null);
    }

    /**
     * A closure Mago knows comes from a function or method (`$o->run(...)`): PHPStan builds it
     * from the callee's reflection, with the callee's throw points and an origin a call of the
     * closure replays (InitializerExprTypeResolver::createFirstClassCallable()). A partial
     * application, whose parameters differ from the callee's, keeps the Mago signature.
     */
    private function firstClassCallable(CallableSignature $signature, int $parameterCount): ?Type
    {
        $source = $signature->source;
        if (null === $source) {
            return null;
        }

        if (FunctionLikeKind::Function_ === $source->kind) {
            $name = new Name($source->name);
            if (!$this->reflectionProvider->hasFunction($name, null)) {
                return null;
            }
            $function = $this->reflectionProvider->getFunction($name, null);
            $origin = ClosureOrigin::forFunction($function->getName());
        } elseif (FunctionLikeKind::Method === $source->kind && null !== $source->class && $this->reflectionProvider->hasClass($source->class)) {
            $class = $this->reflectionProvider->getClass($source->class);
            if (!$class->hasNativeMethod($source->name)) {
                return null;
            }
            $function = $class->getNativeMethod($source->name);
            $origin = ClosureOrigin::forMethod(new ObjectType($class->getName()), $function->getName(), $function->isStatic());
        } else {
            return null;
        }

        $variants = $function->getVariants();
        if (1 !== \count($variants) || \count($variants[0]->getParameters()) !== $parameterCount) {
            return null;
        }

        return $this->initializerExprTypeResolver->createFirstClassCallable($function, $variants, false, null, [], $origin);
    }

    private function unknown(AtomicType $atomic): Type
    {
        $name = $atomic::class.'('.$atomic.')';
        $this->unmapped[$name] = ($this->unmapped[$name] ?? 0) + 1;

        return new MixedType();
    }
}
