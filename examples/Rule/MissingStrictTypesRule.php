<?php

declare(strict_types=1);

namespace MagoPhpstanBridge\Example\Rule;

use PhpParser\Node;
use PhpParser\Node\Stmt\Declare_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports a file that does not start with `declare(strict_types=1)`.
 *
 * Exercises PHPStan's virtual FileNode: the whole file as one node.
 *
 * @implements Rule<FileNode>
 */
final class MissingStrictTypesRule implements Rule
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $first = $node->getNodes()[0] ?? null;
        if ($first instanceof Declare_) {
            foreach ($first->declares as $declare) {
                if ('strict_types' === $declare->key->toString()) {
                    return [];
                }
            }
        }

        return [
            RuleErrorBuilder::message('Start the file with declare(strict_types=1).')
                ->identifier('example.missingStrictTypes')
                ->line(1)
                ->build(),
        ];
    }
}
