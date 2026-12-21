<?php

declare(strict_types=1);

namespace App\Parity;

use Psr\Container\ContainerInterface;

final class Logger
{
    private int $count = 0;

    public function log(mixed $value = null): int
    {
        return ++$this->count;
    }

    public function name(): string
    {
        return 'n'.++$this->count;
    }

    /** @throws \DomainException */
    public function run(): void
    {
    }
}

final class Label
{
    private int $reads = 0;

    public function __toString(): string
    {
        ++$this->reads;

        return 'label';
    }
}

final class ParityCases
{
    /** @var array<string, int> */
    private array $items = [];

    /** @var list<string> */
    private array $matches = [];

    /** @var iterable<int> */
    private iterable $values = [];

    public function __construct(
        private readonly Logger $logger,
        private readonly Label $label,
        private readonly ContainerInterface $container,
    ) {
    }

    // A dynamic throw type extension: no argument, or a constant one, cannot throw.
    public function constructorExtensions(string $when): void
    {
        new \DateTimeImmutable();
        new \DateTimeZone('UTC');
        new \DateTimeImmutable($when);
    }

    public function localIgnores(string $when): void
    {
        new \DateTimeImmutable($when); // @phpstan-ignore example.undeclaredThrow
        new \DateTimeImmutable($when); // @phpstan-ignore-line
        // @phpstan-ignore-next-line
        new \DateTimeImmutable($when);
        // One identifier drops one error of the line.
        new \DateTimeImmutable($when) <=> new \DateTimeImmutable($when); // @phpstan-ignore example.undeclaredThrow
    }

    public function thrownInMatchArm(int $x): string
    {
        return match ($x) {
            1 => 'one',
            default => throw new \LogicException('other'),
        };
    }

    // Mago records no type for a concatenation in a concatenation: it is a string, not an object.
    public function getWrapped(): string
    {
        return 'w('.$this->logger->name().')';
    }

    // The method is looked up on the union's members that have it.
    public function methodOnUnion(Logger|false $logger): void
    {
        if (false !== $logger) {
            $logger->run();
        }
        $logger->run();
    }

    // A method call's own point comes before its arguments'; a function call's after.
    public function getOrder(): int
    {
        return $this->logger->log(random_int(0, 1)) + abs($this->logger->log());
    }

    // An assigned offset's expression keeps its throw points, not its impure points.
    public function getOffset(): int
    {
        $a = [];
        $a[$this->logger->log()] = 1;

        return \count($a);
    }

    // A callback called before the call returns brings its points.
    /** @return list<int> */
    public function getMapped(): array
    {
        return array_map(fn (int $v): int => $this->logger->log($v), [1, 2]);
    }

    /** @return array<int, int> */
    public function getFiltered(): array
    {
        return array_filter([1, 2], static fn (int $v): bool => $v > 1);
    }

    /** @return list<int> */
    public function getMappedByCallable(): array
    {
        return array_map($this->logger->log(...), [1, 2]);
    }

    public function getLabel(): string
    {
        return 'x' . $this->label;
    }

    public function getCastLabel(): string
    {
        return (string) $this->label;
    }

    public function getInterpolatedLabel(): string
    {
        return "x{$this->label}";
    }

    public function isEchoed(): bool
    {
        echo $this->label;

        return true;
    }

    /** @return array<string, int> */
    public function getSorted(): array
    {
        ksort($this->items);

        return $this->items;
    }

    public function isMatching(string $s): bool
    {
        return 1 === preg_match('/a(b)/', $s, $this->matches);
    }

    public function isMatchingNamed(string $s): bool
    {
        return 1 === preg_match(subject: $s, matches: $this->matches, pattern: '/a(b)/');
    }

    // A side effects extension: an explicit encoding does not read the default one.
    public function getInitial(string $s): string
    {
        return mb_substr($s, 0, 1, 'UTF-8') . mb_substr($s, 1);
    }

    // A private method passed as a callable asks whether the scope can call it.
    /** @return array<string, int> */
    public function getRows(): array
    {
        $rows = $this->items;
        uasort($rows, [$this, 'compare']);

        return $rows;
    }

    /** @param iterable<int> $values */
    public function setValues(iterable $values): void
    {
        $this->values = $values;
    }

    // A first-class callable reaches the rules as its callable node, without arguments.
    public function lookupCallable(): \Closure
    {
        return $this->container->get(...);
    }

    private function compare(int $a, int $b): int
    {
        return $this->logger->log() + $a <=> $b;
    }
}

trait MapsThroughCallback
{
    /** @return list<int> */
    public function getMappedInTrait(): array
    {
        return array_map(fn (int $v): int => $this->step($v), [1, 2]);
    }
}

final class PureStep
{
    use MapsThroughCallback;

    /** @phpstan-pure */
    private function step(int $v): int
    {
        return $v + 1;
    }
}

// Analysed after PureStep: the trait's callback has other points here.
final class ImpureStep
{
    use MapsThroughCallback;

    private int $count = 0;

    private function step(int $v): int
    {
        return $v + ++$this->count;
    }
}
