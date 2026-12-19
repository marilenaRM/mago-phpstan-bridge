<?php

declare(strict_types=1);

namespace App\Review;

final class Aborter
{
    public function abort(): never
    {
        throw new \RuntimeException('abort');
    }
}

final class ReviewCases
{
    private int $x = 0;

    // $s may be null, so $s?->abort() may not run: the return is reachable.
    public function nullableNullsafeNever(?Aborter $s): int
    {
        $s?->abort();

        return 1;
    }

    // $s is never null: $s?->abort() terminates, as $s->abort() would.
    public function nullsafeNever(Aborter $s): int
    {
        $s?->abort();
    }

    // array_walk()'s callback parameters ask the scope for the array's key and value types.
    /** @param array<int, int> $a */
    public function walkWithoutReturn(array $a): int
    {
        array_walk($a, static fn (int $v, int $k): int => $v + $k);
    }

    public function getFromSession(): int
    {
        $_SESSION['k'] = 1;

        return $this->x;
    }

    public function getFromVariableVariable(): int
    {
        ${(string) random_int(0, 1)} = 1;

        return $this->x;
    }

    public function fallsThroughNever(): never
    {
        if ($this->x > 0) {
            throw new \RuntimeException('positive');
        }
    }

    public function fallsThroughNull(): null
    {
        if ($this->x > 0) {
            return null;
        }
    }
}
