<?php

declare(strict_types=1);

namespace App\Flow;

final class NotFound extends \RuntimeException
{
}

function fail(string $message): never
{
    throw new \LogicException($message);
}

/** @throws NotFound */
function find(int $id): string
{
    return 0 === $id ? throw new NotFound() : 'found';
}

function ifWithoutElse(bool $flag): int
{
    if ($flag) {
        return 1;
    }
}

function ifElseReturns(bool $flag): int
{
    if ($flag) {
        return 1;
    } elseif (!$flag) {
        return 2;
    } else {
        return 3;
    }
}

function ifElseOneBranchFallsThrough(int $n): int
{
    if ($n > 1) {
        return 1;
    } elseif ($n < 0) {
        $n = 0;
    } else {
        return 3;
    }
}

function infiniteLoop(): int
{
    while (true) {
        if (rand(0, 1)) {
            return 1;
        }
    }
}

function loopThatBreaks(): int
{
    while (true) {
        break;
    }
}

function forEver(): int
{
    for (;;) {
        sleep(1);
    }
}

function doWhileForever(): int
{
    do {
        sleep(1);
    } while (true);
}

function nestedBreakTwo(): int
{
    while (true) {
        while (true) {
            break 2;
        }
    }
}

/** @param non-empty-list<int> $items */
function foreachNonEmpty(array $items): int
{
    foreach ($items as $item) {
        return $item;
    }
}

/** @param list<int> $items */
function foreachMaybeEmpty(array $items): int
{
    foreach ($items as $item) {
        return $item;
    }
}

/** @param non-empty-list<int> $items */
function foreachThatBreaks(array $items): int
{
    foreach ($items as $item) {
        break; // the body always ends, but on a break that leaves the loop
    }
}

function doWhileThatBreaks(): int
{
    do {
        break;
    } while (rand(0, 1));
}

function switchWithDefault(int $n): string
{
    switch ($n) {
        case 1:
            return 'one';
        default:
            return 'other';
    }
}

function switchWithoutDefault(int $n): string
{
    switch ($n) {
        case 1:
            return 'one';
        case 2:
            return 'two';
    }
}

function switchThatBreaks(int $n): string
{
    switch ($n) {
        case 1:
            break;
        default:
            return 'other';
    }
}

function alwaysThrows(): int
{
    throw new \RuntimeException('no');
}

function alwaysExits(): int
{
    exit(1);
}

function callsNever(): int
{
    fail('no');
}

function throwsOrExits(bool $flag): int
{
    if ($flag) {
        throw new \LogicException();
    }

    exit(2);
}

function tryReturns(): int
{
    try {
        return find(1) === 'x' ? 1 : 2;
    } catch (NotFound) {
        return 0;
    }
}

function tryCatchFallsThrough(): int
{
    try {
        return 1;
    } catch (\Throwable) {
        error_log('failed');
    }
}

function finallyThrows(): int
{
    try {
        $x = 1;
    } finally {
        throw new \LogicException();
    }
}

/** @throws void */
function declaresNoThrows(): void
{
    find(1);
    try {
        find(2);
    } catch (NotFound) {
    }
    new \ArrayObject([]);
}

function throwsUndeclared(int $a, int $b): int
{
    if ($a < 0) {
        throw new \InvalidArgumentException('negative');
    }

    return $a % $b;
}

/** @throws \LogicException */
function throwsDeclared(): void
{
    fail('declared');
}

function matchesWithoutDefault(int $n): string
{
    return match ($n) {
        1 => 'one',
        2 => 'two',
    };
}

function matchesBool(bool $flag): string
{
    return match ($flag) {
        true => 'yes',
        false => 'no',
    };
}

function catchesAll(): void
{
    try {
        find(3);
        throw new \LogicException();
    } catch (\Exception) {
    }
}

function closures(): \Closure
{
    return function (bool $flag): int {
        if ($flag) {
            return 1;
        }
    };
}

function emptyBody(): int
{
}

final class Repository
{
    /** @throws NotFound */
    public function get(int $id): string
    {
        return find($id);
    }

    public function throwsFromMethod(): string
    {
        return $this->get(1);
    }

    public function neverReturns(): string
    {
        throw new NotFound();
    }

    public function maybeReturns(bool $flag): string
    {
        if ($flag) {
            return 'yes';
        }
    }
}

function breakTwoInSwitch(int $x): int
{
    while (true) {
        switch ($x) {
            case 1:
                break 2; // leaves the loop, not only the switch
            default:
                return 1;
        }
    }
}

enum Suit
{
    case Hearts;
    case Spades;
}

function exhaustiveSwitch(Suit $suit): int
{
    switch ($suit) {
        case Suit::Hearts:
            return 1;
        case Suit::Spades:
            return 2;
    }
}

function exhaustiveBoolSwitch(bool $flag): int
{
    switch ($flag) {
        case true:
            return 1;
        case false:
            return 0;
    }
}

/** @throws void */
function deadCatchReturns(): int
{
    try {
        $x = 1;
    } catch (\LogicException $e) {
        return 1; // a dead catch: still a return statement of the body
    }

    return $x;
}

function returnInFinally(): int
{
    try {
        $x = 1;
    } finally {
        return 2;
    }
}

final class Counter
{
    private int $count = 0;

    /** @var list<int> */
    private array $seen = [];

    private static int $total = 0;

    public function __construct()
    {
        $this->count++; // its own object: not reported
    }

    public function getIncremented(): int
    {
        $this->count++;
        --$this->count;

        return ++$this->count;
    }

    public function getRemembered(int $value): int
    {
        $this->seen[] = $value;
        $this->seen[0] = $value;
        self::$total += $value;

        return $value;
    }

    /** @return list<int> */
    public function &getByReference(): array
    {
        $ref = &$this->seen;

        return $ref;
    }

    public function getPure(): int
    {
        return $this->count + \count($this->seen);
    }
}
