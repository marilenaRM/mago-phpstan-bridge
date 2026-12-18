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
| AST handed to the rules | PHPStan's own parser, re-parsing the source Mago sends: names resolved and parser visitors run, `phpstan.parser.richParserNodeVisitor` services included |
| `Scope::getType()` | Mago's inferred expression types, looked up by byte span, converted to PHPStan types (`src/Type/TypeMapper.php`) |
| Class reflection (`ClassReflection`, `ObjectType`…) | PHPStan's own `ReflectionProvider`, booted from the project's PHPStan config |
| Rule list | The `rules:` of that PHPStan config (third-party rules only) |

`src/Scope/UnsupportedScope.php` is generated (`php bin/generate-unsupported-scope.php`): every
method of `Scope`, and of the interfaces PHPStan 2 adds to the scope a rule receives, throws
until `MagoScope` implements it. A rule that reaches one is reported by
Mago as a `MagoBridgeUnsupported` warning instead of running on a guess.

Mirrors PHPStan's `NodeScopeResolver` on one point: `$a?->b()` is also handed to `MethodCall`
rules (and `$a?->b` to `PropertyFetch` rules) with `$a` no longer nullable.

Traits follow PHPStan's `TraitUseHandler`: a trait's body is not analysed where it is
declared, but once for each class or enum of the analysed files that `use`s it (directly or
through another trait; not for a subclass), with that class as `getClassReflection()`, the
trait as `getTraitReflection()`, and `$this` typed as the class.

An anonymous class gets the class reflection PHPStan gives it
(`ReflectionProvider::getAnonymousClassReflection()`).

Two virtual nodes are built:

- `FileNode`, the whole file, as PHPStan builds it.
- `ReturnStatementsNode` (`MethodReturnStatementsNode`, `FunctionReturnStatementsNode`,
  `ClosureReturnStatementsNode`) once a method, function or closure with a body has been handed
  to the rules. PHPStan fills it from its flow
  analysis, which Mago does not expose, so the bridge rebuilds only part of it from the syntax:
  - `getReturnStatements()` and `getYieldStatements()`, closures and nested classes excluded;
  - `getImpurePoints()`: one for each method, static method and function call whose callee is
    known, with the purity PHPStan's reflection gives it (a single-variant callee's signature is
    used, without argument-based selection), plus PHPStan's uncertain point for an unknown
    instance method. Other impure points (assignments, `echo`, `new`, unknown functions) are
    missing.
  - Empty: `getExecutionEnds()`, `getReturnStatementsAfterFinally()`, and the exit points,
    throw points and end statements of `getStatementResult()`, whose `isAlwaysTerminating()`
    is always false. A rule relying on them gets wrong answers, not an error.

## Not supported

- Virtual nodes other than the two above (`InClassNode`, `InClassMethodNode`,
  arrow functions' and property hooks' return statements, `CollectedDataNode`…) and
  therefore collectors: they come from PHPStan's analyser, which does not run here.
- PHPStan's own rules.
- `Scope` methods other than `getType`, `getNativeType` (= inferred type: Mago keeps no
  separate native type), `getScopeType`, `getClassReflection`, `getTraitReflection`, `isInClass`, `isInTrait`,
  `getNamespace`, `resolveName`, `getFile`, `getFileDescription`, `getFunction`,
  `getFunctionType`. Dependency tracking (`track*Dependency()`) is a no-op: it feeds
  PHPStan's result cache.
- `getFunction()` inside a property hook: the bridge has no reflection to build it from.
- Trait method aliases (`use T { foo as bar; }`): PHPStan renames the method it analyses, the bridge does not.
- Rules must be autoloadable from this repository (see `autoload-dev` in `composer.json`) or
  from the analysed project's Composer autoloader; the config's `bootstrapFiles` are not run.
- Each worker boots PHPStan's container for reflection and the rule list, which adds to its start-up time.

## Example rules

`examples/Rule/` holds seven rules, each exercising a different part of the bridge:

| Rule | Exercises |
| :--- | :--- |
| `StrictInArrayRule` | scalar types: `getType()`, `getIterableValueType()`, `isInteger()` |
| `MutableDateTimeModifyRule` | object types: `TypeCombinator::removeNull()`, `getObjectClassReflections()`, `ClassReflection::is()`, nullsafe calls |
| `ContainerServiceLookupRule` | class context: `getClassReflection()` (anonymous classes included), `getConstantStrings()`, literal class-strings, intersection types |
| `ExitInFunctionRule` | function context: `getFunction()` in functions, methods and closures, phpDoc and `#[\Deprecated]` deprecation |
| `DiscardedSprintfRule` | parser visitors: reads an attribute set by `examples/Visitor/DiscardedResultVisitor`, a `phpstan.parser.richParserNodeVisitor` service |
| `MissingStrictTypesRule` | the `FileNode` virtual node |
| `UnclosedOutputBufferRule` | the `ReturnStatementsNode` virtual node: impure points of function, method and closure bodies |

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

The worker must run in the analysed project's root, as PHPStan's CLI does. Mago sends file paths
relative to its workspace, and starts workers in the configuration file's directory. When
`mago.toml` is not at the workspace root, set the extension host's `working-directory`. Otherwise
each file not found from the worker's directory gets a `MagoBridgeUnsupported` warning saying so.
A file that happens to exist at the same relative path there cannot be told apart. From that
directory, like PHPStan's CLI, the worker loads the project's Composer autoloader (`vendor-dir`
honoured), with its own loader in front.

```toml
[extension-hosts.phpstan]
command = ["php", "/path/to/mago-phpstan-bridge/worker.php"]
working-directory = "/path/to/project"
environment = { MAGO_PHPSTAN_CONFIG = "/path/to/phpstan.neon" }
```

Set `MAGO_PHPSTAN_BRIDGE_DEBUG=/path/to/log` to log, per file, type lookups that found no Mago
type and Mago types mapped to `mixed`.

## License

MIT
