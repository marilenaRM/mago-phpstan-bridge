<?php

declare(strict_types=1);

namespace App\Versions;

// The analysed range is PHP 8.3 to 8.4: a property named dynamically may be hooked only where
// a guard leaves 8.4 possible.
final class VersionGuards
{
    /** @throws void */
    public function before84(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID < 80400) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function from84(object $object, string $name): mixed
    {
        if (\PHP_VERSION_ID >= 80400) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function afterEarlyReturn(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID >= 80400) {
            return null;
        }

        return $object->$name;
    }

    /** @throws void */
    public function inElse(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID >= 80400) {
            $value = null;
        } else {
            $value = $object->$name;
        }

        return $value;
    }

    /** @throws void */
    public function inElseif(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID >= 80400) {
            return null;
        } elseif (PHP_VERSION_ID >= 80300) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function inTernary(object $object, string $name): mixed
    {
        return PHP_VERSION_ID < 80400 ? $object->$name : null;
    }

    /** @throws void */
    public function rightOfAnd(object $object, string $name): bool
    {
        return PHP_VERSION_ID < 80400 && $object->$name;
    }

    /** @throws void */
    public function negated(object $object, string $name): mixed
    {
        if (!(PHP_VERSION_ID >= 80400)) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function reversed(object $object, string $name): mixed
    {
        if (80400 > PHP_VERSION_ID) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function bothBounds(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80400) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function exactVersion(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID === 80312) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function impossibleGuard(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID < 80000) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function afterNestedEnd(object $object, string $name, bool $flag): mixed
    {
        if (PHP_VERSION_ID >= 80400) {
            if ($flag) {
                return 1;
            } else {
                return 2;
            }
        }

        return $object->$name;
    }

    /** @throws void */
    public function eitherBound(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID <= 80399 || PHP_VERSION_ID > 80499) {
            return $object->$name;
        }

        return null;
    }

    /** @throws void */
    public function notEqual(object $object, string $name): mixed
    {
        if (PHP_VERSION_ID != 80312) {
            return null;
        }

        return $object->$name;
    }
}
