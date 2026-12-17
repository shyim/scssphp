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
use Shyim\ScssPhp\Type;
use Shyim\ScssPhp\Util;

/**
 * The built-in functions about strings: the global ones and the ones of `sass:string`.
 *
 * Each function is a method named after it (`map-get()` is `libMapGet()`),
 * next to the list of its parameters. What it takes from the compiler is
 * what it calls on it.
 *
 * @internal
 */
final class StringFunctions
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
     * `string.split($string, $separator, $limit: null)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function stringModuleSplit($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $separator = $this->compiler->compileStringContent($this->compiler->assertString($args[1], 'separator'));
        $limit = null;

        if (isset($args[2]) && $args[2] !== Compiler::$null) {
            $limit = $this->compiler->assertInteger($args[2], 'limit');

            if ($limit < 1) {
                throw new SassScriptException("\$limit: Must be 1 or greater, was $limit.");
            }
        }

        $text = $this->compiler->compileStringContent($string);
        $list = [Type::T_LIST, ',', []];
        $list['enclosing'] = 'bracket';

        if ($text === '') {
            return $list;
        }

        if ($separator === '') {
            $chunks = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);

            if ($chunks === false) {
                $chunks = str_split($text);
            }

            if ($limit !== null && \count($chunks) > $limit) {
                $chunks = array_merge(\array_slice($chunks, 0, $limit), [implode('', \array_slice($chunks, $limit))]);
            }
        } elseif ($limit !== null) {
            $chunks = explode($separator, $text, $limit + 1);
        } else {
            $chunks = explode($separator, $text);
        }

        foreach ($chunks as $chunk) {
            $list[2][] = [Type::T_STRING, $string[1], [$chunk]];
        }

        return $list;
    }

    /** @var list<string> */
    public static $libUnquote = ['string'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libUnquote($args)
    {
        $str = $this->compiler->assertString($args[0], 'string');

        $str[1] = '';

        return $str;
    }

    /** @var list<string> */
    public static $libQuote = ['string'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libQuote($args)
    {
        $value = $this->compiler->assertString($args[0], 'string');

        $value[1] = '"';

        return $value;
    }

    /** @var list<string> */
    public static $libStrIndex = ['string', 'substring'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libStrIndex($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $stringContent = $this->compiler->compileStringContent($string);

        $substring = $this->compiler->assertString($args[1], 'substring');
        $substringContent = $this->compiler->compileStringContent($substring);

        if (! \strlen($substringContent)) {
            $result = 0;
        } else {
            $result = Util::mbStrpos($stringContent, $substringContent);
        }

        return $result === false ? Compiler::$null : new Number($result + 1, '');
    }

    /** @var list<string> */
    public static $libStrInsert = ['string', 'insert', 'index'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libStrInsert($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $stringContent = $this->compiler->compileStringContent($string);

        $insert = $this->compiler->assertString($args[1], 'insert');
        $insertContent = $this->compiler->compileStringContent($insert);

        $index = $this->compiler->assertInteger($args[2], 'index');
        if ($index > 0) {
            $index = $index - 1;
        }
        if ($index < 0) {
            $index = max(Util::mbStrlen($stringContent) + 1 + $index, 0);
        }

        $string[2] = [
            Util::mbSubstr($stringContent, 0, $index),
            $insertContent,
            Util::mbSubstr($stringContent, $index)
        ];

        return $string;
    }

    /** @var list<string> */
    public static $libStrLength = ['string'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libStrLength($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $stringContent = $this->compiler->compileStringContent($string);

        return new Number(Util::mbStrlen($stringContent), '');
    }

    /** @var list<string> */
    public static $libStrSlice = ['string', 'start-at', 'end-at:-1'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libStrSlice($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $stringContent = $this->compiler->compileStringContent($string);

        $start = $this->compiler->assertNumber($args[1], 'start-at');
        $start->assertNoUnits('start-at');
        $startInt = $this->compiler->assertInteger($start, 'start-at');
        $end = $this->compiler->assertNumber($args[2], 'end-at');
        $end->assertNoUnits('end-at');
        $endInt = $this->compiler->assertInteger($end, 'end-at');

        if ($endInt === 0) {
            return [Type::T_STRING, $string[1], []];
        }

        if ($startInt > 0) {
            $startInt--;
        } elseif ($startInt < 0) {
            // counted from the end, and not before the beginning
            $startInt = max(Util::mbStrlen($stringContent) + $startInt, 0);
        }

        if ($endInt < 0) {
            $endInt = Util::mbStrlen($stringContent) + $endInt;
        } else {
            $endInt--;
        }

        if ($endInt < $startInt) {
            return [Type::T_STRING, $string[1], []];
        }

        $length = $endInt - $startInt + 1; // The end of the slice is inclusive

        $string[2] = [Util::mbSubstr($stringContent, $startInt, $length)];

        return $string;
    }

    /** @var list<string> */
    public static $libToLowerCase = ['string'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libToLowerCase($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $stringContent = $this->compiler->compileStringContent($string);

        $string[2] = [$this->stringTransformAsciiOnly($stringContent, 'strtolower')];

        return $string;
    }

    /** @var list<string> */
    public static $libToUpperCase = ['string'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libToUpperCase($args)
    {
        $string = $this->compiler->assertString($args[0], 'string');
        $stringContent = $this->compiler->compileStringContent($string);

        $string[2] = [$this->stringTransformAsciiOnly($stringContent, 'strtoupper')];

        return $string;
    }

    /**
     * Apply a filter on a string content, only on ascii chars
     * let extended chars untouched
     *
     * @param string $stringContent
     * @param callable $filter
     * @return string
     */
    private function stringTransformAsciiOnly($stringContent, $filter)
    {
        $mblength = Util::mbStrlen($stringContent);
        if ($mblength === strlen($stringContent)) {
            return $filter($stringContent);
        }
        $filteredString = "";
        for ($i = 0; $i < $mblength; $i++) {
            $char = Util::mbSubstr($stringContent, $i, 1);
            if (strlen($char) > 1) {
                $filteredString .= $char;
            } else {
                $filteredString .= $filter($char);
            }
        }

        return $filteredString;
    }

    /** @var list<string> */
    public static $libUniqueId = [];

    /**
     * @return array<mixed>
     */
    public function libUniqueId()
    {
        static $id;

        if (! isset($id)) {
            $id = PHP_INT_SIZE === 4
                ? mt_rand(0, pow(36, 5)) . str_pad((string) (mt_rand(0, pow(36, 5)) % 10000000), 7, '0', STR_PAD_LEFT)
                : mt_rand(0, pow(36, 8));
        }

        $id += mt_rand(0, 10) + 1;

        return [Type::T_STRING, '', ['u' . str_pad(base_convert((string) $id, 10, 36), 8, '0', STR_PAD_LEFT)]];
    }
}
