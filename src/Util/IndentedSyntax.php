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

namespace Shyim\ScssPhp\Util;

use Shyim\ScssPhp\Exception\ParserException;

/**
 * Converts stylesheets using the indented syntax (`.sass` files) to SCSS.
 *
 * The conversion works line by line: a line followed by more indented lines
 * opens a block, any other line is a statement. Each line of the source gives
 * one line of SCSS, so that the positions reported in errors and source maps
 * stay meaningful.
 *
 * Statements can span several lines when a line ends with a comma (selector
 * lists) or leaves a parenthesis or a bracket open (maps, arguments), and so
 * can comments.
 *
 * @internal
 */
final class IndentedSyntax
{
    /**
     * @param string      $source
     * @param string|null $sourceName the name of the stylesheet, for the error messages
     *
     * @return string
     *
     * @throws ParserException
     */
    public static function toScss($source, $sourceName = null)
    {
        $lines = preg_split('/\r\n?|\n|\f/', $source);
        assert($lines !== false);

        $count = \count($lines);
        $output = array_fill(0, $count, '');
        // the indentation of the blocks which are open
        $blocks = [];
        // closing braces to write before the next statement
        $pending = '';
        for ($i = 0; $i < $count; $i++) {
            $line = rtrim($lines[$i]);

            if (trim($line) === '') {
                continue;
            }

            $indentation = \strlen($line) - \strlen(ltrim($line));
            $content = ltrim($line);

            while ($blocks !== [] && end($blocks) >= $indentation) {
                array_pop($blocks);
                $pending .= '} ';
            }

            $prefix = str_repeat(' ', $indentation) . $pending;
            $pending = '';

            if (strncmp($content, '//', 2) === 0) {
                // silent comment: includes the following lines which are more indented
                $output[$i] = $prefix . $content;

                while ($i + 1 < $count && (trim($lines[$i + 1]) === '' || self::indentationOf($lines[$i + 1]) > $indentation)) {
                    $i++;

                    if (trim($lines[$i]) !== '') {
                        $output[$i] = '// ' . trim($lines[$i]);
                    }
                }

                continue;
            }

            if (strncmp($content, '/*', 2) === 0) {
                // loud comment: includes the following lines which are more indented
                $last = $i;
                $output[$i] = $prefix . $content;

                while ($i + 1 < $count && (trim($lines[$i + 1]) === '' || self::indentationOf($lines[$i + 1]) > $indentation)) {
                    $i++;

                    if (trim($lines[$i]) !== '') {
                        $output[$i] = rtrim($lines[$i]);
                        $last = $i;
                    }
                }

                if (substr(rtrim($output[$last]), -2) !== '*/') {
                    $output[$last] .= ' */';
                }

                continue;
            }

            // selector lists can span several lines
            $first = $i;

            // as can anything between parentheses or brackets (maps, arguments...)
            while ((substr($content, -1) === ',' || self::hasOpenBracket($content)) && $i + 1 < $count) {
                $i++;
                $content .= ' ' . trim($lines[$i]);
            }

            if (substr($content, -1) === ';') {
                throw new ParserException(sprintf(
                    'semicolons aren\'t allowed in the indented syntax.: %s on line %d',
                    $sourceName !== null ? $sourceName : '(unknown file)',
                    $i + 1
                ));
            }

            // shorthands for the definition and the inclusion of mixins
            if ($content[0] === '=') {
                $content = '@mixin ' . ltrim(substr($content, 1));
            } elseif ($content[0] === '+') {
                $content = '@include ' . ltrim(substr($content, 1));
            }

            // a block is opened when the next statement is more indented
            $next = $i + 1;

            while ($next < $count && trim($lines[$next]) === '') {
                $next++;
            }

            if ($next < $count && self::indentationOf($lines[$next]) > $indentation) {
                $blocks[] = $indentation;
                $output[$first] = $prefix . $content . ' {';
            } elseif (self::opensEmptyBlock($content)) {
                $output[$first] = $prefix . $content . ' {}';
            } else {
                $output[$first] = $prefix . $content . ';';
            }
        }

        $closing = $pending . str_repeat('} ', \count($blocks));

        if ($closing !== '') {
            // after the last line, which may end with a comment
            $output[] = rtrim($closing);
        }

        return implode("\n", $output);
    }

    /**
     * @param string $line
     *
     * @return int
     */
    private static function indentationOf($line)
    {
        return \strlen($line) - \strlen(ltrim($line));
    }

    /**
     * Whether a statement has a parenthesis or a bracket which is not closed.
     *
     * @param string $content
     *
     * @return bool
     */
    private static function hasOpenBracket($content)
    {
        // leave the strings and the comments out
        $content = preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\/\*.*?\*\//', '', $content);
        assert($content !== null);

        return substr_count($content, '(') + substr_count($content, '[')
            > substr_count($content, ')') + substr_count($content, ']');
    }

    /**
     * Whether a statement without content is a block (rather than a declaration
     * or a rule without block).
     *
     * @param string $content
     *
     * @return bool
     */
    private static function opensEmptyBlock($content)
    {
        if ($content[0] === '@') {
            return (bool) preg_match('/^@(mixin|function|media|supports|if|else|each|for|while|at-root|font-face|keyframes|[\w-]*keyframes)\b/', $content);
        }

        if ($content[0] === '$' || $content[0] === '-' && isset($content[1]) && $content[1] === '-') {
            return false;
        }

        // a declaration has a colon followed by a space (or ending the line)
        return ! preg_match('/^[\w#{}$-]+\s*:(\s|$)/', $content) && strpos($content, '.$') === false;
    }
}
