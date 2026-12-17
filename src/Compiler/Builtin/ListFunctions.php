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

namespace Shyim\ScssPhp\Compiler\Builtin;

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * The built-in functions about lists: the global ones and the ones of `sass:list`.
 *
 * Each function is a method named after it (`map-get()` is `libMapGet()`),
 * next to the list of its parameters. What it takes from the compiler is
 * what it calls on it.
 *
 * @internal
 */
final class ListFunctions
{
    /**
     * @var Compiler
     */
    private $compiler;

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    /**
     * `list.slash($elements...)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function listModuleSlash($args)
    {
        $elements = $args[0][2];

        if (\count($elements) < 2) {
            throw new SassScriptException('At least two elements are required.');
        }

        if ($this->compiler->getSassVersion() === SassVersion::V2) {
            $this->compiler->warnWithTrace(
                "list.slash() is no longer necessary. Sass now supports slash-separated list literals.\n"
                . "This function is deprecated and will be removed in Dart 3.0.0.\n"
                . 'More info and automated migrator: https://sass-lang.com/d/slash-div',
                'list-slash',
                $this->compiler->getCallSpan()
            );
        }

        return [Type::T_LIST, '/', $elements];
    }

    /** @var list<string> */
    public static $libIndex = ['list', 'value'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libIndex($args)
    {
        list($list, $value) = $args;

        if (
            $list[0] === Type::T_MAP ||
            $list[0] === Type::T_STRING ||
            $list[0] === Type::T_KEYWORD ||
            $list[0] === Type::T_INTERPOLATE
        ) {
            $list = $this->compiler->coerceList($list);
        }

        if ($list[0] !== Type::T_LIST) {
            return Compiler::$null;
        }

        // Numbers are represented with value objects, for which the PHP equality operator does not
        // match the Sass rules (and we cannot overload it). As they are the only type of values
        // represented with a value object for now, they require a special case.
        if ($value instanceof Number) {
            $key = 0;
            foreach ($list[2] as $item) {
                $key++;
                $itemValue = $this->compiler->normalizeValue($item);

                if ($itemValue instanceof Number && $value->equals($itemValue)) {
                    return new Number($key, '');
                }
            }
            return Compiler::$null;
        }

        $value = $this->compiler->coerceForExpression($value);
        $key = 0;

        foreach ($list[2] as $item) {
            $key++;

            if (! $item instanceof Number && $this->compiler->opEq($this->compiler->coerceForExpression($item), $value) === Compiler::$true) {
                return new Number($key, '');
            }
        }

        return Compiler::$null;
    }

    /** @var list<string> */
    public static $libLength = ['list'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libLength($args)
    {
        $list = $this->compiler->coerceList($args[0]);

        return new Number(\count($list[2]), '');
    }

    /** @var list<string> */
    public static $libListSeparator = ['list'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libListSeparator($args)
    {
        if (! \in_array($args[0][0], [Type::T_LIST, Type::T_MAP])) {
            return [Type::T_KEYWORD, 'space'];
        }

        $list = $this->compiler->coerceList($args[0]);

        if ($list[1] === '' && \count($list[2]) <= 1 && empty($list['enclosing'])) {
            return [Type::T_KEYWORD, 'space'];
        }

        if ($list[1] === ',') {
            return [Type::T_KEYWORD, 'comma'];
        }

        if ($list[1] === '/') {
            return [Type::T_KEYWORD, 'slash'];
        }

        return [Type::T_KEYWORD, 'space'];
    }

    /** @var list<string> */
    public static $libNth = ['list', 'n'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libNth($args)
    {
        $list = $this->compiler->coerceList($args[0]);
        $n = $this->listIndex($list, $args[1]);

        return $list[2][$n];
    }

    /**
     * Converts the Sass index `$n` to an offset in the list, as Dart Sass does.
     *
     * @param array<mixed>        $list
     * @param array<mixed>|Number $index
     *
     * @return int
     */
    private function listIndex(array $list, $index)
    {
        if ($index instanceof Number && $index->hasUnits()) {
            if ($this->compiler->getSassVersion() === SassVersion::V2) {
                $index->assertNoUnits('n');
            }

            $suggestion = '$n';

            foreach ($index->getDenominatorUnits() as $unit) {
                $suggestion .= ' * 1' . $unit;
            }

            foreach ($index->getNumeratorUnits() as $unit) {
                $suggestion .= ' / 1' . $unit;
            }

            $this->compiler->warnWithTrace(
                '$n: Passing a number with unit ' . $index->unitStr() . " is deprecated.\n\n"
                . 'To preserve current behavior: '
                . ($index->getNumeratorUnits() ? 'calc(' . $suggestion . ')' : $suggestion) . "\n\n"
                . 'More info: https://sass-lang.com/d/function-units',
                'function-units',
                $this->compiler->getCallSpan()
            );
        }

        $n = $this->compiler->assertInteger($index, 'n');
        $length = \count($list[2]);

        if ($n === 0) {
            throw SassScriptException::forArgument('List index may not be 0.', 'n');
        }

        if (abs($n) > $length) {
            throw SassScriptException::forArgument(
                "Invalid index $n for a list with $length elements.",
                'n'
            );
        }

        return $n > 0 ? $n - 1 : $n + $length;
    }

    /** @var list<string> */
    public static $libSetNth = ['list', 'n', 'value'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libSetNth($args)
    {
        $list = $this->compiler->coerceList($args[0]);
        $n = $this->listIndex($list, $args[1]);

        $list[2][$n] = $args[2];

        return $list;
    }

    /** @var list<string> */
    public static $libKeywords = ['args'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libKeywords($args)
    {
        $value = $args[0];

        if ($value[0] !== Type::T_LIST || !isset($value[3]) || !\is_array($value[3])) {
            $compiledValue = $this->compiler->valueToText($value);

            throw SassScriptException::forArgument($compiledValue . ' is not an argument list.', 'args');
        }

        $keys = [];
        $values = [];

        foreach ($this->compiler->getArgumentListKeywords($value) as $name => $arg) {
            $keys[] = [Type::T_KEYWORD, $name];
            $values[] = $arg;
        }

        return [Type::T_MAP, $keys, $values];
    }

    /** @var list<string> */
    public static $libIsBracketed = ['list'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libIsBracketed($args)
    {
        $list = $args[0];

        if (! empty($list['enclosing']) && $list['enclosing'] === 'bracket') {
            return Compiler::$true;
        }

        return Compiler::$false;
    }

    /** @var list<string> */
    public static $libJoin = ['list1', 'list2', 'separator:auto', 'bracketed:auto'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libJoin($args)
    {
        list($list1, $list2, $sep, $bracketed) = $args;

        $list1 = $this->compiler->coerceList($list1);
        $list2 = $this->compiler->coerceList($list2);

        switch ($this->compiler->compileStringContent($this->compiler->assertString($sep, 'separator'))) {
            case 'comma':
                $separator = ',';
                break;

            case 'space':
                $separator = ' ';
                break;

            case 'slash':
                $separator = '/';
                break;

            case 'auto':
                // a list with less than two elements has no separator of its own,
                // unless it was written with one: `(1,)`
                if ($list1[1] !== '' || count($list1[2]) > 1) {
                    $separator = $list1[1] ?: ' ';
                } elseif ($list2[1] !== '' || count($list2[2]) > 1) {
                    $separator = $list2[1] ?: ' ';
                } else {
                    $separator = ' ';
                }
                break;

            default:
                throw SassScriptException::forArgument('Must be "space", "comma", "slash", or "auto".', 'separator');
        }

        if ($bracketed === Compiler::$true) {
            $bracketed = true;
        } elseif ($bracketed === Compiler::$false) {
            $bracketed = false;
        } elseif ($bracketed === [Type::T_KEYWORD, 'auto']) {
            $bracketed = 'auto';
        } elseif ($bracketed === Compiler::$null) {
            $bracketed = false;
        } else {
            $bracketed = $this->compiler->compileValue($bracketed);
            $bracketed = ! ! $bracketed;
        }

        if ($bracketed === 'auto') {
            $bracketed = false;

            if (! empty($list1['enclosing']) && $list1['enclosing'] === 'bracket') {
                $bracketed = true;
            }
        }

        $res = [Type::T_LIST, $separator, array_merge($list1[2], $list2[2])];

        if ($bracketed) {
            $res['enclosing'] = 'bracket';
        }

        return $res;
    }

    /** @var list<string> */
    public static $libAppend = ['list', 'val', 'separator:auto'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libAppend($args)
    {
        list($list1, $value, $sep) = $args;

        $list1 = $this->compiler->coerceList($list1);

        switch ($this->compiler->compileStringContent($this->compiler->assertString($sep, 'separator'))) {
            case 'comma':
                $separator = ',';
                break;

            case 'space':
                $separator = ' ';
                break;

            case 'slash':
                $separator = '/';
                break;

            case 'auto':
                $separator = $list1[1] === '' && \count($list1[2]) <= 1 && (empty($list1['enclosing']) || $list1['enclosing'] === 'parent') ? ' ' : $list1[1];
                break;

            default:
                throw SassScriptException::forArgument('Must be "space", "comma", "slash", or "auto".', 'separator');
        }

        $res = [Type::T_LIST, $separator, array_merge($list1[2], [$value])];

        if (isset($list1['enclosing'])) {
            $res['enclosing'] = $list1['enclosing'];
        }

        return $res;
    }

    /** @var list<string> */
    public static $libZip = ['lists...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libZip($args)
    {
        $argLists = [];
        foreach ($args[0][2] as $arg) {
            $argLists[] = $this->compiler->coerceList($arg);
        }

        $lists = [];
        $firstList = array_shift($argLists);

        $result = [Type::T_LIST, ',', $lists];
        if (! \is_null($firstList)) {
            foreach ($firstList[2] as $key => $item) {
                $list = [Type::T_LIST, ' ', [$item]];

                foreach ($argLists as $arg) {
                    if (isset($arg[2][$key])) {
                        $list[2][] = $arg[2][$key];
                    } else {
                        break 2;
                    }
                }

                $lists[] = $list;
            }

            $result[2] = $lists;
        } else {
            $result['enclosing'] = 'parent';
        }

        return $result;
    }
}
