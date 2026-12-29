# User guide

[Install with Composer](README.md#quick-start) · [Changelog](CHANGELOG.md)

- [Compile a string or file](#compiling-stylesheets) · [Sass language version](#sass-language-version) · [Command line](#command-line)
- [Import paths](#import-paths) · [Filesystems](#filesystems) · [Modules](#modules) · [Colors and calculations](#colors-and-calculations)
- [Output formatting](#output-formatting) · [Source maps](#source-maps)
- [Preset variables](#preset-variables) · [Custom functions](#custom-functions) · [Sass values](#sass-values)
- [Custom importers](#custom-importers) · [Warnings and logging](#warnings-and-logging)
- [Caching](#caching) · [Performance](#performance) · [Security considerations](#security-considerations)
- [Compatibility with Dart Sass](#compatibility-with-dart-sass)

## Compiling stylesheets

Load Composer's autoloader once. Create a `Compiler`, set its options, then
call `compileString()` or `compileFile()`. The PHP examples below assume the
autoloader is available and use `Shyim\ScssPhp` as the package namespace.

```php
<?php

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassException;

require_once __DIR__ . '/vendor/autoload.php';

$compiler = new Compiler();

try {
    $result = $compiler->compileString(<<<'SCSS'
        @use "sass:color";
        $color: #abc;
        div { color: color.adjust($color, $lightness: 20%); }
        SCSS);
    echo $result->getCss();
} catch (SassException $error) {
    // For a local build script. Keep diagnostics out of public responses.
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
```

For a file on disk, pass the entry point to `compileFile()`.

```php
$result = $compiler->compileFile(__DIR__ . '/scss/app.scss');
file_put_contents(__DIR__ . '/public/app.css', $result->getCss());
```

Both methods return a `CompilationResult`. They throw an exception implementing
`Exception\SassException` for Sass errors. A file read failure can also throw
`RuntimeException`.

| Method | Result |
| --- | --- |
| `getCss()` | Compiled CSS as a string. |
| `getIncludedFiles()` | Files loaded during compilation, excluding the entry point. Include the entry point separately in a file watcher. |
| `getSourceMap()` | Source map JSON, or `null` if no map was generated. |

## Sass language version

The compiler defaults to `SassVersion::V1`. Keep this setting for Bootstrap
and other stylesheets that use `/` for arithmetic or rely on legacy color
functions. To try the experimental Sass 2.0 behavior, select `V2` before
compilation.

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\SassVersion;

$compiler = new Compiler();
$compiler->setSassVersion(SassVersion::V2);
echo $compiler->compileString(<<<'SCSS'
    @use "sass:list";
    @use "sass:math";
    $ratio: 12px / 2;
    .card {
      ratio: $ratio;
      parts: list.length($ratio);
      width: math.div(12px, 2);
    }
    SCSS)->getCss();
```

| Declaration | Sass 1.x (default) | Sass 2.0 |
| --- | --- | --- |
| `ratio` | `6px` | `12px / 2` |
| `parts` | `1` | `2` |
| `width` | `6px` | `6px` |

In `V2`, space-separated lists bind more tightly than `/`, so `a b / c d`
contains two pairs. Division still works in `calc()`. Use `math.div()` for
arithmetic across versions. For example, replace `$gap / 2` with
`math.div($gap, 2)` after adding `@use "sass:math"`.

The version also affects color functions, selector extension, and diagnostics.
For example, use `color.channel($color, "red", $space: rgb)` in place of
`color.red($color)`. Declare variables at the stylesheet root before assigning
them with `!global`. Write `1 + 2` with spaces on both sides of the operator.

The setting applies to the entire compilation, including imported modules.
When parsing values separately, pass the same version to
`ValueConverter::parseValue('3/2', $compiler->getSassVersion())`.
Both modes can share a PHP cache directory. The cache stores separate
entries for each version.

## Command line

Composer exposes `vendor/bin/scss` in a project that depends on this
package. In a checkout of the compiler itself, use `bin/scss` after
`composer install`. Create the destination directory before writing files.

```sh
vendor/bin/scss --style=compressed --load-path=scss scss/app.scss public/app.css
vendor/bin/scss --sourcemap --embed-sources scss/app.scss public/app.css
echo 'a { width: 1px + 2px; }' | vendor/bin/scss
echo 'a { aspect-ratio: 3/2; }' | vendor/bin/scss --sass-version=2
```

Without an input file the command reads standard input. Without an output
file it writes CSS to standard output. Repeat `--load-path` (or `-I`) to add
directories. With `--sourcemap`, use `--embed-source-map` for an inline map or
`--embed-sources` to include the source text. Maps are inline when writing to
standard output. Run `vendor/bin/scss --help` for all options.

## Import paths

For `@use`, `@forward` and Sass `@import`, the compiler searches the directory
of the stylesheet making the request first, then the configured import paths.
When compiling a string, pass the existing source file's path as the second
argument to `compileString($scss, $path)` to resolve relative imports from it.
With the default local filesystem, configure search paths explicitly if the
entry file does not exist. The working directory is not searched. Add
`getcwd()` as an import path if you need it.

Import paths are search locations, as in Dart Sass, and do not restrict what a
stylesheet can load. `../`, absolute paths and symbolic links can reach other
files. Use a rooted [filesystem](#filesystems) for untrusted stylesheets.

```php
use Shyim\ScssPhp\Compiler;

$compiler = new Compiler();
$compiler->setImportPaths(__DIR__ . '/assets/stylesheets');
$compiler->addImportPath(__DIR__ . '/node_modules');

echo $compiler->compileString('@use "mixins";')->getCss();
```

`setImportPaths()` replaces the search list and accepts a single directory
or an array. `addImportPath()` appends a directory or a
[custom importer](#custom-importers). In this example the compiler can load
`assets/stylesheets/_mixins.scss` or `assets/stylesheets/mixins.scss`.
Use forward slashes in Sass URLs, including on Windows.

## Filesystems

By default the compiler reads local files. Call `setFilesystem()` to replace the
source of the entry point and all dependencies, including files loaded by
`@import`, `@use`, `@forward` and `meta.load-css()`. This setting applies to
stylesheet inputs. The [PHP code cache](#caching) stays on local disk.

### Layering themes

Put the customer overrides first. Here the base theme supplies the entry point
and the button, while the customer supplies the color.

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Filesystem\InMemoryFilesystem;
use Shyim\ScssPhp\Filesystem\LayeredFilesystem;

$customer = new InMemoryFilesystem([
    '/theme/_colors.scss' => '$accent: red;',
]);
$base = new InMemoryFilesystem([
    '/theme/main.scss' => '@use "button";',
    '/theme/_button.scss' => '@use "colors"; .btn { color: colors.$accent; }',
    '/theme/_colors.scss' => '$accent: blue;',
]);

$compiler = new Compiler();
$compiler->setFilesystem(new LayeredFilesystem([$customer, $base]));
echo $compiler->compileFile('/theme/main.scss')->getCss();
// .btn { color: red; }
```

Each exact filename comes from the first layer that has it. Every nested
import searches the whole stack again. Override `_colors.scss` with the same
filename. Adding `colors.scss` alongside `_colors.scss` creates two different
Sass candidates and produces an ambiguity error.

To keep the base theme on disk, replace `$base` with
`new \Shyim\ScssPhp\Filesystem\LocalFilesystem(__DIR__ . '/base')`.
The logical path `/theme/main.scss` then maps to `base/theme/main.scss`.
A rooted local filesystem rejects paths and symbolic links outside its root.
A stylesheet that tries to load one fails with a `SassException`.

Virtual paths use forward slashes and start at `/`. The compiler normalizes
`.` and `..` before calling the adapter. Use logical paths in `setImportPaths()`
and in [importer callbacks](#custom-importers). A string can have a virtual
location even if that entry does not exist in storage.

```php
$result = $compiler->compileString('@use "button";', '/theme/preview.scss');
```

There is no implicit fallback to the host working directory. The deprecated
`scssphp-glob()` helper is available only with an unrooted local filesystem.

### Custom storage, S3 and Flysystem

Implement `Shyim\ScssPhp\Filesystem\FilesystemInterface` to supply your own
storage or layering policy. Its single method, `resolve(string $path): ?SourceFile`,
receives one exact candidate. The compiler handles partials, extensions,
import-only files and directory indexes.

- Return `null` for a missing file. Throw on storage failures so that another
  layer cannot silently hide an error.
- Keep `SourceFile::$path` logical. Relative imports, diagnostics, source maps
  and `getIncludedFiles()` use this name.
- Give aliases of one file the same stable `canonicalId` for module reuse and
  loop detection. Within one adapter, different files need distinct IDs.
- Supply a reader that returns the original stylesheet text. The compiler
  reads the selected file lazily and reuses its contents for source maps.

A single Sass URL can produce several candidate names. For remote storage,
index the available objects once per deployment or build. The following
adapter checks a manifest in memory and downloads only selected files.

```php
use Shyim\ScssPhp\Filesystem\FilesystemInterface;
use Shyim\ScssPhp\Filesystem\SourceFile;

final readonly class ManifestFilesystem implements FilesystemInterface
{
    /**
     * @param array<string, string> $keys Logical path to object key.
     * @param Closure(string): string $read
     */
    public function __construct(private array $keys, private Closure $read)
    {
    }

    public function resolve(string $path): ?SourceFile
    {
        $key = $this->keys[$path] ?? null;
        if ($key === null) {
            return null;
        }

        return new SourceFile($path, $key, fn () => ($this->read)($key));
    }
}
```

With a configured AWS SDK for PHP S3 client in `$s3`, map logical paths to the
keys in your bucket. This example overrides just the base theme's colors.

```php
$keys = ['/theme/_colors.scss' => 'customers/42/theme/_colors.scss'];
$remote = new ManifestFilesystem($keys, static fn (string $key): string =>
    (string) $s3->getObject(['Bucket' => 'themes', 'Key' => $key])['Body']
);
$compiler->setFilesystem(new LayeredFilesystem([$remote, $base]));
$result = $compiler->compileFile('/theme/main.scss');
```

For a configured Flysystem filesystem, pass its `read` method as the reader.

```php
$remote = new ManifestFilesystem($keys, $flysystem->read(...));
$compiler->setFilesystem(new LayeredFilesystem([$remote, $base]));
```

Both libraries are optional application dependencies. The compiler caches
successful and missing lookups for one compilation. Refresh the manifest
when files are added or removed. Changes to an existing object's contents
are picked up on the next compilation, including with the PHP cache enabled.

## Modules

The [Sass module system](https://sass-lang.com/documentation/at-rules/use/)
lets you publish variables, functions and mixins without adding them all to
the global scope. Put the following files in the same directory.

```scss
// _library.scss
$primary: blue !default;

@function double($value) {
  @return $value * 2;
}
```

```scss
// app.scss
@use "sass:math";
@use "library" as lib with ($primary: red);

.example {
  color: lib.$primary;
  width: lib.double(math.div(10px, 4));
}
```

Compiling `app.scss` gives `.example` a red text color and a width of `5px`.
A module runs once per compilation. Its CSS appears once, before the CSS of
the stylesheets that use it.

- `@use` supports a namespace, `as *` and configuration with `with (...)`.
  Access variables with `lib.$primary`, assign to namespace variables or call
  a mixin with `@include lib.name`.
- `@forward` can add a prefix, select members with `show` or `hide`, and set
  configuration with `with (...)`, including `!default` values.
- Members starting with `-` or `_` are private. An `@extend` affects the
  current module and its dependencies.
- Built-in modules include `sass:math`, `sass:color`, `sass:list`, `sass:map`,
  `sass:meta`, `sass:selector` and `sass:string`. Use `meta.load-css()` to load
  CSS and `meta.get-mixin()` with `meta.apply()` to pass mixins as values.
- Legacy `@import` can load stylesheets that use modules. Import-only files
  such as `_library.import.scss` can provide a separate legacy interface.

### Indented syntax

You can load `.sass` files. The compiler converts the indented syntax line
by line. Multiline statements are limited to selector lists, comments and
content inside parentheses or brackets, such as maps and argument lists.

## Colors and calculations

The compiler supports `rgb()`, `hsl()`, `hwb()`, `lab()`, `lch()`, `oklab()`,
`oklch()` and `color()`, including missing channels written as `none`.
Use `sass:color` for operations such as `color.channel()`, `color.to-space()`,
`color.mix()` with an interpolation method and `color.to-gamut()`.

```scss
@use "sass:color";

.badge {
  color: color.to-space(#036, oklch);
  width: calc(100% - 2 * 8px);
}
```

The width becomes `calc(100% - 16px)`. The compiler can multiply the lengths
at build time, while the percentage depends on the browser's layout.
It also evaluates compatible arguments to `min()`, `max()`, `clamp()`,
`round()`, `mod()`, `rem()`, trigonometric functions, `pow()`, `sqrt()`,
`hypot()`, `log()`, `exp()`, `abs()` and `sign()`. CSS `if()` supports Sass
conditions such as `if(sass($compact): 4px; else: 8px)`.

## Output formatting

`OutputStyle::EXPANDED` is the default. To minimize whitespace, configure
the compiler before compiling.

```php
use Shyim\ScssPhp\OutputStyle;

$compiler->setOutputStyle(OutputStyle::COMPRESSED);
```

For example, start with this SCSS.

```scss
/*! Comment */
.navigation {
  ul {
    line-height: 20px;
    color: blue;
    a { color: red; }
  }
}
.footer {
  .copyright { color: silver; }
}
```

**Expanded CSS**

```css
/*! Comment */
.navigation ul {
  line-height: 20px;
  color: blue;
}
.navigation ul a {
  color: red;
}
.footer .copyright {
  color: silver;
}
```

**Compressed CSS**

```css
/*! Comment */.navigation ul{line-height:20px;color:blue}.navigation ul a{color:red}.footer .copyright{color:silver}
```

## Source maps

Source maps let browser developer tools show the Sass file and line behind a
CSS rule. With `Compiler::SOURCE_MAP_FILE`, your application writes both files.

```php
use Shyim\ScssPhp\Compiler;

$compiler = new Compiler();
$compiler->setSourceMap(Compiler::SOURCE_MAP_FILE);
$compiler->setSourceMapOptions([
    'sourceMapURL' => 'app.css.map',
    'sourceMapFilename' => 'app.css',
    'sourceMapBasepath' => __DIR__,
    'sourceRoot' => '/',
]);

$result = $compiler->compileFile(__DIR__ . '/scss/app.scss');
file_put_contents(__DIR__ . '/public/app.css', $result->getCss());
if ($result->getSourceMap() !== null) {
    file_put_contents(__DIR__ . '/public/app.css.map', $result->getSourceMap());
}
```

- `sourceMapURL` is the relative or absolute URL in the CSS comment.
- `sourceMapFilename` identifies the generated CSS file in the map.
- `sourceMapBasepath` removes a local path prefix from source paths.
- `sourceRoot` gives the browser a base URL for the source paths.
- `outputSourceFiles` includes the original source text when set to `true`,
  including virtual files and strings supplied to `compileString()`.

For an inline map, call `$compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE)`.
Use `Compiler::SOURCE_MAP_NONE` to disable maps.

## Extending the compiler

Use [preset variables](#preset-variables) to supply configuration, [functions](#custom-functions)
to expose PHP logic to Sass, [importers](#custom-importers) to resolve files and
[loggers](#warnings-and-logging) to direct diagnostics to your application.

### Preset variables

Presets act like variable declarations at the start of the entry stylesheet.
Mark the stylesheet's own defaults with `!default` so they respect the values
you supply from PHP.

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\ValueConverter;

$compiler = new Compiler();
$compiler->replaceVariables([
    'brand' => ValueConverter::parseValue('#0d6efd'),
    'size' => ValueConverter::parseValue('25px'),
]);
$compiler->addVariables(['compact' => ValueConverter::fromPhp(false)]);

echo $compiler->compileString(<<<'SCSS'
    $brand: red !default;
    $size: 10px !default;
    .icon { color: $brand; width: $size; }
    SCSS)->getCss();
```

`replaceVariables()` resets the presets. `addVariables()` adds or updates
entries. Inspect them with `getVariables()` and remove one with
`unsetVariable($name)` using the exact key you registered.

A leading `$` is optional. Sass treats dashes and underscores as equivalent,
and the last declaration of a normalized name wins. Prefer keys like
`brand-color` to keep registration and removal consistent.

Both methods require Sass values. Convert PHP scalars and `null` with
`ValueConverter::fromPhp()`. For example, `fromPhp('25px')` produces a Sass
string, while `ValueConverter::parseValue('25px')` produces a number with
units. `parseValue()` accepts one complete Sass expression, including
trailing comments. Extra statements raise `InvalidArgumentException`.

### Custom functions

Register a PHP callable to resolve an asset URL, embed a data URI or expose
application-specific calculations. The callable receives Sass values and
returns a [Sass value](#sass-values).

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\ValueConverter;

$compiler = new Compiler();
$compiler->registerFunction('asset-url', function (array $args) use ($compiler) {
    $path = $compiler->getStringText($compiler->assertString($args[0], 'path'));

    return ValueConverter::fromPhp('/build/' . $path . '?v=3');
}, ['path']);

echo $compiler->compileString('.logo { background: url(asset-url("logo.svg")); }')->getCss();
```

`registerFunction($name, $callback, $argumentDeclaration)` replaces an existing
registration with the same normalized name. Dashes and underscores are
interchangeable. A Sass `@function` can shadow the PHP registration.
Remove it with `$compiler->unregisterFunction('asset-url')`.

Returning PHP `null` leaves the call in the CSS as a CSS function. To return
Sass `null` instead, use `Compiler::$null`. Convert other PHP values with
`ValueConverter::fromPhp()` before returning them. Registering a callback
under a built-in Sass function name raises `InvalidArgumentException`.

#### Declaring arguments

Always pass an argument declaration, using `[]` for a function with no
arguments. List parameter names without the leading `$`. Prefer dashes in names.

| Declaration | Meaning |
| --- | --- |
| `'name'` | Required argument. |
| `'name:default'` | Optional argument. The compiler parses the default as a Sass value. |
| `'args...'` | Rest argument. It must come last and receives a Sass argument list. |

The compiler checks the signature, handles positional and keyword arguments
and fills in defaults. Your callback gets one array entry per declared
argument in declaration order. Validate each value with the compiler's
`assert*` helpers and pass the argument name for useful errors.

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Node\Number;

$compiler = new Compiler();
$compiler->registerFunction('add-two', function (array $args) use ($compiler) {
    $a = $compiler->assertNumber($args[0], 'number1');
    $b = $compiler->assertNumber($args[1], 'number2');
    $a->assertNoUnits('number1');
    $b->assertNoUnits('number2');

    return new Number($a->getDimension() + $b->getDimension(), '');
}, ['number1', 'number2']);

echo $compiler->compileString('.a { result: add-two(10, 10); }')->getCss();
echo $compiler->compileString('.b { result: add-two($number1: 10, $number2: 10); }')->getCss();
```

Both declarations produce `result: 20`. This example deliberately accepts
only unitless numbers. Use Sass arithmetic for addition with compatible units.

#### Variadic functions

Use a rest argument to collect extra positional and keyword arguments.
The callback receives a single array. Read the positional values from
`$args[0][2]` and the keywords with `getArgumentListKeywords()`.

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\ValueConverter;

$compiler = new Compiler();
$compiler->registerFunction('argument-count', function (array $args) use ($compiler) {
    $rest = $args[0];
    $keywords = $compiler->getArgumentListKeywords($rest);

    return ValueConverter::fromPhp(count($rest[2]) + count($keywords));
}, ['args...']);

echo $compiler->compileString('.a { result: argument-count(1, 2, $gap: 3px); }')->getCss();
```

#### Errors and warnings in callbacks

Throw `Shyim\ScssPhp\Exception\SassScriptException` for a function error.
For an invalid argument, use `SassScriptException::forArgument($message, 'path')`.
The compiler adds the Sass call location. Inside a function or importer, use
`Shyim\ScssPhp\Warn::warning($message)` or `Warn::deprecation($message)`
to issue a diagnostic without stopping compilation.

### Sass values

These representations describe values passed to host functions. The compiler
uses additional structures internally. A value is either a
`Shyim\ScssPhp\Node\Number` or an array whose first element identifies
the type using a `Shyim\ScssPhp\Type` constant.

Use the value returned by `$compiler->assertString()`, `assertMap()` or another
type helper. The helper may convert its input. For a readable representation
in a message, use `$compiler->compileValue($value)`.

#### Null, booleans and numbers

- Sass `null` is `[Type::T_NULL]`, available as `Compiler::$null`.
- Use `Compiler::$true` and `Compiler::$false` for booleans. Use
  `$compiler->isTruthy($value)` to apply Sass truth rules.
- `Node\Number` carries the numeric value and its units. Use `assertNumber()`
  and validate units before reading `getDimension()`.

#### Strings

A string has the form `[Type::T_STRING, $quote, $parts]`. The quote is an
empty string for unquoted text or a single or double quote for quoted text.
Prefer double quotes for newly constructed strings. The formatter may choose
a different quote character.

Use `getStringText()` on the result of `assertString()`, since a string-like
argument may arrive as another type. Avoid inspecting interpolated parts
directly. For a new string, use `ValueConverter::fromPhp($text)` or pass
`[$text]` as the parts array.

#### Colors

Call `assertColor()` first. A named color can arrive as `Type::T_KEYWORD`.
The color array starts with `Type::T_COLOR` followed by three channels and
an optional alpha. An ordinary RGB color uses red, green and blue values in
the range 0–255. Alpha runs from 0 to 1 and defaults to 1 when omitted.

The optional `space` key identifies the color space, defaulting to RGB.
Channels can be fractional or outside the usual RGB range. A `null` channel
represents `none`. Check the space before interpreting channel numbers.

#### Maps

A map is `[Type::T_MAP, $keys, $values]`. Keys and values at the same index
belong together. Use `assertMap()` so that an empty Sass list can also act
as a map. Sass keys can be complex values. Prefer Sass map functions for
key comparisons and lookups to avoid changing key semantics in PHP.

#### Lists and argument lists

A list is `[Type::T_LIST, $separator, $items]`. An empty separator means
undecided. Code that depends on a specific separator should check it, since
it can remain undecided in some cases. Bracketed lists have an additional
`'enclosing' => 'bracket'` entry.

A rest argument is a Sass list with positional values in `$list[2]` and
additional keyword information. Read the latter with
`$compiler->getArgumentListKeywords($list)`.

### Custom importers

Add a callable to the import paths. It receives the requested URI and
returns an absolute path in the configured filesystem, or `null` to let
resolution continue.
Strings are always directory names. Wrap a named PHP function with
`Closure::fromCallable()`.

```php
use Shyim\ScssPhp\Compiler;

$compiler = new Compiler();
$compiler->addImportPath(static function (string $uri): ?string {
    if ($uri !== 'theme') {
        return null;
    }

    $file = __DIR__ . '/stylesheets/_theme.scss';

    return is_file($file) ? $file : null;
});

echo $compiler->compileString('@use "theme";')->getCss();
```

CSS `@import` rules bypass custom importers. The compiler leaves imports
of `.css` files, HTTP and HTTPS URLs, protocol-relative URLs and `url(...)`
in the CSS. You can still load a CSS file as a module with `@use`.

### Warnings and logging

The default logger writes to standard error. Pass an implementation of
`Shyim\ScssPhp\Logger\LoggerInterface` to `setLogger()` to handle
`@warn`, `@debug` and deprecation messages.

- `Logger\StreamLogger` writes to an open PHP stream.
- `Logger\QuietLogger` discards diagnostics. Reserve it for tests or
  benchmarks where you deliberately want to suppress messages.
- A custom logger implements `warn($message, $deprecation = false)` and
  `debug($message)`. The second argument to `warn()` is `false` for a regular
  warning, a string identifier for a named deprecation, or `true` for an
  unnamed deprecation.

By default the compiler reports each named deprecation up to five times per
compilation and summarizes repetitions. Use `setVerbose(true)` to see every
occurrence. To silence selected deprecations during a migration, pass their
identifiers to `setSilenceDeprecations()`.

```php
use Shyim\ScssPhp\Logger\StreamLogger;

$compiler->setLogger(new StreamLogger(STDERR));
$compiler->setSilenceDeprecations(['import', 'global-builtin']);
$compiler->setVerbose(true);
```

Other identifiers include `slash-div` for division with `/`, `if-function`
for the legacy Sass `if()` function and `color-functions` for older color
helpers such as `lighten()`.

## Caching

**The compiler loads cache entries as executable PHP.** Anyone who can
replace them can run code as the PHP worker. Use a dedicated directory
outside the web root. Keep it separate from uploads and other applications,
and protect its parent directories from untrusted writes. Cache keys
identify the input. They do not authenticate the contents of a cache file.

Create the directory before enabling caching. On Unix, run the following
as the same account that runs PHP, from your application directory.

```sh
mkdir -p var/scss
chmod 0700 var/scss
```

The compiler rejects group- or world-writable cache directories on Unix.
When PHP provides `posix_geteuid()`, the directory must also belong to
the PHP process's effective user. New files have mode `0600`. On Windows,
restrict the directory and its inherited permissions to the application
account using filesystem access controls.

```php
use Shyim\ScssPhp\Compiler;

$compiler = new Compiler(['cacheDir' => __DIR__ . '/var/scss']);
echo $compiler->compileFile(__DIR__ . '/scss/app.scss')->getCss();
```

By default, `new Compiler()` runs without persistent caching. Setting
`cacheDir` enables the PHP code cache. The optional `prefix` changes the
filename prefix for that compiler instance. It must be nonempty and contain
no path separators, colons or null bytes. Different prefixes share the same
directory permissions. These are the only cache options.

On the first build the compiler writes a PHP file for each cacheable
stylesheet. It contains the parsed tree and PHP closures for supported
functions and mixins. On later builds the compiler loads these files and
interprets any statements it could not translate. The compiler reparses the
source if an entry is missing, unreadable or a symbolic link. On Unix, it
also skips entries that fail the same ownership and write-permission checks
as the directory.

Every build resolves imports and evaluates the stylesheets again. Changes
to PHP variables, callbacks, output style and source map settings take
effect even when the Sass files are identical. Warnings are reported on
each build. If you want to serve finished CSS without recompiling, save the
CSS in your application or build pipeline.

Cache keys include the stylesheet name, contents, source position in the
build, syntax mode and compiler version. Editing a partial lets other
unchanged files keep their entries. A stylesheet that emits a warning
during parsing may need to be parsed again to reproduce that warning.
Old entries are ignored. You can clear the dedicated cache directory between
deployments to reclaim space.

### OPcache

The PHP code cache works with OPcache disabled. For best performance use
persistent OPcache, for example in PHP-FPM. For separate CLI runs,
enable `opcache.enable_cli` and configure a writable `opcache.file_cache`
directory. Otherwise PHP may spend more time recompiling generated files
than it saves.

[OPcache settings](https://www.php.net/manual/en/opcache.configuration.php)
affect warm-up. By default `opcache.file_update_protection` delays caching
new files for two seconds. Allow time for the cache to warm up and enough
memory for the generated code. In an earlier local run, Bootstrap 4 and 5
plus Foundation used about 32 MB of OPcache memory together.

## Performance

Compilation is CPU intensive, particularly when evaluating variables,
arithmetic, functions and loops. The compiler memoizes eligible Sass
functions within a compilation. It reuses the result for the same arguments
and takes dependencies on global variables into account. This helps with
repeated calls to division and color-contrast helpers in CSS frameworks.

Functions with side effects or dynamic dependencies, such as `!global`
assignments, `random()`, `unique-id()`, `call()`, `*-exists()` checks and
registered PHP callbacks, can prevent memoization.

OPcache avoids recompiling PHP source on every request. The tracing JIT
can help arithmetic-heavy loops, though gains may be small for Bootstrap.
Measure with your own stylesheets. For a CLI build from a checkout, try

```sh
php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=128M -d opcache.jit=tracing bin/scss input.scss
```

For PHP-FPM or a long-running worker, configure `php.ini`.

```ini
opcache.enable=1
opcache.jit_buffer_size=128M
opcache.jit=tracing
```

See the [Bootstrap 5 benchmark](README.md#bootstrap-5-benchmark) for
rebuild times with and without the PHP code cache and reproduction steps.

## Security considerations

Compilation errors may contain source excerpts, paths and stack traces.
Handle errors in the application and keep details out of public responses.

```php
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassException;

try {
    echo (new Compiler())->compileString($content)->getCss();
} catch (SassException $error) {
    http_response_code(422);
    error_log('Unable to compile stylesheet');
}
```

For untrusted stylesheets, isolate compilation in a process with limited
filesystem access, execution time and memory. Pass a
[rooted `LocalFilesystem`](#filesystems) to `setFilesystem()` so that imports
cannot leave one directory. Restrict the files that importers can return. PHP's [`open_basedir` setting](https://www.php.net/manual/en/ini.core.php#ini.open-basedir)
can further restrict filesystem access, but it cannot provide isolation on
its own. Keep uploads separate from caches, particularly when the compiler
loads generated PHP. Review source maps before publishing embedded sources.

## Compatibility with Dart Sass

The test runner uses Sass 2.0 mode for the pinned
[December 21, 2026 suite](https://github.com/sass/sass-spec/tree/281a59e76822af1a79883e060eeebbe56d91afdb).
All 13,762 active cases pass. Upstream marks six additional cases as ignored
or pending for Dart Sass. Both local exclusion lists are empty.

The default Sass 1.x mode passed all 14,034 active cases in a separate run
of the [November 20 suite](https://github.com/sass/sass-spec/tree/14072299837bd24f64a7a9c210f3350e2906c142),
before the [Sass 2.0 changes](https://github.com/sass/sass-spec/pull/2211).
See [Sass language version](#sass-language-version) for migration examples.

The runner normalizes CSS and warnings. For the 2,588 active cases that
expect an error, it checks the message without the source excerpt or exact
location. The counts cover the pinned suite. Other known differences include
the following.

- A line break between selectors inside a pseudo-class argument such as
  `:is(a,\n b)` can be lost.
- [Indented syntax](#indented-syntax) has limits on multiline statements.
- Color serialization can depend on context and output style. For example,
  expanded output can preserve `hsl(210, 50%, 40%)` while compressed output
  uses `#369`. Use a color's channels and space for calculations instead of
  relying on its original spelling.
