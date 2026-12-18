<?php

declare(strict_types=1);

namespace App\Buffer;

function render(callable $template): string
{
    ob_start(); // not reported: closed below

    $template();

    return (string) ob_get_clean();
}

function leak(): void
{
    ob_start(); // reported
}

final class View
{
    public function leak(): void
    {
        ob_start(); // reported
    }

    public function closedInClosure(): \Closure
    {
        ob_start(); // reported: the closure's body is not this method's

        return static fn () => ob_get_clean();
    }

    public function leakInClosure(): \Closure
    {
        return static function (): void {
            ob_start(); // reported: in the closure's own body
        };
    }

    public function none(): void
    {
    }
}
