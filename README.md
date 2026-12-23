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

A name, an identifier or a type is handed to the rules on its own only where PHPStan's handlers do
it: the class and the name of `Foo::BAR`, a constant, the type of a parameter or of a property, a
return type. The others (the class of a `new`, of a static call or of an `instanceof`, a parent,
an interface, a trait used, a member of a union type) are only seen through the node that holds them.

A first-class callable is handed over as PHPStan does, as a `FunctionCallableNode`,
`MethodCallableNode`, `StaticMethodCallableNode` or `InstantiationCallableNode` instead of the call.

Three other virtual nodes are built:

- `FileNode`, the whole file, as PHPStan builds it.
- `ExecutionEndNode` and `ReturnStatementsNode` (`MethodReturnStatementsNode`,
  `FunctionReturnStatementsNode`, `ClosureReturnStatementsNode`), once a method, function or
  closure with a body has been handed to the rules.

PHPStan fills those two from its flow analysis, which Mago does not expose. `src/Flow/FlowAnalyser.php`
redoes it from the syntax and Mago's types, following PHPStan's statement and expression
handlers:

- **Termination** (`isAlwaysTerminating()`): `return`, `throw`, `exit`, `break`/`continue`/`goto`,
  calls to a callee that returns an explicit `never`, `if`/`elseif`/`else` (with conditions
  Mago knows are always true or false), `switch` (default case, `break`), loops (a condition
  always true, a `foreach` over a never-empty iterable, `break`/`continue` levels) and
  `try`/`catch`/`finally`. Statements after one that always terminates are not walked, up to
  a label a `goto` jumps to.
- **Exit points**, **execution ends** (the last statement of the body, or of each branch of an
  `if` that ends it), the **return and yield statements** reached and the returns whose value
  is returned after a `finally` block (`getReturnStatementsAfterFinally()`).
- **Throw points**: `throw`; calls and `new`, from the callee's `@throws` (a conditional one
  resolved against the arguments), a `never` return type, PHPStan's dynamic throw type
  extensions or, with `exceptions.implicitThrows`, an implicit point; a static call on an
  expression (`$x::m()`) also on the receiver's class, as `StaticCallHandler` walks it;
  `$callback()`, from the callable's type or its `__invoke()`, and a closure made from a
  first-class callable (`$o->run(...)`) as a call of its callee, with the closure call's
  arguments; `ReflectionMethod::invoke()`; `ArrayAccess` reads, writes (destructuring
  included), `isset()` and `unset()`; reading or writing a declared property where property
  hooks may exist: its hook's `@throws`, or an implicit point when a subclass could add a hook
  (`PropertyHookThrowPointsResolver`); a `TypeError` when the property's native type may refuse
  the value; a property named dynamically (read, written or unset) where property hooks may
  exist, and writing one the holder does not declare, through `__set()`; iterating a
  `Traversable`; `yield`, `include`, `eval`; division by zero; a `match`
  without default whose arms do not cover the subject. A `@throws` tag on a statement replaces
  its points, and `catch` removes the points it handles, as `TryCatchHandler` does.
- **Impure points**: calls and `new` with the purity PHPStan's reflection gives them, `echo`,
  `print`, `exit`, `yield`, `include`, `eval`, shell execution, `global`, `static`, superglobals,
  static property access, property assignment and unset, a `get` hook with side effects.

Where property hooks may exist follows `getPhpVersion()`, which `PHP_VERSION_ID` guards narrow
(`src/Scope/PhpVersionGuards.php`): `PHP_VERSION_ID` compared with an integer literal, with `!`,
`&&` and `||`, in `if`/`elseif`/`else`, ternaries, the right side of `&&`/`||`, and after an
`if` whose branches end with `return`, `throw`, `exit`, `break`, `continue` or an `if`/`else`
that does. A guard the analysed versions decide is typed `true` or `false`, as PHPStan types it.

Differences from PHPStan. The first ones come from Mago answering types by position, not by flow:

- Every point and statement result carries the body's scope, not the scope at that point.
- A `while` or `for` condition has one type, at its position. PHPStan also types it before the
  first iteration, so a loop whose condition is true on entry only (`$i = 1; while ($i) { … }`)
  is not seen as running at least once.
- A `PHP_VERSION_ID` guard PHPStan narrows and the bridge does not read stays unnarrowed: the
  constant through a variable (`$v = PHP_VERSION_ID`), `version_compare()`, `match`,
  `switch (true)`, a branch that ends in a call to a `never` function.
- A closure is replayed from the callee Mago names, whatever made it: PHPStan replays one from
  `$o->m(...)`, `Foo::m(...)` or `f(...)`, but not from `$x::m(...)` (a plain `Closure` for it),
  and the bridge does not replay `parent::m(...)` or `Closure::fromCallable()`. A partial
  application (`$o->run(true, ?)`) keeps the signature Mago gives it, without the callee's
  `@throws`.
- `unset($o->property)` on a property a subclass could hook gets no implicit throw point;
  PHPStan reports that unset as an error of its own.
- PHPStan takes the method called on a union from the union's first member, so the order of
  the members decides which dynamic throw type extension applies. The order Mago gives is not
  always PHPStan's: on `\DateTime|Other` the bridge and PHPStan can disagree.

The others are PHPStan handlers the analyser does not redo:

- A closure passed to a parameter that calls it at once (`array_map`, `usort`…): its throw
  and impure points stay in the closure, PHPStan adds them to the call.
- Inside a property hook, `$this->property` is the backing value for PHPStan, not a hook call;
  the bridge does not analyse hook bodies, but a closure written in one still counts it as a call.
- `switch` and `match` exhaustiveness only counts constant and enum case values.

## Not supported

- Virtual nodes other than those above (`InClassNode`, `InClassMethodNode`,
  arrow functions' and property hooks' return statements, `CollectedDataNode`…) and
  therefore collectors: they come from PHPStan's analyser, which does not run here.
- PHPStan's own rules.
- `Scope` methods other than `getType`, `getNativeType` (= inferred type: Mago keeps no
  separate native type), `getScopeType`, `getClassReflection`, `getTraitReflection`, `isInClass`, `isInTrait`,
  `getNamespace`, `resolveName`, `resolveTypeByName`, `getVariableType` (of a variable the rule's node
  reads, or of a parameter), `getFile`, `getFileDescription`, `getFunction`,
  `getFunctionType`, `getPhpVersion`, `getIterableKeyType`, `getIterableValueType`, `isInAnonymousFunction`,
  `getAnonymousFunctionReturnType` (native return type only), `canCallMethod`, `canAccessConstant`,
  `canAccessProperty`, `canReadProperty` (from the class the code is in: a closure bound to another
  class with `Closure::bind()` is not known). Dependency tracking (`track*Dependency()`) is a no-op: it feeds
  PHPStan's result cache.
- Types come from Mago. Where Mago infers another type than PHPStan, a rule sees Mago's, and its
  findings can differ. On a method call the bridge keeps PHPStan's verdict where Mago's type would
  hide it: a call none of whose receiver's members has the method is an error type, and what is
  called on that is mixed (Symfony Config's `NodeDefinition::end()`, which PHPStan types as
  `NodeParentInterface|null`, Mago as the union it declares); a call PHPStan resolves to an
  implicit `never` (a non-generic class given type arguments in `@return`) is `never`. Where Mago
  records no type, as in a `match` arm it deems unreachable and PHPStan walks, a literal, a
  parameter, a property, a method call and an instantiation are typed from the expression.
  Measured on Kimai with the example rules, the remaining differences come from flow, which Mago's
  types by position do not carry:
  - a variable PHPStan keeps as an error type after `(string)` of a union with an array, assigned
    in an `if`: Mago types the cast `string`, and the variable read after the `if` is Mago's;
  - an instantiation, which PHPStan types as exactly its class (`ClassReflection::asFinal()`), as
    does the variable it is assigned to: a method of it returning `$this` then has side effects
    only maybe, where the bridge, with Mago's type of the variable, finds them certain.
- Native types: Mago keeps none, so what PHPStan derives from them (the `TypeError` of `get_class()`
  on a value not known natively as an object) is not produced. Declarations would give them for
  parameters, properties and call results only; on Kimai the values are local variables (a
  `foreach` value, the result of a call assigned earlier), whose native type PHPStan infers with a
  flow analysis of its own, native narrowing (`instanceof`, `is_object()`) included.
- `getFunction()` inside a property hook: the bridge has no reflection to build it from.
- The `use` adaptations of a trait reached through another trait are not applied, only those
  of the analysed class's own `use`.
- Rules must be autoloadable from this repository (see `autoload-dev` in `composer.json`), from
  the analysed project's Composer autoloader or from an autoloader the config's `bootstrapFiles`
  register.
- Each worker boots PHPStan's container for reflection and the rule list, which adds to its start-up time.

## Example rules

`examples/Rule/` holds eleven rules, each exercising a different part of the bridge:

| Rule | Exercises |
| :--- | :--- |
| `StrictInArrayRule` | scalar types: `getType()`, `getIterableValueType()`, `isInteger()` |
| `MutableDateTimeModifyRule` | object types: `TypeCombinator::removeNull()`, `getObjectClassReflections()`, `ClassReflection::is()`, nullsafe calls |
| `ContainerServiceLookupRule` | class context: `getClassReflection()` (anonymous classes included), `getConstantStrings()`, literal class-strings, intersection types |
| `ExitInFunctionRule` | function context: `getFunction()` in functions, methods and closures, phpDoc and `#[\Deprecated]` deprecation |
| `DiscardedSprintfRule` | parser visitors: reads an attribute set by `examples/Visitor/DiscardedResultVisitor`, a `phpstan.parser.richParserNodeVisitor` service |
| `MissingStrictTypesRule` | the `FileNode` virtual node |
| `UnclosedOutputBufferRule` | the `ReturnStatementsNode` virtual node: impure points of function, method and closure bodies |
| `MissingReturnRule` | `ExecutionEndNode`: where a body may end, and whether it terminates there; `bin/compare.php` checks it lands on the lines of PHPStan's own `return.missing` |
| `NeverReturnsRule` | the statement result of `ReturnStatementsNode`: `isAlwaysTerminating()` and exit points |
| `UndeclaredThrowRule` | throw points, explicit and implicit, after `try`/`catch` |
| `ImpureGetterRule` | impure points of a public method body, property writes and hook calls included; trait `use` visibility adaptations |
| `ReturnAfterFinallyRule` | `getReturnStatementsAfterFinally()`: the returns a `finally` block runs before |

## Run

```bash
composer install   # also downloads the Mago binary
composer qa        # PHPStan on the bridge, then the parity check
```

`composer parity` (`bin/compare.php <directory>`) runs PHPStan and Mago + bridge on `fixtures/`, with
the rules of `fixtures/phpstan.neon`, and fails unless both report the same findings: same file,
line, identifier and message. It then does the same on `fixtures-disallowed-calls/`, with the rules
of a published package,
[spaze/phpstan-disallowed-calls](https://github.com/spaze/phpstan-disallowed-calls), and the sets it ships.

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

The bridge also works as a Composer dependency of the analysed project (not on Packagist yet: add the
GitHub repository to `repositories`); the command is then
`["php", "vendor/marilena/mago-phpstan-bridge/worker.php"]`.

`php worker.php --list`, with `MAGO_PHPSTAN_CONFIG` set and from the project root, prints as JSON the
paths PHPStan analyses, its level, the rules the bridge runs and those it leaves out, with the reason.
[mago-migrate](https://github.com/marilenaRM/mago-migrate) reads it to write the `mago.toml`.

### Comparing with PHPStan on a project

`parity.neon` makes PHPStan run only the rules the bridge runs: include it after the project's
configuration. When the bridge is not one of the project's dependencies, pass
`--autoload-file=parity-autoload.php` so PHPStan finds its registry.

```neon
includes:
    - phpstan.neon
    - vendor/marilena/mago-phpstan-bridge/parity.neon
```

`mago-migrate parity phpstan` runs both tools this way and compares their findings.

## License

MIT
