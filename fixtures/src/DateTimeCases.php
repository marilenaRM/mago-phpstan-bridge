<?php

declare(strict_types=1);

namespace App;

class AppDateTime extends \DateTime
{
}

final class Other
{
    public function modify(string $modifier): self
    {
        return $this;
    }
}

final class DateTimeCases
{
    // `Other|\DateTime`, not `\DateTime|Other`: a method on a union is taken from its first
    // member, and Mago does not keep the declared order (see the README's limits).
    public function run(\DateTime $date, ?\DateTime $maybe, AppDateTime $sub, \DateTimeImmutable $immutable, Other|\DateTime $either, $untyped): void
    {
        $date->modify('+1 day');      // reported
        $maybe?->modify('+1 day');    // reported: nullsafe calls reach MethodCall rules
        $maybe->modify('+1 day');     // reported: null set aside
        $sub->modify('+1 day');       // reported: subclass
        $immutable->modify('+1 day'); // not reported: immutable
        $either->modify('+1 day');    // not reported: may be Other
        $untyped->modify('+1 day');   // not reported: unknown
        $date
            ->modify('+1 day');       // reported, on the line of `modify`
    }
}
