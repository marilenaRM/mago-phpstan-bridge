<?php

declare(strict_types=1);

/*
 * Mago extension worker. Boots PHPStan's container from a PHPStan config (for its
 * rules and class reflection, not its analyser) and serves the rules to Mago.
 *
 * MAGO_PHPSTAN_CONFIG: path to the PHPStan config listing the rules to run.
 * --list: print the analysed paths, the level, the rules the bridge runs and those it leaves out,
 * as JSON, instead of serving Mago.
 *
 * The worker runs in the analysed project's root, as PHPStan's CLI does: Mago sends file
 * paths relative to its workspace, and starts workers in the configuration file's directory
 * unless the extension host's `working-directory` says otherwise.
 */

use Composer\Autoload\ClassLoader;
use Mago\Sdk\Extension;
use Mago\Sdk\Worker;
use MagoPhpstanBridge\BridgedRules;
use MagoPhpstanBridge\Flow\FlowAnalyser;
use MagoPhpstanBridge\Node\ReturnStatementsNodeFactory;
use MagoPhpstanBridge\PhpstanRulesPlugin;
use MagoPhpstanBridge\Scope\FunctionReflectionFactory;
use MagoPhpstanBridge\Scope\PhpVersionGuards;
use MagoPhpstanBridge\TraitUsers;
use MagoPhpstanBridge\Type\TypeMapper;
use PHPStan\Analyser\ConstantResolver;
use PHPStan\Command\BootstrapFilesRunner;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileFinder;
use PHPStan\Parser\Parser;
use PHPStan\PharAutoloader;
use PHPStan\Php\ConfiguredPhpVersionRangeHelper;
use PHPStan\Php\PhpVersion;
use PHPStan\Php\PhpVersionFactory;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\IntegerRangeType;

// The bridge's own vendor directory, or the project's when the bridge is installed as a dependency.
$bridgeAutoload = null;
foreach ([__DIR__.'/vendor/autoload.php', __DIR__.'/../../autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $bridgeAutoload = (string) realpath($candidate);

        break;
    }
}
if (null === $bridgeAutoload) {
    throw new RuntimeException('Run composer install in the bridge, or install the bridge with Composer.');
}
$bridgeLoader = require $bridgeAutoload;
\assert($bridgeLoader instanceof ClassLoader);

$config = getenv('MAGO_PHPSTAN_CONFIG');
$config = is_string($config) ? realpath($config) : false;
$cwd = getcwd();
if (false === $config || false === $cwd) {
    throw new RuntimeException('MAGO_PHPSTAN_CONFIG must name a PHPStan config file.');
}

// Like PHPStan's CLI: the analysed project's classes become autoloadable (rules and their
// services may need them at run time), and the bridge's own loader is put back in front.
$composerJson = getenv('COMPOSER');
$composerJson = $cwd.'/'.basename(trim(is_string($composerJson) ? $composerJson : 'composer.json'));
$composer = is_file($composerJson) ? json_decode((string) file_get_contents($composerJson), true) : null;
$vendorDir = \is_array($composer) && \is_array($composer['config'] ?? null) && \is_string($composer['config']['vendor-dir'] ?? null) ? $composer['config']['vendor-dir'] : 'vendor';
$vendorDir = $cwd.'/'.trim($vendorDir, '/');
$projectPaths = [];
if (is_file($vendorDir.'/autoload.php') && realpath($vendorDir.'/autoload.php') !== $bridgeAutoload) {
    $bridgeLoader->unregister();
    require_once $vendorDir.'/autoload.php';
    $bridgeLoader->register(true);
    if (is_array($composer)) {
        $projectPaths[] = $cwd;
    }
}

// Like PHPStan's binary: configurations name files inside the archive by this alias, as conf/bleedingEdge.neon does.
Phar::loadPhar(dirname((string) (new ReflectionClass(PharAutoloader::class))->getFileName()).'/phpstan.phar', 'phpstan.phar');

$tmp = sys_get_temp_dir().'/mago-phpstan-bridge';
$factory = new ContainerFactory($cwd);
// Reflection must know the classes declared in the analysed files: build once to
// read the config's `paths`, then again with them, as PHPStan's CLI does.
/** @var list<string> $paths */
$paths = $factory->create($tmp, [$config], [], $projectPaths)->getParameter('paths');
$container = $factory->create($tmp, [$config], $paths, $projectPaths, analysedPathsFromConfig: $paths);
ContainerFactory::postInitializeContainer($container);

// Like BootstrapFilesRunner::run(): the config's bootstrapFiles, with $container in scope,
// before any rule is built; the autoloaders they register reach reflection.
$autoloadFunctionsBefore = spl_autoload_functions();
$bootstrapFiles = $container->getParameter('bootstrapFiles');
\assert(\is_array($bootstrapFiles));
foreach ($bootstrapFiles as $bootstrapFile) {
    \assert(\is_string($bootstrapFile));
    if (!is_file($bootstrapFile)) {
        throw new RuntimeException(sprintf('Bootstrap file %s does not exist.', $bootstrapFile));
    }
    (static function (string $file) use ($container): void {
        require_once $file;
    })($bootstrapFile);
}
BootstrapFilesRunner::mergeNewAutoloadFunctions($autoloadFunctionsBefore);

$selection = BridgedRules::select($container->getServicesByTag('phpstan.rules.rule'));
foreach ($selection->skipped as $ruleClass => $reason) {
    // PHPStan's own rules are always left out: only the others are worth a line.
    if (!str_starts_with($ruleClass, 'PHPStan\\')) {
        fwrite(STDERR, sprintf("[bridge] skipped %s: %s\n", $ruleClass, $reason));
    }
}
$rules = $selection->bridged;

// `--list`: print which rules the bridge runs and which it leaves out, as JSON, and stop.
if (\in_array('--list', $argv, true)) {
    echo json_encode([
        'paths' => $paths,
        // PHPStan's CLI adds the level's rules from this parameter; the container built here has none of them.
        'level' => $container->getParameter('level'),
        'bridged' => array_map(static fn (object $rule): string => $rule::class, $rules),
        'skipped' => $selection->skipped,
    ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), "\n";

    exit(0);
}

// The parser PHPStan analyses with, minus its cache: it runs the extensions'
// richParserNodeVisitor services, which rules may rely on.
// The PHP_VERSION_ID values getPhpVersion() answers, as MutatingScope::resolvePhpVersion() does
// outside version guards: the configured phpVersion range, else the single analysed version.
[$minPhpVersion, $maxPhpVersion] = $container->getByType(ConfiguredPhpVersionRangeHelper::class)->getVersionRange();
$analysedVersionId = $container->getByType(PhpVersion::class)->getVersionId();
$configuredRange = null === $minPhpVersion && (null === $maxPhpVersion || PhpVersionFactory::MAX_PHP_VERSION === $maxPhpVersion->getVersionId())
    ? null
    : IntegerRangeType::fromInterval($minPhpVersion?->getVersionId() ?? ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID, $maxPhpVersion?->getVersionId());
$phpVersions = new PhpVersionGuards(
    $configuredRange ?? new ConstantIntegerType($analysedVersionId),
    // PHP_VERSION_ID before any guard, as ConstantResolver types it.
    IntegerRangeType::fromInterval(max(ConstantResolver::PHP_MIN_ANALYZABLE_VERSION_ID, $minPhpVersion?->getVersionId() ?? 0), $maxPhpVersion?->getVersionId()),
    $configuredRange,
    $analysedVersionId,
);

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
            }, $parser),
            new ReturnStatementsNodeFactory(FlowAnalyser::fromContainer($container), $functionReflectionFactory),
            $phpVersions,
            new TypeMapper($reflectionProvider, $container->getByType(InitializerExprTypeResolver::class)),
        ),
    ],
)))->run();
