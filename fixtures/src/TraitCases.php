<?php

declare(strict_types=1);

namespace Fixtures\Traits;

use Psr\Container\ContainerInterface;

// PHPStan analyses a trait's body once per using class, in that class's context.
trait LooksUpServices
{
    public function mailer(ContainerInterface $container): mixed
    {
        return $container->get('mailer'); // reported for Newsletter, Wrapper (via Composite), Base - not for Registry, a container itself, nor Child, which inherits it
    }
}

trait Composite
{
    use LooksUpServices;
}

trait ShiftsItself
{
    public function shift(): void
    {
        $this->modify('+1 day'); // reported: `$this` is the using class, a DateTime
    }
}

trait NeverUsed
{
    public function mailer(ContainerInterface $container): mixed
    {
        return $container->get('mailer'); // not reported: no class uses this trait
    }
}

final class Newsletter
{
    use LooksUpServices;
}

final class Registry implements ContainerInterface
{
    use LooksUpServices;

    public function get(string $id): mixed
    {
        return null;
    }

    public function has(string $id): bool
    {
        return false;
    }
}

final class Wrapper
{
    use Composite;
}

final class Clock extends \DateTime
{
    use ShiftsItself;
}

class Base
{
    use LooksUpServices;
}

final class Child extends Base
{
}

// An anonymous class: PHPStan's parser hands it over as an AnonymousClassNode.
$anonymous = new class {
    public function mailer(ContainerInterface $container): mixed
    {
        return $container->get('mailer'); // reported
    }
};

trait Overridable
{
    public function lookup(ContainerInterface $container): mixed
    {
        return $container->get('mailer'); // reported for KeepsLookup only: Overrides declares its own lookup()
    }
}

final class KeepsLookup
{
    use Overridable;
}

final class Overrides
{
    use Overridable;

    public function lookup(ContainerInterface $container): mixed
    {
        return null;
    }
}

trait Counting
{
    private int $count = 0;

    public function getNext(): int
    {
        return ++$this->count;
    }
}

// PHPStan analyses getNext() under its alias only.
final class AliasesCounting
{
    use Counting {
        getNext as getIncremented;
    }
}

// PHPStan analyses getNext() as protected: the public-getter rule skips it.
final class HidesCounting
{
    use Counting {
        getNext as protected;
    }
}

// The alias is the method analysed, with the visibility the same adaptation sets.
final class HidesAliasedCounting
{
    use Counting {
        getNext as private getHidden;
    }
}

// Both adaptations apply to the one analysed method: protected getVisible().
final class SplitsCountingAdaptations
{
    use Counting {
        getNext as protected;
        getNext as getVisible;
    }
}
