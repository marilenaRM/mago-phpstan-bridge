<?php

declare(strict_types=1);

/*
 * Mago extension worker. Boots PHPStan's container from a PHPStan config (for its
 * rules and class reflection, not its analyser) and serves the rules to Mago.
 *
 * MAGO_PHPSTAN_CONFIG: path to the PHPStan config listing the rules to run.
 */

use Mago\Sdk\Extension;
use Mago\Sdk\Worker;
use MagoPhpstanBridge\Node\ReturnStatementsNodeFactory;
use MagoPhpstanBridge\PhpstanRulesPlugin;
use MagoPhpstanBridge\Scope\FunctionReflectionFactory;
use MagoPhpstanBridge\TraitUsers;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileFinder;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\FileNode;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Node\ReturnStatementsNode;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;

require __DIR__.'/vendor/autoload.php';

$config = getenv('MAGO_PHPSTAN_CONFIG');
$config = is_string($config) ? realpath($config) : false;
$cwd = getcwd();
if (false === $config || false === $cwd) {
    throw new RuntimeException('MAGO_PHPSTAN_CONFIG must name a PHPStan config file.');
}

$tmp = sys_get_temp_dir().'/mago-phpstan-bridge';
$factory = new ContainerFactory($cwd);
// Reflection must know the classes declared in the analysed files: build once to
// read the config's `paths`, then again with them, as PHPStan's CLI does.
/** @var list<string> $paths */
$paths = $factory->create($tmp, [$config], [])->getParameter('paths');
$container = $factory->create($tmp, [$config], $paths, analysedPathsFromConfig: $paths);
ContainerFactory::postInitializeContainer($container);

$rules = [];
foreach ($container->getServicesByTag('phpstan.rules.rule') as $rule) {
    \assert($rule instanceof Rule);

    // PHPStan's own rules need its full analyser; only third-party rules are bridged.
    if (str_starts_with($rule::class, 'PHPStan\\')) {
        continue;
    }

    // Virtual nodes (InClassNode, CollectedDataNode...) are produced by PHPStan's
    // NodeScopeResolver, which does not run here; the bridge builds only these.
    $nodeType = $rule->getNodeType();
    if (str_starts_with($nodeType, 'PHPStan\\Node\\') && !\in_array($nodeType, [FileNode::class, ReturnStatementsNode::class, FunctionReturnStatementsNode::class, MethodReturnStatementsNode::class, ClosureReturnStatementsNode::class], true)) {
        fwrite(STDERR, sprintf("[bridge] skipped %s: virtual node %s is not supported\n", $rule::class, $nodeType));

        continue;
    }

    $rules[] = $rule;
}

// The parser PHPStan analyses with, minus its cache: it runs the extensions'
// richParserNodeVisitor services, which rules may rely on.
$parser = $container->getService('currentPhpVersionRichParser');
\assert($parser instanceof Parser);

fwrite(STDERR, sprintf("[bridge] %d rule(s) bridged from %s\n", count($rules), $config));

$reflectionProvider = $container->getByType(ReflectionProvider::class);
$functionReflectionFactory = FunctionReflectionFactory::fromContainer($container);

(new Worker(new Extension(
    identifier: 'marilena/mago-phpstan-bridge',
    name: 'PHPStan rules bridge',
    version: '0.1.0',
    analyzerPlugins: [
        new PhpstanRulesPlugin(
            $rules,
            $parser,
            $reflectionProvider,
            $functionReflectionFactory,
            new TraitUsers($reflectionProvider, static function () use ($container, $paths): array {
                // The files PHPStan itself would analyse: a trait is analysed only for their classes.
                $fileFinder = $container->getService('fileFinderAnalyse');
                \assert($fileFinder instanceof FileFinder);

                return array_values($fileFinder->findFiles($paths)->getFiles());
            }),
            new ReturnStatementsNodeFactory($reflectionProvider, $functionReflectionFactory),
        ),
    ],
)))->run();
