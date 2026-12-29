<?php

/**
 * SCSSPHP
 *
 * @copyright 2012-2020 Leaf Corcoran
 *
 * @license http://opensource.org/licenses/MIT MIT
 *
 * @link http://scssphp.github.io/scssphp
 */

namespace Shyim\ScssPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Logger\StreamLogger;

/**
 * The parsed stylesheets cached as PHP code, and the bodies of the functions
 * evaluated as generated PHP code: the result is the one of the compiler
 * evaluating the tree.
 */
class CodeCacheTest extends TestCase
{
    /**
     * @var string|null
     */
    private $cacheDir;

    protected function tearDown(): void
    {
        if ($this->cacheDir !== null) {
            array_map('unlink', glob($this->cacheDir . '/*') ?: []);
            rmdir($this->cacheDir);
            $this->cacheDir = null;
        }
    }

    /**
     * @return array{string, string, array{int, int}} the CSS or the error, what was logged, and how
     *                                                 many bodies of functions ran as generated code
     *                                                 and as a tree
     */
    private function compileWith($scss, $generate, ?Compiler $compiler = null)
    {
        $stream = fopen('php://memory', 'w+');
        $compiler = $compiler ?: new Compiler();
        // absolute URLs are only loaded through an import path
        $compiler->addImportPath(__DIR__);
        $compiler->setLogger(new StreamLogger($stream));
        $compiler->setFunctionCodeGeneration($generate);

        try {
            $result = $compiler->compileString($scss)->getCss();
        } catch (\Exception $e) {
            $result = \get_class($e) . ': ' . $e->getMessage();
        }

        rewind($stream);

        return [$result, (string) stream_get_contents($stream), $compiler->generatedCodeCalls];
    }

    #[DataProvider('provideFunctions')]
    public function testGeneratedCodeGivesTheSameResult($scss, $isGenerated = true)
    {
        list($expected, $expectedLog, $calls) = $this->compileWith($scss, false);
        $this->assertSame(0, $calls[0]);

        list($actual, $actualLog, $calls) = $this->compileWith($scss, true);

        $this->assertSame($expected, $actual);
        $this->assertSame($expectedLog, $actualLog);

        if ($isGenerated) {
            $this->assertGreaterThan(0, $calls[0], 'The function is evaluated as generated code.');
        } else {
            $this->assertSame(0, $calls[0], 'The function is not evaluated as generated code.');
        }
    }

    public static function provideFunctions()
    {
        return [
            'arithmetic and comparisons' => ['
                @function f($a, $b: 2) { $c: $a * $b + 1; @if $c > 10 { @return $c - 10; } @return $c; }
                a { b: f(3); c: f(7, 3); d: f(1px); e: f($b: 4, $a: 5%); }
            '],
            'operations on other values than numbers' => ['
                @function f($a, $b) { @return $a + $b; }
                @function g($a, $b) { @return $a == $b; }
                @function h($a, $b) { @return $a - $b; }
                a { b: f("x", 1); c: f(a, b); d: g(1, 1.0); e: g(a, "a"); f: g((1 2), (1 2)); g: h(a, b); h: f(1px, 2); }
            '],
            'variable of a branch' => ['
                $x: global;
                @function f($a) { @if $a { $x: local; $y: $x; } @return $x; }
                a { b: f(true); c: f(false); }
            '],
            'variable of the function assigned by a branch' => ['
                @function f($a) { $x: 1; @if $a { $x: 2; } @else { $x: 3; } @return $x; }
                a { b: f(true); c: f(false); }
            '],
            'global variable read before the local one is assigned' => ['
                $x: 10;
                @function f() { $y: $x; $x: 1; @return $y + $x; }
                a { b: f(); c: $x; }
            '],
            'variable of a loop kept from an iteration to the next' => ['
                $x: 100;
                @function f($n) {
                    $i: 0; $sum: 0;
                    @while $i < $n { $sum: $sum + $x; $x: $i; $i: $i + 1; }
                    @return $sum $x;
                }
                a { b: f(3); c: f(0); }
            '],
            'variable of a branch in a loop' => ['
                @function f($n) {
                    $r: ();
                    @for $i from 1 through $n { @if $i % 2 == 0 { $even: $i; $r: append($r, $even); } }
                    @return $r;
                }
                a { b: f(6); }
            '],
            'variables of loops hide the ones of the function' => ['
                @function f($list) {
                    $i: before; $k: kept; $r: ();
                    @each $i in $list { $r: append($r, $i); $k: $i; $new: $i; }
                    @for $k from 3 to 1 { $r: append($r, $k); }
                    @return $r $i $k;
                }
                a { b: f(a b c); c: f(()); }
            '],
            'each with several variables' => ['
                @function f($map) {
                    $r: "";
                    @each $key, $value, $none in $map { $r: "#{$r}#{$key}=#{$value}:#{$none};"; }
                    @return $r;
                }
                a { b: f((a: 1, b: 2px)); c: f((x y z, 1 2)); }
            '],
            'undefined variable after its branch' => ['
                @function f() { @if true { $y: 1; } @return $y; }
                a { b: f(); }
            '],
            'undefined variable after its loop' => ['
                @function f() { @each $i in 1 2 { $y: $i; } @return $y; }
                a { b: f(); }
            '],
            'if only evaluates the argument it returns' => ['
                @function f($list, $n) { @return if($n > length($list), none, nth($list, $n)); }
                @function g($a) { @return if($a, 1, 2) + if(not $a, 10, 20) + if($a and null, 100, 200); }
                a { b: f(a b, 2); c: f(a b, 3); d: g(true); e: g(false); }
            '],
            'and, or, not' => ['
                @function f($a, $b) { @return ($a and $b) ($a or $b) (not $a) ($a or nth((), 1)); }
                a { b: f(1, 2); c: f(1, false); d: inspect(f(x, null)); }
            '],
            'strings, lists and maps' => ['
                @function f($a, $b) {
                    $s: "a#{$a}b" + c;
                    $l: 1px $a, $b;
                    $m: (k: $a, "l": ($b $a), 3: $s);
                    @return inspect($l) + " " + inspect($m) + " " + map-get($m, k) + " #{$a + $b}";
                }
                a { b: f(1, 2); c: f("x", y); }
            '],
            'calls with names, a list of arguments and a rest parameter' => ['
                @function sum($numbers...) { $s: 0; @each $n in $numbers { $s: $s + $n; } @return $s; }
                @function f($a, $list) { @return sum($a, 2) + sum($list...) + g($b: $a, $a: 1); }
                @function g($a, $b: 5) { @return $a * 100 + $b; }
                a { b: f(1, 3 4 5); }
            '],
            'recursion' => ['
                @function fib($n) { @if $n < 2 { @return $n; } @return fib($n - 1) + fib($n - 2); }
                a { b: fib(15); }
            '],
            'division polyfill' => ['
                @function divide($dividend, $divisor, $precision: 10) {
                    $sign: if($dividend > 0 and $divisor > 0 or $dividend < 0 and $divisor < 0, 1, -1);
                    $dividend: abs($dividend); $divisor: abs($divisor);
                    @if $dividend == 0 { @return 0; }
                    @if $divisor == 0 { @error "Cannot divide by 0"; }
                    $remainder: $dividend; $result: 0; $factor: 10;
                    @while ($remainder > 0 and $precision >= 0) {
                        $quotient: 0;
                        @while ($remainder >= $divisor) { $remainder: $remainder - $divisor; $quotient: $quotient + 1; }
                        $result: $result * 10 + $quotient; $factor: $factor * .1; $remainder: $remainder * 10;
                        $precision: $precision - 1;
                        @if ($precision < 0 and $remainder >= $divisor * 5) { $result: $result + 1; }
                    }
                    $result: $result * $factor * $sign;
                    @if unit($dividend) != unit($divisor) { $result: $result * 1px; }
                    @return $result;
                }
                a { b: divide(1440, 16); c: divide(-10px, 3); d: divide(1, 3, 3); e: divide(0, 2); f: divide(5em, 2px); }
            '],
            'no value returned' => ['
                @function f($a) { @if $a { @return 1; } }
                a { b: f(true); c: f(false); }
            '],
            '@error' => ['
                @function f($a) { @if $a > 1 { @error "too big: #{$a}"; } @return $a; }
                a { b: f(1); c: f(2); }
            '],
            'error of an operation' => ['
                @function f($a, $b) { $c: $a + $b; @return $c; }
                a { b: f(1px, 1s); }
            '],
            'error of a built-in function' => ['
                @function f($a) { $c: 1; @return $c + percentage($a); }
                a { b: f(a); }
            '],
            'error of a function called by the function' => ['
                @function g($a) { @return nth($a, 5); }
                @function f($a) { @if true { $c: g($a); @return $c; } @return 0; }
                a { b: f(1 2); }
            '],
            'messages calling a function written on other lines' => ['
                @function g($a) {
                    $b: $a;

                    @return $b;
                }
                @function f($a) { @debug g($a); @warn g($a); @error "no #{g($a)}"; }
                a { b: f(1); }
            '],
            '@warn and @debug' => ['
                @function f($a) { @warn "careful with #{$a}"; @debug $a + 1; @debug "text"; @return $a; }
                a { b: f(1); c: f(2); }
            '],
            'deprecation of a built-in function called by the function' => ['
                @function f($a) { $b: 1; @return $b + unit($a) + length(1 2) + transparentize(red, $a); }
                a { b: f(0.5); }
            '],
            'division written with a slash' => ['
                @function f($a, $b) { $c: $a / 2; $d: (1 / 2); @return $c $d ($a / $b / 2) (1/2) #{$a}/2 "a" / $b; }
                a { b: f(4, 3px); font: 12px / 1.5 f(1, 1); }
            '],
            'calculations and plain CSS functions' => ['
                @function f($a, $b) {
                    $c: calc(#{$a} + #{$b});
                    $d: calc($a * 2 + 1px);
                    $e: max($a, 3px) min($a, $b, 9px) clamp(1px, $a, 2px);
                    @return $c $d $e var(--x, $a) calc(1px + var(--y)) calc(1% + $b) url("a#{$a}.png");
                }
                a { b: f(2px, 5px); c: f(1px, 1%); }
            '],
            'function looking at the variables' => ['
                @function f($a) { $b: 1; @return variable-exists(b); }
                a { b: f(1); }
            ', false],
            'function looking at the variables of the stylesheet' => ['
                $known: 1;
                @function f($a) { $b: 1; @return variable-exists(known) variable-exists(unknown) variable-exists(a); }
                a { b: f(1); }
            '],
            'assignment of a global variable' => ['
                $count: 0;
                @function f() { $count: $count + 1 !global; $count: 10; $new: 5 !global; @return $count; }
                a { b: f(); c: f(); d: $count $new; }
            '],
            'default value of a variable' => ['
                $g: 1; $n: null;
                @function f($a, $b: null) {
                    $a: 9 !default; $b: 8 !default; $g: 7 !default; $n: 6 !default; $new: 5 !default; $new: 4 !default;
                    @return $a $b $g $n $new;
                }
                a { b: f(2); c: $g inspect($n); }
            '],
            'map with keys which are not plain values' => ['
                @function f($k, $v) { $m: (a: 1); $m: map-merge($m, ($k: $v, "x#{$k}": 2)); @return inspect($m); }
                @function g($k) { @return inspect(($k: 1, b: 2)); }
                a { b: f(c, 3); c: g(a); d: g(b); }
            '],
            'function declared in a rule' => ['
                a { $x: 1; @function f() { $x: $x + 1; @return $x; } b: f(); c: $x; }
            ', false],
            'built-in module' => ['
                @use "sass:math";
                @use "sass:map" as m;
                @function f($a) { $h: math.div($a, 2); @return $h + math.$pi + m.get((k: 1), k); }
                a { b: f(4); }
            '],
        ];
    }

    #[DataProvider('provideMixins')]
    public function testGeneratedCodeOfMixinsGivesTheSameResult($scss, $isGenerated = true)
    {
        $this->cacheDir = sys_get_temp_dir() . '/scssphp-code-cache-' . bin2hex(random_bytes(6));
        mkdir($this->cacheDir);

        file_put_contents($this->cacheDir . '/_mixins.scss', '
            $gap: 4px !default;
            @mixin box($w: $gap) { width: $w; .inner-#{$w} { height: $w * 2; @content; } }
            @mixin wrap($name) { @media (min-width: 10px) { .#{$name} { @content; } } }
        ');

        $compile = function ($generate) use ($scss) {
            $compiler = new Compiler();
            $compiler->setImportPaths($this->cacheDir);
            // the positions of what is written are part of the result
            $compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE);

            return $this->compileWith($scss, $generate, $compiler);
        };

        list($expected, $expectedLog, $calls) = $compile(false);
        $this->assertSame(0, $calls[2]);

        list($actual, $actualLog, $calls) = $compile(true);
        $this->assertSame($expected, $actual);
        $this->assertSame($expectedLog, $actualLog);

        if ($isGenerated === null) {
            // some of the mixins only
            $this->assertGreaterThan(0, $calls[2] + $calls[3]);
        } elseif ($isGenerated) {
            $this->assertGreaterThan(0, $calls[2], 'The mixin is evaluated as generated code.');
            $this->assertSame(0, $calls[3], 'No mixin is evaluated as a tree.');
        } else {
            $this->assertSame(0, $calls[2], 'The mixin is not evaluated as generated code.');
        }
    }

    public static function provideMixins()
    {
        return [
            'declarations and rules' => ['
                $prefix: bs-;
                @mixin m($a, $b: 2px) {
                    $c: $a * 2;
                    color: red; margin: $c $b !important; #{$a}-x: $c + $b;
                    --#{$prefix}var-#{$a}: #{$c} solid;
                    /* comment #{$a} */
                    .x-#{$a}:hover > &.b, c[data-a="#{$a}"] { top: $c; /* plain */ d { e: $b; } }
                    after: $c;
                }
                .r { @include m(1); }
                .s, .t { @include m(3, 4px); }
            '],
            'variables of rules' => ['
                $g: global;
                @mixin m($a) {
                    $outer: 1;
                    .a { $outer: 2; $inner: 3; $g: local; x: $outer $inner $g; }
                    .b { y: $outer $g; $a: changed; }
                    z: $a;
                    @if $a == changed { .c { $late: 1; w: $late; } }
                }
                .r { @include m(first); }
            '],
            'undefined variable after its rule' => ['
                @mixin m { .a { $inner: 3; } b: $inner; }
                .r { @include m; }
            '],
            'block given to a mixin' => ['
                $g: 1;
                @mixin inner($x) { .i-#{$x} { @content; } i: $x; @content; }
                @mixin m($a) {
                    $n: 0;
                    @include inner($a) { p: $a $n; $n: $n + 1; $own: $n; q: $own; .deep { r: $a; } }
                    n: $n;
                    @include inner($a + 1);
                }
                .r { @include m(5); }
                .s { $k: 1; @include inner(2) { k: $k $g; $k: $k + 1; } l: $k; }
            '],
            'block given through several mixins' => ['
                @mixin a($x) { .a-#{$x} { @content; } }
                @mixin b($x) { @include a($x) { b: $x; @content; } }
                @mixin c($x) { $y: $x * 2; @include b($x) { c: $y; @content; $y: $y + 1; } y: $y; }
                .r { $z: 1; @include c(3) { z: $z; $z: 2; } zz: $z; }
            '],
            'block with parameters' => ['
                @mixin each-size { @content(1px, small); @content(2px, large); }
                @mixin m($f) { @include each-size using ($size, $name) { .#{$name} { w: $size * $f; } } }
                .r { @include m(3); @include each-size using ($a, $b...) { a: $a $b; } }
            ', null],
            'mixin calling a block with arguments' => ['
                @mixin sizes($f) { $n: 2px; @content($n * $f, small); @content($n + $f, large); }
                .r { @include sizes(3) using ($size, $name) { #{$name}: $size; } }
            '],
            'media rules' => ['
                @mixin up($w) { @media (min-width: $w) { @content; } }
                @mixin m($a) {
                    @media screen and (max-width: $a * 10) { .in { x: $a; } y: $a; @media (orientation: landscape) { z: $a; } }
                    @include up($a) { w: $a; .n { v: $a; } }
                    @media #{"print and (min-width: #{$a})"} { u: 1; }
                    @media print { .only-rules { t: 1; } }
                }
                .r { @include m(10px); }
                @include up(5px) { .root { a: b; } }
            '],
            'control directives writing rules' => ['
                @mixin m($list) {
                    $n: 0;
                    @each $name, $value in $list {
                        $n: $n + 1;
                        .#{$name} { v: $value; n: $n; @if $value > 1 { big: true; $n: $n * 10; } @else { small: true; } }
                    }
                    @for $i from 1 through 2 { .f-#{$i} { i: $i; } $n: $n + $i; }
                    @while $n > 30 { .w-#{$n} { n: $n; } $n: $n - 100; }
                    n: $n;
                }
                .r { @include m((a: 1, b: 2, c: 3)); }
            '],
            '@extend' => ['
                %base { color: red; }
                .btn-a { a: b; }
                @mixin m($n) { @extend %base; @extend .btn-#{$n}; .x { @extend %base; n: $n; } @extend .none !optional; }
                .r { @include m(a); }
            '],
            'parent selector' => ['
                @mixin m($a) {
                    &:hover { a: $a; }
                    & + & { b: &; }
                    .ctx & { c: $a; }
                    &-suffix { d: selector-append(&, ".e"); }
                    #{&}__el { e: $a; }
                    :not(&) { f: $a; }
                    @if & { has: parent; } @else { no: parent; }
                }
                .r, .s { @include m(1); }
                .t { .u & { @include m(2); } }
            '],
            'mixin without parent selector' => ['
                @mixin m($a) { .top-#{$a} { x: $a; } @if & { has: parent; } }
                @include m(1);
                @media print { @include m(2); }
            '],
            '@at-root' => ['
                @mixin m($a) { x: $a; .in { y: $a; } &.and { z: $a; } }
                .a { @at-root { @include m(1); } }
                .b { @at-root .c { @include m(2); } }
                .d { @at-root { .e { @include m(3); } } }
                @mixin n { @at-root .x { y: z; } }
                .f { @include n; }
            ', null],
            'keyframes' => ['
                @mixin frames($to) { 0% { opacity: 0; } #{$to} { opacity: 1; } }
                @keyframes fade { @include frames(100%); }
            '],
            'directives and nested properties are left to the compiler' => ['
                @mixin m($a) { font: { family: $a; size: 1px; } @supports (display: grid) { g: $a; } }
                .r { @include m(serif); }
            ', false],
            'variables with flags' => ['
                $g: 1; $count: 0;
                @mixin m($a: null) {
                    $a: 5 !default; $g: 9 !default; $l: 3 !default;
                    $count: $count + 1 !global; $made: $a !global;
                    x: $a $g $l $count variable-exists(count) global-variable-exists(made);
                }
                .r { @include m; @include m(2); y: $count $made; }
            '],
            'divisions, calculations and CSS functions' => ['
                @mixin m($a, $b) {
                    w: $a / $b; x: (1 / 2) 1 / 2 $a/2; y: calc(#{$a} - #{$b}) calc($a * 2) max($a, $b) min(1px, 2px);
                    z: var(--v, $a) rgba(var(--c), .5) rgba(red, $b / 4);
                    font: #{$a}/#{$b} serif; margin: -$a (-$a) +$b; $half: $a / 2; h: $half;
                }
                .r { @include m(4px, 2); }
            '],
            'arguments' => ['
                $g: 3px;
                @mixin m($a, $b: $a * 2, $c: $g, $rest...) { x: $a $b $c; r: $rest length($rest); k: inspect(keywords($rest)); }
                .r { @include m(1); @include m(1, 2, 3, 4, 5); @include m($b: 9, $a: 8); @include m(1 2 3...); @include m(1, 2, 3, $k: v); }
            '],
            'recursion' => ['
                @mixin m($n) { @if $n > 0 { .l-#{$n} { n: $n; @include m($n - 1); } } }
                .r { @include m(3); }
            '],
            '@error in a mixin' => ['
                @mixin m($a) { .x { @if $a > 1 { @error "too big: #{$a}"; } y: $a; } }
                .r { @include m(1); @include m(2); }
            '],
            'error of a declaration' => ['
                @mixin inner($a) { z: $a + 1px; }
                @mixin m($a) { .x { @include inner($a) } }
                .r { @include m(1s); }
            '],
            'undefined mixin' => ['
                @mixin m($a) { .x { @include none($a); } }
                .r { @include m(1); }
            '],
            'wrong arguments' => ['
                @mixin inner($a) { z: $a; }
                @mixin m($a) { @include inner($a, 2); }
                .r { @include m(1); }
            '],
            'block given to a mixin without @content' => ['
                @mixin inner($a) { z: $a; }
                @mixin m($a) { @include inner($a) { b: c; } }
                .r { @include m(1); }
            '],
            'declaration outside of a rule' => ['
                @mixin m($a) { z: $a; }
                @include m(1);
            '],
            '@warn and @debug with the trace of the calls' => ['
                @function f($a) { @warn "in f #{$a}"; @return $a; }
                @mixin inner($a) { @warn "inner #{$a}"; z: f($a); }
                @mixin m($a) { .x { @debug $a; @include inner($a + 1); } @include inner($a) }
                .r { @include m(1); }
            '],
            'mixins and blocks of modules' => ['
                @use "mixins" as mx with ($gap: 6px);
                $gap: 1px;
                @mixin m($a) { @include mx.box { own: $a $gap mx.$gap; } @include mx.box($a); @include mx.wrap(w-#{$a}) { c: $a; } }
                .r { @include m(2px); @include mx.box { direct: $gap; } }
            '],
            'imported mixins' => ['
                @import "mixins";
                @mixin m($a) { @include box($a) { own: $gap; $gap: 2px !global; } }
                .r { @include m(3px); g: $gap; }
            '],
            'mixin declared in a rule' => ['
                .r { $x: 1; @mixin m { $x: $x + 1; y: $x; } @include m; z: $x; }
            ', false],
        ];
    }

    #[DataProvider('provideStylesheets')]
    public function testGeneratedCodeOfStylesheetsGivesTheSameResult($scss)
    {
        $this->cacheDir = sys_get_temp_dir() . '/scssphp-code-cache-' . bin2hex(random_bytes(6));
        mkdir($this->cacheDir);

        file_put_contents($this->cacheDir . '/_part.scss', '
            $part: 1 !default;
            $count: 0 !default;
            @mixin up($w) { @media (min-width: $w) { @content; } }
            @function twice($a) { @return $a * 2; }
            .part { p: $part; $count: $count + 1 !global; @if & { in: &; } }
            @each $i in 1 2 { .part-#{$i} { q: twice($i) + $part; } }
        ');
        file_put_contents($this->cacheDir . '/plain.css', 'a { b: c }');

        $compile = function ($generate) use ($scss) {
            $compiler = new Compiler();
            $compiler->setImportPaths($this->cacheDir);
            $compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE);

            return $this->compileWith($scss, $generate, $compiler);
        };

        list($expected, $expectedLog, $calls) = $compile(false);
        $this->assertSame(0, $calls[4]);

        list($actual, $actualLog, $calls) = $compile(true);
        $this->assertSame($expected, $actual);
        $this->assertSame($expectedLog, $actualLog);

        $this->assertGreaterThan(0, $calls[4], 'The stylesheet is evaluated as generated code.');
        $this->assertSame(0, $calls[5], 'No stylesheet is evaluated as a tree.');
    }

    public static function provideStylesheets()
    {
        return [
            'variables of the stylesheet and of its rules' => ['
                $a: 1; $b: $a + 1; $c: null; $c: 3 !default; $b: 9 !default;
                .r { $a: 10; $local: $a * 2; x: $a $b $c $local; .n { $a: 20; $deep: 1; y: $a; } z: $a; }
                .s { x: $a; $made: 5 !global; $a: 7 !global; }
                .t { x: $a $made; y: variable-exists(local) variable-exists(a) global-variable-exists(made); }
            '],
            'control directives at the root' => ['
                $n: 0; $list: a b c; $map: (x: 1px, y: 2px);
                @each $i in $list { $n: $n + 1; $tmp: $i; .e-#{$i} { n: $n; t: $tmp; } }
                @each $k, $v in $map { .m-#{$k} { v: $v * $n; } }
                @for $i from 1 through 3 { @if $i == 2 { $n: $n * 10; $branch: $i; .two { b: $branch; } } @else { .f-#{$i} { n: $n; } } }
                @for $i from 3 to 1 { .d-#{$i} { i: $i; } }
                @while $n > 28 { .w { n: $n; } $n: $n - 1; $in-loop: $n; }
                @if $n == 28 { .yes { n: $n; } } @else if $n > 0 { .maybe { n: $n; } } @else { .no { n: $n; } }
                .end { n: $n; e: variable-exists(tmp) variable-exists(branch) variable-exists(in-loop); }
            '],
            'undefined variable after a loop' => ['
                @each $i in 1 2 { $tmp: $i; }
                .r { x: $tmp; }
            '],
            'control directives in rules' => ['
                $g: 1;
                .r {
                    $l: 0;
                    @each $i in 1 2 3 { $l: $l + $i; $g: $g + 1; $new: $i; &-#{$i} { v: $l $g; } }
                    @if $l > 5 { $l: 100; $branch: 1; big: $l; }
                    @while $l > 98 { w: $l; $l: $l - 1; }
                    x: $l $g variable-exists(new) variable-exists(branch);
                }
                .s { g: $g; }
            '],
            'rules, parent selectors and @media' => ['
                $w: 10px; $name: "x";
                .a-#{$name}, b { c: $w; &:hover { d: &; } .e & { f: $w * 2; } & + & { g: h; } #{&}--m { i: j; }
                    @media (min-width: $w) { k: $w; .l { m: n; } @media print { o: p; } }
                }
                @media screen and (max-width: $w * 5) { .q { r: $w; } @media (orientation: landscape) { .s { t: u; } } }
                [data-#{$name}="#{$w}"] > .v { w: x; }
                %ph { y: z; } .ext { @extend %ph; @extend .a-#{$name}; }
            '],
            'mixins with blocks' => ['
                @import "part";
                $w: 5px;
                @mixin sizes { @content(1px, s); @content(2px, l); }
                .r { $l: 1; @include up($w * 2) { a: $l $w; $l: $l + 1; .in { b: $l; } } c: $l; }
                @include up(1px) { .root { d: $w; } }
                .s { @include sizes using ($size, $n) { #{$n}: $size * $w; } }
                @each $i in 1 2 { @include up($i * 100px) { .col-#{$i} { e: twice($i); } } }
                .t { @include up($w); @include none-such; }
            '],
            'functions: arguments as they are written' => ['
                @function f($a, $b: 1) { @return $a $b; }
                $x: 4; $u: 0;
                .r {
                    a: f(1/2, $x / 2) f($x, 1/2) join(1/2, 3/4) f((1/2), 2);
                    b: if(true, 1, $undefined) if($condition: false, $if-true: 1/0, $if-false: $x) if($u == 0, zero, 1 / $u);
                    c: rgb(1 2 3 / 50%) rgba(1, 2, 3, $x / 8) hsl(10deg 20% 30% / $x * 10%) rgb(#abc, .5);
                    d: calc(if(true, 1, $undefined) + 1) calc(#{$x}px + 1%) min($x, 1) max(1px, 2px, $x * 1px) clamp(1, $x, 3);
                    e: unit(1px / 1em) type-of(2/3) round(7px / 4em * 1em) length(1/2 3) nth(1/2 3/4, 2);
                    f: map-get((a: 1/2), a) inspect((a: $x / 2, b: (1/2)));
                    g: fade_in(red, .1) FADE-IN(rgba(red, .5), .1) unquote("a") + b;
                }
            '],
            'declarations' => ['
                $v: 2px; $p: "pad";
                .r { margin: $v $v * 2 auto; #{$p}ding-#{left}: $v; --c: #{$v}; --d: $v; font: #{$v}/#{$v * 2} serif;
                    width: $v / 2; height: (1 / 2); line-height: 1 / 2; w2: math-div($v, 2); null: null; empty: ();
                    border: { top: $v solid; left: { width: $v * 3; } }
                    /* comment #{$v} */ // silent
                    important: $v !important; str: "a" + $v + b; neg: -$v; color: darken(#369, 10% * $v / 2px);
                }
            '],
            'other statements are left to the compiler' => ['
                @charset "utf-8";
                @import "plain.css", "part";
                @import url(foo.css);
                $v: 3;
                @font-face { font-family: f; src: url("f#{$v}.woff"); }
                @keyframes spin-#{$v} { from { a: $v; } #{$v * 10%} { b: c; } }
                @supports (display: grid) and (gap: $v * 1px) { .g { d: $v; } }
                .r { @at-root .s-#{$v} { e: $v; } @at-root { f: g; } @debug $v; @warn "careful #{$v}"; }
                @mixin late($a) { h: $a; } @function late-fn($a) { @return $a + $v; }
                .t { @include late(late-fn(1)); count: $count; }
                @page :first { margin: $v * 1in; }
                @unknown-rule something #{$v};
            '],
            'imported in a rule' => ['
                $part: 7;
                .scope { $inner: 1; @import "part"; i: $inner twice(2); }
                .after { c: $count; }
            '],
            'modules' => ['
                @use "sass:math";
                @use "part" as p with ($part: 3);
                $own: math.div(10, 4);
                p.$count: 10;
                .r { a: p.$part p.$count $own p.twice($own); @include p.up(math.max(1px, $own * 1px)) { b: math.$pi > 3; } }
                @each $i in 1 2 { $own: $own + $i; .m-#{$i} { c: $own; } }
            '],
            '@error at the root' => ['
                $v: 2;
                @each $i in 1 2 3 { @if $i > $v { @error "too many: #{$i}"; } .ok-#{$i} { a: b; } }
            '],
            'error of a declaration' => ['
                @function f($a) {
                    @return $a;
                }
                $v: 1px;
                .r { a: f($v); b: f($v) + 1s; }
            '],
            'error of an argument' => ['
                @mixin m($a) { a: $a; }
                .r {
                    @include m(1);
                    @include m(1px + 1s);
                }
            '],
            'error in a selector' => ['
                $v: 1;
                .a { b: c; }
                .#{$v} { d: e; }
            '],
            'undefined variable in a loop' => ['
                @each $i in 1 2 { .r-#{$i} { a: $i + $missing; } }
            '],
            '@return outside of a function' => ['
                $v: 1;
                .r { a: $v; @if $v == 1 { @return 2; } }
            '],
        ];
    }

    #[DataProvider('provideModules')]
    public function testGeneratedCodeOfFunctionsOfModules($scss, $isEvaluated = true)
    {
        $this->cacheDir = sys_get_temp_dir() . '/scssphp-code-cache-' . bin2hex(random_bytes(6));
        mkdir($this->cacheDir);

        file_put_contents($this->cacheDir . '/_lib.scss', '
            @use "sass:math";
            $base: 4px !default;
            $-private: 3;
            $count: 0;
            @function scale($n) { $r: $n * $base; @return math.div($r, 2) + $-private; }
            @function -hidden($a) { @return $a + 1; }
            @function twice($list) { $l: (); @each $i in $list { $l: append($l, -hidden($i) * 2); } @return $l; }
            @function shadow() { $base: 1em; @if true { $count: 5; } @return $base $count; }
            @function base() { @return $base; }
            @mixin grow { $count: $count + 1 !global; }
            @function count() { $n: $count; @while $n < 3 { $n: $n + 1; } @return $n $count; }
        ');
        file_put_contents($this->cacheDir . '/_fwd.scss', '
            @forward "lib" as l-* show l-scale, l-base, $l-base;
            @function own($a) { $b: $a * 2; @return $b; }
        ');

        $compile = function ($generate) use ($scss) {
            $compiler = new Compiler();
            $compiler->setImportPaths($this->cacheDir);

            return $this->compileWith($scss, $generate, $compiler);
        };

        list($expected, $expectedLog, $calls) = $compile(false);
        $this->assertSame(0, $calls[0]);

        list($actual, $actualLog, $calls) = $compile(true);
        $this->assertSame($expected, $actual);
        $this->assertSame($expectedLog, $actualLog);
        $this->assertSame(0, $calls[1], 'No function is evaluated as a tree.');

        if ($isEvaluated) {
            $this->assertGreaterThan(0, $calls[0], 'The functions are evaluated as generated code.');
        } else {
            $this->assertStringContainsString('Exception', $actual);
        }
    }

    public static function provideModules()
    {
        return [
            'functions of a module' => ['
                @use "lib";
                a { b: lib.scale(3); c: lib.twice(1 2); d: lib.shadow(); e: lib.$base lib.$count lib.base(); }
            '],
            'function reading the variables of a module' => ['
                @use "lib";
                $base: 100px;
                @function f($a) { $x: lib.$base * $a; $base: $x + $base; @return $base lib.base(); }
                a { b: f(2); c: $base; }
            '],
            'module configured and used without namespace' => ['
                @use "lib" as * with ($base: 10px);
                @function local($a) { $r: scale($a) + $base; @return $r; }
                a { b: local(2); c: base(); }
            '],
            'variable of a module changed between two calls' => ['
                @use "lib";
                a { b: lib.count(); @include lib.grow; c: lib.count(); lib.$count: 7; d: lib.count(); }
            '],
            'forwarded functions' => ['
                @use "fwd";
                @function f($a) { @return fwd.l-scale($a) + fwd.$l-base + fwd.own($a); }
                a { b: f(2); c: fwd.l-base(); }
            '],
            'error in the function of a module' => ['
                @use "lib";
                a { b: lib.twice(1 a); }
            '],
            'private function of a module' => ['
                @use "lib";
                @function f($a) { @return lib.-hidden($a); }
                a { b: f(1); }
            ', false],
            'unknown module' => ['
                @use "lib";
                @function f($a) { $b: $a; @return other.scale($b); }
                a { b: f(1); }
            '],
            'imported stylesheet using modules' => ['
                @import "fwd";
                @function f($a) { $b: l-scale($a); @return $b + own($a) + $l-base; }
                a { b: f(1); }
            '],
        ];
    }

    public function testFunctionsOfBootstrapAreGenerated()
    {
        $path = __DIR__ . '/../vendor/twbs/bootstrap/scss/bootstrap.scss';

        if (! is_file($path)) {
            $this->markTestSkipped('Bootstrap is not installed.');
        }

        $scss = '@import "' . str_replace(DIRECTORY_SEPARATOR, '/', $path) . '";';
        list($expected, , $calls) = $this->compileWith($scss, false);
        $this->assertSame(0, $calls[0]);

        list($actual, , $calls) = $this->compileWith($scss, true);
        $this->assertSame($expected, $actual);
        $this->assertGreaterThan($calls[1], $calls[0], 'Most bodies of functions are evaluated as generated code.');
    }

    public function testStylesheetsCachedAsCode()
    {
        $this->cacheDir = sys_get_temp_dir() . '/scssphp-code-cache-' . bin2hex(random_bytes(6));
        mkdir($this->cacheDir, 0700);

        $imported = $this->cacheDir . '/_imported.scss';
        file_put_contents($imported, '
            $base: 4px !default;
            @function double($a) { $r: $a * 2; @return $r; }
            @function spacing($n...) { $r: (); @each $i in $n { $r: append($r, double($i) * $base); } @return $r; }
            @mixin box($w: 10px) { width: $w; @content; &:hover { height: double($w) } }
            %placeholder { color: red; }
            .e { @extend %placeholder; }
            @media (min-width: 100px) { .m { margin: spacing(1, 2); } }
            .n { @include box { padding: 1px 2px / 3px; } @each $k, $v in (a: 1, b: 2) { --#{$k}: #{$v}; } }
        ');

        $scss = '$base: 2px; @import "' . str_replace(DIRECTORY_SEPARATOR, '/', $imported) . '"; .o { x: spacing(3); }';
        list($expected) = $this->compileWith($scss, false);
        $this->assertStringContainsString('margin: 4px 8px;', $expected);

        $compiler = new Compiler(['cacheDir' => $this->cacheDir]);
        list($first) = $this->compileWith($scss, null, $compiler);
        $this->assertSame($expected, $first);
        $files = glob($this->cacheDir . '/*.tree.scsscache.php') ?: [];
        $this->assertCount(2, $files, 'The entry point and the imported stylesheet are written as PHP files.');

        // The second compilation does not parse the imported stylesheet: the file
        // written for it would be written again otherwise.
        foreach ($files as $file) {
            touch($file, 1000000000);
        }

        clearstatcache();
        list($second, , $calls) = $this->compileWith($scss, null, $compiler);
        $this->assertSame($expected, $second);
        clearstatcache();
        $unchanged = 0;

        foreach ($files as $file) {
            $unchanged += filemtime($file) === 1000000000 ? 1 : 0;
        }

        $this->assertSame(2, $unchanged, 'The entry point and import were reused.');
        $this->assertSame($files, glob($this->cacheDir . '/*.tree.scsscache.php'));
        $this->assertGreaterThan(0, $calls[0], 'The functions come with their generated code.');
        $this->assertGreaterThan(0, $calls[2], 'The mixins come with their generated code.');
        $this->assertSame(0, $calls[4], 'Top-level statements are interpreted.');
    }
}
