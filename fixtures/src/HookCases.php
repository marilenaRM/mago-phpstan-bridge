<?php

declare(strict_types=1);

namespace App\Hooks;

// Reading or writing a property a subclass could hook may throw: the analysed range
// includes PHP 8.4.
class Settings
{
    public string $name = '';

    private string $secret = '';

    /** @throws void */
    public function readOpen(): string
    {
        return $this->name;
    }

    /** @throws void */
    public function readPrivate(): string
    {
        return $this->secret;
    }

    /** @throws void */
    public function writeOpen(): void
    {
        $this->name = 'x';
    }

    /** @throws void */
    public function appendOpen(): void
    {
        $this->name .= 'x';
    }

    public int $hits = 0;

    /** @var array<string, int> */
    public array $items = [];

    // Writing an offset reads the property first.
    /** @throws void */
    public function writeItem(): void
    {
        $this->items['a'] = 1;
    }

    // Unlike an assignment, PHPStan gives an increment no write throw point.
    /** @throws void */
    public function countHit(): void
    {
        $this->hits++;
    }
}

final class Sealed
{
    public string $name = '';

    /** @throws void */
    public function read(): string
    {
        return $this->name;
    }
}

final class Temperature
{
    public float $celsius {
        /** @throws \RangeException */
        set (float $value) {
            if ($value < -273.15) {
                throw new \RangeException();
            }
            $this->celsius = $value;
        }
    }

    public string $label {
        /**
         * @throws \LengthException
         * @phpstan-impure
         */
        get {
            echo 'reading';

            return 'x';
        }
    }

    public function warm(): void
    {
        $this->celsius = 20.0;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function warmBy(float $degrees): void
    {
        $this->celsius += $degrees;
    }

    public function nullsafeLabel(?self $other): ?string
    {
        return $other?->label;
    }
}

// A value the native type may refuse is a TypeError.
final class Counter
{
    public int $count = 0;

    /** @var int */
    public $loose = 0;

    /** @throws void */
    public function setFromString(string $value): void
    {
        $this->count = $value;
    }

    /** @throws void */
    public function setFromMixed(mixed $value): void
    {
        $this->count = $value;
    }

    /** @throws void */
    public function setFromInt(int $value): void
    {
        $this->count = $value;
    }

    /** @throws void */
    public function setUntyped(string $value): void
    {
        $this->loose = $value;
    }

    /** @throws void */
    public function increment(): void
    {
        ++$this->count;
    }

    /**
     * @param array{string} $values
     *
     * @throws void
     */
    public function destructure(array $values): void
    {
        [$this->count] = $values;
    }
}
