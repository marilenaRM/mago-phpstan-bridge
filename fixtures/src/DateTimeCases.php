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
    public function run(\DateTime $date, ?\DateTime $maybe, AppDateTime $sub, \DateTimeImmutable $immutable, \DateTime|Other $either, $untyped): void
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
