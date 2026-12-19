<?php

declare(strict_types=1);

namespace App;

final class InArrayCases
{
    /**
     * @param list<string> $names
     * @param array<mixed> $anything
     * @param list<int> $ids
     */
    public function run(mixed $unknown, array $anything, int $id, ?int $maybeId, string $name, array $names, array $ids): void
    {
        in_array($unknown, $anything);       // reported: mixed
        in_array($id, [1, 2, 3]);            // not reported: int against ints
        in_array($id, $ids);                 // not reported: int against list<int>
        in_array($name, $names);             // reported: strings
        in_array($unknown, $anything, true); // not reported: strict flag
        in_array($maybeId, [1, 2]);          // reported: nullable needle
        \in_array($id, ['1', '2']);          // reported: int against strings
        IN_ARRAY($id, [1.0]);                // reported: function names are case-insensitive
    }
}
