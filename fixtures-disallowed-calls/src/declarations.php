<?php

declare(strict_types=1);

namespace DisallowedCalls\Legacy {
    class Old
    {
    }

    interface OldContract
    {
    }

    trait OldTrait
    {
    }
}

namespace DisallowedCalls {
    interface Contract
    {
        public function run(): string;
    }

    #[\Attribute]
    final class Marker
    {
    }

    class Forbidden
    {
    }

    enum Suit
    {
        case Hearts;
        case Spades;
    }

    function helper(): string
    {
        return '';
    }

    class Service implements Contract
    {
        public const OLD = 1;

        public string $state = '';

        public static int $shared = 0;

        public function run(): string
        {
            return $this->state;
        }

        public static function create(): static
        {
            return new static();
        }

        public static function other(): self
        {
            return new self();
        }

        public function allowed(): string
        {
            $callable = helper(...);

            return helper().$callable();
        }
    }

    class Child extends Service
    {
        public static function make(): Service
        {
            return new parent();
        }

        public function run(): string
        {
            return parent::run();
        }
    }
}
