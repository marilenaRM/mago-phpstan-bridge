# mago-phpstan-bridge (prototype)

Runs unmodified PHPStan rules inside [`mago analyze`](https://github.com/carthage-software/mago),
as a Mago analyzer extension. A rule written for PHPStan reports the same findings, on the same
lines, with the same identifiers.

This is a prototype exploring whether existing PHPStan rule sets can move to Mago without being
rewritten. It is not a package to install in production.

## How it works

| Concern | Provided by |
| :--- | :--- |
| Parsing, type inference, control flow | Mago (Rust) |
| AST handed to the rules | nikic/php-parser, re-parsing the source Mago sends |
| `Scope::getType()` | Mago's inferred expression types, looked up by byte span, converted to PHPStan types (`src/Type/TypeMapper.php`) |
| Class reflection (`ClassReflection`, `ObjectType`…) | PHPStan's own `ReflectionProvider`, booted from the project's PHPStan config |
| Rule list | The `rules:` of that PHPStan config (third-party rules only) |

`src/Scope/UnsupportedScope.php` is generated (`php bin/generate-unsupported-scope.php`): every
method of `Scope`, and of the interfaces PHPStan 2 adds to the scope a rule receives, throws
until `MagoScope` implements it. A rule that reaches one is reported by
Mago as a `MagoBridgeUnsupported` warning instead of running on a guess.

Mirrors PHPStan's `NodeScopeResolver` on one point: `$a?->b()` is also handed to `MethodCall`
rules (and `$a?->b` to `PropertyFetch` rules) with `$a` no longer nullable.

## Not supported

- Virtual nodes (`InClassNode`, `InClassMethodNode`, `FileNode`, `CollectedDataNode`…) and
  therefore collectors: they come from PHPStan's analyser, which does not run here.
- PHPStan's own rules.
- `Scope` methods other than `getType`, `getNativeType` (= inferred type: Mago keeps no
  separate native type), `getScopeType`, `getClassReflection`, `isInClass`, `isInTrait`,
  `getNamespace`, `resolveName`, `getFile`, `getFileDescription`. Dependency tracking
  (`track*Dependency()`) is a no-op: it feeds PHPStan's result cache.
- Inside a trait, `getClassReflection()` is `null`; PHPStan analyses a trait once per using class.
- The worker loads this repository's autoloader only: rules from another project must be
  autoloadable from here (see `autoload-dev` in `composer.json`).
- Each worker boots PHPStan's container for reflection and the rule list, which adds to its start-up time.

## Example rules

`examples/Rule/` holds three rules, each exercising a different part of the bridge:

| Rule | Exercises |
| :--- | :--- |
| `StrictInArrayRule` | scalar types: `getType()`, `getIterableValueType()`, `isInteger()` |
| `MutableDateTimeModifyRule` | object types: `TypeCombinator::removeNull()`, `getObjectClassReflections()`, `ClassReflection::is()`, nullsafe calls |
| `ContainerServiceLookupRule` | class context: `getClassReflection()`, `getConstantStrings()`, literal class-strings |

## Run

```bash
composer install   # also downloads the Mago binary
composer qa        # PHPStan on the bridge, then the parity check
```

`composer parity` (`bin/compare.php fixtures`) runs PHPStan and Mago + bridge on `fixtures/`, with
the rules of `fixtures/phpstan.neon`, and fails unless both report the same
`(file, line, identifier)` triples.

The worker is wired as a Mago extension host in `fixtures/mago.toml`; `MAGO_PHPSTAN_CONFIG`
names the PHPStan config whose `rules:` it runs.

Set `MAGO_PHPSTAN_BRIDGE_DEBUG=/path/to/log` to log, per file, type lookups that found no Mago
type and Mago types mapped to `mixed`.

## License

MIT
