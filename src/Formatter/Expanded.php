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

namespace Shyim\ScssPhp\Formatter;

use Shyim\ScssPhp\Formatter;

/**
 * Expanded formatter
 *
 * @author Leaf Corcoran <leafot@gmail.com>
 *
 * @internal
 */
final class Expanded extends Formatter
{
    /**
     * {@inheritdoc}
     */
    public function __construct()
    {
        $this->indentLevel = 0;
        $this->indentChar = '  ';
        $this->break = "\n";
        $this->open = ' {';
        $this->close = '}';
        $this->tagSeparator = ', ';
        $this->assignSeparator = ': ';
        $this->keepSemicolons = true;
    }

    /**
     * {@inheritdoc}
     */
    protected function indentStr()
    {
        static $indents = [
            0 => '',
            1 => '  ',
            2 => '    ',
            3 => '      ',
            4 => '        ',
            5 => '          ',
            6 => '            ',
        ];

        if ($this->indentChar === '  ' && isset($indents[$this->indentLevel])) {
            return $indents[$this->indentLevel];
        }

        return str_repeat($this->indentChar, $this->indentLevel);
    }

    /**
     * {@inheritdoc}
     */
    protected function blockLines(OutputBlock $block)
    {
        $inner = $this->indentStr();

        $glue = $this->break . $inner;

        foreach ($block->lines as $index => $line) {
            if (! isset($line[1]) || ($line[0] !== '-' && $line[0] !== '/')) {
                // neither a custom property nor a comment
                continue;
            }

            if (substr($line, 0, 2) === '--' && strpos($line, "\n") !== false) {
                // the lines of the value of a custom property are indented as the property
                $block->lines[$index] = (string) preg_replace('/\n(?!\n)/', $this->break . $inner, $line);
                continue;
            }

            if (substr($line, 0, 2) === '/*') {
                // the lines of a comment are indented as its first one
                $replacedLine = preg_replace('/\r\n?|\n|\f/', $this->break . $inner, $line);

                if ($replacedLine !== null) {
                    $replacedLine = preg_replace('/\n[ \t]+(?=\n)/', "\n", $replacedLine);
                }

                assert($replacedLine !== null);
                $block->lines[$index] = $replacedLine;
            }
        }

        $this->write($inner . implode($glue, $block->lines));

        if (empty($block->selectors) || ! empty($block->children)) {
            $this->write($this->break);
        }
    }
}
