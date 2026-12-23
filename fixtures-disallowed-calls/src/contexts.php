<?php

declare(strict_types=1);

namespace DisallowedCalls;

use DisallowedCalls\Legacy\Old;
use DisallowedCalls\Legacy\OldContract;

interface ExtendsOld extends OldContract
{
}

enum Status: string implements OldContract
{
    case On = 'on';

    public const ?Old DEFAULT = null;
}

trait Builds
{
    public function build(): object
    {
        $build = static fn (Old $old): Old => new Old();

        return $build(new static()) ?? new self();
    }

    public function name(): string
    {
        return Old::class.md5('trait');
    }
}

final class Builder extends Service
{
    use Builds;

    public function __construct(private readonly ?Old $promoted = null)
    {
    }

    public function closures(): \Closure
    {
        try {
            return function (Old $old) use (&$captured): ?Old {
                $method = 'run';
                $this->$method();

                return $old instanceof Old ? new Old() : null;
            };
        } catch (Old $e) {
            return fn (string $method) => $this->$method();
        }
    }

    public function lateStatic(string $method, string $function): void
    {
        static::create();
        parent::create();
        static::create(...);
        static::$shared;
        static::OLD;
        $this->$method();
        $function();
        Suit::Spades;
    }
}
