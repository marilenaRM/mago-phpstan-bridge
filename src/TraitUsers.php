<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\ClassLikeKind;
use Mago\Sdk\Analyzer\Metadata\ClassLikeMetadata;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ReflectionProvider;

/**
 * The classes a trait is analysed for, as PHPStan's TraitUseHandler decides them: every
 * class or enum declared in an analysed file that uses the trait, directly or through
 * other analysed traits, once per `use` path. A subclass inherits the trait's methods but
 * is not analysed for it.
 *
 * @internal
 */
final class TraitUsers
{
    /** @var array<string, true>|null normalized paths of the files PHPStan would analyse */
    private ?array $analysedFiles = null;

    /** @var array<string, list<ClassLikeMetadata>>|null lowercased trait name => class-likes using it, for $usersGeneration */
    private ?array $usersByTrait = null;

    private ?int $usersGeneration = null;

    /** @var array<string, list<Node\Stmt\TraitUse>> by lowercased class name */
    private array $traitUses = [];

    /**
     * @param \Closure(): list<string> $findAnalysedFiles
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly \Closure $findAnalysedFiles,
        private readonly Parser $parser,
    ) {
    }

    /**
     * @return list<string> class names, repeated when the trait reaches a class by several paths
     */
    public function usingClasses(Codebase $codebase, string $traitName): array
    {
        return $this->collect($this->usersByTrait($codebase), strtolower($traitName), []);
    }

    /**
     * Built once per codebase generation: fetching every class-like, vendor included, for each
     * trait cost seconds on a real project.
     *
     * @return array<string, list<ClassLikeMetadata>>
     */
    private function usersByTrait(Codebase $codebase): array
    {
        $generation = self::generation($codebase);
        if (null !== $this->usersByTrait && null !== $generation && $generation === $this->usersGeneration) {
            return $this->usersByTrait;
        }

        $usersByTrait = [];
        foreach ($codebase->getMultipleClassLikes($codebase->getClassLikeNames()) as $classLike) {
            if (null === $classLike) {
                continue;
            }

            foreach ($classLike->usedTraits as $usedTrait) {
                $usersByTrait[strtolower($usedTrait)][] = $classLike;
            }
        }

        $this->usersGeneration = $generation;

        return $this->usersByTrait = $usersByTrait;
    }

    /**
     * The generation the worker's metadata cache belongs to: Mago bumps it when the codebase
     * changes. The SDK does not expose it, so it is read from the codebase's cache; null, and
     * no memo, if that internal shape changes.
     */
    private static function generation(Codebase $codebase): ?int
    {
        try {
            return (fn (): int => $this->cache->generation)->call($codebase);
        } catch (\Error) {
            return null;
        }
    }

    /**
     * @param array<string, list<ClassLikeMetadata>> $usersByTrait
     * @param array<string, true>                    $visiting     traits on the current path: PHP rejects a cycle, the bridge must not loop on one
     *
     * @return list<string>
     */
    private function collect(array $usersByTrait, string $trait, array $visiting): array
    {
        $visiting[$trait] = true;
        $classes = [];
        foreach ($usersByTrait[$trait] ?? [] as $user) {
            // Mago lists every trait a class-like ends up with; PHPStan follows `use` statements one by one.
            if (!$this->isAnalysed($user->originalName) || !$this->usesDirectly($user->originalName, $trait)) {
                continue;
            }

            if (ClassLikeKind::Trait === $user->kind) {
                $usedTrait = strtolower($user->name);
                if (!isset($visiting[$usedTrait])) {
                    array_push($classes, ...$this->collect($usersByTrait, $usedTrait, $visiting));
                }
            } elseif (ClassLikeKind::Class_ === $user->kind || ClassLikeKind::Enum === $user->kind) {
                $classes[] = $user->originalName;
            }
        }

        return $classes;
    }

    /**
     * Whether $className takes $methodName from $traitName: otherwise PHPStan skips the trait's
     * method for that class (the class overrides it, or another trait provides it).
     */
    public function takesMethodFromTrait(string $className, string $traitName, string $methodName): bool
    {
        if (!$this->reflectionProvider->hasClass($className)) {
            return true;
        }

        $native = $this->reflectionProvider->getClass($className)->getNativeReflection();

        // As NodeScopeResolver::processStmtNode() decides it.
        return !$native->hasMethod($methodName)
            || $native->getMethod($methodName)->getBetterReflection()->getDeclaringClass()->getName() === $traitName;
    }

    /**
     * The `use` adaptations that apply to a trait in a class, as TraitUseHandler collects them:
     * those of the class's `use` statements naming the trait, without a trait or for that trait.
     * A trait reached through another trait gets none.
     *
     * @return list<Node\Stmt\TraitUseAdaptation\Alias>
     */
    public function aliasAdaptations(string $className, string $traitName): array
    {
        $uses = $this->traitUses[strtolower($className)] ??= $this->findTraitUses($className);

        $adaptations = [];
        foreach ($uses as $use) {
            $names = array_map(static fn (Node\Name $name): string => strtolower($name->toString()), $use->traits);
            if (!\in_array(strtolower($traitName), $names, true)) {
                continue;
            }
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Node\Stmt\TraitUseAdaptation\Alias
                    && (null === $adaptation->trait || 0 === strcasecmp($adaptation->trait->toString(), $traitName))) {
                    $adaptations[] = $adaptation;
                }
            }
        }

        return $adaptations;
    }

    /**
     * @return list<Node\Stmt\TraitUse> the `use` statements of a class, from its file
     */
    private function findTraitUses(string $className): array
    {
        if (!$this->reflectionProvider->hasClass($className)) {
            return [];
        }
        $file = $this->reflectionProvider->getClass($className)->getFileName();
        if (null === $file) {
            return [];
        }

        $classLike = (new NodeFinder())->findFirst(
            $this->parser->parseFile($file),
            // An anonymous class leaves namespacedName uninitialised.
            static fn (Node $node): bool => $node instanceof Node\Stmt\ClassLike && isset($node->namespacedName) && 0 === strcasecmp($node->namespacedName->toString(), $className),
        );
        return $classLike instanceof Node\Stmt\ClassLike ? $classLike->getTraitUses() : [];
    }

    private function usesDirectly(string $className, string $trait): bool
    {
        foreach ($this->reflectionProvider->getClass($className)->getNativeReflection()->getTraitNames() as $usedTrait) {
            if (strtolower($usedTrait) === $trait) {
                return true;
            }
        }

        return false;
    }

    private function isAnalysed(string $className): bool
    {
        if (!$this->reflectionProvider->hasClass($className)) {
            return false;
        }

        $file = $this->reflectionProvider->getClass($className)->getFileName();
        if (null === $file) {
            return false;
        }

        if (null === $this->analysedFiles) {
            $this->analysedFiles = [];
            foreach (($this->findAnalysedFiles)() as $analysedFile) {
                $this->analysedFiles[self::normalize($analysedFile)] = true;
            }
        }

        return isset($this->analysedFiles[self::normalize($file)]);
    }

    private static function normalize(string $file): string
    {
        return realpath($file) ?: $file;
    }
}
