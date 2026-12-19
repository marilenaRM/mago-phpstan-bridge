<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Scope;

use Mago\Sdk\Analyzer\FileAnalysis;
use Mago\Sdk\Analyzer\Type;

/**
 * Mago's expression types for one file, indexed by byte span, fetched once per file.
 */
final class ExpressionTypes
{
    private int $misses = 0;

    /**
     * @param array<string, Type> $bySpan keyed "start:end", end exclusive
     */
    private function __construct(private readonly array $bySpan)
    {
    }

    public static function fromAnalysis(FileAnalysis $analysis): self
    {
        $bySpan = [];
        foreach ($analysis->getAllExpressionTypes() as $expression) {
            $bySpan[$expression->span->start.':'.$expression->span->end] = $expression->type;
        }

        return new self($bySpan);
    }

    public function at(int $start, int $end): ?Type
    {
        $type = $this->bySpan[$start.':'.$end] ?? null;
        if (null === $type) {
            ++$this->misses;
        }

        return $type;
    }

    public function count(): int
    {
        return \count($this->bySpan);
    }

    public function getMisses(): int
    {
        return $this->misses;
    }
}
