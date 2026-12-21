<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use PhpParser\Node;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\NonIgnorableRuleError;
use PHPStan\Rules\RuleError;

/**
 * The PHPStan ignore comments of one file (phpstan-ignore, with or without identifiers, and its
 * -line and -next-line forms), applied like PHPStan's LocalIgnoresProcessor: a line ignored
 * without identifiers drops every error on it, and each listed identifier drops one error.
 *
 * PHPStan analyses a trait once per class using it, each time with its own copy of the
 * trait's ignores: the context is the using class.
 */
final class LocalIgnores
{
    /** @var array<string, array<int, list<array{name: string, comment: string|null}>|null>> by context */
    private array $remaining = [];

    /**
     * @param array<int, list<array{name: string, comment: string|null}>|null> $lines as PHPStan's RichParser sets them on the first statement
     */
    private function __construct(
        private readonly array $lines,
    ) {
    }

    /**
     * @param array<Node> $ast
     */
    public static function fromAst(array $ast): self
    {
        /** @var array<int, list<array{name: string, comment: string|null}>|null> $lines */
        $lines = [] === $ast ? [] : $ast[array_key_first($ast)]->getAttribute('linesToIgnore', []);

        return new self($lines);
    }

    public function ignores(RuleError $error, int $line, string $context): bool
    {
        if ($error instanceof NonIgnorableRuleError || !\array_key_exists($line, $this->lines)) {
            return false;
        }

        $this->remaining[$context] ??= $this->lines;
        if (!\array_key_exists($line, $this->remaining[$context])) {
            return false;
        }

        $identifiers = $this->remaining[$context][$line];
        if (null === $identifiers) {
            return true;
        }
        if (!$error instanceof IdentifierRuleError) {
            return false;
        }

        foreach ($identifiers as $i => $identifier) {
            if ($identifier['name'] !== $error->getIdentifier()) {
                continue;
            }

            unset($identifiers[$i]);
            if ([] === $identifiers) {
                unset($this->remaining[$context][$line]);
            } else {
                $this->remaining[$context][$line] = array_values($identifiers);
            }

            return true;
        }

        return false;
    }
}
