<?php

declare(strict_types=1);

namespace App\Statements;

final class StatementCases
{
    private int $a = 0;

    private int $b = 0;

    // The statements after `end:` are reached through the goto.
    public function gotoThenFallsThrough(): int
    {
        goto end;
        echo 'skipped';
        end:
        echo 'reached';
    }

    public function gotoForward(bool $skip): int
    {
        if ($skip) {
            goto end;
        }

        return 1;
        end:
        return 2;
    }

    // A loop that never iterates has no side effects.
    public function getNeverLooping(): int
    {
        while (false) {
            echo 'never';
        }

        return $this->a;
    }

    public function getDestructured(): int
    {
        [$this->a, [, $this->b]] = [1, [2, 3]];

        return $this->a;
    }

    public function returnsBeforeFinally(): int
    {
        try {
            return $this->a;
        } finally {
            $this->b = 0;
        }
    }

    public function finallyReturns(): int
    {
        try {
            return $this->a;
        } finally {
            return $this->b;
        }
    }

    public function catchReturnsBeforeFinally(): int
    {
        try {
            $this->a = random_int(0, 1);
        } catch (\Exception) {
            return 0;
        } finally {
            echo 'done';
        }

        return 1;
    }
}

// bootstrap_abort() is declared by the config's bootstrap file: it never returns.
function returnsThroughBootstrap(bool $fail): int
{
    if ($fail) {
        bootstrap_abort();
    }

    return 1;
}

function endsThroughBootstrap(): int
{
    bootstrap_abort();
}
