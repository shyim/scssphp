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

namespace Shyim\ScssPhp\Compiler\Part;

use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Colors;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Parser;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Selector\SelectorFunctions;
use Shyim\ScssPhp\Selector\SelectorParser;
use Shyim\ScssPhp\Type;

/**
 * Warnings and errors: their wording, the excerpt of the stylesheet they show, the trace of the calls.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 */
trait Diagnostics
{
    /**
     * The error of an `@error` rule
     *
     * @internal
     *
     * @param int|null            $sourceIndex where the rule is, which is not where the compiler is anymore
     *                                         when its message calls a function
     * @param int|null            $line
     * @param array<mixed>|Number $value
     *
     * @return CompilerException
     */
    public function errorOfRule($sourceIndex, $line, $value)
    {
        $fname = $this->getPrettyPath($this->sourceNameAt($sourceIndex));
        $value = $this->compileValue($value);

        return $this->error("File $fname on line $line ERROR: $value\n");
    }

    /**
     * Logs the message of a `@debug` rule
     *
     * @internal
     *
     * @param int|null            $sourceIndex
     * @param int|null            $line
     * @param array<mixed>|Number $value
     *
     * @return void
     */
    public function debugOfRule($sourceIndex, $line, $value)
    {
        $fname = $this->getPrettyPath($this->sourceNameAt($sourceIndex));

        if (! $value instanceof Number && $value[0] === Type::T_STRING) {
            $value = $this->compileStringContent($value);
        } else {
            // any other value is written as inspect() writes it
            $value = $this->compileValue($this->inspectFormatValue($value));
        }

        ++$this->loggedMessages;
        $this->logger->debug("$fname:$line DEBUG: $value");
    }

    /**
     * Warns about the selectors of a style rule which are not valid CSS
     *
     * @param Block       $block
     * @param OutputBlock $out
     *
     * @return void
     */
    private function warnAboutBogusRule(Block $block, OutputBlock $out)
    {
        assert($out->selectors !== null);
        $moreInfo = "\nThis will be an error in Dart Sass 2.0.0.\n\nMore info: https://sass-lang.com/d/bogus-combinators";

        foreach ($this->bogusComplexSelectors($out->selectors, $block) as list($complex, $span)) {
            $text = trim(SelectorParser::serializeComplex($complex));

            if ($this->sassVersion === SassVersion::V2) {
                $this->assertValidNesting($complex);
                if ($complex[0]) {
                    throw $this->error('This selector is invalid CSS.');
                }

                throw $this->error("This selector is only valid for nesting and shouldn't have children other than\nstyle rules.");
            }

            if ($this->isUselessSelector($complex)) {
                $this->warnWithTrace(
                    'The selector "' . $text . '" is invalid CSS. It will be omitted from the generated CSS.' . $moreInfo,
                    'bogus-combinators',
                    $span
                );
            } elseif ($complex[0]) {
                $this->warnWithTrace('The selector "' . $text . '" is invalid CSS.' . $moreInfo, 'bogus-combinators', $span);
            } else {
                $secondary = null;

                $children = $block->children;

                if (isset($children[0][0]) && $children[0][0] === Type::T_GENERATED) {
                    // the statements the generated code stands for
                    $children = $children[0]['children'];
                }

                foreach ($children as $child) {
                    if (
                        ($child[0] === Type::T_ASSIGN && $child[1][0] !== Type::T_VARIABLE)
                        || $child[0] === Type::T_CUSTOM_PROPERTY || $child[0] === Type::T_COMMENT
                    ) {
                        $secondary = $this->statementSpan($child);
                        break;
                    }
                }

                $this->warnWithTrace(
                    'The selector "' . $text . "\" is only valid for nesting and shouldn't\n"
                    . 'have children other than style rules.'
                    . (SelectorFunctions::isBogus($complex, false) ? ' It will be omitted from the generated CSS.' : '')
                    . $moreInfo,
                    'bogus-combinators',
                    $span,
                    $secondary !== null ? ['invalid selector', $secondary, 'this is not a style rule'] : null
                );
            }
        }
    }

    /**
     * Warns about the selectors of the rule of an `@extend` rule which are not
     * valid CSS
     *
     * @param array<mixed> $selectors
     * @param array<mixed> $statement the `@extend` rule
     *
     * @return void
     */
    private function warnAboutBogusExtender(array $selectors, array $statement)
    {
        $block = $this->currentRule !== null ? $this->currentRule[0] : null;

        foreach ($this->bogusComplexSelectors($selectors, $block) as list($complex, $span)) {
            if ($this->sassVersion === SassVersion::V2) {
                throw $this->error("This selector is invalid CSS and can't be an extender.");
            }

            $extend = $this->statementSpan($statement);

            $this->warnWithTrace(
                'The selector "' . trim(SelectorParser::serializeComplex($complex)) . '" is invalid CSS and '
                . ($this->isUselessSelector($complex) ? "can't" : "shouldn't") . " be an extender.\n"
                . "This will be an error in Dart Sass 2.0.0.\n\nMore info: https://sass-lang.com/d/bogus-combinators",
                'bogus-combinators',
                $span,
                $extend !== null ? ['invalid selector', $extend, '@extend rule'] : null
            );
        }
    }

    /**
     * Where a statement is written: from its start to its semicolon or to the
     * end of its rule
     *
     * @param array<mixed> $statement
     *
     * @return array{int, int, int}|null
     */
    private function statementSpan(array $statement)
    {
        if (! isset($statement[Parser::SOURCE_LINE], $statement[Parser::SOURCE_INDEX])) {
            return null;
        }

        $index = $statement[Parser::SOURCE_INDEX];

        if (! isset($this->sourceTexts[$index])) {
            return null;
        }

        $text = $this->sourceTexts[$index];
        $line = $statement[Parser::SOURCE_LINE];
        $offset = 0;

        for ($i = 1; $i < $line; $i++) {
            $newline = strpos($text, "\n", $offset);

            if ($newline === false) {
                return null;
            }

            $offset = $newline + 1;
        }

        // the columns are counted from 0 on the first line only
        $start = $offset + $statement[Parser::SOURCE_COLUMN] - ($line === 1 ? 0 : 1);
        $length = \strlen($text);
        $depth = 0;
        $quote = null;

        for ($end = $start; $end < $length; $end++) {
            $char = $text[$end];

            if ($quote !== null) {
                if ($char === '\\') {
                    $end++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[' || ($char === '#' && isset($text[$end + 1]) && $text[$end + 1] === '{')) {
                $depth++;
                $end += $char === '#' ? 1 : 0;
            } elseif ($char === ')' || $char === ']' || ($char === '}' && $depth > 0)) {
                $depth--;
            } elseif ($depth <= 0 && ($char === ';' || $char === '}' || $char === '{')) {
                break;
            }
        }

        while ($end > $start && ctype_space($text[$end - 1])) {
            $end--;
        }

        return [$start, $end, $index];
    }

    /**
     * Warns about a color which has a name in the interpolation of a selector
     *
     * @param array<mixed>        $interpolation the interpolation, with its value
     * @param array<mixed>|Number $source        the expression the value is the result of
     *
     * @return void
     */
    private function warnAboutInterpolatedColor(array $interpolation, $source)
    {
        $value = $interpolation[1];

        if ($value instanceof Number || ($value[0] !== Type::T_KEYWORD && $value[0] !== Type::T_COLOR)) {
            return;
        }

        $color = $this->coerceColor($value);

        if (! $color) {
            return;
        }

        $alpha = isset($color[4]) ? $color[4] : 1;
        $name = is_numeric($color[1]) && is_numeric($color[2]) && is_numeric($color[3]) && is_numeric($alpha)
            ? Colors::RGBaToColorName((int) $color[1], (int) $color[2], (int) $color[3], (float) $alpha)
            : null;

        if ($name === null) {
            return;
        }

        $this->warnWithTrace(
            "You probably don't mean to use the color value " . $name . " in interpolation here.\n"
            . 'It may end up represented as ' . $this->compileValue($value) . ", which will likely produce invalid CSS.\n"
            . 'Always quote color names when using them as strings or map keys (for example, "' . $name . "\").\n"
            . "If you really want to use the color value here, use '\"\" + "
            . $this->expressionSource($source) . "'.",
            false,
            $interpolation['span']
        );
    }

    /**
     * Logs the warnings of the parser about a stylesheet
     *
     * @param list<array<mixed>> $warnings
     * @param int                $sourceIndex
     *
     * @return void
     */
    private function logParseWarnings(array $warnings, $sourceIndex)
    {
        foreach ($warnings as $warning) {
            list($message, $start, $end, $deprecation) = $warning;

            $hasLabels = $message !== null && isset($warning[4]);

            if ($message === null && $deprecation === 'if-function') {
                // the function `if()` of Sass, with its arguments
                $suggestion = $this->modernIfSuggestion($warning[4]);
                $message = "The Sass if() syntax is deprecated in favor of the modern CSS syntax.\n\n"
                    . ($suggestion !== null ? 'Suggestion: ' . $suggestion . "\n\n" : '')
                    . 'More info: https://sass-lang.com/d/if-function';
            }

            $labels = $hasLabels
                ? [$warning[4][0], [$warning[4][1], $warning[4][2], $sourceIndex], $warning[4][3]]
                : null;

            // Dart Sass parses the selectors when it evaluates their rule, and
            // writes what it finds then without a stack trace
            $this->warnWithTrace(
                $message,
                $deprecation,
                [$start, $end, $sourceIndex],
                $labels,
                $deprecation !== 'adjacent-compounds'
            );
        }
    }

    /**
     * The `if()` expression of CSS which replaces a call of the function of Sass
     *
     * @param array<mixed> $arguments the arguments of the call
     *
     * @return string|null
     */
    private function modernIfSuggestion(array $arguments)
    {
        if (\count($arguments) !== 3) {
            return null;
        }

        foreach ($arguments as $argument) {
            if (! empty($argument[0]) || ! empty($argument[2]) || ! \array_key_exists(1, $argument)) {
                return null;
            }
        }

        $isNull = function ($node) {
            return ! $node instanceof Number && ($node[0] === Type::T_NULL || $node === [Type::T_KEYWORD, 'null']);
        };
        $condition = $this->expressionSource($arguments[0][1]);
        $ifTrue = $this->expressionSource($arguments[1][1]);
        $ifFalse = $this->expressionSource($arguments[2][1]);

        if ($isNull($arguments[2][1])) {
            return "if(sass($condition): $ifTrue)";
        }

        if ($isNull($arguments[1][1])) {
            return "if(not sass($condition): $ifFalse)";
        }

        return "if(sass($condition): $ifTrue; else: $ifFalse)";
    }

    /**
     * Evaluates the `if()` expression of CSS: the value of the first branch
     * whose condition is true, or the expression with what is left for the
     * browser to decide.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>|Number
     */
    private function evaluateIfExpression(array $node)
    {
        $results = null;

        foreach ($node[1] as list($condition, $expression)) {
            $result = $condition === null ? true : $this->evaluateIfCondition($condition);

            if (\is_string($result)) {
                $results[] = [$result, $this->reduce($expression)];
            } elseif ($result === true) {
                if ($results === null) {
                    return $this->reduce($expression);
                }

                $results[] = ['else', $this->reduce($expression)];
            }
        }

        if ($results === null) {
            return static::$null;
        }

        $texts = [];

        foreach ($results as list($condition, $value)) {
            $texts[] = $condition . ': ' . $this->compileValue($value);
        }

        return [Type::T_STRING, '', ['if(' . implode('; ', $texts) . ')']];
    }

    /**
     * Evaluates a condition of the `if()` expression of CSS
     *
     * @param array<mixed> $condition
     *
     * @return string|bool whether it is true, or its text when the browser decides
     */
    private function evaluateIfCondition(array $condition)
    {
        switch ($condition[0]) {
            case 'paren':
                $result = $this->evaluateIfCondition($condition[1]);

                return \is_string($result) ? '(' . $result . ')' : $result;

            case 'not':
                $result = $this->evaluateIfCondition($condition[1]);

                return \is_string($result) ? 'not ' . $result : ! $result;

            case 'op':
                $values = [];

                foreach ($condition[2] as $expression) {
                    $result = $this->evaluateIfCondition($expression);

                    if (\is_string($result)) {
                        $values[] = [$expression, $result];
                    } elseif ($result === false && $condition[1] === 'and') {
                        return false;
                    } elseif ($result === true && $condition[1] === 'or') {
                        return true;
                    }
                }

                if (! $values) {
                    return $condition[1] === 'and';
                }

                // If the only condition left for the browser is in parentheses, they are
                // removed: the operation itself stood where a group does.
                if (\count($values) === 1 && $values[0][0][0] === 'paren') {
                    return substr($values[0][1], 1, -1);
                }

                $texts = [];

                foreach ($values as $pair) {
                    $texts[] = $pair[1];
                }

                return implode(' ' . $condition[1] . ' ', $texts);

            case 'fn':
                return $this->compileStringContent([Type::T_STRING, '', $condition[1]])
                    . '(' . $this->compileStringContent([Type::T_STRING, '', $condition[2]]) . ')';

            case 'sass':
                $value = $this->reduce($condition[1]);

                return $value !== static::$false && $value !== static::$null
                    && ($value instanceof Number || $value[0] !== Type::T_NULL);

            default:
                return $this->compileStringContent([Type::T_STRING, '', $condition[1]]);
        }
    }

    /**
     * @internal
     *
     * Warns about a built-in function called as a global function
     *
     * @param string $module the built-in module it is in
     * @param string $name   its name there
     *
     * @return void
     */
    public function warnForGlobalBuiltIn($module, $name)
    {
        if (! $this->warnGlobalBuiltIn) {
            return;
        }

        $this->warnWithTrace(
            "Global built-in functions are deprecated and will be removed in Dart Sass 3.0.0.\n"
            . 'Use ' . $module . '.' . $name . " instead.\n\n"
            . 'More info and automated migrator: https://sass-lang.com/d/import',
            'global-builtin',
            $this->callSpan
        );
    }

    /**
     * @internal
     *
     * Warns about a built-in function called as a global function, when the
     * function being called was
     *
     * @param string $module
     * @param string $name
     *
     * @return void
     */
    public function warnIfGlobalBuiltIn($module, $name)
    {
        if ($this->globalBuiltInCall) {
            $this->warnForGlobalBuiltIn($module, $name);
        }
    }

    /**
     * Checks a selector argument which is not valid CSS: leading, trailing
     * or repeated combinators
     *
     * @param array<mixed> $list
     * @param string       $name the name of the argument
     *
     * @return void
     */
    private function checkSelectorArgument(array $list, $name, bool $allowRelative = false)
    {
        foreach ($list as $complex) {
            if (SelectorFunctions::isBogus($complex, ! $allowRelative || $this->sassVersion === SassVersion::V1)) {
                if ($this->sassVersion === SassVersion::V2) {
                    throw $this->error("$%s: Selectors that aren't valid on their own aren't allowed in this function.", $name);
                }

                $this->warnWithTrace(
                    '$' . $name . ': ' . SelectorParser::serialize($list) . " is not valid CSS.\n"
                    . "This will be an error in Dart Sass 2.0.0.\n\n"
                    . 'More info: https://sass-lang.com/d/bogus-combinators',
                    'bogus-combinators',
                    $this->callSpan
                );

                return;
            }
        }
    }

    /**
     * @internal
     *
     * Logs a warning the way Dart Sass writes it: the message, the part of
     * the stylesheet it is about when there is one, and the stack trace.
     *
     * @param string                    $message
     * @param bool|string               $deprecation the identifier of the deprecation, true for one
     *                                               without identifier, or false
     * @param array{int, int, int}|null $span        where what the warning is about is written
     * @param array{string, array{int, int, int}, string}|null $labels the label of the span, another span
     *                                                                 and its label
     * @param bool                      $trace       whether the stack trace follows, or the position
     *                                               comes first
     *
     * @return void
     */
    public function warnWithTrace($message, $deprecation = false, $span = null, $labels = null, $trace = true)
    {
        if (\is_string($deprecation) && ($this->isQuiet || isset($this->logger->silenced[$deprecation]))) {
            // nothing is logged: nothing to write, and nothing a caller has to know about
            return;
        }

        if ($span !== null) {
            // as in Dart Sass, a warning about the same part of the stylesheet is logged once
            $key = $span[2] . ':' . $span[0] . ':' . $span[1] . ':' . $message;

            if (isset($this->warningsEmitted[$key])) {
                return;
            }

            $this->warningsEmitted[$key] = true;
        }

        ++$this->loggedMessages;

        if (\is_string($deprecation) && $this->logger->recordIfSkipped($deprecation)) {
            return;
        }

        if (! $trace && $span !== null) {
            list($line, $column) = $this->spanPosition($span);

            $this->logger->warn(
                'on line ' . $line . ', column ' . $column . ' of ' . $this->tracePath($span[2]) . ": \n"
                . $message . "\n" . $this->codeFrame($span),
                $deprecation
            );

            return;
        }

        if ($span !== null && isset($this->sourceTexts[$span[2]])) {
            $message .= "\n\n" . ($labels !== null ? $this->labeledCodeFrame($span, $labels) : $this->codeFrame($span));
        }

        $this->logger->warn($message . "\n" . $this->stackTrace($span), $deprecation);
    }

    /**
     * The line and the column of the start of a span, counted from 1
     *
     * @param array{int, int, int} $span
     *
     * @return array{int, int}
     */
    private function spanPosition(array $span)
    {
        $before = substr(isset($this->sourceTexts[$span[2]]) ? $this->sourceTexts[$span[2]] : '', 0, $span[0]);
        $newline = strrpos($before, "\n");

        return [substr_count($before, "\n") + 1, $span[0] - ($newline === false ? -1 : $newline)];
    }

    /**
     * The lines of a stylesheet a span is on, with marks under the span
     *
     * @param array{int, int, int} $span
     *
     * @return string
     */
    private function codeFrame(array $span)
    {
        $text = $this->sourceTexts[$span[2]];
        list($line, $column) = $this->spanPosition($span);

        if (strpos(substr($text, $span[0], $span[1] - $span[0]), "\n") !== false) {
            // on several lines
            list($lastLine, $lastColumn) = $this->spanPosition([$span[1], $span[1], $span[2]]);
            $allLines = explode("\n", $text);
            $width = \strlen((string) $lastLine);
            $padding = str_repeat(' ', $width + 1);
            $lines = [$padding . ','];
            $firstText = isset($allLines[$line - 1]) ? rtrim($allLines[$line - 1], "\r") : '';
            $lastText = isset($allLines[$lastLine - 1]) ? rtrim($allLines[$lastLine - 1], "\r") : '';
            // whether the span starts where the text of its first line does, and
            // ends where its last line does
            $startsLine = trim(substr($firstText, 0, $column - 1)) === '';
            $endsLine = $lastColumn - 1 >= \strlen($lastText);

            for ($i = $line; $i <= $lastLine; $i++) {
                $lineText = isset($allLines[$i - 1]) ? $allLines[$i - 1] : '';

                if ($i === $line) {
                    $lines[] = str_pad((string) $i, $width + 1) . '| ' . ($startsLine ? '/ ' : '  ') . $lineText;

                    if (! $startsLine) {
                        $lines[] = $padding . '| ,' . str_repeat('-', $column) . '^';
                    }
                } elseif ($i === $lastLine) {
                    $lines[] = str_pad((string) $i, $width + 1) . '| ' . ($endsLine ? '\\ ' : '| ') . $lineText;

                    if (! $endsLine) {
                        $lines[] = $padding . "| '" . str_repeat('-', max(0, $lastColumn - 1)) . '^';
                    }
                } else {
                    $lines[] = str_pad((string) $i, $width + 1) . '| | ' . $lineText;
                }
            }

            $lines[] = $padding . "'";

            return implode("\n", $lines);
        }

        $lineStart = $span[0] - $column + 1;
        $lineEnd = strpos($text, "\n", $lineStart);
        // a carriage return before the end of the line is part of what is written
        $lineText = $lineEnd === false ? substr($text, $lineStart) : substr($text, $lineStart, $lineEnd - $lineStart);
        $length = max(1, min($span[1], $lineStart + \strlen(rtrim($lineText, "\r"))) - $span[0]);
        $padding = str_repeat(' ', \strlen((string) $line) + 1);
        $before = $column - 1;

        if (strpos($lineText, "\t") !== false) {
            // a tab is written as four spaces
            $before = \strlen(str_replace("\t", '    ', substr($lineText, 0, $column - 1)));
            $length = max(1, \strlen(str_replace("\t", '    ', substr($lineText, $column - 1, $length))));
            $lineText = str_replace("\t", '    ', $lineText);
        }

        return $padding . ",\n"
            . $line . ' | ' . $lineText . "\n"
            . $padding . '| ' . str_repeat(' ', $before) . str_repeat('^', $length) . "\n"
            . $padding . "'";
    }

    /**
     * The lines of a stylesheet two spans are on, each one with its label
     *
     * @param array{int, int, int}                         $span
     * @param array{string, array{int, int, int}, string} $labels
     *
     * @return string
     */
    private function labeledCodeFrame(array $span, array $labels)
    {
        list($label, $secondary, $secondaryLabel) = $labels;
        $text = $this->sourceTexts[$span[2]];
        $marks = [];

        if (strpos(substr($text, $span[0], $span[1] - $span[0]), "\n") !== false) {
            return $this->multilineLabeledCodeFrame($span, $labels);
        }

        foreach ([[$span, '^', $label], [$secondary, '=', $secondaryLabel]] as list($markSpan, $char, $markLabel)) {
            list($line, $column) = $this->spanPosition($markSpan);
            $lineStart = $markSpan[0] - $column + 1;
            $lineEnd = strpos($text, "\n", $lineStart);
            $lineText = $lineEnd === false ? substr($text, $lineStart) : substr($text, $lineStart, $lineEnd - $lineStart);
            $length = max(1, min($markSpan[1], $lineStart + \strlen(rtrim($lineText, "\r"))) - $markSpan[0]);
            $marks[] = [$line, $lineText, str_repeat(' ', $column - 1) . str_repeat($char, $length) . ' ' . $markLabel];
        }

        usort($marks, function ($a, $b) {
            return $a[0] - $b[0];
        });

        $width = \strlen((string) $marks[\count($marks) - 1][0]);
        $padding = str_repeat(' ', $width + 1);
        $lines = [$padding . ','];
        $previousLine = null;

        foreach ($marks as list($line, $lineText, $mark)) {
            if ($line !== $previousLine) {
                if ($previousLine !== null && $line > $previousLine + 1) {
                    $lines[] = str_pad('...', $width + 1) . '|';
                }

                $lines[] = str_pad((string) $line, $width + 1) . '| ' . $lineText;
            }

            $lines[] = $padding . '| ' . $mark;
            $previousLine = $line;
        }

        $lines[] = $padding . "'";

        return implode("\n", $lines);
    }

    /**
     * The lines of a stylesheet a span on several lines is on, with its label
     * and with another span on its last line
     *
     * @param array{int, int, int}                         $span
     * @param array{string, array{int, int, int}, string} $labels
     *
     * @return string
     */
    private function multilineLabeledCodeFrame(array $span, array $labels)
    {
        list($label, $secondary, $secondaryLabel) = $labels;
        $text = $this->sourceTexts[$span[2]];
        list($line) = $this->spanPosition($span);
        list($lastLine, $lastColumn) = $this->spanPosition([$span[1], $span[1], $span[2]]);
        list($secondaryLine, $secondaryColumn) = $this->spanPosition($secondary);
        $allLines = explode("\n", $text);
        $width = \strlen((string) $lastLine);
        $padding = str_repeat(' ', $width + 1);
        $lines = [$padding . ','];

        for ($i = $line; $i <= $lastLine; $i++) {
            $lines[] = str_pad((string) $i, $width + 1) . '| ' . ($i === $line ? '/ ' : '| ')
                . (isset($allLines[$i - 1]) ? $allLines[$i - 1] : '');
        }

        $lines[] = $padding . "| '" . str_repeat('-', max(0, $lastColumn - 1)) . '^ ' . $label;

        if ($secondaryLine === $lastLine) {
            $lines[] = $padding . '|   ' . str_repeat(' ', $secondaryColumn - 1)
                . str_repeat('=', max(1, $secondary[1] - $secondary[0])) . ' ' . $secondaryLabel;
        }

        $lines[] = $padding . "'";

        return implode("\n", $lines);
    }

    /**
     * The stack trace of what is being evaluated, as Dart Sass writes it
     *
     * @param array{int, int, int}|null $span where the innermost frame is, the current statement by default
     *
     * @return string
     */
    private function stackTrace($span = null)
    {
        if ($span !== null) {
            list($line, $column) = $this->spanPosition($span);
            $index = $span[2];
        } else {
            // the columns of the statements are counted from 0 on the first line only
            $line = $this->sourceLine;
            $column = $this->sourceColumn + ($line === 1 ? 1 : 0);
            $index = $this->sourceIndex;
        }

        $frames = [];

        for ($i = \count($this->callStack) - 1; $i >= 0; $i--) {
            $call = $this->callStack[$i];

            if (empty($call['n'])) {
                continue;
            }

            list($kind, $name) = explode(' ', $call['n'], 2) + [1 => ''];

            if ($kind === 'function' || $kind === 'mixin') {
                // the names are written with hyphens
                $member = str_replace('_', '-', $name) . '()';
            } elseif (substr($kind, -2) === '()') {
                // a mixin of a built-in module: `load-css()`
                $member = $kind;
            } else {
                $member = '@' . $kind;
            }

            $frames[] = [$this->tracePath($index) . ' ' . $line . ':' . $column, $member];

            if (isset($call['span'])) {
                list($line, $column) = $this->spanPosition($call['span']);
                $index = $call['span'][2];
            } else {
                $line = $call[Parser::SOURCE_LINE];
                $column = $call[Parser::SOURCE_COLUMN] + ($line === 1 ? 1 : 0);
                $index = $call[Parser::SOURCE_INDEX];
            }
        }

        $frames[] = [$this->tracePath($index) . ' ' . $line . ':' . $column, 'root stylesheet'];
        $width = 0;

        foreach ($frames as $frame) {
            $width = max($width, \strlen($frame[0]));
        }

        $lines = [];

        foreach ($frames as $frame) {
            $lines[] = '    ' . str_pad($frame[0], $width) . '  ' . $frame[1];
        }

        return implode("\n", $lines);
    }

    /**
     * The path of a stylesheet in a stack trace
     *
     * @param int|null $index
     *
     * @return string
     */
    private function tracePath($index)
    {
        return $index !== null && isset($this->sourceNames[$index])
            ? $this->getPrettyPath($this->sourceNames[$index])
            : '-';
    }

    /**
     * The call of `math.div()` giving a number written as a division
     *
     * @param Number $number
     *
     * @return string
     */
    private function divisionOfNumber(Number $number)
    {
        $slash = $number->getSlash();

        if ($slash === null) {
            return $number->output($this);
        }

        return 'math.div(' . $this->divisionOfNumber($slash[0]) . ', ' . $this->divisionOfNumber($slash[1]) . ')';
    }

    /**
     * Warns about a division made with `/`
     *
     * @param array<mixed> $node the operation
     *
     * @return void
     */
    private function warnAboutDivision(array $node)
    {
        $this->warnWithTrace(
            "Using / for division outside of calc() is deprecated and will be removed in Dart Sass 2.0.0.\n\n"
            . 'Recommendation: ' . $this->divisionOfExpression($node, true) . ' or calc('
            . $this->expressionSource($node, true, true) . ")\n\n"
            . 'More info and automated migrator: https://sass-lang.com/d/slash-div',
            'slash-div',
            isset($node['span']) ? $node['span'] : null
        );
    }

    /**
     * The call of `math.div()` replacing a division
     *
     * @param array<mixed>|Number $node
     * @param bool                $isRoot whether this is the division the warning is about
     *
     * @return string
     */
    private function divisionOfExpression($node, $isRoot = false)
    {
        if (! $node instanceof Number && $node[0] === Type::T_EXPRESSION && $node[1] === '/' && ($isRoot || empty($node['paren']))) {
            return 'math.div(' . $this->divisionOfExpression($node[2]) . ', ' . $this->divisionOfExpression($node[3]) . ')';
        }

        // what is in parentheses is written without them
        return $this->expressionSource($node, true);
    }

    /**
     * Writes an expression the way Dart Sass writes it in its messages
     *
     * @param array<mixed>|Number $node
     * @param bool                $withoutParens whether to leave out the parentheses the expression is in
     * @param bool                $forCalc       whether the expression is written in `calc()`
     *
     * @return string
     */
    private function expressionSource($node, $withoutParens = false, $forCalc = false)
    {
        if ($node instanceof Number) {
            return $node->output($this);
        }

        static $precedence = [
            '=' => 0, 'or' => 1, 'and' => 2, '==' => 3, '!=' => 3, '<' => 4, '>' => 4, '<=' => 4, '>=' => 4,
            '+' => 5, '-' => 5, '*' => 6, '/' => 6, '%' => 6,
        ];

        switch ($node[0]) {
            case Type::T_VARIABLE:
                // the variable of a module is written `namespace.$name`
                $dot = strpos($node[1], '.');
                $text = $dot === false ? '$' . $node[1] : substr($node[1], 0, $dot) . '.$' . substr($node[1], $dot + 1);
                break;

            case Type::T_KEYWORD:
                return $node[1];

            case Type::T_NULL:
                return 'null';

            case Type::T_SELF:
                return '&';

            case Type::T_INTERPOLATE:
                return '#{' . $this->expressionSource($node[1]) . '}';

            case Type::T_STRING:
                $text = '';

                foreach ($node[2] as $part) {
                    $text .= \is_string($part) ? $part : $this->expressionSource($part);
                }

                // (a string is written with double quotes, unless it has some)
                $quote = $node[1] === "'" && strpos($text, '"') === false ? '"' : $node[1];

                return $quote . $text . $quote;

            case Type::T_CALCULATION:
                if (isset($node['span'], $this->sourceTexts[$node['span'][2]])) {
                    // as it is written
                    return substr($this->sourceTexts[$node['span'][2]], $node['span'][0], $node['span'][1] - $node['span'][0]);
                }

                return $this->compileValue($node);

            case Type::T_FUNCTION_CALL:
                $arguments = [];

                foreach (\is_array($node[2]) ? $node[2] : [] as $argument) {
                    if (! \array_key_exists(1, $argument)) {
                        continue;
                    }

                    $arguments[] = (! empty($argument[0]) ? '$' . $argument[0][1] . ': ' : '')
                        . $this->expressionSource($argument[1])
                        . (! empty($argument[2]) ? '...' : '');
                }

                $text = (\is_string($node[1]) ? $node[1] : $this->compileValue($node[1])) . '(' . implode(', ', $arguments) . ')';
                break;

            case Type::T_EXPRESSION:
                list(, $operator, $left, $right) = $node;
                $isOperation = function ($operand) {
                    return ! $operand instanceof Number && $operand[0] === Type::T_EXPRESSION && empty($operand['paren']);
                };
                $isList = function ($operand) {
                    return ! $operand instanceof Number && $operand[0] === Type::T_LIST && \count($operand[2]) > 1
                        && (empty($operand['enclosing']) || $operand['enclosing'] !== 'bracket');
                };
                $leftText = $this->expressionSource($left, false, $forCalc);
                $rightText = $this->expressionSource($right, false, $forCalc);

                if (($isOperation($left) && $precedence[$left[1]] < $precedence[$operator]) || $isList($left)) {
                    $leftText = '(' . $leftText . ')';
                }

                if (
                    $isList($right) || ($isOperation($right) && $precedence[$right[1]] <= $precedence[$operator]
                    && ! ($right[1] === $operator && \in_array($operator, ['+', '*', 'and', 'or'], true)))
                ) {
                    $rightText = '(' . $rightText . ')';
                }

                $text = $leftText . ' ' . $operator . ' ' . $rightText;
                break;

            case Type::T_UNARY:
                if (! empty($node['parenNumber'])) {
                    $text = $this->expressionSource($node[2]);
                    break;
                }

                $operand = $this->expressionSource($node[2], false, $forCalc);

                if (
                    ! empty($node['parenOperand']) && ($node[2] instanceof Number || empty($node[2]['paren']))
                    && ! (isset($operand[0]) && $operand[0] === '(' && substr($operand, -1) === ')')
                ) {
                    // `not(a)`: the operand is written in parentheses
                    $operand = '(' . $operand . ')';
                }

                if ($forCalc && ($node[1] === '+' || $node[1] === '-')) {
                    // a calculation has no unary operation
                    $text = $node[1] === '+' ? $operand : '-1 * ' . $operand;
                    break;
                }

                $text = $node[1] . ($node[1] === 'not' ? ' ' : '') . $operand;
                break;

            case Type::T_LIST:
                $items = [];

                foreach ($node[2] as $item) {
                    $items[] = $this->expressionSource($item, false, $forCalc);
                }

                $text = implode($node[1] === ',' ? ', ' : ($node[1] === '/' ? ' / ' : ' '), $items);

                if (isset($node['enclosing'])) {
                    return $node['enclosing'] === 'bracket' ? '[' . $text . ']' : '(' . $text . ')';
                }

                return $text;

            case Type::T_MAP:
                $entries = [];

                foreach ($node[1] as $i => $key) {
                    $entries[] = $this->expressionSource($key) . ': ' . $this->expressionSource($node[2][$i]);
                }

                return '(' . implode(', ', $entries) . ')';

            default:
                return $this->compileValue($node);
        }

        return ! empty($node['paren']) && ! $withoutParens ? '(' . $text . ')' : $text;
    }

    /**
     * The name of a stylesheet, when it has one: the text given to the
     * compiler without a path has none
     *
     * @param int|null $sourceIndex
     *
     * @return string|null
     */
    private function sourceNameAt($sourceIndex)
    {
        return $sourceIndex !== null ? $this->sourceNames[$sourceIndex] ?? null : null;
    }

    /**
     * @param string|null $path
     *
     * @return string
     */
    private function getPrettyPath($path)
    {
        if ($path === null) {
            return '(unknown file)';
        }

        $root = $this->rootDirectory . '/';

        if (\DIRECTORY_SEPARATOR === '\\') {
            $root = str_replace('\\', '/', $root);
            $path = str_replace('\\', '/', $path);
        }

        if (strpos($path, '/../') !== false) {
            // `a/../b` is `b`
            $segments = [];

            foreach (explode('/', $path) as $segment) {
                if ($segment === '..' && $segments && end($segments) !== '..' && end($segments) !== '') {
                    array_pop($segments);
                } else {
                    $segments[] = $segment;
                }
            }

            $path = implode('/', $segments);
        }

        if (str_starts_with($path, $root)) {
            return substr($path, \strlen($root));
        }

        return $path;
    }

    /**
     * @param string $msg
     *
     * @return string
     */
    private function addLocationToMessage($msg)
    {
        $line   = $this->sourceLine;
        $column = $this->sourceColumn;

        $sourceName = $this->sourceNameAt($this->sourceIndex);
        $loc = $sourceName !== null
            ? $this->getPrettyPath($sourceName) . " on line $line, at column $column"
            : "line: $line, column: $column";

        $msg = "$msg: $loc";

        $callStackMsg = $this->callStackMessage();

        if ($callStackMsg) {
            $msg .= "\nCall Stack:\n" . $callStackMsg;
        }

        return $msg;
    }

    /**
     * Beautify call stack for output
     *
     * @param bool     $all
     * @param int|null $limit
     *
     * @return string
     */
    private function callStackMessage($all = false, $limit = null)
    {
        $callStackMsg = [];
        $ncall = 0;

        if ($this->callStack) {
            foreach (array_reverse($this->callStack) as $call) {
                if ($all || (isset($call['n']) && $call['n'])) {
                    $msg = '#' . $ncall++ . ' ' . $call['n'] . ' ';
                    $msg .= (isset($this->sourceNames[$call[Parser::SOURCE_INDEX]])
                          ? $this->getPrettyPath($this->sourceNames[$call[Parser::SOURCE_INDEX]])
                          : '(unknown file)');
                    $msg .= ' on line ' . $call[Parser::SOURCE_LINE];

                    $callStackMsg[] = $msg;

                    if (! \is_null($limit) && $ncall > $limit) {
                        break;
                    }
                }
            }
        }

        return implode("\n", $callStackMsg);
    }
}
