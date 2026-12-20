<?php

declare(strict_types=1);

namespace MagoPhpstanBridge;

use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\ClassLikeKind;
use Mago\Sdk\Analyzer\Metadata\ClassLikeMetadata;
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

    /**
     * @param \Closure(): list<string> $findAnalysedFiles
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly \Closure $findAnalysedFiles,
    ) {
    }

    /**
     * @return list<string> class names, repeated when the trait reaches a class by several paths
     */
    public function usingClasses(Codebase $codebase, string $traitName): array
    {
        /** @var array<string, list<ClassLikeMetadata>> $usersByTrait lowercased trait name => class-likes using it */
        $usersByTrait = [];
        foreach ($codebase->getMultipleClassLikes($codebase->getClassLikeNames()) as $classLike) {
            if (null === $classLike) {
                continue;
            }

            foreach ($classLike->usedTraits as $usedTrait) {
                $usersByTrait[strtolower($usedTrait)][] = $classLike;
            }
        }

        return $this->collect($usersByTrait, strtolower($traitName), []);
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
     * The aliases $className gives $traitName's methods, as its `use` adaptations declare them.
     *
     * @return array<string, string> lowercased method name => alias
     */
    public function methodAliases(string $className, string $traitName): array
    {
        if (!$this->reflectionProvider->hasClass($className)) {
            return [];
        }

        $aliases = [];
        foreach ($this->reflectionProvider->getClass($className)->getNativeReflection()->getTraitAliases() as $alias => $traitMethod) {
            [$trait, $method] = explode('::', $traitMethod, 2) + [1 => ''];
            if (strtolower($trait) === strtolower($traitName)) {
                $aliases[strtolower($method)] = $alias;
            }
        }

        return $aliases;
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
