# sluz – Agent Guidance

## Project

Single-file PHP templating engine with Smarty-like syntax. Zero dependencies, PHP ≥8.0.

- Class: `sluz` (lowercase) in `sluz.class.php`
- Composer autoload: `"files": ["sluz.class.php"]` — no PSR-4 namespace
- Template extension: `.stpl`
- Version string: `$sluz->version` (see `public $version` in `sluz.class.php`)

## Versioning

Development happens on **odd** patch numbers; releases use **even** patch numbers. Bump to an odd version while developing (e.g. `0.9.7`) and to an even version when releasing (e.g. `0.9.8`). See `release-notes.md` for the full release process.

## Commands

```sh
php unit_tests/tests.php           # full suite
php unit_tests/tests.php "Foreach" # filter by test name substring
php unit_tests/tests.php --simple  # quiet mode (pass/fail counts only)
```

## Benchmarking

Evaluate any changes to `sluz.class.php` for performance regressions with the detail benchmark:

```sh
php unit_tests/detail-benchmark.php            # full suite (15000 iters)
php unit_tests/detail-benchmark.php -f foreach # filter by name/description
php unit_tests/detail-benchmark.php -n 50000   # alternate iteration flag
php unit_tests/detail-benchmark.php --brief    # TOTAL millis only (for automated before/after compare)
```

Runs a warmup then times each template scenario (variables, modifiers, foreach, if, mixed, etc.) and prints per-scenario millis/iter-per-second plus a TOTAL. Compare TOTAL (and any scenario you touched) before and after your change to catch regressions. Iterations can also be passed positionally (`php unit_tests/detail-benchmark.php 50000`). `unit_tests/benchmark.php` is a cruder renders-per-second smoke benchmark.

## Architecture

- `sluz.class.php` — the entire library. Parse `{...}` blocks, variables `{$var}`, dot-notation array access (`{$user.name.first}` → `$user['name']['first']`), modifiers (`|strtoupper`, `|substr:0,3`, `|default:"fallback"`), modifier chaining (`{$var|default:"none"|strtoupper}`), `{if}`/`{elseif}`/`{else}`, `{foreach}` (with `$__FOREACH_FIRST`, `$__FOREACH_LAST`, `$__FOREACH_INDEX`), `{include}`, `{literal}`, `{* comments *}`, expression blocks `{$x + 3}`.
- `unit_tests/tests.php` — inline test definitions calling `sluz_test(input, expected, label)`. No test framework. Custom helper functions (`truncate`, `join_comma`, etc.) defined at bottom of file.
- `docs/` — runnable PHP examples in subdirectories. Each includes `sluz.class.php` and fetches a paired `.stpl`.
- `tpls/` — template files. Default lookup path: `tpls/[script_filename_minus_php].stpl`.

## Key API

```php
$s = new sluz();
$s->assign('name', 'value');                            // single var
$s->assign(['k1' => 'v1', ...]);                        // bulk assign
print $s->fetch('tpls/file.stpl');                      // normal fetch
print $s->fetch('tpls/child.stpl', 'tpls/parent.stpl'); // parent/child
print $s->parse_string('Hello {$name}');                // parse string, not file
$s->display('tpls/file.stpl');                          // fetch + print
$s->parse('tpls/file.stpl');                            // alias for fetch()
$s->parent_tpl('tpls/parent.stpl');                     // get/set parent template
$s->set_delimiters('[', ']');                           // custom delimiters (default { / })
$s->setEscapeHtml(true);                                // auto-escape all {$var} output
$s->setSafeMode(true);                                  // never eval(); only built-in modifiers run (placeholder: 'safe mode enabled')
$s->setTemplateRoot('/path/to/tpls');                   // {include} base dir + security fence (both modes)
$s->debug = 1;                                          // verbose debug output
$s->in_unit_test = true;                                // suppress error output during testing
// Global helper functions usable in templates:
//   {$var|escape}  — htmlspecialchars (default), or "url", "js"
//   {$var|raw}     — opt out of auto-escaping
```

## Modes

- **Simple mode**: global function `sluz(key, val)` returns singleton. Auto-prints in destructor. Template auto-resolved as `tpls/[script].stpl`.
- **Inline mode**: `$s->fetch(SLUZ_INLINE)` reads template from `__halt_compiler();` section of the same PHP file.

## Error codes

| Code  | Meaning                           |
|-------|-----------------------------------|
| 18485 | Unable to load include template   |
| 18933 | Bad function/expression           |
| 42280 | Unable to load template file      |
| 45821 | Unclosed tag                      |
| 31558 | Unquoted function parameter       |
| 47204 | Unknown function call in modifier |
| 50981 | Whitespace next to delimiters     |
| 58200 | TypeError in modifier call        |
| 68493 | Missing file in include block     |
| 73467 | Bare word / unknown block         |
| 79134 | Exception in modifier call        |
| 65491 | Unknown escape type in `escape`   |
| 78135 | No inline template found          |
| 52893 | Include path not allowed          |
| 52894 | Circular include                  |
| 88201 | Invalid key passed to `assign()`  |

## Gotchas

- **No PHP diagnostics.** On every supported PHP version (≥8.0), the library must not trigger any PHP-originated diagnostic (`E_NOTICE`, `E_WARNING`, `E_DEPRECATED`, etc.) under `error_reporting(E_ALL)`. All errors must be captured and handled by the library, and reported through its own numbered error codes where appropriate. The unit tests fail any test during which PHP raises such a diagnostic.
- `foreach` loop vars do NOT persist after the loop block (tested explicitly).
- `$__FOREACH_FIRST`/`$__FOREACH_LAST`/`$__FOREACH_INDEX` are reserved variable names inside `{foreach}`.
- **Safe mode** (`setSafeMode(true)`) is an **undocumented** feature for now: it is intentionally absent from `README.md` and should not be advertised in user-facing docs until the maintainer decides otherwise. Behavior: nothing is `eval()`'d, and only the built-in modifiers (`default`, `escape`, `raw`) run — every other modifier, and any chain with a non-built-in link, becomes the literal string `safe mode enabled`. Complex `{if}` conditions fail closed (the branch is skipped; `{else}` still renders). `{include}` must resolve inside the include root (`setTemplateRoot()` pins it and resolves relative names against it, Smarty-style; otherwise resolution is CWD or the simple-mode script dir); absolute, `..`, null-byte, and symlink-escape paths are rejected (52893) before the file is read. Circular includes are rejected in BOTH modes (52894). `setEscapeHtml(true)` composes with `|escape`/`|raw`: the auto-escape opt-out keys off executed modifier names, so params containing "raw"/"escape" cannot bypass it.
- `.gitattributes` controls Packagist archive — see the file for excluded paths.
- `.gitignore` excludes scratch files `x.php`, `tpls/x.stpl`, `tpls/child.stpl`, `tpls/parent.stpl`.
