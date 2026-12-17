# shyim/scssphp

[![CI](https://github.com/shyim/scssphp/actions/workflows/ci.yml/badge.svg)](https://github.com/shyim/scssphp/actions/workflows/ci.yml)

Compile SCSS to CSS entirely in PHP. Use Sass modules, configure a theme with
PHP values, and build stylesheets from your application or the command line.
No Node.js or external Sass executable is required.

`shyim/scssphp` started as a fork of [scssphp v1](https://github.com/scssphp/scssphp).
It has since evolved independently, adding support for `@use` and `@forward`,
custom filesystems, and a PHP code cache.

[User guide](USER_GUIDE.md) · [Bootstrap benchmark](#bootstrap-5-benchmark) · [Changelog](CHANGELOG.md)

## Quick start

Requires PHP 8.2+ with `ctype` and `json`. Install `mbstring` for faster string
handling, or enable `iconv` as a fallback.

With access to the GitHub repository, install the development branch through Composer.

```sh
composer config repositories.scssphp vcs https://github.com/shyim/scssphp
composer require shyim/scssphp:dev-main
```

Save this as `build.php` next to your `composer.json` and run `php build.php`.

```php
<?php

use Shyim\ScssPhp\Compiler;

require __DIR__ . '/vendor/autoload.php';

$compiler = new Compiler();
echo $compiler->compileString(<<<'SCSS'
    @use "sass:math";

    $gap: 12px;
    .card {
      padding: math.div($gap, 2);
      &:hover { color: #036; }
    }
    SCSS)->getCss();
```

```css
.card {
  padding: 6px;
}
.card:hover {
  color: #036;
}
```

For an existing stylesheet, call
`$compiler->compileFile(__DIR__ . '/scss/app.scss')->getCss()` or use the CLI.

```sh
vendor/bin/scss --style=compressed scss/app.scss public/app.css
```

Use [custom filesystems](USER_GUIDE.md#filesystems) to compile from memory,
overlay customer overrides on a local theme, or load sources from S3 through
your own adapter.

## Bootstrap 5 benchmark

With PHP OPcache enabled, `shyim/scssphp` compiled Bootstrap 5.3.9 in
**162 ms** without a compiler cache and **91 ms** with a warm PHP code cache.
[`scssphp/scssphp` 2.1.0](https://packagist.org/packages/scssphp/scssphp#v2.1.0)
took **832 ms** on the same machine.

| Compiler and cache configuration | OPcache off | OPcache on |
| --- | ---: | ---: |
| `scssphp/scssphp` 2.1.0 | 829.13 ms | 832.05 ms |
| `shyim/scssphp` 1.0.0, compiler cache off | 196.19 ms | 162.32 ms |
| `shyim/scssphp` 1.0.0, warm PHP code cache | 136.86 ms | 90.65 ms |

Each round changes a comment in the entry stylesheet while leaving
Bootstrap's imports unchanged. With a [PHP code cache](USER_GUIDE.md#caching),
the compiler reuses the parsed imports and runs their functions and mixins
as generated PHP. Every build produces fresh CSS.

Cache entries are executable PHP. Point `cacheDir` at an existing directory
outside the web root that only the application can write to. On Unix, use
mode `0700` and run PHP as the directory owner.

```php
$compiler = new Shyim\ScssPhp\Compiler(['cacheDir' => __DIR__ . '/var/scss']);
```

<details>
<summary>Method and reproduction steps</summary>

The [script](https://github.com/shyim/scssphp/blob/main/benchmarks/bootstrap.php) times `compileFile()` through
`getCss()` on a copy of Bootstrap's `scss/bootstrap.scss`. Each result is
the median of 11 runs after warm-up on an Apple M3 Max with PHP 8.5.13.
Each run uses a fresh compiler in the same process. The order rotates
between rounds. Both compilers use expanded output, quiet loggers and no
source maps or JIT.

The script checks representative Bootstrap selectors and verifies identical
CSS with caching on and off. The two compilers produce different
output (276,339 bytes here and 271,964 bytes upstream). Timings depend on
the machine and stylesheet.

From a checkout, install the [benchmark dependencies](https://github.com/shyim/scssphp/blob/main/benchmarks/composer.json)
and run the script twice. The second PHP invocation lets OPcache load newly
generated files immediately for this process.

```sh
composer install --working-dir=benchmarks
php -d opcache.enable_cli=0 -d memory_limit=1G benchmarks/bootstrap.php
php -d opcache.enable_cli=1 -d opcache.jit=disable \
    -d opcache.file_update_protection=0 -d memory_limit=1G benchmarks/bootstrap.php
```

</details>

## What you can build

- **Shared Sass libraries.** Configure modules with `@use`, expose a public API
  with `@forward`, and load existing `@import` stylesheets. See [modules](USER_GUIDE.md#modules).
- **Themes driven by PHP.** Set [variables](USER_GUIDE.md#preset-variables),
  register [custom functions](USER_GUIDE.md#custom-functions) or resolve
  [imports](USER_GUIDE.md#custom-importers) from your application.
- **Modern CSS.** Work with [CSS Color 4 and calculations](USER_GUIDE.md#colors-and-calculations),
  nested rules and selectors. Generate [source maps](USER_GUIDE.md#source-maps)
  to debug the original stylesheets.
- **Repeated builds.** [Reuse parsed stylesheets](USER_GUIDE.md#caching)
  while changing theme variables, callbacks or individual partials.

## Compatibility

Sass 1.x is the default for compatibility with frameworks such as Bootstrap.
To try [Sass 2.0](USER_GUIDE.md#sass-language-version), set
`$compiler->setSassVersion(\Shyim\ScssPhp\SassVersion::V2)` or pass
`--sass-version=2` on the command line. In this mode `/` creates a list.
Use `math.div()` for division in either mode.

The experimental Sass 2.0 mode passes all **13,756 active cases** in the
[December 15 sass-spec suite](https://github.com/sass/sass-spec/tree/c3bbfe4e40d70a0147e95981d7412378ae0e23cb).
See [compatibility notes](USER_GUIDE.md#compatibility-with-dart-sass) for
the Sass 1.x results and test coverage.

This project started from `scssphp/scssphp` 1.13.0. It uses its own
`Shyim\ScssPhp` namespace and `scss` executable. When migrating,
review the [PHP API](USER_GUIDE.md#compiling-stylesheets) and
[warning handling](USER_GUIDE.md#warnings-and-logging).

## Development

```sh
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse --memory-limit=2G
vendor/bin/php-cs-fixer check --diff
```

Run `vendor/bin/php-cs-fixer fix` to apply formatting changes locally.

See the [maintenance notes](https://github.com/shyim/scssphp/blob/main/MAINTENANCE.md)
for fixture updates and release steps.

## License

[MIT](LICENSE.md). Based on [scssphp](https://github.com/scssphp/scssphp)
by Leaf Corcoran, Anthon Pang, Cédric Morin and contributors.
