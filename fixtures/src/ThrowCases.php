<?php

declare(strict_types=1);

namespace App\Throws;

/** @implements \ArrayAccess<string, int> */
final class Box implements \ArrayAccess
{
    /** @throws \LengthException */
    public function offsetExists(mixed $offset): bool
    {
        throw new \LengthException();
    }

    /** @throws \OutOfBoundsException */
    public function offsetGet(mixed $offset): int
    {
        throw new \OutOfBoundsException();
    }

    /** @throws \UnexpectedValueException */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \UnexpectedValueException();
    }

    /** @throws \RangeException */
    public function offsetUnset(mixed $offset): void
    {
        throw new \RangeException();
    }
}

final class Invokable
{
    /** @throws \DomainException */
    public function __invoke(): int
    {
        throw new \DomainException();
    }
}

/**
 * @throws ($fail is true ? \RuntimeException : void)
 */
function conditionalThrow(bool $fail): void
{
    if ($fail) {
        throw new \RuntimeException();
    }
}

final class ThrowCases
{
    // The statement's @throws replaces what the call may throw.
    /** @throws void */
    public function statementThrows(): void
    {
        /** @throws \LogicException */
        $this->helper();
    }

    public function helper(): void
    {
    }

    public function conditionalNotThrowing(): void
    {
        conditionalThrow(false);
    }

    public function conditionalThrowing(): void
    {
        conditionalThrow(true);
    }

    /** @throws void */
    public function callbackCall(callable $callback): void
    {
        $callback();
    }

    /** @param \Closure(): never $abort */
    public function closureNever(\Closure $abort): int
    {
        $abort();
    }

    public function invokableCall(Invokable $invokable): int
    {
        return $invokable();
    }

    public function offsetRead(Box $box): int
    {
        return $box['k'];
    }

    public function offsetIsset(Box $box): bool
    {
        return isset($box['k']);
    }

    public function offsetWrite(Box $box): void
    {
        $box['k'] = 1;
    }

    /** @param array{box: Box} $boxes */
    public function nestedOffsetWrite(array $boxes): void
    {
        $boxes['box']['k'] = 1;
    }

    public function offsetUnset(Box $box): void
    {
        unset($box['k']);
    }

    /** @throws void */
    public function reflectionInvoke(\ReflectionMethod $method): void
    {
        $method->invoke(null);
    }
}

final class Magic
{
    /** @throws \BadMethodCallException */
    public function __set(string $name, mixed $value): void
    {
        throw new \BadMethodCallException();
    }
}

final class DynamicProperty
{
    /** @throws void */
    public function write(object $object, string $name): void
    {
        $object->$name = 1;
    }

    /** @throws void */
    public function unsetByName(object $object, string $name): void
    {
        unset($object->$name);
    }

    /** @throws void */
    public function nullsafeRead(?object $object, string $name): mixed
    {
        return $object?->$name;
    }

    /** @throws void */
    public function appendByName(object $object, string $name): void
    {
        $object->$name .= 'x';
    }

    public function magicWrite(Magic $magic): void
    {
        $magic->undeclared = 1;
    }

    public function destructureIntoOffsets(Box $box): void
    {
        [$box['a'], $box['b']] = [1, 2];
    }

    // From PHP 8.4, a property read by name may run a get hook.
    /** @throws void */
    public function read(object $object, string $name): mixed
    {
        return $object->$name;
    }
}

final class Runner
{
    /** @throws ($fail is true ? \RuntimeException : void) */
    public function run(bool $fail): void
    {
        if ($fail) {
            throw new \RuntimeException();
        }
    }

    /** @throws \LogicException */
    public static function check(): void
    {
        throw new \LogicException();
    }
}

final class FirstClassCallables
{
    public function methodCallable(Runner $runner): void
    {
        $run = $runner->run(...);
        $run(true);
    }

    public function quietCallable(Runner $runner): void
    {
        $run = $runner->run(...);
        $run(false);
    }

    public function staticCallable(): void
    {
        $check = Runner::check(...);
        $check();
    }

    public function staticOnObject(Runner $runner): void
    {
        $runner::check();
    }

    /** @throws void */
    public function staticOnString(string $class): void
    {
        $class::check();
    }

    public function functionCallable(): void
    {
        $throws = conditionalThrow(...);
        $throws(true);
    }
}
