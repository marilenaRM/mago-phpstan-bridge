<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

final class UnsupportedScopeMethod extends \LogicException
{
    public static function named(string $method): self
    {
        return new self(sprintf('Scope::%s() is not supported by the Mago bridge yet.', $method));
    }
}
