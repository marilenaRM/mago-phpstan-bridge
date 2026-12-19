<?php

declare(strict_types=1);

namespace App;

if ('cli' !== \PHP_SAPI) {
    exit(1); // not reported: top level
}

function shutdown(int $code): never
{
    exit($code); // reported: App\shutdown()
}

function guarded(): \Closure
{
    return fn (bool $ok) => $ok ?: exit(2); // reported: App\guarded(), arrow functions stay in it
}

/**
 * @deprecated use shutdown()
 */
function legacyShutdown(): never
{
    die(); // not reported: deprecated by phpDoc
}

final class Cli
{
    public function run(callable $command): void
    {
        $handler = static function () use ($command): void {
            $command() || exit(3); // reported: App\Cli::run(), closures stay in it
        };
        $handler();
    }

    #[\Deprecated]
    public function legacyRun(): void
    {
        exit; // not reported: deprecated by attribute
    }
}
