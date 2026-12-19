<?php

declare(strict_types=1);

namespace App;

use Psr\Container\ContainerInterface;

final class Mailer
{
}

final class Newsletter
{
    public function __construct(private ContainerInterface $container)
    {
    }

    public function send(string $dynamic): void
    {
        $this->container->get(Mailer::class); // reported: literal class-string
        $this->container->get('app.mailer');  // reported: constant string
        $this->container->get($dynamic);      // not reported: not a constant
    }
}

final class ChainContainer implements ContainerInterface
{
    public function __construct(private ContainerInterface $inner)
    {
    }

    public function get(string $id): mixed
    {
        return $this->inner->get('fallback'); // not reported: inside a container
    }

    public function has(string $id): bool
    {
        return $this->inner->has($id);
    }
}

final class CountedLookup
{
    public function find(\Countable&ContainerInterface $services): mixed
    {
        return $services->get('app.mailer'); // reported: the intersection is a container
    }
}

function containerFactory(ContainerInterface $inner): ContainerInterface
{
    return new class($inner) implements ContainerInterface {
        public function __construct(private ContainerInterface $inner)
        {
        }

        public function get(string $id): mixed
        {
            return $this->inner->get('fallback'); // not reported: inside a container, anonymous
        }

        public function has(string $id): bool
        {
            return $this->inner->has($id);
        }
    };
}
