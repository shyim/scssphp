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

namespace Shyim\ScssPhp;

/**
 * Block/node types
 *
 * The values of Sass are numbers (Node\Number) and arrays starting with one
 * of these types. The arrays of the kinds of values below are described for
 * the static analysis, and imported (`phpstan-import-type`) by the classes
 * and traits returning them.
 *
 * A value of any kind is `array<mixed>|Number`: what takes a value does not
 * say more, what gives a value of a known kind does.
 *
 * @phpstan-type SassValue   array<mixed>|Node\Number
 * @phpstan-type SassKeyword array{0: self::T_KEYWORD, 1: string}
 * @phpstan-type SassString  array{0: self::T_STRING, 1: string, 2: array<int, string|array<mixed>|Node\Number>}
 * @phpstan-type SassList    array{0: self::T_LIST, 1: string, 2: array<int, array<mixed>|Node\Number>, 3?: array<string, array<mixed>|Node\Number>, enclosing?: string}
 * @phpstan-type SassMap     array{0: self::T_MAP, 1: array<int, array<mixed>|Node\Number>, 2: array<int, array<mixed>|Node\Number>}
 * @phpstan-type SassColor   array{0: self::T_COLOR, 1: int|float|null, 2: int|float|null, 3: int|float|null, 4?: int|float|null, space?: string, format?: mixed}
 *
 * The three channels of a color are the ones of its space (`space`, `rgb`
 * when it is not there); a channel which is null is a missing one (`none`).
 * See `Compiler\ColorSpaces`.
 *
 * Selectors are lists, without a type of their own. A compound selector is
 * the list of its simple selectors, as text (`['a', '.b', ':hover']`), with
 * arrays for what is not text yet: the parent selector and interpolations. A
 * combinator stands where a compound selector does (`['>']`). A complex
 * selector is the list of its compound selectors and combinators, and the
 * selector of a rule the list of its complex selectors.
 *
 * @phpstan-type CompoundSelector array<int, string|array<mixed>>
 * @phpstan-type ComplexSelector  array<int, array<int, string|array<mixed>>>
 * @phpstan-type SelectorList     array<int, array<int, array<int, string|array<mixed>>>>
 *
 * Once the parent selector is replaced, selectors are text only: what the
 * `@extend` rules work on.
 *
 * @phpstan-type ResolvedCompound     array<int, string>
 * @phpstan-type ResolvedSelector     array<int, array<int, string>>
 * @phpstan-type ResolvedSelectorList array<int, array<int, array<int, string>>>
 *
 * @author Anthon Pang <anthon.pang@gmail.com>
 */
final class Type
{
    /**
     * @internal
     */
    const T_ASSIGN = 'assign';
    /**
     * @internal
     */
    const T_AT_ROOT = 'at-root';
    /**
     * @internal
     */
    const T_BLOCK = 'block';
    /**
     * @internal
     */
    const T_CHARSET = 'charset';
    const T_COLOR = 'color';
    /**
     * @internal
     */
    const T_COMMENT = 'comment';
    /**
     * @internal
     */
    const T_CUSTOM_PROPERTY = 'custom';
    /**
     * @internal
     */
    const T_DEBUG = 'debug';
    /**
     * @internal
     */
    const T_DIRECTIVE = 'directive';
    /**
     * @internal
     */
    const T_EACH = 'each';
    /**
     * @internal
     */
    const T_ELSE = 'else';
    /**
     * @internal
     */
    const T_ELSEIF = 'elseif';
    /**
     * @internal
     */
    const T_ERROR = 'error';
    /**
     * @internal
     */
    const T_EXPRESSION = 'exp';
    /**
     * @internal
     */
    const T_EXTEND = 'extend';
    /**
     * @internal
     */
    const T_FOR = 'for';
    /**
     * @internal
     */
    const T_FUNCTION = 'function';
    /**
     * A `calc()`, `clamp()`, `min()` or `max()` expression to evaluate
     *
     * @internal
     */
    const T_CALCULATION = 'calculation';

    /**
     * The `if()` expression of CSS: `[T_IF_EXPRESSION, $branches]`, each branch
     * being its condition (null for `else`) and its value. A condition is
     * `['sass', $expression]`, `['fn', $nameParts, $argumentParts]`,
     * `['raw', $parts]`, `['paren', $condition]`, `['not', $condition]` or
     * `['op', 'and'|'or', $conditions]`.
     *
     * @internal
     */
    const T_IF_EXPRESSION = 'if-expression';
    /**
     * An operation which could not be simplified, in the arguments of a calculation
     *
     * @internal
     */
    const T_CALCULATION_OPERATION = 'calc-op';
    /**
     * @internal
     */
    const T_FUNCTION_REFERENCE = 'function-reference';
    /**
     * @internal
     */
    const T_MIXIN_REFERENCE = 'mixin-reference';

    /**
     * A module as a value: `[T_MODULE_REFERENCE, $module]`
     *
     * @internal
     */
    const T_MODULE_REFERENCE = 'module-reference';
    /**
     * @internal
     */
    const T_FUNCTION_CALL = 'fncall';
    /**
     * @internal
     */
    const T_HSL = 'hsl';
    /**
     * @internal
     */
    const T_HWB = 'hwb';
    /**
     * @internal
     */
    const T_IF = 'if';
    /**
     * @internal
     */
    const T_IMPORT = 'import';
    /**
     * @internal
     */
    const T_USE = 'use';
    /**
     * @internal
     */
    const T_FORWARD = 'forward';
    /**
     * @internal
     */
    const T_INCLUDE = 'include';
    /**
     * @internal
     */
    const T_INTERPOLATE = 'interpolate';
    /**
     * @internal
     */
    const T_INTERPOLATED = 'interpolated';
    /**
     * @internal
     */
    const T_KEYWORD = 'keyword';
    const T_LIST = 'list';
    const T_MAP = 'map';
    /**
     * @internal
     */
    const T_MEDIA = 'media';
    /**
     * @internal
     */
    const T_MEDIA_EXPRESSION = 'mediaExp';
    /**
     * @internal
     */
    const T_MEDIA_TYPE = 'mediaType';
    /**
     * @internal
     */
    const T_MEDIA_VALUE = 'mediaValue';
    /**
     * @internal
     */
    const T_MIXIN = 'mixin';
    /**
     * @internal
     */
    const T_MIXIN_CONTENT = 'mixin_content';
    /**
     * @internal
     */
    const T_NESTED_PROPERTY = 'nestedprop';
    /**
     * @internal
     */
    const T_NOT = 'not';
    const T_NULL = 'null';
    const T_NUMBER = 'number';
    /**
     * @internal
     */
    const T_RETURN = 'return';
    /**
     * @internal
     */
    const T_ROOT = 'root';
    /**
     * @internal
     */
    const T_SCSSPHP_IMPORT_ONCE = 'scssphp-import-once';
    /**
     * A declaration in a `@supports` condition: `(name: value)`
     *
     * @internal
     */
    const T_SUPPORTS_DECLARATION = 'supports-declaration';

    /**
     * @internal
     */
    const T_SELF = 'self';

    /**
     * The statements of a block as generated PHP code: a closure called with the
     * block they write to.
     *
     * @internal
     */
    const T_GENERATED = 'generated';
    const T_STRING = 'string';
    /**
     * @internal
     */
    const T_UNARY = 'unary';
    /**
     * @internal
     */
    const T_VARIABLE = 'var';
    /**
     * @internal
     */
    const T_WARN = 'warn';
    /**
     * @internal
     */
    const T_WHILE = 'while';
}
