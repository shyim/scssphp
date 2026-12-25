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

use Shyim\ScssPhp\Block\AtRootBlock;
use Shyim\ScssPhp\Block\CallableBlock;
use Shyim\ScssPhp\Block\ContentBlock;
use Shyim\ScssPhp\Block\DirectiveBlock;
use Shyim\ScssPhp\Block\EachBlock;
use Shyim\ScssPhp\Block\ElseBlock;
use Shyim\ScssPhp\Block\ElseifBlock;
use Shyim\ScssPhp\Block\ForBlock;
use Shyim\ScssPhp\Block\IfBlock;
use Shyim\ScssPhp\Block\MediaBlock;
use Shyim\ScssPhp\Block\NestedPropertyBlock;
use Shyim\ScssPhp\Block\WhileBlock;
use Shyim\ScssPhp\Exception\ParserException;
use Shyim\ScssPhp\Logger\LoggerInterface;
use Shyim\ScssPhp\Logger\QuietLogger;
use Shyim\ScssPhp\Node\Number;

/**
 * Parser
 *
 * @author Leaf Corcoran <leafot@gmail.com>
 *
 * @internal
 *
 * @phpstan-import-type SelectorList from \Shyim\ScssPhp\Type
 */
final class Parser
{
    const SOURCE_INDEX  = -1;
    const SOURCE_LINE   = -2;
    const SOURCE_COLUMN = -3;

    /**
     * @var array<string, int>
     */
    private static $precedence = [
        '='   => 0,
        'or'  => 1,
        'and' => 2,
        '=='  => 3,
        '!='  => 3,
        '<='  => 4,
        '>='  => 4,
        '<'   => 4,
        '>'   => 4,
        '+'   => 5,
        '-'   => 5,
        '*'   => 6,
        '/'   => 6,
        '%'   => 6,
    ];

    /**
     * @var string
     */
    private static $commentPattern;
    /**
     * @var string
     */
    private static $operatorPattern;
    /**
     * @var string
     */
    private static $whitePattern;

    private const ASCII_NAME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-';

    /**
     * @var Cache|null
     */
    private $cache;

    private $sourceName;
    private $sourceIndex;
    /**
     * @var array<int, int>
     */
    private $sourcePositions;
    /**
     * The current offset in the buffer
     *
     * @var int
     */
    private $count;
    /**
     * @var Block|null
     */
    private $env;
    /**
     * @var bool
     */
    private $inParens;
    /**
     * @var bool
     */
    private $eatWhiteDefault;
    /**
     * @var bool
     */
    private $discardComments;

    /**
     * Whether `#{&}` is the value of the parent selector rather than the
     * parent selector itself (which is what it is in selectors).
     *
     * @var bool
     */
    private $interpolatedSelfIsValue = false;

    /**
     * The selectors of the last list which was parsed which are not on the
     * line of the previous one, by their position (null when there is none)
     *
     * @var array<int, true>|null
     */
    private $selectorLineBreaks;

    /**
     * What is wrong in the statement being parsed if nothing parses it: the
     * position and the message
     *
     * @var array{int, string}|null
     */
    private $softError;

    /**
     * Whether the arguments being parsed are the ones of `var()`, whose
     * fallback may be empty
     *
     * @var bool
     */
    private $inVarFunction = false;

    /**
     * Whether the expressions end before the operators `<` and `>` (in the
     * features of media queries).
     *
     * @var bool
     */
    private $untilComparison = false;
    private $allowVars;
    /**
     * @var string
     */
    private $buffer;
    private $patternModifiers;
    private $commentsSeen;

    private $cssOnly;

    /**
     * Whether a rule other than `@use`, `@forward` or a variable declaration
     * was met at the root of the stylesheet
     *
     * @var bool
     */
    private $hasRootRules = false;

    /**
     * The functions which are calculations: true for the ones which are also
     * Sass functions, called when their arguments are not the ones of a
     * calculation.
     */
    private const CALCULATION_FUNCTIONS = [
        'calc' => false, 'clamp' => false, 'min' => true, 'max' => true, 'round' => true, 'abs' => true,
        'hypot' => false, 'sin' => false, 'cos' => false, 'tan' => false, 'asin' => false, 'acos' => false,
        'atan' => false, 'sqrt' => false, 'exp' => false, 'sign' => false, 'mod' => false, 'rem' => false,
        'atan2' => false, 'pow' => false, 'log' => false, 'calc-size' => false,
    ];

    /**
     * The reason why the content of a calculation could not be parsed, if known
     *
     * @var string|null
     */
    private $calculationError;

    /**
     * Greater than zero where calculations are kept as they are written
     *
     * @var int
     */
    private $rawCalculations = 0;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Constructor
     *
     * @api
     *
     * @param string|null          $sourceName
     * @param int                  $sourceIndex
     * @param Cache|null           $cache
     * @param bool                 $cssOnly
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        $sourceName,
        $sourceIndex = 0,
        ?Cache $cache = null,
        $cssOnly = false,
        ?LoggerInterface $logger = null,
        private readonly SassVersion $sassVersion = SassVersion::V1
    ) {
        $this->sourceName       = $sourceName ?: '(stdin)';
        $this->sourceIndex      = $sourceIndex;
        $this->patternModifiers = 'Aisu';
        $this->commentsSeen     = [];
        $this->allowVars        = true;
        $this->cssOnly          = $cssOnly;
        $this->logger = $logger ?: new QuietLogger();

        if (empty(static::$operatorPattern)) {
            static::$operatorPattern = '([*\/%+-]|[!=]\=|\>\=?|\<\=?|and|or)';

            $commentSingle      = '\/\/';
            $commentMultiLeft   = '\/\*';
            $commentMultiRight  = '\*\/';

            static::$commentPattern = $commentMultiLeft . '.*?' . $commentMultiRight;
            static::$whitePattern = '/' . $commentSingle . '[^\n]*\s*|(' . static::$commentPattern . ')\s*|\s+/AisuS';
        }

        $this->cache = $cache;
    }

    /**
     * Get source file name
     *
     * @api
     *
     * @return string
     */
    public function getSourceName()
    {
        return $this->sourceName;
    }

    /**
     * Notes what is wrong at a position of the stylesheet. The rule being
     * parsed may still be something else: this is the error of the statement
     * when nothing else parses it, the one found the furthest being kept.
     *
     * @param string $message
     * @param int    $position
     *
     * @return void
     */
    private function noteError($message, $position)
    {
        if ($this->softError === null || $position > $this->softError[0]) {
            $this->softError = [$position, $message];
        }
    }

    /**
     * An error where the parser is, unless something wrong was noted there or
     * further: that one then
     *
     * @param string $message
     *
     * @return ParserException
     */
    private function notedOr($message)
    {
        $noted = $this->softError;

        if ($noted !== null && $noted[0] >= $this->count) {
            $this->seek($noted[0]);

            return $this->parseError($noted[1]);
        }

        return $this->parseError($message);
    }

    /**
     * The error of the arguments of a calculation which are not ones: what is
     * wrong with them as expressions, which is what Dart Sass parses them as
     *
     * @param int $start where the arguments start
     *
     * @return ParserException
     */
    private function calculationSyntaxError($start)
    {
        $softError = $this->softError;
        $this->softError = null;
        $this->seek($start);
        $args = [];

        try {
            $parsed = $this->argValues($args);
        } catch (ParserException $e) {
            $this->softError = $softError;

            return $e;
        }

        $noted = $this->softError;
        $this->softError = $softError;

        if ($noted !== null) {
            $this->seek($noted[0]);

            return $this->parseError($noted[1]);
        }

        foreach ($parsed ? $args : [] as $argument) {
            if (! empty($argument[2])) {
                $this->seek($start);

                return $this->parseError("Rest arguments can't be used with calculations.");
            }
        }

        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
            return $this->parseError('expected ")".');
        }

        $this->seek($start);

        return $this->parseError("This expression can't be used in a calculation.");
    }

    /**
     * The error of a statement nothing parses and nothing was noted about:
     * as in Dart Sass, it is read as a style rule, which has a selector and
     * a block.
     *
     * @return ParserException
     */
    private function statementError()
    {
        $start = $this->count;
        $c = isset($this->buffer[$start]) ? $this->buffer[$start] : '';

        if ($this->cssOnly && $c === '/' && substr($this->buffer, $start, 2) === '//') {
            return $this->parseError("Silent comments aren't allowed in plain CSS.");
        }

        if (preg_match('/\G@import(?![a-zA-Z0-9_-])\s*["\']/i', $this->buffer, $m, 0, $start)) {
            // what follows the URL and its conditions is not one of them
            return $this->parseError('expected ";".');
        }

        if (($c === ')' || $c === '}') && $start >= 2 && substr($this->buffer, $start - 2, 2) === '#{') {
            // an interpolation without an expression
            return $this->parseError('Expected expression.');
        }

        if ($c === '' || $c === '@' || $c === '$' || $c === '}' || $this->cssOnly) {
            return $this->parseError();
        }

        // where the selector ends, its interpolations being skipped
        $length = \strlen($this->buffer);

        for ($stop = $start; $stop < $length; $stop++) {
            $char = $this->buffer[$stop];

            if ($char === ';' || $char === '{' || $char === '}') {
                break;
            }

            if ($char === '\\') {
                $stop++;
            } elseif ($char === '#' && isset($this->buffer[$stop + 1]) && $this->buffer[$stop + 1] === '{') {
                $inside = $stop + 2 + strspn($this->buffer, " \t\n\r\f", $stop + 2);

                if (isset($this->buffer[$inside]) && ($this->buffer[$inside] === '}' || $this->buffer[$inside] === ')')) {
                    // an interpolation without an expression
                    $this->seek($stop);

                    return $this->parseError('Expected expression.');
                }

                $depth = 0;

                for ($stop++; $stop < $length; $stop++) {
                    if ($this->buffer[$stop] === '{') {
                        $depth++;
                    } elseif ($this->buffer[$stop] === '}' && --$depth === 0) {
                        break;
                    }
                }
            }
        }

        if (isset($this->buffer[$stop]) && $this->buffer[$stop] === '{') {
            // the selector is not one: where it stops being one
            $selectors = [];
            $this->selectors($selectors);
            $this->whitespace();

            if ($this->count >= $stop) {
                $this->seek($start);

                return $this->parseError();
            }

            // a bracket which another one closes: `[a)`
            $open = [];

            for ($i = $start; $i < $stop; $i++) {
                $char = $this->buffer[$i];

                if ($char === '[' || $char === '(') {
                    $open[] = $char;
                } elseif ($char === ']' || $char === ')') {
                    $last = array_pop($open);

                    if ($last === '[' && $char === ')') {
                        $this->seek($i);

                        return $this->parseError('expected "]".');
                    }
                } elseif ($char === '"' || $char === "'") {
                    // (the strings are skipped)
                    for ($i++; $i < $stop && $this->buffer[$i] !== $char; $i++) {
                        if ($this->buffer[$i] === '\\') {
                            $i++;
                        }
                    }
                }
            }

            return $this->parseError('expected selector.');
        }

        $this->seek($stop);

        return $this->parseError('expected "{".');
    }

    /**
     * Creates a parser error
     *
     * @api
     *
     * @param string $msg
     *
     * @return ParserException
     */
    public function parseError($msg = 'parse error')
    {
        list($line, $column) = $this->getSourcePosition($this->count);

        $loc = empty($this->sourceName)
             ? "line: $line, column: $column"
             : "$this->sourceName on line $line, at column $column";

        if ($this->peek('(.*?)(\n|$)', $m, $this->count)) {
            $e = new ParserException("$msg: failed at `$m[1]` $loc");
            $e->setSourcePosition([$this->sourceName, $line, $column]);

            return $e;
        }

        $e = new ParserException("$msg: $loc");
        $e->setSourcePosition([$this->sourceName, $line, $column]);

        return $e;
    }

    /**
     * Whether a warning was logged while parsing
     *
     * @var bool
     */
    private $hasWarned = false;

    /**
     * The warnings about the stylesheet being parsed, for the compiler to log
     * with the stack trace of where the stylesheet is loaded: the message,
     * where the part it is about starts and ends, and the deprecation.
     *
     * @var list<array<mixed>>
     */
    public $parseWarnings = [];

    /**
     * Where the URLs of the stylesheets an `@import` rule loads are written
     *
     * @var list<array{int, int}>
     */
    private $dynamicImportSpans = [];

    /**
     * Where the arguments of the call being parsed are written: the start of
     * the argument, the start and the end of its value
     *
     * @var list<array{int, int, int}>
     */
    private $argumentSpans = [];

    /**
     * Whether the warnings are kept in $parseWarnings instead of being logged
     *
     * @var bool
     */
    private $keepsWarnings = false;

    /**
     * Parser buffer
     *
     * @api
     *
     * @param string $buffer
     *
     * @return Block
     */
    public function parse($buffer)
    {
        $cacheKey = null;
        if ($this->cache) {
            $cacheKey = $this->cache->key($this->sourceName, $this->sourceIndex, $this->cssOnly, $buffer, $this->sassVersion);
            $v = $this->cache->getTree($cacheKey);

            if (! \is_null($v)) {
                $this->parseWarnings = $v->parseWarnings ?? [];

                return $v;
            }
        }

        // strip BOM (byte order marker)
        if (substr($buffer, 0, 3) === "\xef\xbb\xbf") {
            $buffer = substr($buffer, 3);
        }

        $this->buffer          = rtrim($buffer, "\x00..\x1f");

        if (strpos($this->buffer, '\\') !== false && ! $this->cssOnly) {
            // `@u\73 e` is `@use`: the names of the rules of Sass may be written with escapes
            $this->buffer = (string) preg_replace_callback(
                '/@((?:[a-zA-Z]|\\\\[0-9a-fA-F]{1,6}[ \\t]?)+)(?![a-zA-Z0-9_\\\\-])/',
                function ($match) {
                    if (strpos($match[1], '\\') === false) {
                        return $match[0];
                    }

                    $name = preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})[ \\t]?/', function ($escape) {
                        $code = (int) hexdec($escape[1]);

                        return $code < 0x80 ? \chr($code) : $escape[0];
                    }, $match[1]);

                    static $rules = [
                        'use', 'forward', 'import', 'if', 'else', 'each', 'for', 'while', 'mixin', 'include',
                        'function', 'return', 'content', 'extend', 'warn', 'error', 'debug', 'at-root',
                    ];

                    if (! \in_array($name, $rules, true)) {
                        return $match[0];
                    }

                    // (of the same length: the positions in the stylesheet are the same)
                    return str_pad('@' . $name, \strlen($match[0]));
                },
                $this->buffer
            );
        }
        $this->count           = 0;
        $this->hasWarned       = false;
        $this->parseWarnings   = [];
        $this->keepsWarnings   = true;
        $this->env             = null;
        $this->inParens        = false;
        $this->eatWhiteDefault = true;

        $this->extractLineNumbers($buffer);

        if (!preg_match('//u', $buffer)) {
            $message = $this->sourceName ? 'Invalid UTF-8 file: ' . $this->sourceName : 'Invalid UTF-8 file';
            throw new ParserException($message);
        }

        $this->pushBlock(null); // root block
        $this->whitespace();
        $this->pushBlock(null);
        $this->popBlock();
        $this->hasRootRules = false;

        $this->softError = null;
        $statementStart = $this->count;

        while ($this->parseChunk()) {
            $this->softError = null;
            $statementStart = $this->count;
        }

        if ($this->count !== \strlen($this->buffer)) {
            // (where the statement which is not one starts)
            $this->seek($statementStart);

            if (preg_match('/\G@else(?![a-zA-Z0-9_-])\s*/', $this->buffer, $m, 0, $this->count) && ! $this->cssOnly) {
                $previous = $this->env !== null && $this->env->children ? end($this->env->children) : null;

                if (\is_array($previous) && $previous[0] === Type::T_IF) {
                    // the clause of the `@if` rule before it: its block is expected
                    $this->count += \strlen($m[0]);

                    throw $this->parseError('expected "{".');
                }

                throw $this->parseError('This at-rule is not allowed here.');
            }

            if ($this->softError !== null) {
                $c = $this->buffer[$this->count];
                $end = $this->count + strcspn($this->buffer, ';{}', $this->count);

                if (
                    $c === '@' || $c === '$' || (isset($this->buffer[$end]) && $this->buffer[$end] === '{')
                    || strpos(substr($this->buffer, $this->count, $end - $this->count), ':') !== false
                ) {
                    // what was wrong in the statement, where it was found
                    $noted = $this->softError;
                    $this->seek($noted[0]);

                    throw $this->parseError($noted[1]);
                }

                // (not a declaration: what was noted is about something it is not)
            }

            throw $this->statementError();
        }

        if (! empty($this->env->parent)) {
            throw $this->parseError('expected end of rule.');
        }

        assert($this->env !== null);

        $this->env->parseWarnings = $this->parseWarnings ?: null;

        // A stylesheet the parser logged a warning about is parsed each time: the
        // warning is a part of what compiling it gives. The warnings the compiler
        // logs are kept with the tree.
        if ($this->cache && $cacheKey !== null && ! $this->hasWarned) {
            $this->cache->setTree($cacheKey, $this->env);
        }

        return $this->env;
    }

    /**
     * Parse a value or value list
     *
     * @api
     *
     * @param string $buffer
     * @param mixed  $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    public function parseValue($buffer, &$out)
    {
        $this->count           = 0;
        $this->env             = null;
        $this->inParens        = false;
        $this->eatWhiteDefault = true;
        $this->buffer          = (string) $buffer;

        $this->extractLineNumbers($this->buffer);

        return $this->valueList($out) && $this->count === \strlen($this->buffer);
    }

    /**
     * Parse a selector or selector list
     *
     * @api
     *
     * @param string $buffer
     * @param array<mixed>  $out
     * @param bool   $shouldValidate
     * @param array<int, true>|null $lineBreaks the selectors which are not on the line of the previous one
     *
     * @return bool
     */
    public function parseSelector($buffer, &$out, $shouldValidate = true, &$lineBreaks = null)
    {
        $this->count           = 0;
        $this->env             = null;
        $this->inParens        = false;
        $this->eatWhiteDefault = true;
        $this->buffer          = (string) $buffer;

        $this->extractLineNumbers($this->buffer);

        // discard space/comments at the start
        $this->discardComments = true;
        $this->whitespace();
        $this->discardComments = false;

        $selector = $this->selectors($out);
        $lineBreaks = $selector ? $this->selectorLineBreaks : null;

        if ($shouldValidate && $this->count !== \strlen($buffer)) {
            throw $this->parseError('expected selector.');
        }

        return $selector;
    }

    /**
     * Parse a media Query
     *
     * @api
     *
     * @param string $buffer
     * @param array<mixed>  $out
     *
     * @return bool
     */
    public function parseMediaQueryList($buffer, &$out)
    {
        $this->count           = 0;
        $this->env             = null;
        $this->inParens        = false;
        $this->eatWhiteDefault = true;
        $this->buffer          = (string) $buffer;
        $this->discardComments = true;

        $this->extractLineNumbers($this->buffer);

        $this->whitespace();

        $isMediaQuery = $this->mediaQueryList($out);

        return $isMediaQuery;
    }

    /**
     * Parse a single chunk off the head of the buffer and append it to the
     * current parse environment.
     *
     * Returns false when the buffer is empty, or when there is an error.
     *
     * This function is called repeatedly until the entire document is
     * parsed.
     *
     * This parser is most similar to a recursive descent parser. Single
     * functions represent discrete grammatical rules for the language, and
     * they are able to capture the text that represents those rules.
     *
     * Consider the function Compiler::keyword(). (All parse functions are
     * structured the same.)
     *
     * The function takes a single reference argument. When calling the
     * function it will attempt to match a keyword on the head of the buffer.
     * If it is successful, it will place the keyword in the referenced
     * argument, advance the position in the buffer, and return true. If it
     * fails then it won't advance the buffer and it will return false.
     *
     * All of these parse functions are powered by Compiler::match(), which behaves
     * the same way, but takes a literal regular expression. Sometimes it is
     * more convenient to use match instead of creating a new function.
     *
     * Because of the format of the functions, to parse an entire string of
     * grammatical rules, you can chain them together using &&.
     *
     * But, if some of the rules in the chain succeed before one fails, then
     * the buffer position will be left at an invalid state. In order to
     * avoid this, Compiler::seek() is used to remember and set buffer positions.
     *
     * Before parsing a chain, use $s = $this->count to remember the current
     * position into $s. Then if a chain fails, use $this->seek($s) to
     * go back where we started.
     *
     * @return bool
     */
    private function parseChunk()
    {
        $this->inStatement = true;

        try {
            return $this->parseStatement();
        } finally {
            $this->inStatement = false;
        }
    }

    /**
     * Parse a single statement
     *
     * @return bool
     */
    private function parseStatement()
    {
        $s = $this->count;

        // the directives
        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '@') {
            if (! isset($this->buffer[$this->count + 1]) || ctype_space($this->buffer[$this->count + 1])) {
                // the name follows right away
                $this->count++;

                throw $this->parseError('Expected identifier.');
            }

            // Peek the ASCII @-rule name once (when unescaped) so we jump
            // directly to the matching rule instead of probing ~20 rules + regexes.
            $atName = null;
            $atNameLen = strspn($this->buffer, self::ASCII_NAME_CHARS, $s + 1);

            if ($atNameLen > 0) {
                $afterAtName = $this->buffer[$s + 1 + $atNameLen] ?? '';

                if ($afterAtName !== '\\' && $afterAtName < "\x80") {
                    $atName = strtolower(substr($this->buffer, $s + 1, $atNameLen));
                }
            }

            if (($atName === null || $atName === 'at-root') && $this->atRule('@at-root', 8)) {
                $this->selectors($selector);
                $this->map($with);

                if ($this->matchChar('(') && $this->interpolation($with)) {
                    $this->matchChar(')');
                }

                if ($this->matchChar('{', false)) {
                    ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                    $atRoot = new AtRootBlock();
                    $this->registerPushedBlock($atRoot, $s);
                    $atRoot->selector = $selector;
                    $atRoot->with     = $with;

                    return true;
                }
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'media') &&
                $this->atRule('@media', 6, false) &&
                preg_match('/\\G(?:\\s|\\/[\\/*]|[(#])/', $this->buffer, $m, 0, $this->count)
            ) {
                $this->mediaQueryText($mediaQueryText);

                if (! $this->matchChar('{', false)) {
                    throw $this->parseError('expected "{".');
                }

                $media = new MediaBlock();
                $this->registerPushedBlock($media, $s);
                $media->queryText = $mediaQueryText;

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'mixin') &&
                preg_match('/\\G@mixin\\s+[a-zA-Z0-9_-]+(?=\\.)/', $this->buffer, $m, 0, $this->count)
            ) {
                // a mixin cannot be declared in another module
                $this->count += \strlen($m[0]);

                throw $this->parseError('expected "{".');
            }

            if (
                ($atName === null || $atName === 'mixin' || $atName === 'include') &&
                ! $this->cssOnly &&
                preg_match('/\G@(?:mixin|include)\s+--/', $this->buffer, $m, 0, $s)
            ) {
                $this->count = $s + \strlen($m[0]) - 2;

                throw $this->parseError(
                    'Sass @mixin names beginning with -- are forbidden for forward-compatibility with plain CSS '
                    . "mixins.\n\nFor details, see https://sass-lang.com/d/css-function-mixin"
                );
            }

            if (
                ($atName === null || $atName === 'mixin') &&
                $this->atRule('@mixin', 6) &&
                $this->keyword($mixinName)
            ) {
                $this->argumentDef($args);

                if ($this->matchChar('{', false)) {
                    ! $this->cssOnly || $this->assertPlainCssValid(false, $s);
                    $this->assertAtRuleAllowedHere('mixin', $s);

                    $mixin = new CallableBlock(Type::T_MIXIN);
                    $this->registerPushedBlock($mixin, $s);
                    $mixin->name = $mixinName;
                    $mixin->args = $args;

                    return true;
                }
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'include') &&
                $this->atRule('@include', 8) &&
                ($this->mixinName($mixinName) || ($this->cssOnly ? false : $this->expectChar(null)))
            ) {
                $argValues = null;
                $argUsing = null;
                $hasBlock = false;

                if ($this->matchChar('(')) {
                    $values = [];

                    if ($this->argValues($values)) {
                        $argValues = $values;
                    }

                    if (! $this->matchChar(')')) {
                        throw $this->notedOr('expected ")".');
                    }
                }

                if (
                    preg_match('/\\Gusing(?![a-zA-Z0-9_-])/i', $this->buffer, $m, 0, $this->count)
                    && $this->literal('using', 5)
                ) {
                    // the arguments of the content block, which is required
                    $isArgumentList = isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(';

                    if (! $this->argumentDef($argUsing)) {
                        throw $this->parseError($isArgumentList ? 'Expected expression.' : 'expected "(".');
                    }

                    if (! $this->matchChar('{')) {
                        throw $this->parseError('expected "{".');
                    }

                    $hasBlock = true;
                } elseif ($this->matchChar('{')) {
                    $hasBlock = true;
                } elseif (! $this->end()) {
                    throw $this->parseError('expected ";".');
                }

                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $child = [
                    Type::T_INCLUDE,
                    $mixinName,
                    isset($argValues) ? $argValues : null,
                    null,
                    isset($argUsing) ? $argUsing : null
                ];

                if (! empty($hasBlock)) {
                    $include = new ContentBlock();
                    $this->registerPushedBlock($include, $s);
                    $include->child = $child;
                } else {
                    $this->append($child, $s);
                }

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'use') &&
                $this->atRule('@use', 4) &&
                ($this->string($url) || $this->moduleUrlExpected())
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $namespace = null;

                $this->assertModuleRuleAllowed('@use');

                if ($this->literal('as', 2)) {
                    if ($this->matchChar('*')) {
                        $namespace = '*';
                    } elseif ($this->lookingAtPlainIdentifier() && $this->keyword($asName)) {
                        $namespace = $asName;
                    } else {
                        throw $this->parseError('Expected identifier.');
                    }
                }

                $configuration = [];
                $this->moduleConfiguration($configuration, false);

                if (! $this->end()) {
                    throw $this->parseError('expected ";".');
                }

                $this->append([Type::T_USE, $url, $namespace, $configuration], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'forward') &&
                $this->atRule('@forward', 8) &&
                ($this->string($url) || $this->moduleUrlExpected())
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $this->assertModuleRuleAllowed('@forward');

                $prefix = null;
                $show = null;
                $hide = null;

                if ($this->literal('as', 2)) {
                    if (! $this->lookingAtPlainIdentifier() || ! $this->keyword($prefix, false)) {
                        throw $this->parseError('Expected identifier.');
                    }

                    if (! $this->matchChar('*')) {
                        throw $this->parseError('expected "*".');
                    }
                }

                if ($this->literal('show', 4)) {
                    $show = $this->moduleMemberList();
                } elseif ($this->literal('hide', 4)) {
                    $hide = $this->moduleMemberList();
                }

                $configuration = [];
                $this->moduleConfiguration($configuration, true);

                if (! $this->end()) {
                    throw $this->parseError('expected ";".');
                }

                $this->append([Type::T_FORWARD, $url, $prefix, $show, $hide, $configuration], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'scssphp-import-once') &&
                $this->atRule('@scssphp-import-once', 20) &&
                $this->valueList($importPath) &&
                $this->end()
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                list($line, $column) = $this->getSourcePosition($s);
                $file = $this->sourceName;
                $this->hasWarned = true;
                $this->logger->warn("The \"@scssphp-import-once\" directive is deprecated and will be removed in ScssPhp 2.0, in \"$file\", line $line, column $column.", true);

                $this->append([Type::T_SCSSPHP_IMPORT_ONCE, $importPath], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'import') &&
                $this->atRule('@import', 7) &&
                $this->importArguments($importPath) &&
                $this->end()
            ) {
                if ($this->cssOnly) {
                    $this->assertPlainCssValid([Type::T_IMPORT, $importPath], $s);
                    $this->append([Type::T_COMMENT, $this->plainCssImport($s)]);
                    return true;
                }

                if ($this->isDynamicImport($importPath)) {
                    $this->assertAtRuleAllowedHere('import', $s);
                }

                foreach ($this->dynamicImportSpans as list($urlStart, $urlEnd)) {
                    $this->warnAt(
                        "Sass @import rules are deprecated and will be removed in Dart Sass 3.0.0.\n\n"
                        . 'More info and automated migrator: https://sass-lang.com/d/import',
                        $urlStart,
                        $urlEnd,
                        'import'
                    );
                }

                $this->append([Type::T_IMPORT, $importPath], $s);

                return true;
            }

            $this->count = $s;

            // the path of an import may be an expression, which is specific to this implementation
            if (
                ($atName === null || $atName === 'import') &&
                $this->atRule('@import', 7) &&
                ! preg_match('/\G(?:["\']|url\()/i', $this->buffer, $m, 0, $this->count) &&
                $this->valueList($importPath) &&
                $importPath[0] !== Type::T_FUNCTION_CALL &&
                $this->end()
            ) {
                if ($this->cssOnly) {
                    $this->assertPlainCssValid([Type::T_IMPORT, $importPath], $s);
                    $this->append([Type::T_COMMENT, $this->plainCssImport($s)]);
                    return true;
                }

                $this->append([Type::T_IMPORT, $importPath], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'extend') &&
                $this->atRule('@extend', 7) &&
                ($this->selectors($selectors) || ($this->cssOnly ? false : $this->expectChar(null, 'expected selector.'))) &&
                $this->end()
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                // check for '!flag'
                $optional = $this->stripOptionalFlag($selectors);
                $this->append([Type::T_EXTEND, $selectors, $optional], $s);

                return true;
            }

            $this->count = $s;

            if ($atName === null || $atName === 'function') {
                // `@function --name()` is the rule of CSS, kept as it is written
                $isCssFunction = preg_match('/\G@function\s+--/i', $this->buffer, $m, 0, $s) === 1;
                $isSassFunction = ! $isCssFunction && $this->atRule('@function', 9);
                $nameStart = $this->count;

                if (
                    $isSassFunction &&
                    $this->keyword($fnName) &&
                    $this->expectChar('(') &&
                    $this->argumentDef($args) &&
                    $this->matchChar('{', false)
                ) {
                    ! $this->cssOnly || $this->assertPlainCssValid(false, $s);
                    $this->assertAtRuleAllowedHere('function', $s);

                    $lowerName = strtolower($fnName);

                    if ($lowerName === 'type') {
                        $this->count = $nameStart;

                        throw $this->parseError('This name is reserved for the plain-CSS function.');
                    }

                    if (
                        \in_array($fnName, ['expression', 'url', 'and', 'or', 'not'], true)
                        || preg_replace('/^-[^-]+-/', '', $fnName) === 'element'
                    ) {
                        // these names are the ones of special CSS functions
                        $this->count = $s;

                        throw $this->parseError('Invalid function name.');
                    }

                    if (
                        $lowerName === 'expression' || $lowerName === 'url'
                        || preg_replace('/^-[^-]+-/', '', $lowerName) === 'element'
                    ) {
                        if ($this->sassVersion === SassVersion::V2) {
                            $this->seek($nameStart);
                            throw $this->parseError('Invalid function name.');
                        }

                        $this->warnAt(
                            "Custom functions with this name are deprecated and will be removed in a future\n"
                            . "release. Please choose a different name.\n"
                            . 'More info: https://sass-lang.com/d/function-name',
                            $nameStart,
                            $nameStart + \strlen($fnName),
                            'function-name'
                        );
                    }

                    $func = new CallableBlock(Type::T_FUNCTION);
                    $this->registerPushedBlock($func, $s);
                    $func->name = $fnName;
                    $func->args = $args;

                    return true;
                }

                $this->count = $s;
            }

            if (
                ($atName === null || $atName === 'return') &&
                $this->atRule('@return', 7) &&
                $this->valueList($retVal) &&
                $this->end()
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $this->append([Type::T_RETURN, isset($retVal) ? $retVal : [Type::T_NULL]], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'each') &&
                $this->atRule('@each', 5) &&
                $this->genericList($varNames, 'variable', ',', false) &&
                $this->literal('in', 2)
            ) {
                $listStart = $this->count;

                if ($this->valueList($list) && $this->matchChar('{', false)) {
                    ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                    $each = new EachBlock();
                    $this->registerPushedBlock($each, $s);

                    foreach ($varNames[2] as $varName) {
                        $each->vars[] = $varName[1];
                    }

                    $each->list = $list;
                    $each->listSpan = [$listStart, $this->endOfToken($listStart) - 1, $this->sourceIndex];
                    $each->listSpan[1] = $listStart
                        + \strlen(rtrim(substr($this->buffer, $listStart, $each->listSpan[1] - $listStart)));

                    return true;
                }
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'while') &&
                $this->atRule('@while', 6) &&
                $this->expression($cond) &&
                $this->matchChar('{', false)
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                while (
                    $cond[0] === Type::T_LIST &&
                    ! empty($cond['enclosing']) &&
                    $cond['enclosing'] === 'parent' &&
                    \count($cond[2]) == 1
                ) {
                    $cond = reset($cond[2]);
                }

                $while = new WhileBlock();
                $this->registerPushedBlock($while, $s);
                $while->cond = $cond;

                return true;
            }

            $this->count = $s;

            $forUntil = false;

            if (
                ($atName === null || $atName === 'for') &&
                $this->atRule('@for', 4) &&
                $this->variable($varName) &&
                $this->literal('from', 4) &&
                $this->sassExpression($start, false, false, false, true) &&
                ($this->literal('through', 7) ||
                    ($forUntil = $this->literal('to', 2))) &&
                $this->expression($end) &&
                $this->matchChar('{', false)
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $for = new ForBlock();
                $this->registerPushedBlock($for, $s);
                $for->var   = $varName[1];
                $for->start = $start;
                $for->end   = $end;
                $for->until = $forUntil;

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'if') &&
                $this->atRule('@if', 3) &&
                $this->functionCallArgumentsList($cond, false, '{', false)
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $if = new IfBlock();
                $this->registerPushedBlock($if, $s);

                while (
                    $cond[0] === Type::T_LIST &&
                    ! empty($cond['enclosing']) &&
                    $cond['enclosing'] === 'parent' &&
                    \count($cond[2]) == 1
                ) {
                    $cond = reset($cond[2]);
                }

                $if->cond  = $cond;
                $if->cases = [];

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'debug') &&
                $this->atRule('@debug', 6) &&
                $this->functionCallArgumentsList($value, false)
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $this->append([Type::T_DEBUG, $value], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'warn') &&
                $this->atRule('@warn', 5) &&
                $this->functionCallArgumentsList($value, false)
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $this->append([Type::T_WARN, $value], $s);

                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'error') &&
                $this->atRule('@error', 6) &&
                $this->functionCallArgumentsList($value, false)
            ) {
                ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

                $this->append([Type::T_ERROR, $value], $s);

                return true;
            }

            $this->count = $s;

            if (($atName === null || $atName === 'content') && $this->atRule('@content', 8)) {
                $ended = $this->end();

                if (! $ended && $this->matchChar('(')) {
                    $this->argValues($argContent);
                    $ended = $this->matchChar(')') && $this->end();
                }

                if ($ended) {
                    ! $this->cssOnly || $this->assertPlainCssValid(false, $s);
                    $this->append([Type::T_MIXIN_CONTENT, $argContent ?? null], $s);

                    return true;
                }
            }

            $this->count = $s;

            if ($atName === null || $atName === 'else' || ($atName === 'elseif' && $this->sassVersion === SassVersion::V1)) {
                $last = $this->last();

                if (
                    isset($last) && $last[0] === Type::T_COMMENT && isset($this->buffer[$this->count + 4])
                    && substr($this->buffer, $this->count, 5) === '@else'
                ) {
                    // the comments between `}` and `@else` are not kept
                    /** @var Block $env */
                    $env = $this->env;

                    for ($i = \count($env->children) - 1; $i >= 0; $i--) {
                        if ($env->children[$i][0] !== Type::T_COMMENT) {
                            break;
                        }
                    }

                    if ($i >= 0 && $env->children[$i][0] === Type::T_IF) {
                        array_splice($env->children, $i + 1);
                        $last = $this->last();
                    }
                }

                if (isset($last) && $last[0] === Type::T_IF) {
                    /** @var IfBlock $if */
                    list(, $if) = $last;

                    $isElseif = false;

                    if (
                        $this->atRule('@else', 5)
                        || ($this->sassVersion === SassVersion::V1 && ($isElseif = substr($this->buffer, $this->count, 7) === '@elseif' && $this->literal('@else', 5)))
                    ) {
                        if ($isElseif) {
                            $this->warnAt(
                                "@elseif is deprecated and will not be supported in future Sass versions.\n\n"
                                . 'Recommendation: @else if',
                                $s,
                                $s + 7,
                                'elseif'
                            );
                        }

                        if ($this->matchChar('{', false)) {
                            $else = new ElseBlock();
                        } elseif (
                            $this->literal('if', 2) &&
                            $this->functionCallArgumentsList($cond, false, '{', false)
                        ) {
                            $else = new ElseifBlock();
                            $else->cond = $cond;
                        }

                        if (isset($else)) {
                            $this->registerPushedBlock($else, $s);
                            $if->cases[] = $else;

                            return true;
                        }
                    }

                    $this->count = $s;
                }
            }

            // only retain the first @charset directive encountered
            if (
                ($atName === null || $atName === 'charset') &&
                $this->atRule('@charset', 8) &&
                $this->valueList($charset) &&
                $this->end()
            ) {
                return true;
            }

            $this->count = $s;

            if (
                ($atName === null || $atName === 'supports') &&
                $this->atRule('@supports', 9, false) &&
                ! preg_match('/\\G(?:[a-zA-Z0-9_\\\\-]|[^\\x00-\\x7f])/', $this->buffer, $m, 0, $this->count)
            ) {
                $discardComments = $this->discardComments;
                $this->discardComments = true;

                try {
                    $this->whitespace();
                    $parts = [];
                    $this->serializeSupportsCondition($this->supportsCondition(), $parts);
                    $this->whitespace();
                } finally {
                    $this->discardComments = $discardComments;
                }

                if (! $this->matchChar('{', false)) {
                    throw $this->parseError('expected "{".');
                }

                $directive = new DirectiveBlock();
                $this->registerPushedBlock($directive, $s);
                $directive->name  = 'supports';
                $directive->value = [Type::T_STRING, '', $parts];

                return true;
            }

            $this->count = $s;

            // doesn't match built in directive, do generic one
            if (
                $this->matchChar('@', false) &&
                $this->mixedKeyword($dirName) &&
                $this->directiveValue($dirValue, '{', $dirName === ['-moz-document'])
            ) {
                if ($dirName === ['-moz-document'] && isset($dirValue) && $dirValue[0] === Type::T_STRING) {
                    // the comments after the functions are not part of the value
                    $parts = $dirValue[2];

                    while (
                        $parts && \is_string($last = end($parts))
                        && (trim($last) === '' || (strpos($last, '/*') === 0 && substr($last, -2) === '*/'))
                    ) {
                        array_pop($parts);
                    }

                    if ($parts && \is_string($last = end($parts))) {
                        $parts[\count($parts) - 1] = rtrim($last);
                    }

                    $dirValue[2] = $parts;
                }

                if (\count($dirName) === 1 && \is_string(reset($dirName))) {
                    $dirName = reset($dirName);
                } else {
                    $dirName = [Type::T_STRING, '', $dirName];
                }

                if ($dirName === 'at-root' && ! $this->cssOnly) {
                    $this->seek($s);

                    throw $this->parseError('expected selector.');
                }

                if (
                    \is_string($dirName) && ! $this->cssOnly && \in_array($dirName, [
                        'mixin', 'include', 'function', 'return', 'each', 'while', 'for', 'if', 'else',
                        'debug', 'warn', 'error', 'content', 'extend', 'use', 'forward',
                    ], true)
                    && ! ($dirName === 'function' && preg_match('/\G@function\s+--/', $this->buffer, $m, 0, $s))
                ) {
                    // a rule of Sass which was not parsed as such
                    if ($this->softError !== null && $this->softError[0] > $s && $dirName !== 'else') {
                        // what was wrong with it
                        $noted = $this->softError;
                        $this->seek($noted[0]);

                        throw $this->parseError($noted[1]);
                    }

                    $this->seek($s);

                    throw $this->parseError(
                        $dirName === 'else' ? 'This at-rule is not allowed here.' : 'Invalid CSS after "@' . $dirName . '".'
                    );
                }

                if ($dirName === 'media') {
                    $directive = new MediaBlock();
                } else {
                    $directive = new DirectiveBlock();
                    $directive->name = $dirName;
                }
                $this->registerPushedBlock($directive, $s);

                if (isset($dirValue)) {
                    ! $this->cssOnly || ($dirValue = $this->assertPlainCssValid($dirValue));
                    $directive->value = $dirValue;
                }

                return true;
            }

            $this->seek($s);

            // maybe it's a generic blockless directive
            if (
                $this->matchChar('@', false) &&
                $this->mixedKeyword($dirName) &&
                ! $this->isKnownGenericDirective($dirName) &&
                ($this->end(false) || ($this->directiveValue($dirValue, '') && $this->end(false)))
            ) {
                if (\count($dirName) === 1 && \is_string(\reset($dirName))) {
                    $dirName = \reset($dirName);
                } else {
                    $dirName = [Type::T_STRING, '', $dirName];
                }
                if (
                    ! empty($this->env->parent) &&
                    $this->env->type &&
                    ! \in_array($this->env->type, [Type::T_DIRECTIVE, Type::T_MEDIA])
                ) {
                    $this->seek($s + (\is_string($dirName) ? 0 : 1));

                    // (the name of an at-rule which is not allowed is not interpolated)
                    throw $this->parseError(
                        \is_string($dirName) ? 'This at-rule is not allowed here.' : 'Expected identifier.'
                    );
                }
                // blockless directives with a blank line after keeps their blank lines after
                // sass-spec compliance purpose
                $s = $this->count;
                $hasBlankLine = false;
                if ($this->match('\s*?\n\s*\n', $out, false)) {
                    $hasBlankLine = true;
                    $this->seek($s);
                }
                $isNotRoot = ! empty($this->env->parent);
                $this->append([Type::T_DIRECTIVE, [$dirName, $dirValue ?? null, $hasBlankLine, $isNotRoot]], $s);
                $this->whitespace();

                return true;
            }

            $this->seek($s);

            return false;
        }

        $firstChar = isset($this->buffer[$s]) ? $this->buffer[$s] : '';

        if (
            $firstChar !== '$' && $firstChar !== '.' && $firstChar !== '&' && $firstChar !== '#'
            && $firstChar !== '[' && $firstChar !== ':' && $firstChar !== '%' && $firstChar !== '}'
        ) {
            if (
                $this->env instanceof DirectiveBlock && \is_string($this->env->name)
                && strtolower($this->env->name) === 'function'
                && preg_match('/\G(result)[ \t]*:/i', $this->buffer, $m, 0, $this->count)
            ) {
                // the result of a function of CSS is kept as it is written
                $this->count += \strlen($m[0]);
                $this->whitespace();
                $value = $this->customPropertyValue();

                if (! $this->end()) {
                    throw $this->parseError('expected ";".');
                }

                $this->append([Type::T_ASSIGN, [Type::T_STRING, '', [$m[1]]], $value], $s);

                return true;
            }

            // custom properties: the value is kept as it is written
            if (
                $firstChar === '-' && isset($this->buffer[$s + 1]) && $this->buffer[$s + 1] === '-'
                && $this->customProperty($name) && $this->matchChar(':', false)
            ) {
                $lineStart = $s > 0 ? strrpos($this->buffer, "\n", $s - \strlen($this->buffer) - 1) : false;
                $column = $lineStart === false ? $s : $s - $lineStart - 1;
                $value = $this->customPropertyValue();

                if (! $this->end()) {
                    throw $this->parseError('expected ";".');
                }

                $this->assertDeclarationAllowedHere($s);
                $statement = [Type::T_CUSTOM_PROPERTY, $name, $value];
                $statement['column'] = $column;
                $this->append($statement, $s);

                return true;
            }

            $this->count = $s;

            // property shortcut
            // captures most properties before having to parse a selector
            if (
                $this->keyword($name, false) &&
                $this->literal(': ', 2) &&
                $this->valueList($value) &&
                $this->end()
            ) {
                $this->assertDeclarationAllowedHere($s);
                $name = [Type::T_STRING, '', [$name]];
                $this->append([Type::T_ASSIGN, $name, $value], $s);

                return true;
            }

            $this->count = $s;
        }

        // variable assigns
        if ($firstChar === '$') {
            if ($this->variableAssignment($s)) {
                return true;
            }

            $this->count = $s;
        }

        // assignment to the variable of a module: `namespace.$variable: value`
        if (
            $firstChar !== '$' && $firstChar !== '.' && $firstChar !== '&' && $firstChar !== '#' &&
            $firstChar !== '[' && $firstChar !== ':' && $firstChar !== '%' && $firstChar !== '}' &&
            $this->keyword($namespace, false) &&
            $this->matchChar('.', false) &&
            $this->variable($name) &&
            $this->matchChar(':') &&
            $this->valueList($value) &&
            $this->end()
        ) {
            ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

            $this->assertPublicMember($name[1]);
            $assignmentFlags = $this->stripAssignmentFlags($value);
            // marks the assignment as targeting the variable of a module
            $assignmentFlags[] = '!module';
            $name[1] = $namespace . '.' . $name[1];
            $this->append([Type::T_ASSIGN, $name, $value, $assignmentFlags], $s);

            return true;
        }

        $this->count = $s;

        // the selector of a keyframe block: a percentage written with an exponent
        if (
            (($firstChar === '.' && isset($this->buffer[$s + 1]) && ctype_digit($this->buffer[$s + 1]))
                || ($firstChar >= '0' && $firstChar <= '9'))
            && preg_match(
                '/\G((?:from|to|(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?%)'
                . '(?:\s*,\s*(?:from|to|(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?%))*)\s*\{/i',
                $this->buffer,
                $m,
                0,
                $this->count
            )
            && stripos($m[1], 'e') !== false
        ) {
            $selectors = [];

            foreach (preg_split('/\s*,\s*/', $m[1]) ?: [] as $selector) {
                $selectors[] = [[preg_match('/^[\d.]/', $selector) ? strtolower($selector) : $selector]];
            }

            $this->count += \strlen($m[0]) - 1;
            $this->matchChar('{', false);
            $this->pushBlock($selectors, $s);

            if ($this->eatWhiteDefault) {
                $this->whitespace();
                $this->append(null);
            }

            return true;
        }

        // opening css block
        if (
            $this->selectors($selectors) &&
            $this->matchChar('{', false)
        ) {
            if ($this->env !== null && $this->env->type === Type::T_NESTED_PROPERTY) {
                $this->seek($s);

                throw $this->parseError('expected ":".');
            }

            if (
                $this->env instanceof DirectiveBlock && \is_string($this->env->name)
                && ($this->env->name === 'keyframes' || substr($this->env->name, -10) === '-keyframes')
                && ($escape = strpos($this->buffer, '\\', $s)) !== false && $escape < $this->count
                && preg_match('/\G\s*\+?[0-9.][0-9.eE+-]*\\\\/', $this->buffer, $m, 0, $s)
            ) {
                // an escape is not a part of a number
                $this->seek($escape);

                throw $this->parseError('expected "%".');
            }

            $rule = $this->pushBlock($selectors, $s);
            $rule->selectorLineBreaks = $this->selectorLineBreaks;
            $rule->isPlainCss = $this->cssOnly;

            if ($this->eatWhiteDefault) {
                $this->whitespace();
                $this->append(null); // collect comments at the beginning if needed
            }

            return true;
        }

        $this->seek($s);

        // property assign, or nested assign
        if (
            $this->propertyName($name) &&
            $this->matchChar(':')
        ) {
            $foundSomething = false;

            if ($this->valueList($value)) {
                $this->assertDeclarationAllowedHere($s);

                $this->append([Type::T_ASSIGN, $name, $value], $s);
                $foundSomething = true;
            }

            if ($this->matchChar('{', false)) {
                if ($this->cssOnly) {
                    $this->count--;

                    throw $this->parseError("Nested declarations aren't allowed in plain CSS.");
                }

                $propBlock = new NestedPropertyBlock();
                $this->registerPushedBlock($propBlock, $s);
                $propBlock->prefix = $name;
                $propBlock->hasValue = $foundSomething;

                $foundSomething = true;
            } elseif ($foundSomething) {
                $foundSomething = $this->end();

                if (! $foundSomething) {
                    // the declaration ends after its value
                    $this->noteError('expected ";".', $this->count);
                }

                assert($this->env !== null);

                if ($foundSomething && $this->env->comments) {
                    // the comments following the declaration
                    $this->append(null);
                }
            }

            if ($foundSomething) {
                return true;
            }
        }

        $this->seek($s);

        // closing a block
        $this->inStatement = false;

        if ($this->matchChar('}', false)) {
            $block = $this->popBlock();
            $block->sourceEnd = $this->count;

            if (
                $block instanceof DirectiveBlock && $block->name === '-moz-document' && $block->sourceOffset !== null
                && ! $this->cssOnly
                // an empty prefix is the way to target Firefox, and is not deprecated
                && ! preg_match(
                    '/\G@-moz-document\s+url-prefix\(\s*(?:\'\'|"")?\s*\)\s*\{/',
                    $this->buffer,
                    $m,
                    0,
                    $block->sourceOffset
                )
            ) {
                $this->warnAt(
                    "@-moz-document is deprecated and support will be removed in Dart Sass 2.0.0.\n\n"
                    . 'For details, see https://sass-lang.com/d/moz-document.',
                    $block->sourceOffset,
                    $this->count,
                    'moz-document'
                );
            }

            if (! isset($block->type) || $block->type !== Type::T_IF) {
                assert($this->env !== null);

                if ($this->env->parent) {
                    $this->append(null); // collect comments before next statement if needed
                }
            }

            if ($block instanceof ContentBlock) {
                $include = $block->child;
                assert(\is_array($include));
                $block->child = null;
                $include[3] = $block;
                // the rule is where it starts, not where its block ends
                $this->append($include, $block->sourceOffset !== null ? $block->sourceOffset : $s);
            } elseif (!$block instanceof ElseBlock && !$block instanceof ElseifBlock) {
                $type = isset($block->type) ? $block->type : Type::T_BLOCK;
                $this->append([$type, $block], $s);
            }

            // collect comments just after the block closing if needed
            if ($this->eatWhiteDefault) {
                $this->whitespace();
                assert($this->env !== null);

                if ($this->env->comments) {
                    $this->append(null);
                }
            }

            return true;
        }

        // extra stuff
        if ($this->matchChar(';')) {
            return true;
        }

        return false;
    }

    private function variableAssignment(int $s): bool
    {
        if (! $this->variable($name) || ! $this->matchChar(':')) {
            return false;
        }

        $valueStart = $this->count;
        if (! $this->valueList($value)) {
            return false;
        }

        $valueEnd = $this->endOfToken($s);
        if (! $this->end()) {
            return false;
        }

        ! $this->cssOnly || $this->assertPlainCssValid(false, $s);

        // check for '!flag'
        $assignmentFlags = $this->stripAssignmentFlags($value);
        $statement = [Type::T_ASSIGN, $name, $value, $assignmentFlags];

        if (\count($assignmentFlags) > \count(array_unique($assignmentFlags))) {
            // a flag written twice
            $seen = [];
            $source = substr($this->buffer, $valueStart, $valueEnd - $valueStart);

            if (preg_match_all('/!\s*(default|global)(?![a-zA-Z0-9_-])/i', $source, $flagMatches, PREG_OFFSET_CAPTURE)) {
                foreach ($flagMatches[0] as $i => $flagMatch) {
                    $flag = strtolower($flagMatches[1][$i][0]);

                    if (isset($seen[$flag])) {
                        if ($this->sassVersion === SassVersion::V2) {
                            $this->seek($valueStart + $flagMatch[1]);
                            throw $this->parseError("Only one !$flag is allowed per declaration.");
                        }

                        $this->warnAt(
                            '!' . $flag . " should only be written once for each variable.\n"
                            . 'This will be an error in Dart Sass 2.0.0.',
                            $valueStart + $flagMatch[1],
                            $valueStart + $flagMatch[1] + \strlen($flagMatch[0]),
                            'duplicate-var-flags'
                        );
                    }

                    $seen[$flag] = true;
                }
            }
        }

        if ($assignmentFlags) {
            // where the declaration is written, for the warnings about its flags
            $statement['span'] = [$s, $valueEnd, $this->sourceIndex];
        } elseif (! $value instanceof Number && $value[0] === Type::T_LIST) {
            // where the list is written, for the warnings about its items
            $statement['valueSpan'] = [$valueStart, $valueEnd, $this->sourceIndex];
        }

        $this->append($statement, $s);

        return true;
    }

    /**
     * Push block onto parse tree
     *
     * @param array|null $selectors
     * @param int        $pos
     *
     * @return Block
     *
     * @phpstan-param SelectorList|null $selectors
     */
    private function pushBlock($selectors, $pos = 0)
    {
        $b = new Block();
        $b->selectors = $selectors;

        $this->registerPushedBlock($b, $pos);

        return $b;
    }

    /**
     * @param Block $b
     * @param int   $pos
     *
     * @return void
     */
    private function registerPushedBlock(Block $b, $pos)
    {
        list($line, $column) = $this->getSourcePosition($pos);

        $b->sourceName   = $this->sourceName;
        $b->sourceLine   = $line;
        $b->sourceColumn = $column;
        $b->sourceIndex  = $this->sourceIndex;
        $b->sourceOffset = $pos;
        $b->sourceBrace  = $this->count - 1;
        $b->comments     = [];
        $b->parent       = $this->env;

        if ($this->env !== null && $this->env->parent === null) {
            $this->hasRootRules = true;
        }

        if (! $this->env) {
            $b->children = [];
        } elseif (empty($this->env->children)) {
            $this->env->children = $this->env->comments;
            $b->children = [];
            $this->env->comments = [];
        } else {
            $b->children = $this->env->comments;
            $this->env->comments = [];
        }

        $this->env = $b;

        // the comments following the opening bracket are kept
        $this->inStatement = false;

        // collect comments at the beginning of a block if needed
        if ($this->eatWhiteDefault) {
            $this->whitespace();
            assert($this->env !== null);

            if ($this->env->comments) {
                $this->append(null);
            }
        }
    }

    /**
     * Pop scope and return last block
     *
     * @return Block
     *
     * @throws \Exception
     */
    private function popBlock()
    {
        assert($this->env !== null);

        // collect comments ending just before of a block closing
        if ($this->env->comments) {
            $this->append(null);
        }

        // pop the block
        $block = $this->env;

        if (empty($block->parent)) {
            throw $this->parseError('unmatched "}".');
        }

        if ($block->type == Type::T_AT_ROOT) {
            // keeps the parent in case of self selector &
            $block->selfParent = $block->parent;
        }

        $this->env = $block->parent;

        $block->parent = null;

        return $block;
    }

    /**
     * Peek input stream
     *
     * @param string $regex
     * @param array<mixed>  $out
     * @param int    $from
     *
     * @return int|false
     */
    private function peek($regex, &$out, $from = null)
    {
        if (! isset($from)) {
            $from = $this->count;
        }

        $r = '/' . $regex . '/' . $this->patternModifiers;
        $result = preg_match($r, $this->buffer, $out, 0, $from);

        return $result;
    }

    /**
     * Seek to position in input stream (or return current position in input stream)
     *
     * @param int $where
     *
     * @return void
     */
    private function seek($where)
    {
        $this->count = $where;
    }

    /**
     * Assert a parsed part is plain CSS Valid
     *
     * @param array<mixed>|Number|false $parsed
     * @param int                       $startPos
     *
     * @return array<mixed>|Number
     *
     * @throws ParserException
     */
    private function assertPlainCssValid($parsed, $startPos = null)
    {
        $type = '';
        $original = $parsed;
        if ($parsed) {
            $type = $parsed[0];
            $parsed = $this->isPlainCssValidElement($parsed);
        }
        if (! $parsed) {
            $plain = ! \is_null($startPos)
                ? rtrim(substr($this->buffer, $startPos, $this->count - $startPos))
                : null;
            $message = $this->plainCssReason($original, $plain);

            if ($message === null) {
                if ($plain !== null) {
                    $message = "Error : `{$plain}` isn't allowed in plain CSS";
                } else {
                    $message = 'Error: SCSS syntax not allowed in CSS file';
                }
                if ($type) {
                    $message .= " ($type)";
                }
            }

            throw $this->parseError($message);
        }

        return $parsed;
    }

    /**
     * The `@import` rule of a plain CSS file as it is written, with the name
     * of `url()` without escapes
     *
     * @param int $start
     *
     * @return string
     */
    private function plainCssImport($start)
    {
        $text = rtrim(substr($this->buffer, $start, $this->count - $start));

        if (strpos($text, '\\') === false) {
            return $text;
        }

        return (string) preg_replace(
            '/^(@import\s+)(?:u|\\\\0{0,4}[57]5\s?)(?:r|\\\\0{0,4}[57]2\s?)(?:l|\\\\0{0,4}[46]c\s?)\(/i',
            '$1url(',
            $text
        );
    }

    /**
     * Why something is not allowed in a plain CSS file, as Dart Sass says it
     *
     * @param mixed       $parsed what was parsed, when it is a node
     * @param string|null $plain  how it is written
     *
     * @return string|null null when the reason is not one of the known ones
     */
    private function plainCssReason($parsed, $plain)
    {
        if ($plain !== null && isset($plain[0])) {
            if ($plain[0] === '@' && preg_match('/^@([a-zA-Z-]+)/', $plain, $m)) {
                $name = strtolower($m[1]);

                if ($name === 'import') {
                    return strpos($plain, '#{') !== false ? "Interpolation isn't allowed in plain CSS." : 'expected ";".';
                }

                if (
                    \in_array($name, [
                        'at-root', 'content', 'debug', 'each', 'error', 'extend', 'for', 'function', 'if', 'include',
                        'mixin', 'return', 'warn', 'while', 'else',
                    ], true)
                ) {
                    return "This at-rule isn't allowed in plain CSS.";
                }
            } elseif ($plain[0] === '$') {
                return "Sass variables aren't allowed in plain CSS.";
            } elseif ($plain[0] === '/' && isset($plain[1]) && $plain[1] === '/') {
                return "Silent comments aren't allowed in plain CSS.";
            }
        }

        $reason = \is_array($parsed) ? $this->plainCssNodeReason($parsed) : null;

        if ($reason === null && $plain !== null && strpos($plain, '#{') !== false) {
            return "Interpolation isn't allowed in plain CSS.";
        }

        return $reason;
    }

    /**
     * The first thing of a node which is not allowed in a plain CSS file
     *
     * @param mixed $node
     *
     * @return string|null
     */
    private function plainCssNodeReason($node)
    {
        if (! \is_array($node) || ! isset($node[0]) || ! \is_string($node[0])) {
            return null;
        }

        switch ($node[0]) {
            case Type::T_INTERPOLATE:
                return "Interpolation isn't allowed in plain CSS.";

            case Type::T_VARIABLE:
                return "Sass variables aren't allowed in plain CSS.";

            case Type::T_SELF:
                return "The parent selector isn't allowed in plain CSS.";

            case Type::T_EXPRESSION:
                $reason = $this->plainCssNodeReason($node[2]);

                if ($reason !== null) {
                    return $reason;
                }

                if (! \in_array($node[1], ['and', 'or', '/'], true)) {
                    return "Operators aren't allowed in plain CSS.";
                }

                return $this->plainCssNodeReason($node[3]);

            case Type::T_FUNCTION_CALL:
                if (\is_string($node[1]) && Compiler::isNativeFunction($node[1]) && $this->isPlainCssValidElement($node) === false) {
                    foreach (\is_array($node[2]) ? $node[2] : [] as $argument) {
                        if (! empty($argument[0])) {
                            return "Sass variables aren't allowed in plain CSS.";
                        }

                        if (! empty($argument[2])) {
                            return 'expected ")".';
                        }

                        $reason = isset($argument[1]) ? $this->plainCssNodeReason($argument[1]) : null;

                        if ($reason !== null) {
                            return $reason;
                        }
                    }

                    return "This function isn't allowed in plain CSS.";
                }

                foreach (\is_array($node[2]) ? $node[2] : [] as $argument) {
                    if (! empty($argument[0])) {
                        return "Sass variables aren't allowed in plain CSS.";
                    }

                    if (! empty($argument[2])) {
                        return 'expected ")".';
                    }

                    $reason = isset($argument[1]) ? $this->plainCssNodeReason($argument[1]) : null;

                    if ($reason !== null) {
                        return $reason;
                    }
                }

                return null;
        }

        // the nodes a node holds, in the order they are written
        foreach ($node as $key => $child) {
            if ($key === 0 || ! \is_array($child)) {
                continue;
            }

            $reason = $this->plainCssNodeReason($child);

            if ($reason === null && ! (isset($child[0]) && \is_string($child[0]))) {
                foreach ($child as $item) {
                    $reason = $this->plainCssNodeReason($item);

                    if ($reason !== null) {
                        break;
                    }
                }
            }

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Check a parsed element is plain CSS Valid
     *
     * @param array<mixed>|Number|string $parsed
     * @param bool                       $allowExpression
     *
     * @return ($parsed is string ? string : ($parsed is Number ? Number : array<mixed>|false))
     */
    private function isPlainCssValidElement($parsed, $allowExpression = false)
    {
        // keep string as is
        if (\is_string($parsed)) {
            return $parsed;
        }

        if ($parsed instanceof Number) {
            return $parsed;
        }

        if (
            \in_array($parsed[0], [Type::T_FUNCTION, Type::T_FUNCTION_CALL]) &&
            !\in_array($parsed[1], [
                'alpha',
                'attr',
                'calc',
                'cubic-bezier',
                'env',
                'grayscale',
                'hsl',
                'hsla',
                'hwb',
                'invert',
                'linear-gradient',
                'min',
                'max',
                'radial-gradient',
                'repeating-linear-gradient',
                'repeating-radial-gradient',
                'rgb',
                'rgba',
                'rotate',
                'saturate',
                'var',
            ]) &&
            Compiler::isNativeFunction($parsed[1])
        ) {
            return false;
        }

        switch ($parsed[0]) {
            case Type::T_BLOCK:
            case Type::T_KEYWORD:
            case Type::T_NULL:
            case Type::T_NUMBER:
            case Type::T_MEDIA:
                return $parsed;

            case Type::T_COMMENT:
                if (isset($parsed[2])) {
                    return false;
                }
                return $parsed;

            case Type::T_DIRECTIVE:
                if (\is_array($parsed[1]) && $parsed[1][1] !== null) {
                    $parsed[1][1] = $this->isPlainCssValidElement($parsed[1][1]);
                    if (! $parsed[1][1]) {
                        return false;
                    }
                }

                return $parsed;

            case Type::T_IMPORT:
                if ($parsed[1][0] === Type::T_LIST) {
                    return false;
                }
                $parsed[1] = $this->isPlainCssValidElement($parsed[1]);
                if ($parsed[1] === false) {
                    return false;
                }
                return $parsed;

            case Type::T_STRING:
                foreach ($parsed[2] as $k => $substr) {
                    if (\is_array($substr)) {
                        $parsed[2][$k] = $this->isPlainCssValidElement($substr);
                        if (! $parsed[2][$k]) {
                            return false;
                        }
                    }
                }
                return $parsed;

            case Type::T_LIST:
                if (!empty($parsed['enclosing'])) {
                    return false;
                }
                foreach ($parsed[2] as $k => $listElement) {
                    $parsed[2][$k] = $this->isPlainCssValidElement($listElement);
                    if (! $parsed[2][$k]) {
                        return false;
                    }
                }
                return $parsed;

            case Type::T_ASSIGN:
                foreach ([1, 2, 3] as $k) {
                    if (! empty($parsed[$k])) {
                        $parsed[$k] = $this->isPlainCssValidElement($parsed[$k]);
                        if (! $parsed[$k]) {
                            return false;
                        }
                    }
                }
                return $parsed;

            case Type::T_EXPRESSION:
                list(, $op, $lhs, $rhs, , $whiteBefore, $whiteAfter) = $parsed;
                if (! $allowExpression &&  ! \in_array($op, ['and', 'or', '/'])) {
                    return false;
                }
                $lhs = $this->isPlainCssValidElement($lhs, true);
                if (! $lhs) {
                    return false;
                }
                $rhs = $this->isPlainCssValidElement($rhs, true);
                if (! $rhs) {
                    return false;
                }

                return [
                    Type::T_STRING,
                    '', [
                        $this->inParens ? '(' : '',
                        $lhs,
                        $op === '/' ? '/' : ($whiteBefore ? ' ' : '') . $op . ($whiteAfter ? ' ' : ''),
                        $rhs,
                        $this->inParens ? ')' : ''
                    ]
                ];

            case Type::T_CUSTOM_PROPERTY:
            case Type::T_UNARY:
                $parsed[2] = $this->isPlainCssValidElement($parsed[2]);
                if (! $parsed[2]) {
                    return false;
                }
                return $parsed;

            case Type::T_FUNCTION:
                $argsList = $parsed[2];
                foreach ($argsList[2] as $argElement) {
                    if (! $this->isPlainCssValidElement($argElement)) {
                        return false;
                    }
                }
                return $parsed;

            case Type::T_CALCULATION:
                // evaluated in plain CSS as well (and already checked by the parser)
                return $parsed;

            case Type::T_IF_EXPRESSION:
                // its conditions were checked by the parser
                foreach ($parsed[1] as $k => $branch) {
                    $parsed[1][$k][1] = $this->isPlainCssValidElement($branch[1]);

                    if (! $parsed[1][$k][1]) {
                        return false;
                    }
                }

                return $parsed;

            case Type::T_FUNCTION_CALL:
                $parsed[0] = Type::T_FUNCTION;
                $argsList = [Type::T_LIST, ',', []];
                foreach ($parsed[2] as $arg) {
                    if ($arg[0] || ! empty($arg[2])) {
                        // no named arguments possible in a css function call
                        // nor ... argument
                        return false;
                    }
                    $arg = $this->isPlainCssValidElement($arg[1], $parsed[1] === 'calc');
                    if (! $arg) {
                        return false;
                    }
                    $argsList[2][] = $arg;
                }
                $parsed[2] = $argsList;
                return $parsed;
        }

        return false;
    }

    /**
     * Match string looking for either ending delim, escape, or string interpolation
     *
     * {@internal This is a workaround for preg_match's 250K string match limit. }}
     *
     * @param array<mixed>  $m     Matches (passed by reference)
     * @param string $delim Delimiter
     *
     * @return bool True if match; false otherwise
     *
     * @phpstan-impure
     */
    private function matchString(&$m, $delim)
    {
        $buf = $this->buffer;
        $start = $this->count;
        $bufLen = \strlen($buf);
        $mask = "#\\\r\n\f" . $delim;
        $scan = $start;

        while ($scan < $bufLen) {
            $scan += strcspn($buf, $mask, $scan);

            if ($scan >= $bufLen) {
                return false;
            }

            $ch = $buf[$scan];

            if ($ch === '#') {
                if ($scan + 1 < $bufLen && $buf[$scan + 1] === '{') {
                    $token = '#{';
                    $match = substr($buf, $start, $scan - $start);
                    $m = [$match . $token, $match, $token];
                    $this->count = $scan + 2;

                    return true;
                }

                if ($delim !== '#') {
                    $scan++;
                    continue;
                }
            }

            $match = substr($buf, $start, $scan - $start);
            $m = [$match . $ch, $match, $ch];
            $this->count = $scan + 1;

            return true;
        }

        return false;
    }

    /**
     * Try to match something on head of buffer
     *
     * @param string $regex
     * @param array<mixed>  $out
     * @param bool   $eatWhitespace
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function match($regex, &$out, $eatWhitespace = null)
    {
        $r = '/' . $regex . '/' . $this->patternModifiers;

        if (! preg_match($r, $this->buffer, $out, 0, $this->count)) {
            return false;
        }

        $this->count += \strlen($out[0]);

        if (! isset($eatWhitespace)) {
            $eatWhitespace = $this->eatWhiteDefault;
        }

        if ($eatWhitespace) {
            $this->whitespace();
        }

        return true;
    }

    /**
     * Match a single string
     *
     * @param string $char
     * @param bool   $eatWhitespace
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function matchChar($char, $eatWhitespace = null)
    {
        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== $char) {
            return false;
        }

        $this->count++;

        if (! isset($eatWhitespace)) {
            $eatWhitespace = $this->eatWhiteDefault;
        }

        if ($eatWhitespace) {
            $this->whitespace();
        }

        return true;
    }

    /**
     * Match literal string
     *
     * @param string $what
     * @param int    $len
     * @param bool   $eatWhitespace
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function literal($what, $len, $eatWhitespace = null)
    {
        $pos = $this->count;

        if (! isset($this->buffer[$pos + $len - 1])) {
            return false;
        }

        $c0 = $this->buffer[$pos];
        $w0 = $what[0];

        if ($c0 !== $w0 && ($c0 | ' ') !== ($w0 | ' ')) {
            return false;
        }

        if ($len > 1) {
            if (substr_compare($this->buffer, $what, $pos, $len, true) !== 0) {
                return false;
            }
        } elseif ($c0 !== $w0 && strcasecmp($c0, $w0) !== 0) {
            return false;
        }

        $this->count = $pos + $len;

        if ($eatWhitespace ?? $this->eatWhiteDefault) {
            $this->whitespace();
        }

        return true;
    }

    /**
     * Match some whitespace
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function whitespace()
    {
        $pos = $this->count;
        $buf = $this->buffer;

        if (! isset($buf[$pos])) {
            return false;
        }

        $c = $buf[$pos];

        if ($c > ' ' && $c !== '/') {
            return false;
        }

        if ($c === ' ' && (! isset($buf[$pos + 1]) || ($buf[$pos + 1] > ' ' && $buf[$pos + 1] !== '/'))) {
            $this->count = $pos + 1;

            return true;
        }

        // Most calls find no whitespace at all, or nothing but spaces and line
        // breaks: these need no regular expression.
        $len = strspn($buf, " \n\t\r\f\v", $pos);
        $after = $pos + $len;

        if (
            ! isset($buf[$after])
            || $buf[$after] !== '/'
            || ! isset($buf[$after + 1])
            || ($buf[$after + 1] !== '/' && $buf[$after + 1] !== '*')
        ) {
            $this->count = $after;

            return $len > 0;
        }

        $gotWhite = false;

        while (preg_match(static::$whitePattern, $this->buffer, $m, 0, $this->count)) {
            if ($this->cssOnly && $m[0][0] === '/' && $m[0][1] === '/') {
                // plain CSS has no silent comments: these are two slashes
                break;
            }

            if (
                isset($m[1]) && empty($this->commentsSeen[$this->count])
                // a comment which is not kept is not parsed
                && ! $this->discardComments && ! $this->inStatement
            ) {
                // comment that are kept in the output CSS
                $comment = [];
                $startCommentCount = $this->count;
                $endCommentCount = $this->count + \strlen($m[1]);

                // find interpolations in comment
                $p = strpos($this->buffer, '#{', $this->count);

                while ($p !== false && $p < $endCommentCount) {
                    $c           = substr($this->buffer, $this->count, $p - $this->count);
                    $comment[]   = $c;
                    $this->count = $p;
                    $out         = null;

                    if ($this->interpolation($out)) {
                        // keep right spaces in the following string part
                        if ($out[3]) {
                            while ($this->buffer[$this->count - 1] !== '}') {
                                $this->count--;
                            }

                            $out[3] = '';
                        }

                        $comment[] = [Type::T_COMMENT, substr($this->buffer, $p, $this->count - $p), $out];
                    } else {
                        throw $this->parseError('Expected expression.');
                    }

                    $p = strpos($this->buffer, '#{', $this->count);
                }

                // remaining part
                $c = substr($this->buffer, $this->count, $endCommentCount - $this->count);

                if (! $comment) {
                    // single part static comment
                    $commentStatement = [Type::T_COMMENT, $c];
                } else {
                    $comment[] = $c;
                    $staticComment = substr($this->buffer, $startCommentCount, $endCommentCount - $startCommentCount);
                    $commentStatement = [Type::T_COMMENT, $staticComment, [Type::T_STRING, '', $comment]];
                }

                list($line, $column) = $this->getSourcePosition($startCommentCount);
                $commentStatement[self::SOURCE_LINE] = $line;
                $commentStatement[self::SOURCE_COLUMN] = $column;
                $commentStatement[self::SOURCE_INDEX] = $this->sourceIndex;

                $commentStatement = $this->locateComment($commentStatement, $startCommentCount);

                $this->appendComment($commentStatement);

                $this->commentsSeen[$startCommentCount] = true;
                $this->count = $endCommentCount;
            } else {
                // In plain CSS, the loop stops at double slashes before reaching this branch.
                $this->count += \strlen($m[0]);
            }

            $gotWhite = true;
        }

        if (
            isset($this->buffer[$this->count + 1]) && $this->buffer[$this->count] === '/'
            && $this->buffer[$this->count + 1] === '*' && strpos($this->buffer, '*/', $this->count + 2) === false
        ) {
            // a comment which does not end
            $this->seek(\strlen($this->buffer));

            throw $this->parseError('expected more input.');
        }

        return $gotWhite;
    }

    /**
     * Append comment to current block
     *
     * @param array<mixed> $comment
     *
     * @return void
     */
    private function appendComment($comment)
    {
        if (! $this->discardComments && ! $this->inStatement) {
            assert($this->env !== null);

            $this->env->comments[] = $comment;
        }
    }

    /**
     * Append statement to current block
     *
     * @param array<mixed>|null $statement
     * @param int        $pos
     *
     * @return void
     */
    private function append($statement, $pos = null)
    {
        /** @var Block $env */
        $env = $this->env;

        if ($statement !== null) {
            ! $this->cssOnly || ($statement = $this->assertPlainCssValid($statement, $pos));
            /** @var array<mixed> $statement */

            if ($pos !== null) {
                list($line, $column) = $this->getSourcePosition($pos);

                $statement[static::SOURCE_LINE]   = $line;
                $statement[static::SOURCE_COLUMN] = $column;
                $statement[static::SOURCE_INDEX]  = $this->sourceIndex;
            }

            if (! $this->hasRootRules && $env->parent === null) {
                // `@use` and `@forward` rules are only allowed before any other rule,
                // apart from variable declarations
                $type = $statement[0];

                if (
                    $type !== Type::T_USE && $type !== Type::T_FORWARD && $type !== Type::T_COMMENT &&
                    ! ($type === Type::T_ASSIGN && $statement[1][0] === Type::T_VARIABLE)
                ) {
                    $this->hasRootRules = true;
                }
            }

            $env->children[] = $statement;
        }

        $comments = $env->comments;

        if ($comments) {
            foreach ($comments as $i => $comment) {
                if (! isset($comment['after'])) {
                    continue;
                }

                $previous = $i > 0 ? $comments[$i - 1] : end($env->children);

                switch ($comment['after']) {
                    case ';':
                        // after a declaration, on its line
                        $declaration = $statement !== null ? $statement : $previous;
                        $isTrailing = $i === 0 && \is_array($declaration) && (
                            ($declaration[0] === Type::T_ASSIGN && $declaration[1][0] !== Type::T_VARIABLE)
                            || $declaration[0] === Type::T_CUSTOM_PROPERTY
                        );
                        break;

                    case '{':
                        // after the opening bracket of a rule, on its line
                        $isTrailing = $i === 0 && $statement === null && ! $env->children && (
                            $env->type === null || $env->type === Type::T_BLOCK
                            || $env->type === Type::T_MEDIA || $env->type === Type::T_DIRECTIVE
                        ) && ($env->type !== null || $env->selectors !== null);
                        break;

                    case '}':
                        // after the closing bracket of a rule, on its line
                        $isTrailing = $i === 0 && $statement === null && \is_array($previous) && (
                            $previous[0] === Type::T_BLOCK || $previous[0] === Type::T_MEDIA
                            || $previous[0] === Type::T_DIRECTIVE
                        ) && $previous[1] instanceof Block;

                        if (
                            $i === 0 && $statement === null && \is_array($previous)
                            && $previous[0] === Type::T_NESTED_PROPERTY && ! empty($comment['afterInline'])
                        ) {
                            // after the declarations nested in another one, on the line of the last one
                            $isTrailing = true;
                            $comments[$i]['after'] = ';';
                        }
                        break;

                    default:
                        // after another comment, on its line
                        $isTrailing = \is_array($previous) && $previous[0] === Type::T_COMMENT
                            && $comment['after'] === '/';
                }

                if ($isTrailing) {
                    $comments[$i]['trailing'] = true;
                }
            }

            $env->children = array_merge($env->children, $comments);
            $env->comments = [];
        }
    }

    /**
     * Parses the value of a custom property: anything, with matching brackets,
     * up to a semicolon or to the end of the rule
     *
     * @return array<mixed> the value as a string, with its interpolations
     */
    private function customPropertyValue()
    {
        return $this->declarationValue(true);
    }

    /**
     * Parses anything with matching brackets, up to a semicolon or to a closing
     * bracket: the value of a custom property, the content of `expression()`...
     *
     * @param bool $allowEmpty
     * @param bool $allowSemicolon whether a semicolon is a part of the value
     * @param bool $raw            whether the strings are kept as they are written, and the
     *                             silent comments left out
     *
     * @return array<mixed> the value as a string, with its interpolations
     */
    private function declarationValue($allowEmpty, $allowSemicolon = false, $raw = false)
    {
        $buffer = $this->buffer;
        $length = \strlen($buffer);
        $i = $this->count;
        $parts = [];
        $text = '';
        $brackets = [];
        $wroteNewline = false;
        $closers = ['(' => ')', '{' => '}', '[' => ']'];

        while ($i < $length) {
            $c = $buffer[$i];

            if ($c === '\\') {
                $text .= substr($buffer, $i, 2);
                $i += 2;
                $wroteNewline = false;
                continue;
            }

            if ($c === '#' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '{') {
                $this->count = $i;
                $oldWhite = $this->eatWhiteDefault;
                $this->eatWhiteDefault = false;
                $inter = null;

                try {
                    $isInterpolation = $this->interpolation($inter, false);
                } finally {
                    $this->eatWhiteDefault = $oldWhite;
                }

                if (! $isInterpolation) {
                    throw $this->parseError('Expected expression.');
                }

                if ($inter === [Type::T_SELF]) {
                    $inter = [Type::T_INTERPOLATE, $inter, false, false];
                }

                if ($text !== '') {
                    $parts[] = $text;
                    $text = '';
                }

                $parts[] = $inter;
                $i = $this->count;
                $wroteNewline = false;
                continue;
            }

            if ($c === '"' || $c === "'") {
                // a string, written again with its quotes
                $this->count = $i;
                $oldWhite = $this->eatWhiteDefault;
                $this->eatWhiteDefault = false;
                $string = [];

                try {
                    $isString = ! $raw && $this->string($string, true);
                } finally {
                    $this->eatWhiteDefault = $oldWhite;
                }

                if ($isString) {
                    if ($text !== '') {
                        $parts[] = $text;
                        $text = '';
                    }

                    $parts[] = $string;
                    $i = $this->count;
                    $wroteNewline = false;
                    continue;
                }

                $text .= $c;
                $i++;

                while ($i < $length && $buffer[$i] !== $c) {
                    if ($buffer[$i] === '#' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '{') {
                        $this->count = $i;
                        $oldWhite = $this->eatWhiteDefault;
                        $this->eatWhiteDefault = false;
                        $inter = null;

                        try {
                            $isInterpolation = $this->interpolation($inter, false);
                        } finally {
                            $this->eatWhiteDefault = $oldWhite;
                        }

                        if ($isInterpolation) {
                            if ($text !== '') {
                                $parts[] = $text;
                                $text = '';
                            }

                            $parts[] = $inter === [Type::T_SELF] ? [Type::T_INTERPOLATE, $inter, false, false] : $inter;
                            $i = $this->count;
                            continue;
                        }
                    }

                    if ($buffer[$i] === '\\' && isset($buffer[$i + 1])) {
                        $text .= $buffer[$i];
                        $i++;
                    }

                    $text .= $buffer[$i];
                    $i++;
                }

                if ($i >= $length) {
                    $this->count = $i;

                    throw $this->parseError('Expected ' . $c . '.');
                }

                $text .= $c;
                $i++;
                $wroteNewline = false;
                continue;
            }

            if ($raw && $c === '/' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '/' && ! $this->cssOnly) {
                // a silent comment
                $i += strcspn($buffer, "\n\r\f", $i);
                $wroteNewline = false;
                continue;
            }

            if ($c === '/' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '*') {
                $end = strpos($buffer, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $text .= substr($buffer, $i, $end - $i);
                $i = $end;
                $wroteNewline = false;
                continue;
            }

            if ($c === ' ' || $c === "\t") {
                $next = isset($buffer[$i + 1]) ? $buffer[$i + 1] : '';

                // the spaces are collapsed, apart from the indentation
                if ($wroteNewline || ! ($next === ' ' || $next === "\t" || $next === "\n" || $next === "\r" || $next === "\f")) {
                    $text .= $c;
                }

                $i++;
                continue;
            }

            if ($c === "\n" || $c === "\r" || $c === "\f") {
                $previous = $i > 0 ? $buffer[$i - 1] : '';

                if (! ($previous === "\n" || $previous === "\r" || $previous === "\f")) {
                    $text .= "\n";
                }

                $i++;
                $wroteNewline = true;
                continue;
            }

            if (isset($closers[$c])) {
                $text .= $c;
                $brackets[] = $closers[$c];
                $i++;
                $wroteNewline = false;
                continue;
            }

            if ($c === ')' || $c === '}' || $c === ']') {
                if (! $brackets) {
                    break;
                }

                $expected = array_pop($brackets);

                if ($c !== $expected) {
                    $this->count = $i;

                    throw $this->parseError('expected "' . $expected . '".');
                }

                $text .= $c;
                $i++;
                $wroteNewline = false;
                continue;
            }

            if ($c === ';' && ! $brackets && ! $allowSemicolon) {
                break;
            }

            $text .= $c;
            $i++;
            $wroteNewline = false;
        }

        $this->count = $i;

        if ($brackets) {
            throw $this->parseError('expected "' . end($brackets) . '".');
        }

        if ($text !== '') {
            $parts[] = $text;
        }

        if (! $parts && ! $allowEmpty) {
            throw $this->parseError('Expected token.');
        }

        return [Type::T_STRING, '', $parts];
    }

    /**
     * Notes what a comment follows on its line, and removes the indentation
     * its lines have in common, as Dart Sass does to write it again
     *
     * @param array<mixed> $comment
     * @param int   $start   the position of the comment
     *
     * @return array<mixed>
     */
    private function locateComment(array $comment, $start)
    {
        $buffer = $this->buffer;
        $lineStart = $start > 0 ? strrpos($buffer, "\n", $start - \strlen($buffer) - 1) : false;
        $column = $lineStart === false ? $start : $start - $lineStart - 1;
        $before = rtrim(substr($buffer, $start - $column, $column));

        if ($before !== '') {
            $comment['after'] = substr($before, -1);

            if ($comment['after'] === '}') {
                // whether what the bracket closes ends on this line with a statement
                $inside = rtrim(substr($before, 0, -1));

                if ($inside !== '' && strpos('{}', substr($inside, -1)) === false) {
                    $comment['afterInline'] = true;
                }
            }
        }

        if (strpos($comment[1], "\n") === false) {
            return $comment;
        }

        $lines = explode("\n", str_replace(["\r\n", "\r", "\f"], "\n", $comment[1]));
        $minimum = null;

        foreach (\array_slice($lines, 1) as $line) {
            $indentation = strspn($line, " \t");

            if ($indentation === \strlen($line)) {
                continue;
            }

            $minimum = $minimum === null ? $indentation : min($minimum, $indentation);
        }

        $minimum = min($minimum === null ? 0 : $minimum, $column);
        $strip = function ($text) use ($minimum) {
            $text = str_replace(["\r\n", "\r", "\f"], "\n", (string) $text);
            // the lines made of spaces are empty lines
            $text = (string) preg_replace('/\n[ \t]+(?=\n)/', "\n", $text);

            return $minimum > 0 ? (string) preg_replace('/\n[ \t]{1,' . $minimum . '}/', "\n", $text) : $text;
        };

        $comment[1] = $strip($comment[1]);

        if (isset($comment[2]) && \is_array($comment[2]) && $comment[2][0] === Type::T_STRING) {
            foreach ($comment[2][2] as $i => $part) {
                if (\is_string($part)) {
                    $comment[2][2][$i] = $strip($part);
                }
            }
        }

        return $comment;
    }

    /**
     * Returns last child was appended
     *
     * @return array<mixed>|null
     */
    private function last()
    {
        assert($this->env !== null);

        $i = \count($this->env->children) - 1;

        if (isset($this->env->children[$i])) {
            return $this->env->children[$i];
        }

        return null;
    }

    /**
     * Parse media query list
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function mediaQueryList(&$out)
    {
        return $this->genericList($out, 'mediaQuery', ',', false);
    }

    /**
     * Parse media query
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function mediaQuery(&$out)
    {
        $expressions = null;
        $parts = [];

        $only = $this->literal('only', 4);
        $not = ! $only && $this->literal('not', 3);

        if ($this->mixedKeyword($mediaType)) {
            $prop = [Type::T_MEDIA_TYPE];

            if ($only) {
                $prop[] = [Type::T_KEYWORD, 'only'];
            }

            if ($not) {
                $prop[] = [Type::T_KEYWORD, 'not'];
            }

            $media = [Type::T_LIST, '', []];

            foreach ((array) $mediaType as $type) {
                if (\is_array($type)) {
                    $media[2][] = $type;
                } else {
                    $media[2][] = [Type::T_KEYWORD, $type];
                }
            }

            $prop[]  = $media;
            $parts[] = $prop;
        }

        if (empty($parts) || $this->literal('and', 3)) {
            $this->genericList($expressions, 'mediaExpression', 'and', false);

            if (\is_array($expressions)) {
                $parts = array_merge($parts, $expressions[2]);
            }
        }

        $out = $parts;

        return true;
    }

    /**
     * Whether an `@import` rule loads a Sass file, rather than being a plain
     * CSS import.
     *
     * @param array<mixed>|Number $path
     *
     * @return bool
     */
    private function isDynamicImport($path)
    {
        if ($path instanceof Number) {
            return false;
        }

        if ($path[0] === Type::T_LIST) {
            if ($path[1] !== ',') {
                // an import with media queries
                return false;
            }

            foreach ($path[2] as $item) {
                if ($this->isDynamicImport($item)) {
                    return true;
                }
            }

            return false;
        }

        if ($path[0] !== Type::T_STRING || $path[1] === '') {
            return false;
        }

        $url = '';

        foreach ($path[2] as $part) {
            if (! \is_string($part)) {
                return false;
            }

            $url .= $part;
        }

        return ! preg_match('~^(?:https?:)?//|\\.css$~i', $url);
    }

    /**
     * Checks that `@import`, `@mixin` or `@function` is not used in a mixin,
     * a function or a control directive.
     *
     * @param string $rule
     * @param int    $start the position of the rule
     *
     * @return void
     */
    private function assertAtRuleAllowedHere($rule, $start)
    {
        $inControlDirective = false;
        $inMixin = false;
        $inFunction = false;

        for ($block = $this->env; $block !== null; $block = isset($block->parent) ? $block->parent : null) {
            switch ($block->type) {
                case Type::T_IF:
                case Type::T_ELSE:
                case Type::T_ELSEIF:
                case Type::T_EACH:
                case Type::T_FOR:
                case Type::T_WHILE:
                    $inControlDirective = true;
                    break;

                case Type::T_MIXIN:
                case Type::T_INCLUDE:
                    $inMixin = true;
                    break;

                case Type::T_FUNCTION:
                    $inFunction = true;
                    break;
            }
        }

        $message = null;

        if ($inFunction || ($rule === 'import' && ($inControlDirective || $inMixin))) {
            $message = 'This at-rule is not allowed here.';
        } elseif ($inMixin) {
            $message = $rule === 'mixin'
                ? 'Mixins may not contain mixin declarations.'
                : 'Mixins may not contain function declarations.';
        } elseif ($inControlDirective) {
            $message = $rule === 'mixin'
                ? 'Mixins may not be declared in control directives.'
                : 'Functions may not be declared in control directives.';
        }

        if ($message !== null) {
            $this->seek($start);

            throw $this->parseError($message);
        }
    }

    /**
     * Parses the list of media queries of a `@media` rule the way Dart Sass
     * does: the result is the text of the queries, with the expressions of the
     * media features and the interpolations still to evaluate.
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return true
     */
    private function mediaQueryText(&$out)
    {
        $discardComments = $this->discardComments;
        $this->discardComments = true;
        $parts = [];

        try {
            for (;;) {
                $this->whitespace();
                $this->mediaQueryInto($parts);
                $this->whitespace();

                if (! $this->matchChar(',', false)) {
                    break;
                }

                $parts[] = ', ';
            }
        } finally {
            $this->discardComments = $discardComments;
        }

        $out = [Type::T_STRING, '', $parts];

        return true;
    }

    /**
     * @param array<mixed> $parts
     *
     * @return void
     */
    private function mediaQueryInto(array &$parts)
    {
        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
            $this->mediaInParensInto($parts);
            $this->whitespace();

            foreach (['and', 'or'] as $operator) {
                if ($this->scanMediaIdentifier($operator)) {
                    $parts[] = ' ' . $operator . ' ';
                    $this->expectMediaWhitespace();
                    $this->mediaLogicSequenceInto($parts, $operator);
                    break;
                }
            }

            return;
        }

        $identifier1 = $this->mediaIdentifier();

        if ($this->isPlainMediaIdentifier($identifier1, 'not')) {
            // for example, `@media not (...) {`
            $this->expectMediaWhitespace();

            if (! $this->lookingAtMediaIdentifier()) {
                $parts[] = 'not ';
                $this->mediaOrInterpolationInto($parts);

                return;
            }
        }

        $this->whitespace();

        foreach ($identifier1 as $part) {
            $parts[] = $part;
        }

        if (! $this->lookingAtMediaIdentifier()) {
            // for example, `@media screen {`
            return;
        }

        $parts[] = ' ';
        $identifier2 = $this->mediaIdentifier();

        if ($this->isPlainMediaIdentifier($identifier2, 'and')) {
            // for example, `@media screen and ...`
            $this->expectMediaWhitespace();
            $parts[] = 'and';
        } else {
            $this->whitespace();

            foreach ($identifier2 as $part) {
                $parts[] = $part;
            }

            if (! $this->scanMediaIdentifier('and')) {
                // for example, `@media only screen {`
                return;
            }

            // for example, `@media only screen and ...`
            $this->expectMediaWhitespace();
            $parts[] = ' and';
        }

        if ($this->scanMediaIdentifier('not')) {
            // for example, `@media screen and not (...) {`
            $this->expectMediaWhitespace();
            $parts[] = ' not ';
            $this->mediaOrInterpolationInto($parts);

            return;
        }

        $parts[] = ' ';
        $this->mediaLogicSequenceInto($parts, 'and');
    }

    /**
     * @param array<mixed> $parts
     * @param string       $operator
     *
     * @return void
     */
    private function mediaLogicSequenceInto(array &$parts, $operator)
    {
        for (;;) {
            $this->mediaOrInterpolationInto($parts);
            $this->whitespace();

            if (! $this->scanMediaIdentifier($operator)) {
                return;
            }

            $this->expectMediaWhitespace();
            $parts[] = ' ' . $operator . ' ';
        }
    }

    /**
     * @param array<mixed> $parts
     *
     * @return void
     */
    private function mediaOrInterpolationInto(array &$parts)
    {
        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '#') {
            $eatWhiteDefault = $this->eatWhiteDefault;
            $this->eatWhiteDefault = false;

            try {
                if (! $this->interpolation($interpolation, false)) {
                    throw $this->parseError('expected "{".');
                }
            } finally {
                $this->eatWhiteDefault = $eatWhiteDefault;
            }

            $parts[] = $interpolation;

            return;
        }

        $this->mediaInParensInto($parts);
    }

    /**
     * @param array<mixed> $parts
     *
     * @return void
     */
    private function mediaInParensInto(array &$parts)
    {
        if (! $this->matchChar('(', false)) {
            throw $this->parseError('expected media condition in parentheses.');
        }

        $parts[] = '(';
        $this->whitespace();

        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
            // conditions in parentheses: `((a) and (b))`
            $this->mediaInParensInto($parts);
            $this->whitespace();

            if ($this->scanMediaIdentifier('and')) {
                $parts[] = ' and ';
                $this->expectMediaWhitespace();
                $this->whitespace();
                $this->mediaLogicSequenceInto($parts, 'and');
            } elseif ($this->scanMediaIdentifier('or')) {
                $parts[] = ' or ';
                $this->expectMediaWhitespace();
                $this->whitespace();
                $this->mediaLogicSequenceInto($parts, 'or');
            }

            $this->whitespace();

            if (! $this->matchChar(')', false)) {
                throw $this->parseError('expected ")".');
            }

            $this->whitespace();
            $parts[] = ')';

            return;
        }

        if ($this->scanMediaIdentifier('not')) {
            $parts[] = 'not ';
            $this->expectMediaWhitespace();
            $this->whitespace();
            $this->mediaOrInterpolationInto($parts);
            $this->whitespace();

            if (! $this->matchChar(')', false)) {
                throw $this->parseError('expected ")".');
            }

            $this->whitespace();
            $parts[] = ')';

            return;
        }

        $parts[] = $this->mediaFeatureExpression(true);

        if ($this->matchChar(':', false)) {
            $this->whitespace();
            $parts[] = ': ';
            $parts[] = $this->mediaFeatureExpression(false);
        } else {
            $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($next === '<' || $next === '>' || $next === '=') {
                $this->count++;
                $comparison = ' ' . $next;

                if ($next !== '=' && $this->matchChar('=', false)) {
                    $comparison .= '=';
                }

                $parts[] = $comparison . ' ';
                $this->whitespace();
                $parts[] = $this->mediaFeatureExpression(true);

                if ($next !== '=' && $this->matchChar($next, false)) {
                    $comparison = ' ' . $next;

                    if ($this->matchChar('=', false)) {
                        $comparison .= '=';
                    }

                    $parts[] = $comparison . ' ';
                    $this->whitespace();
                    $parts[] = $this->mediaFeatureExpression(true);
                }
            }
        }

        if (! $this->matchChar(')', false)) {
            throw $this->parseError('expected ")".');
        }

        $this->whitespace();
        $parts[] = ')';
    }

    /**
     * Parses an expression of a media feature: its result is written unquoted.
     *
     * @param bool $untilComparison whether the expression ends before `<`, `>` and `=`
     *
     * @return array<mixed>
     */
    private function mediaFeatureExpression($untilComparison)
    {
        $inParens = $this->inParens;
        $previous = $this->untilComparison;
        $this->inParens = false;
        $this->untilComparison = $untilComparison;

        try {
            if (! $this->spaceList($expression)) {
                throw $this->parseError('Expected expression.');
            }
        } finally {
            $this->inParens = $inParens;
            $this->untilComparison = $previous;
        }

        return [Type::T_INTERPOLATE, $expression, false, false];
    }

    /**
     * Parses an identifier which may contain interpolation, without the
     * whitespace following it.
     *
     * @return array<mixed>
     */
    private function mediaIdentifier()
    {
        $eatWhiteDefault = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;

        try {
            if (! $this->lookingAtMediaIdentifier() || ! $this->mixedKeyword($identifier)) {
                throw $this->parseError('Expected identifier.');
            }
        } finally {
            $this->eatWhiteDefault = $eatWhiteDefault;
        }

        foreach ($identifier as $i => $part) {
            if (\is_array($part) && $part[0] === Type::T_INTERPOLATE) {
                // the whitespace around the interpolation is not part of the identifier
                $identifier[$i][2] = $identifier[$i][3] = false;
            }
        }

        return $identifier;
    }

    /**
     * @param array<mixed> $identifier
     * @param string       $name
     *
     * @return bool
     */
    private function isPlainMediaIdentifier(array $identifier, $name)
    {
        return \count($identifier) === 1 && \is_string($identifier[0]) && strtolower($identifier[0]) === $name;
    }

    /**
     * @return bool
     */
    private function lookingAtMediaIdentifier()
    {
        return preg_match(
            '/\\G(?:#\\{|--|-?(?:[a-zA-Z_\\\\]|[^\\x00-\\x7f]|#\\{))/',
            $this->buffer,
            $m,
            0,
            $this->count
        ) === 1;
    }

    /**
     * Consumes an identifier of a media query (`and`, `or`, `not`), whatever its case.
     *
     * @param string $name
     *
     * @return bool
     */
    private function scanMediaIdentifier($name)
    {
        if (
            ! preg_match(
                '/\\G' . $name . '(?![a-zA-Z0-9_\\\\-]|[^\\x00-\\x7f])/i',
                $this->buffer,
                $m,
                0,
                $this->count
            )
        ) {
            return false;
        }

        $this->count += \strlen($name);

        return true;
    }

    /**
     * @return void
     */
    private function expectMediaWhitespace()
    {
        if (! preg_match('/\\G(?:\\s|\\/[\\/*])/', $this->buffer, $m, 0, $this->count)) {
            throw $this->parseError('Expected whitespace.');
        }

        $this->whitespace();
    }

    /**
     * Parses the condition of a `@supports` rule the way Dart Sass does.
     *
     * @return array<mixed> one of `['not', condition]`, `['operation', left, right, operator]`,
     *                      `['declaration', name, value, rawValue]`, `['function', name, arguments]`,
     *                      `['interpolation', expression]` and `['anything', contents]`
     */
    private function supportsCondition()
    {
        if ($this->scanMediaIdentifier('not')) {
            $this->whitespace();

            return ['not', $this->supportsConditionInParens()];
        }

        $condition = $this->supportsConditionInParens();
        $this->whitespace();
        $operator = null;

        while ($this->lookingAtPlainIdentifier()) {
            if ($operator !== null) {
                if (! $this->scanMediaIdentifier($operator)) {
                    throw $this->parseError(sprintf('Expected "%s".', $operator));
                }
            } elseif ($this->scanMediaIdentifier('or')) {
                $operator = 'or';
            } elseif ($this->scanMediaIdentifier('and')) {
                $operator = 'and';
            } else {
                throw $this->parseError('Expected "and".');
            }

            $this->whitespace();
            $condition = ['operation', $condition, $this->supportsConditionInParens(), $operator];
            $this->whitespace();
        }

        return $condition;
    }

    /**
     * @return array<mixed>
     */
    private function supportsConditionInParens()
    {
        if ($this->lookingAtMediaIdentifier()) {
            $identifier = $this->mediaIdentifier();

            if ($this->isPlainMediaIdentifier($identifier, 'not')) {
                throw $this->parseError('"not" is not a valid identifier here.');
            }

            if ($this->matchChar('(', false)) {
                $arguments = $this->supportsRawValue(true);

                if (! $this->matchChar(')', false)) {
                    throw $this->parseError('expected ")".');
                }

                return ['function', $identifier, $arguments];
            }

            if (\count($identifier) === 1 && \is_array($identifier[0])) {
                return ['interpolation', $identifier[0]];
            }

            throw $this->parseError('Expected @supports condition.');
        }

        if (! $this->matchChar('(', false)) {
            throw $this->parseError('expected "(".');
        }

        $this->whitespace();

        if ($this->scanMediaIdentifier('not')) {
            $this->whitespace();
            $condition = $this->supportsConditionInParens();

            if (! $this->matchChar(')', false)) {
                throw $this->parseError('expected ")".');
            }

            return ['not', $condition];
        }

        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
            $condition = $this->supportsCondition();

            if (! $this->matchChar(')', false)) {
                throw $this->parseError('expected ")".');
            }

            return $condition;
        }

        // Either a declaration (two expressions separated by a colon), or an
        // identifier followed by anything but a top-level colon.
        $nameStart = $this->count;
        $inParens = $this->inParens;
        $name = null;

        try {
            $this->inParens = false;

            if (! $this->expression($name) || ! $this->matchChar(':', false)) {
                $name = null;
            }
        } catch (ParserException $e) {
            $name = null;
        } finally {
            $this->inParens = $inParens;
        }

        if ($name !== null) {
            return $this->supportsDeclarationValue($name);
        }

        $this->seek($nameStart);
        $identifier = $this->mediaIdentifier();
        $operation = $this->trySupportsOperation($identifier);

        if ($operation !== null) {
            if (! $this->matchChar(')', false)) {
                throw $this->parseError('expected ")".');
            }

            return $operation;
        }

        $contents = $identifier;

        foreach ($this->supportsRawValue(false) as $part) {
            $contents[] = $part;
        }

        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === ':') {
            // probably meant as a declaration
            throw $this->parseError('expected ":".');
        }

        if (! $this->matchChar(')', false)) {
            throw $this->parseError('expected ")".');
        }

        return ['anything', $contents];
    }

    /**
     * @param array<mixed>|Number $name
     *
     * @return array<mixed>
     */
    private function supportsDeclarationValue($name)
    {
        $isCustomProperty = ! $name instanceof Number && (
            ($name[0] === Type::T_KEYWORD && strncmp($name[1], '--', 2) === 0)
            || ($name[0] === Type::T_STRING && $name[1] === '' && isset($name[2][0])
                && \is_string($name[2][0]) && strncmp($name[2][0], '--', 2) === 0)
        );

        if ($isCustomProperty) {
            $rawValue = $this->supportsRawValue(true);

            if (! $rawValue) {
                throw $this->parseError('Expected token.');
            }

            $condition = ['declaration', $name, null, $rawValue];
        } else {
            $this->whitespace();
            $inParens = $this->inParens;
            $this->inParens = false;

            try {
                if (! $this->valueList($value)) {
                    throw $this->parseError('Expected expression.');
                }
            } finally {
                $this->inParens = $inParens;
            }

            $condition = ['declaration', $name, $value, null];
        }

        if (! $this->matchChar(')', false)) {
            throw $this->parseError('expected ")".');
        }

        return $condition;
    }

    /**
     * Parses the operation whose first operand is an interpolation:
     * `(#{$condition} and (a: b))`.
     *
     * @param array<mixed> $identifier
     *
     * @return array<mixed>|null
     */
    private function trySupportsOperation(array $identifier)
    {
        if (\count($identifier) !== 1 || ! \is_array($identifier[0])) {
            return null;
        }

        $beforeWhitespace = $this->count;
        $this->whitespace();
        $operation = null;
        $operator = null;

        while ($this->lookingAtPlainIdentifier()) {
            if ($operator !== null) {
                if (! $this->scanMediaIdentifier($operator)) {
                    throw $this->parseError(sprintf('Expected "%s".', $operator));
                }
            } elseif ($this->scanMediaIdentifier('and')) {
                $operator = 'and';
            } elseif ($this->scanMediaIdentifier('or')) {
                $operator = 'or';
            } else {
                $this->seek($beforeWhitespace);

                return null;
            }

            $this->whitespace();
            $right = $this->supportsConditionInParens();
            $operation = [
                'operation',
                $operation !== null ? $operation : ['interpolation', $identifier[0]],
                $right,
                $operator
            ];
            $this->whitespace();
        }

        if ($operation === null) {
            $this->seek($beforeWhitespace);
        }

        return $operation;
    }

    /**
     * Parses anything up to the closing bracket of the condition, keeping it
     * as it is written apart from its interpolations.
     *
     * @param bool $allowColon whether a colon outside of brackets is part of the value
     *
     * @return list<string|array<mixed>>
     */
    private function supportsRawValue($allowColon)
    {
        $parts = [];
        $text = '';
        $brackets = [];
        $length = \strlen($this->buffer);
        $quote = null;
        $wroteNewline = false;

        while ($this->count < $length) {
            $char = $this->buffer[$this->count];

            if ($char === '\\') {
                $text .= substr($this->buffer, $this->count, 2);
                $this->count += 2;
                $wroteNewline = false;
                continue;
            }

            if ($char === '#' && isset($this->buffer[$this->count + 1]) && $this->buffer[$this->count + 1] === '{') {
                $eatWhiteDefault = $this->eatWhiteDefault;
                $this->eatWhiteDefault = false;

                try {
                    if (! $this->interpolation($interpolation, false)) {
                        throw $this->parseError('Expected expression.');
                    }
                } finally {
                    $this->eatWhiteDefault = $eatWhiteDefault;
                }

                if ($text !== '') {
                    $parts[] = $text;
                    $text = '';
                }

                $parts[] = $interpolation;
                continue;
            }

            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[' || $char === '{') {
                $brackets[] = $char === '(' ? ')' : ($char === '[' ? ']' : '}');
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                if (! $brackets) {
                    break;
                }

                if (array_pop($brackets) !== $char) {
                    throw $this->parseError(sprintf('expected "%s".', $char));
                }
            } elseif ($char === ':' && ! $allowColon && ! $brackets) {
                break;
            } elseif (
                $char === '/' && isset($this->buffer[$this->count + 1]) && $this->buffer[$this->count + 1] === '/'
                && ! $this->cssOnly
            ) {
                // a silent comment
                $this->count += strcspn($this->buffer, "\n\r\f", $this->count);
                $wroteNewline = false;
                continue;
            } elseif ($char === ' ' || $char === "\t") {
                $next = isset($this->buffer[$this->count + 1]) ? $this->buffer[$this->count + 1] : '';

                // the spaces are collapsed, apart from the indentation
                if ($wroteNewline || ! ($next === ' ' || $next === "\t" || $next === "\n" || $next === "\r" || $next === "\f")) {
                    $text .= $char;
                }

                $this->count++;
                continue;
            } elseif ($char === "\n" || $char === "\r" || $char === "\f") {
                $previous = $this->count > 0 ? $this->buffer[$this->count - 1] : '';

                if (! ($previous === "\n" || $previous === "\r" || $previous === "\f")) {
                    $text .= "\n";
                }

                $this->count++;
                $wroteNewline = true;
                continue;
            }

            $text .= $char;
            $this->count++;
            $wroteNewline = false;
        }

        if ($brackets) {
            throw $this->parseError(sprintf('expected "%s".', end($brackets)));
        }

        if ($text !== '') {
            $parts[] = $text;
        }

        return $parts;
    }

    /**
     * @return bool
     */
    private function lookingAtPlainIdentifier()
    {
        return preg_match(
            '/\\G(?:--|-?(?:[a-zA-Z_\\\\]|[^\\x00-\\x7f]))/',
            $this->buffer,
            $m,
            0,
            $this->count
        ) === 1;
    }

    /**
     * Writes a `@supports` condition as the parts of a string.
     *
     * @param array<mixed> $condition
     * @param array<mixed> $parts
     * @param string|null  $operator  the operator of the operation the condition is an operand of, in
     *                                which case it may need parentheses
     * @param bool         $isOperand
     *
     * @return void
     */
    private function serializeSupportsCondition(array $condition, array &$parts, $operator = null, $isOperand = false)
    {
        $needsParens = $isOperand && (
            $condition[0] === 'not'
            || ($condition[0] === 'operation' && ($operator === null || $operator !== $condition[3]))
        );

        if ($needsParens) {
            $parts[] = '(';
        }

        switch ($condition[0]) {
            case 'not':
                $parts[] = 'not ';
                $this->serializeSupportsCondition($condition[1], $parts, null, true);
                break;

            case 'operation':
                $this->serializeSupportsCondition($condition[1], $parts, $condition[3], true);
                $parts[] = ' ' . $condition[3] . ' ';
                $this->serializeSupportsCondition($condition[2], $parts, $condition[3], true);
                break;

            case 'declaration':
                $parts[] = [Type::T_SUPPORTS_DECLARATION, $condition[1], $condition[2], $condition[3]];
                break;

            case 'function':
                foreach ($condition[1] as $part) {
                    $parts[] = $part;
                }

                $parts[] = '(';

                foreach ($condition[2] as $part) {
                    $parts[] = $part;
                }

                $parts[] = ')';
                break;

            case 'interpolation':
                $parts[] = $condition[1];
                break;

            default:
                $parts[] = '(';

                foreach ($condition[1] as $part) {
                    $parts[] = $part;
                }

                $parts[] = ')';
                break;
        }

        if ($needsParens) {
            $parts[] = ')';
        }
    }

    /**
     * Parse supports query
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function supportsQuery(&$out)
    {
        $expressions = null;
        $parts = [];

        $s = $this->count;

        $not = $this->literal('not', 3);

        if (
            $this->matchChar('(') &&
            ($this->expression($property)) &&
            $this->literal(': ', 2) &&
            $this->valueList($value) &&
            $this->matchChar(')')
        ) {
            $support = [Type::T_STRING, '', [[Type::T_KEYWORD, ($not ? 'not ' : '') . '(']]];
            $support[2][] = $property;
            $support[2][] = [Type::T_KEYWORD, ': '];
            $support[2][] = $value;
            $support[2][] = [Type::T_KEYWORD, ')'];

            $parts[] = $support;
            $s = $this->count;
        } else {
            $this->seek($s);
        }

        if (
            $this->matchChar('(') &&
            $this->supportsQuery($subQuery) &&
            $this->matchChar(')')
        ) {
            $parts[] = [Type::T_STRING, '', [[Type::T_KEYWORD, '('], $subQuery, [Type::T_KEYWORD, ')']]];
            $s = $this->count;
        } else {
            $this->seek($s);
        }

        if (
            $this->literal('not', 3) &&
            $this->supportsQuery($subQuery)
        ) {
            $parts[] = [Type::T_STRING, '', [[Type::T_KEYWORD, 'not '], $subQuery]];
            $s = $this->count;
        } else {
            $this->seek($s);
        }

        if (
            $this->literal('selector(', 9) &&
            $this->selector($selector) &&
            $this->matchChar(')')
        ) {
            $support = [Type::T_STRING, '', [[Type::T_KEYWORD, 'selector(']]];

            $selectorList = [Type::T_LIST, '', []];

            foreach ($selector as $sc) {
                $compound = [Type::T_STRING, '', []];

                foreach ($sc as $scp) {
                    if (\is_array($scp)) {
                        $compound[2][] = $scp;
                    } else {
                        $compound[2][] = [Type::T_KEYWORD, $scp];
                    }
                }

                $selectorList[2][] = $compound;
            }

            $support[2][] = $selectorList;
            $support[2][] = [Type::T_KEYWORD, ')'];
            $parts[] = $support;
            $s = $this->count;
        } else {
            $this->seek($s);
        }

        if ($this->variable($var) or $this->interpolation($var)) {
            $parts[] = $var;
            $s = $this->count;
        } else {
            $this->seek($s);
        }

        if (
            $this->literal('and', 3) &&
            $this->genericList($expressions, 'supportsQuery', ' and', false)
        ) {
            array_unshift($expressions[2], [Type::T_STRING, '', $parts]);

            $parts = [$expressions];
            $s = $this->count;
        } else {
            $this->seek($s);
        }

        if (
            $this->literal('or', 2) &&
            $this->genericList($expressions, 'supportsQuery', ' or', false)
        ) {
            array_unshift($expressions[2], [Type::T_STRING, '', $parts]);

            $parts = [$expressions];
        } else {
            $this->seek($s);
        }

        if (\count($parts)) {
            if ($this->eatWhiteDefault) {
                $this->whitespace();
            }

            $out = [Type::T_STRING, '', $parts];

            return true;
        }

        return false;
    }

    /**
     * Parse media expression
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function mediaExpression(&$out)
    {
        $s = $this->count;
        $value = null;

        if ($this->matchChar('(') && $this->expression($feature)) {
            if ($this->matchChar(':')) {
                $this->expression($value);
            }

            if ($this->matchChar(')')) {
                $out = [Type::T_MEDIA_EXPRESSION, $feature];

                if ($value) {
                    $out[] = $value;
                }

                return true;
            }
        }

        $this->seek($s);

        return false;
    }

    /**
     * Parse argument values
     *
     * @param array<mixed> $out
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function argValues(&$out)
    {
        $discardComments = $this->discardComments;
        $this->discardComments = true;
        $untilComparison = $this->untilComparison;
        $this->untilComparison = false;

        // the spans of the arguments of this call only
        $argumentSpans = $this->swapArgumentSpans([]);

        $first = $this->count + strspn($this->buffer, " \t\n\r\f", $this->count);

        if (isset($this->buffer[$first]) && $this->buffer[$first] !== ')') {
            $count = $this->count;
            $this->count = $first;

            if (! $this->lookingAtSassExpression()) {
                // no argument starts here
                $this->noteError('expected ")".', $first);
            }

            $this->count = $count;
        }

        try {
            if ($this->genericList($list, 'argValue', ',', false)) {
                $out = \is_array($list[2]) ? array_values($list[2]) : [];
                $spans = $this->argumentSpans;

                if (\count($spans) === \count($out)) {
                    $named = [];

                    foreach ($out as $i => $argument) {
                        if (! empty($argument[0])) {
                            $name = str_replace('_', '-', $argument[0][1]);

                            if (isset($named[$name])) {
                                $this->seek($spans[$i][0]);

                                throw $this->parseError('Duplicate argument.');
                            }

                            $named[$name] = true;
                        } elseif ($named && empty($argument[2])) {
                            $this->seek($spans[$i][0]);

                            throw $this->parseError('Positional arguments must come before keyword arguments.');
                        }
                    }
                }

                if (\count($spans) === \count($out)) {
                    // an argument after a list of arguments: `a($list..., $b)`
                    $rest = null;

                    foreach ($out as $i => $argument) {
                        if (! empty($argument[2])) {
                            if ($rest !== null) {
                                break;
                            }

                            $rest = $i;
                        } elseif ($rest !== null) {
                            $isNamed = ! empty($argument[0]);
                            if ($this->sassVersion === SassVersion::V2) {
                                $this->seek($isNamed ? $spans[$i][0] : $spans[$i][1]);
                                throw $this->parseError(($isNamed ? 'Named' : 'Positional') . ' arguments must come before rest arguments.');
                            }

                            $this->warnAt(
                                ($isNamed ? 'Named' : 'Positional') . " arguments must come before rest arguments.\n"
                                . 'This will be an error in Dart Sass 2.0.0.',
                                $isNamed ? $spans[$i][0] : $spans[$i][1],
                                $spans[$i][2],
                                'misplaced-rest',
                                [
                                    $isNamed ? 'named argument' : 'positional argument',
                                    $spans[$rest][1],
                                    $spans[$rest][2],
                                    'rest argument',
                                ]
                            );

                            if (! $isNamed) {
                                // the arguments given by position come before the ones of the list
                                $positional = [];
                                $others = [];

                                foreach (\array_slice($out, $rest) as $later) {
                                    if (empty($later[0]) && empty($later[2])) {
                                        $positional[] = $later;
                                    } else {
                                        $others[] = $later;
                                    }
                                }

                                $out = array_merge(\array_slice($out, 0, $rest), $positional, $others);
                            }

                            break;
                        }
                    }
                }

                if ($this->listHadTrailingDelim) {
                    // marks the trailing comma
                    $out[] = [Type::T_NULL];
                }

                return true;
            }
        } finally {
            $this->discardComments = $discardComments;
            $this->untilComparison = $untilComparison;
            $this->swapArgumentSpans($argumentSpans);
        }

        return false;
    }

    /**
     * Replaces the spans of the arguments being parsed
     *
     * @param list<array{int, int, int}> $spans
     *
     * @return list<array{int, int, int}> the spans there were
     */
    private function swapArgumentSpans(array $spans)
    {
        $previous = $this->argumentSpans;
        $this->argumentSpans = $spans;

        return $previous;
    }

    /**
     * Parse argument value
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function argValue(&$out)
    {
        $s = $this->count;

        $keyword = null;

        if (! $this->lookingAtSassExpression()) {
            if (isset($this->buffer[$s]) && $this->buffer[$s] !== ')' && ! $this->inVarFunction) {
                // no argument: the list ends here
                $this->noteError('expected ")".', $s);
            }

            return false;
        }

        if (! $this->variable($keyword) || ! $this->matchChar(':')) {
            $this->seek($s);

            $keyword = null;
        }

        $valueStart = $this->count;

        if ($this->sassExpression($value, true, true)) {
            $out = [$keyword, $value, false];
            $this->argumentSpans[] = [$s, $valueStart, $this->endOfToken($valueStart)];
            $s = $this->count;

            if ($this->literal('...', 3)) {
                $out[2] = true;
                // where the list of arguments is written, for the warnings about its items
                $out[3] = [$valueStart, $this->endOfToken($valueStart) - 3, $this->sourceIndex];
                $out[3][1] = $valueStart + \strlen(rtrim(substr($this->buffer, $valueStart, $out[3][1] - $valueStart)));
            } else {
                $this->seek($s);
            }

            return true;
        }

        return false;
    }

    /**
     * Check if a generic directive is known to be able to allow almost any syntax or not
     * @param mixed $directiveName
     * @return bool
     */
    private function isKnownGenericDirective($directiveName)
    {
        if (\is_array($directiveName) && \is_string(reset($directiveName))) {
            $directiveName = reset($directiveName);
        }
        if (! \is_string($directiveName)) {
            return false;
        }
        if (
            \in_array($directiveName, [
            'at-root',
            'media',
            'mixin',
            'include',
            'scssphp-import-once',
            'import',
            'extend',
            'function',
            'break',
            'continue',
            'return',
            'each',
            'while',
            'for',
            'if',
            'debug',
            'warn',
            'error',
            'content',
            'else',
            'charset',
            'supports',
            // Todo
            'use',
            'forward',
            ])
        ) {
            return true;
        }
        return false;
    }

    /**
     * Whether openString() parses the value of an unknown at-rule (1), which
     * may end with the stylesheet (2)
     *
     * @var int
     */
    private $rawValueOfAtRule = 0;

    /**
     * Whether the at-rule being parsed is `@-moz-document`
     *
     * @var bool
     */
    private $inMozDocument = false;

    /**
     * Parse directive value list that considers $vars as keyword
     *
     * @param mixed        $out
     * @param string|false $endChar
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function directiveValue(&$out, $endChar = false, bool $inMozDocument = false)
    {
        $s = $this->count;

        if (\is_string($endChar)) {
            // the silent comments are not part of the value, and the value of
            // a rule without a block may end with the stylesheet
            $this->rawValueOfAtRule = $endChar === '' ? 2 : 1;
            $this->inMozDocument = $inMozDocument;

            try {
                $isString = $this->openString($endChar ? $endChar : ';', $out, null, null, true, ";}{");
            } finally {
                $this->rawValueOfAtRule = 0;
                $this->inMozDocument = false;
            }

            if ($isString) {
                if ($endChar && $this->matchChar($endChar, false)) {
                    return true;
                }
                $ss = $this->count;
                if (!$endChar && $this->end()) {
                    $this->seek($ss);
                    return true;
                }
            }
        }

        $this->seek($s);

        $allowVars = $this->allowVars;
        $this->allowVars = false;

        $res = $this->genericList($out, 'spaceList', ',');
        $this->allowVars = $allowVars;

        if ($res) {
            if ($endChar && $this->matchChar($endChar, false)) {
                return true;
            }

            if (! $endChar && $this->end()) {
                return true;
            }
        }

        $this->seek($s);

        if ($endChar && $this->matchChar($endChar, false)) {
            return true;
        }

        return false;
    }

    /**
     * Parse comma separated value list
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function valueList(&$out)
    {
        return $this->sassExpression($out);
    }

    /**
     * Parse a function call, where externals () are part of the call
     * and not of the value list
     *
     * @param mixed       $out
     * @param bool        $mandatoryEnclos
     * @param null|string $charAfter
     * @param null|bool   $eatWhiteSp
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function functionCallArgumentsList(&$out, $mandatoryEnclos = true, $charAfter = null, $eatWhiteSp = null)
    {
        $s = $this->count;

        if (
            $this->matchChar('(') &&
            $this->valueList($out) &&
            $this->matchChar(')') &&
            ($charAfter ? $this->matchChar($charAfter, $eatWhiteSp) : $this->end())
        ) {
            return true;
        }

        if (! $mandatoryEnclos) {
            $this->seek($s);

            if (
                $this->valueList($out) &&
                ($charAfter ? $this->matchChar($charAfter, $eatWhiteSp) : $this->end())
            ) {
                return true;
            }
        }

        $this->seek($s);

        return false;
    }

    /**
     * Parse space separated value list
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function spaceList(&$out)
    {
        return $this->sassExpression($out, true);
    }

    /**
     * Whether what is being parsed is a statement up to its `{` or its `;`:
     * the comments in there are not part of the output
     *
     * @var bool
     */
    private $inStatement = false;

    /**
     * Whether the last list parsed by genericList() ended with its delimiter
     *
     * @var bool
     */
    private $listHadTrailingDelim = false;

    /**
     * Parse generic list
     *
     * @param mixed  $out
     * @param string $parseItem The name of the method used to parse items
     * @param string $delim
     * @param bool   $flatten
     * @param-out ($flatten is false ? array<mixed> : array<mixed>|Number) $out
     *
     * @return bool
     */
    private function genericList(&$out, $parseItem, $delim = '', $flatten = true)
    {
        $s     = $this->count;
        $items = [];
        /** @var array<mixed>|Number|null $value */
        $value = null;

        while ($this->$parseItem($value)) {
            // what was parsed is given
            /** @var array<mixed>|Number $value */
            $trailing_delim = false;
            $items[] = $value;

            if ($delim) {
                if (! $this->literal($delim, \strlen($delim))) {
                    break;
                }

                $trailing_delim = true;
            } else {
                // if no delim watch that a keyword didn't eat the single/double quote
                // from the following starting string
                if (\is_array($value) && $value[0] === Type::T_KEYWORD) {
                    /** @var string $word */
                    $word = $value[1];

                    $last_char = substr($word, -1);

                    if (
                        \strlen($word) > 1 &&
                        ($last_char === "'" || $last_char === '"') &&
                        substr($word, -2, 1) !== '\\'
                    ) {
                        // if there is a non escaped opening quote in the keyword, this seems unlikely a mistake
                        $word = str_replace('\\' . $last_char, '\\\\', $word);
                        if (strpos($word, $last_char) < \strlen($word) - 1) {
                            continue;
                        }

                        $currentCount = $this->count;

                        // let's try to rewind to previous char and try a parse
                        $this->count--;
                        // in case the keyword also eat spaces
                        while (substr($this->buffer, $this->count, 1) !== $last_char) {
                            $this->count--;
                        }

                        /** @var array<mixed>|Number|null $nextValue */
                        $nextValue = null;
                        if ($this->$parseItem($nextValue)) {
                            assert(\is_array($nextValue) || $nextValue instanceof Number);
                            if ($nextValue[0] === Type::T_KEYWORD && $nextValue[1] === $last_char) {
                                // bad try, forget it
                                $this->seek($currentCount);
                                continue;
                            }
                            if ($nextValue[0] !== Type::T_STRING) {
                                // bad try, forget it
                                $this->seek($currentCount);
                                continue;
                            }

                            // OK it was a good idea
                            $value[1] = substr($value[1], 0, -1);
                            array_pop($items);
                            $items[] = $value;
                            $items[] = $nextValue;
                        } else {
                            // bad try, forget it
                            $this->seek($currentCount);
                            continue;
                        }
                    }
                }
            }
        }

        if (! $items) {
            $this->seek($s);

            return false;
        }

        $this->listHadTrailingDelim = $trailing_delim;

        if ($flatten && \count($items) === 1 && ! $trailing_delim) {
            $out = $items[0];
        } else {
            $out = [Type::T_LIST, $delim, $items];
        }

        return true;
    }

    /**
     * Checks that a declaration may be written at the current position: in a
     * style rule, an unknown at-rule, a mixin or the block passed to a mixin.
     *
     * @param int $start the position of the declaration
     *
     * @return void
     */
    private function assertDeclarationAllowedHere($start)
    {
        if ($this->cssOnly) {
            return;
        }

        for ($block = $this->env; $block !== null && ! empty($block->parent); $block = $block->parent) {
            switch ($block->type) {
                case Type::T_FUNCTION:
                    $this->seek($start);

                    throw $this->parseError('@function rules may not contain declarations.');

                case Type::T_MIXIN:
                case Type::T_INCLUDE:
                case Type::T_NESTED_PROPERTY:
                    return;

                case Type::T_DIRECTIVE:
                    if (! $block instanceof DirectiveBlock || $block->name !== 'supports') {
                        return;
                    }
                    break;

                case null:
                case Type::T_BLOCK:
                    if ($block->selectors !== null) {
                        return;
                    }
                    break;
            }
        }

        // only a style rule may be there
        throw $this->parseError('expected "{".');
    }

    /**
     * Logs a warning about a part of the stylesheet, as Dart Sass writes the
     * warnings of its parser: the position, the message and the excerpt.
     *
     * @param string $message
     * @param int    $start       where the part starts
     * @param int    $end         where it ends
     * @param bool|string $deprecation the identifier of the deprecation, or false
     * @param array{string, int, int, string}|null $labels the label of the part, where another part
     *                                                     starts and ends, and its label
     *
     * @return void
     */
    private function warnAt($message, $start, $end, $deprecation = true, $labels = null)
    {
        if ($this->keepsWarnings) {
            $this->parseWarnings[] = $labels !== null
                ? [$message, $start, $end, $deprecation, $labels]
                : [$message, $start, $end, $deprecation];

            return;
        }

        $buffer = $this->buffer;
        $before = substr($buffer, 0, $start);
        $newline = strrpos($before, "\n");
        $line = substr_count($before, "\n") + 1;
        $column = $start - ($newline === false ? -1 : $newline);
        $allLines = explode("\n", $buffer);
        $lastLine = $line + substr_count(substr($buffer, $start, $end - $start), "\n");
        $width = \strlen((string) $lastLine);
        $padding = str_repeat(' ', $width + 1);
        $frame = [$padding . ','];

        if ($lastLine === $line) {
            $frame[] = $line . ' | ' . $allLines[$line - 1];
            $frame[] = $padding . '| ' . str_repeat(' ', $column - 1) . str_repeat('^', max(1, $end - $start));
        } else {
            for ($i = $line; $i <= $lastLine; $i++) {
                $frame[] = str_pad((string) $i, $width + 1) . '| '
                    . ($i === $line ? '/ ' : ($i === $lastLine ? '\\ ' : '| ')) . $allLines[$i - 1];
            }
        }

        $frame[] = $padding . "'";

        $this->hasWarned = true;
        $this->logger->warn(
            'on line ' . $line . ', column ' . $column . ' of ' . ($this->sourceName !== null ? $this->sourceName : '-')
            . ": \n" . $message . "\n" . implode("\n", $frame),
            $deprecation
        );
    }

    /**
     * Matches the name of an at-rule, which is not the beginning of a longer name
     *
     * @param string    $what
     * @param int       $len
     * @param bool|null $eatWhitespace
     *
     * @return bool
     */
    private function atRule($what, $len, $eatWhitespace = null)
    {
        if (isset($this->buffer[$this->count + $len])) {
            $next = $this->buffer[$this->count + $len];

            if (ctype_alnum($next) || $next === '-' || $next === '_' || $next === '\\' || $next >= "\x80") {
                return false;
            }
        }

        return $this->literal($what, $len, $eatWhitespace);
    }

    /**
     * Parses the arguments of `@import`: URLs, each one followed by its conditions
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function importArguments(&$out)
    {
        $s = $this->count;
        $imports = [];
        $discardComments = $this->discardComments;
        $this->discardComments = true;

        try {
            return $this->importArgumentsInto($imports, $s, $out);
        } finally {
            $this->discardComments = $discardComments;
        }
    }

    /**
     * @param array<mixed> $imports
     * @param int   $s
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function importArgumentsInto(array $imports, $s, &$out)
    {
        $this->dynamicImportSpans = [];

        do {
            $this->whitespace();
            $url = null;
            $urlStart = $this->count;
            $c = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($c === 'u' || $c === 'U') {
                $isRawUrl = false;

                if (strncasecmp(substr($this->buffer, $this->count, 4), 'url(', 4) === 0) {
                    $this->count += 3;
                    $isRawUrl = $this->sassUrl($url);
                    $this->count -= $isRawUrl ? 0 : 3;
                }

                if (! $isRawUrl && ! $this->url($url)) {
                    $this->seek($s);

                    return false;
                }
            } elseif (! $this->string($url)) {
                $this->seek($s);

                return false;
            }

            $urlEnd = $this->endOfToken($urlStart);
            $this->whitespace();
            $modifiers = $this->importModifiers();

            if ($modifiers === null) {
                if ($url !== null && $this->isDynamicImport($url)) {
                    $this->dynamicImportSpans[] = [$urlStart, $urlEnd];
                    // where the stack traces say the stylesheet is loaded
                    $url['span'] = [$urlStart, $urlEnd, $this->sourceIndex];
                }

                $imports[] = $url;
            } else {
                $imports[] = [Type::T_LIST, '', [$url, [Type::T_STRING, '', $modifiers]]];
            }

            $this->whitespace();
        } while ($this->matchChar(','));

        $out = \count($imports) === 1 ? $imports[0] : [Type::T_LIST, ',', $imports];

        return true;
    }

    /**
     * Parses the conditions following the URL of a plain CSS import
     *
     * @return array<mixed>|null the parts of the text of the conditions
     */
    private function importModifiers()
    {
        $isParen = isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(';

        if (! $isParen && ! $this->lookingAtInterpolatedIdentifier()) {
            return null;
        }

        $parts = [];

        while (true) {
            if ($this->lookingAtInterpolatedIdentifier()) {
                if ($parts) {
                    $parts[] = ' ';
                }

                $identifier = $this->sassInterpolatedIdentifier();

                if ($identifier === null) {
                    throw $this->parseError('Expected identifier.');
                }

                foreach ($identifier as $part) {
                    $parts[] = $part;
                }

                $name = \count($identifier) === 1 && \is_string($identifier[0]) ? strtolower($identifier[0]) : null;

                if ($name !== 'and' && isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
                    $this->count++;

                    if ($name === 'supports') {
                        $query = $this->importSupportsQuery();
                        $isDeclaration = $query[0] === 'declaration';

                        if (! $isDeclaration) {
                            $parts[] = '(';
                        }

                        $this->serializeSupportsCondition($query, $parts);

                        if (! $isDeclaration) {
                            $parts[] = ')';
                        }
                    } else {
                        $parts[] = '(';

                        foreach ($this->supportsRawValue(true) as $part) {
                            $parts[] = $part;
                        }

                        $parts[] = ')';

                        if (! $this->matchChar(')', false)) {
                            throw $this->parseError('expected ")".');
                        }
                    }

                    $this->whitespace();
                } else {
                    $this->whitespace();

                    if ($this->matchChar(',', false)) {
                        $parts[] = ', ';
                        $query = null;
                        $this->mediaQueryText($query);

                        foreach ($query[2] as $part) {
                            $parts[] = $part;
                        }

                        return $parts;
                    }
                }
            } elseif (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
                if ($parts) {
                    $parts[] = ' ';
                }

                $query = null;
                $this->mediaQueryText($query);

                foreach ($query[2] as $part) {
                    $parts[] = $part;
                }

                return $parts;
            } else {
                return $parts;
            }
        }
    }

    /**
     * Parses the condition of `supports()` in an import, up to its closing parenthesis
     *
     * @return array<mixed>
     */
    private function importSupportsQuery()
    {
        if ($this->scanMediaIdentifier('not')) {
            $this->whitespace();
            $condition = ['not', $this->supportsConditionInParens()];
        } elseif (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
            $condition = $this->supportsCondition();
        } else {
            $start = $this->count;

            if ($this->lookingAtInterpolatedIdentifier()) {
                $identifier = $this->sassInterpolatedIdentifier();

                if ($identifier !== null && $this->matchChar('(', false)) {
                    $arguments = $this->supportsRawValue(true);

                    if (! $this->matchChar(')', false)) {
                        throw $this->parseError('expected ")".');
                    }

                    $this->whitespace();

                    if (! $this->matchChar(')', false)) {
                        throw $this->parseError('expected ")".');
                    }

                    return ['function', $identifier, $arguments];
                }

                $this->seek($start);
            }

            $name = null;
            $inParens = $this->inParens;
            $this->inParens = false;

            try {
                if (! $this->sassExpression($name)) {
                    throw $this->parseError('Expected expression.');
                }
            } finally {
                $this->inParens = $inParens;
            }

            if (! $this->matchChar(':', false)) {
                throw $this->parseError('expected ":".');
            }

            // reads the closing parenthesis too
            return $this->supportsDeclarationValue($name);
        }

        $this->whitespace();

        if (! $this->matchChar(')', false)) {
            throw $this->parseError('expected ")".');
        }

        return $condition;
    }

    /**
     * The precedence of the binary operators, as in Dart Sass
     *
     * @var array<string, int>
     */
    private static $sassPrecedence = [
        '=' => 0,
        'or' => 1,
        'and' => 2,
        '==' => 3,
        '!=' => 3,
        '<' => 4,
        '>' => 4,
        '<=' => 4,
        '>=' => 4,
        '+' => 5,
        '-' => 5,
        '*' => 6,
        '/' => 6,
        '%' => 6,
    ];

    /**
     * Parses an expression the way Dart Sass does: operands and operators by
     * precedence, then the lists separated by spaces, then by commas.
     *
     * A division is written as it is (`1/2`) when both operands are numbers
     * written as such and nothing else of the expression needs an evaluation.
     *
     * @param mixed $out
     * @param bool  $untilComma   stops before a comma which is not in parentheses
     * @param bool  $singleEquals whether `a=b` is an operation (function arguments)
     * @param bool  $bracketList  parses a list in square brackets
     * @param bool  $untilRange   stops before `to` and `through` (`@for`)
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassExpression(&$out, $untilComma = false, $singleEquals = false, $bracketList = false, $untilRange = false)
    {
        $s0 = $this->count;
        $discard = $this->discardComments;
        $wasInParens = $this->inParens;
        $untilComparison = $this->untilComparison;
        $this->discardComments = true;
        $ok = false;

        if ($bracketList) {
            $this->untilComparison = false;
        }

        try {
            $ok = $this->sassExpressionBody($out, $wasInParens, $untilComma, $singleEquals, $bracketList, $untilRange);
        } finally {
            $this->discardComments = $discard;
            $this->untilComparison = $untilComparison;

            if (! $ok) {
                $this->inParens = $wasInParens;
                $this->seek($s0);
            }
        }

        return $ok;
    }

    /**
     * @param mixed $out
     * @param bool  $wasInParens
     * @param bool  $untilComma
     * @param bool  $singleEquals
     * @param bool  $bracketList
     * @param bool  $untilRange
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassExpressionBody(&$out, $wasInParens, $untilComma, $singleEquals, $bracketList, $untilRange)
    {
        $buffer = $this->buffer;

        if ($bracketList) {
            $this->count++;
            $this->whitespace();

            if (isset($buffer[$this->count]) && $buffer[$this->count] === ']') {
                $this->count++;
                $out = [Type::T_LIST, '', []];
                $out['enclosing'] = 'bracket';

                return true;
            }
        }

        $start = $this->count;
        $commas = null;
        $slashes = null;
        $spaces = null;
        $operators = [];
        $operands = [];
        $allowSlash = true;
        $cur = null;
        $curSlash = false;
        // where the current operand starts and ends
        $curStart = $start;
        $curEnd = $start;

        while (true) {
            $this->whitespace();

            if (! isset($buffer[$this->count])) {
                break;
            }

            $pos = $this->count;
            $c = $buffer[$pos];
            $next = isset($buffer[$pos + 1]) ? $buffer[$pos + 1] : '';

            if ($untilComma && $c === ',') {
                break;
            }

            if ($this->untilComparison && ($c === '<' || $c === '>' || ($c === '=' && $next !== '='))) {
                break;
            }

            if (
                $untilRange && $c === 't' && $cur !== null
                && preg_match('/\G(?:to|through)(?![a-zA-Z0-9_\\\\-]|[^\x00-\x7f])/', $buffer, $m, 0, $pos)
            ) {
                break;
            }

            $operator = null;
            $node = null;
            $nodeSlash = false;
            $parsed = true;

            switch ($c) {
                case '(':
                    $parsed = $this->sassParentheses($node);
                    break;

                case '[':
                    $parsed = $this->sassExpression($node, false, false, true);
                    break;

                case '$':
                    $parsed = $this->variable($node);

                    if (! $parsed) {
                        $this->noteError('Expected identifier.', $pos + 1);
                    }
                    break;

                case '&':
                    if ($next === '&') {
                        $this->warnAt(
                            'In Sass, "&&" means two copies of the parent selector. '
                            . 'You probably want to use "and" instead.',
                            $pos,
                            $pos + 2,
                            false
                        );
                    }

                    $this->count++;
                    $node = [Type::T_SELF];
                    break;

                case '"':
                case "'":
                    $parsed = $this->string($node);
                    break;

                case '#':
                    $parsed = $this->sassHash($node);

                    if (! $parsed) {
                        $this->noteError('Expected identifier.', $pos + 1);
                    }
                    break;

                case '=':
                    if ($next === '=') {
                        $this->count += 2;
                        $operator = '==';
                    } elseif ($singleEquals) {
                        $this->count++;
                        $operator = '=';
                    } else {
                        break 2;
                    }
                    break;

                case '!':
                    if ($next === '=') {
                        $this->count += 2;
                        $operator = '!=';
                    } elseif (preg_match('/\G!\s*(important|default|global)(?![a-zA-Z0-9_-])/i', $buffer, $m, 0, $pos)) {
                        $this->count += \strlen($m[0]);
                        $node = [Type::T_KEYWORD, '!' . strtolower($m[1])];
                    } elseif (
                        strpos($buffer, '\\', $pos) !== false
                        && preg_match(
                            '/\G!\s*((?:[a-zA-Z]|\\\\[0-9a-fA-F]{1,6}[ \t\n\r\f]?)+)(?![a-zA-Z0-9_-])/',
                            $buffer,
                            $m,
                            0,
                            $pos
                        )
                        && strtolower((string) preg_replace_callback(
                            '/\\\\([0-9a-fA-F]{1,6})[ \t\n\r\f]?/',
                            function ($escape) {
                                $code = (int) hexdec($escape[1]);

                                return $code < 0x80 ? \chr($code) : '?';
                            },
                            $m[1]
                        )) === 'important'
                    ) {
                        // `!important` written with escapes
                        $this->count += \strlen($m[0]);
                        $node = [Type::T_KEYWORD, '!important'];
                    } else {
                        if ($next === '' || ctype_space($next)) {
                            $this->noteError('Expected "important".', $pos + 1 + strspn($buffer, " \t\n\r\f", $pos + 1));
                        }

                        break 2;
                    }
                    break;

                case '<':
                case '>':
                    $this->count++;
                    $operator = $c;

                    if ($next === '=') {
                        $this->count++;
                        $operator .= '=';
                    }
                    break;

                case '%':
                    $this->count++;

                    if ($cur === null) {
                        // `%` where an expression starts is the text
                        $node = [Type::T_KEYWORD, '%'];
                        break;
                    }

                    $this->whitespace();

                    if ($this->lookingAtSassExpression()) {
                        $operator = '%';
                    } else {
                        // not followed by an operand: the text
                        $node = [Type::T_KEYWORD, '%'];
                    }
                    break;

                case '*':
                    $this->count++;
                    $operator = $c;
                    break;

                case '-':
                    if (
                        ($next === '.' || ($next >= '0' && $next <= '9'))
                        // `1-2` is `1 - 2`, not `1 (-2)`
                        && ($cur === null || ($pos > 0 && ctype_space($buffer[$pos - 1])))
                    ) {
                        $parsed = $this->sassNumber($node);
                        $nodeSlash = true;
                    } elseif ($this->lookingAtInterpolatedIdentifier()) {
                        $parsed = $this->sassIdentifierLike($node, $nodeSlash);
                    } elseif ($cur === null) {
                        $parsed = $this->sassSingleExpression($node, $nodeSlash);
                    } else {
                        $this->count++;
                        $operator = '-';
                    }
                    break;

                case '.':
                    if ($next < '0' || $next > '9') {
                        if ($next !== '.') {
                            // after a name, the member of a module is expected
                            $afterName = $pos > 0 && $cur !== null && ! $cur instanceof Number
                                && preg_match('/[a-zA-Z0-9_-]|[^\x00-\x7f]/', $buffer[$pos - 1]);
                            $this->noteError($afterName ? 'Expected identifier.' : 'Expected digit.', $pos + 1);
                        }

                        break 2;
                    }

                    $parsed = $this->sassNumber($node);
                    $nodeSlash = true;
                    break;

                case '0':
                case '1':
                case '2':
                case '3':
                case '4':
                case '5':
                case '6':
                case '7':
                case '8':
                case '9':
                    $parsed = $this->sassNumber($node);
                    $nodeSlash = true;
                    break;

                case '+':
                case '/':
                    if ($c === '+' || $this->sassVersion === SassVersion::V1 || ($cur === null && $slashes === null)) {
                        if ($cur === null) {
                            $parsed = $this->sassSingleExpression($node, $nodeSlash);
                        } else {
                            $this->count++;
                            $operator = $c;
                        }
                        break;
                    }

                    // In Sass 2, space lists bind more tightly than slashes, then commas.
                    // no break
                case ',':
                    if ($c === '/' && $cur === null) {
                        // Consecutive separators keep an empty item, as in `a / / b`.
                        $cur = [Type::T_STRING, '', ['']];
                    }

                    // The first element of a list in parentheses may be a division
                    // written as it is: `(1/2, 3)`.
                    if ($this->inParens && $this->sassVersion === SassVersion::V1) {
                        $this->inParens = false;

                        if ($allowSlash) {
                            $this->count = $start;
                            $commas = null;
                            $spaces = null;
                            $operators = [];
                            $operands = [];
                            $cur = null;
                            $curSlash = false;
                            continue 2;
                        }
                    }

                    if ($cur === null) {
                        $this->noteError('Expected expression.', $pos);

                        return false;
                    }

                    while ($operators) {
                        $this->sassResolveOperation($operators, $operands, $cur, $curSlash, $allowSlash, $curStart, $curEnd);
                    }

                    if ($spaces !== null) {
                        $spaces[] = $cur;
                        $cur = [Type::T_LIST, '', $spaces];
                        $spaces = null;
                    }

                    if ($c === '/') {
                        $slashes[] = $cur;
                    } else {
                        if ($slashes !== null) {
                            $slashes[] = $cur;
                            $cur = [Type::T_LIST, '/', $slashes];
                            $slashes = null;
                        }
                        $commas[] = $cur;
                    }
                    $this->count++;
                    $allowSlash = true;
                    $cur = null;
                    $curSlash = false;
                    continue 2;

                default:
                    if (
                        ($c === 'a' || $c === 'o') && $cur !== null
                        && preg_match('/\G(and|or)(?![a-zA-Z0-9_\\\\-]|[^\x00-\x7f]|#\{)/', $buffer, $m, 0, $pos)
                    ) {
                        $this->count += \strlen($m[1]);
                        $operator = $m[1];
                    } elseif (
                        ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || $c === '\\' || $c >= "\x80"
                    ) {
                        if (($c === 'u' || $c === 'U') && $next === '+') {
                            $parsed = $this->sassUnicodeRange($node);
                        } else {
                            $parsed = $this->sassIdentifierLike($node, $nodeSlash);
                        }
                    } else {
                        break 2;
                    }
            }

            if ($operator !== null) {
                if ($cur === null) {
                    $this->noteError('Expected expression.', $pos);

                    return false;
                }

                $allowSlash = $allowSlash && $operator === '/';
                $precedence = self::$sassPrecedence[$operator];

                while ($operators && $operators[\count($operators) - 1][1] >= $precedence) {
                    $this->sassResolveOperation($operators, $operands, $cur, $curSlash, $allowSlash, $curStart, $curEnd);
                }

                $operators[] = [
                    $operator,
                    $precedence,
                    $pos > 0 && ctype_space($buffer[$pos - 1]),
                    isset($buffer[$this->count]) && ctype_space($buffer[$this->count]),
                ];
                $operands[] = [$cur, $curSlash, $curStart];
                $this->whitespace();
                $cur = null;
                $curStart = $this->count;

                if (! $this->sassSingleExpression($cur, $curSlash)) {
                    $this->noteError('Expected expression.', $curStart);

                    return false;
                }

                $curEnd = $this->endOfToken($curStart);

                continue;
            }

            if (! $parsed || $node === null) {
                return false;
            }

            if ($cur !== null) {
                // The first element of a list in parentheses may be a division
                // written as it is: `(1/2 3)`.
                if ($this->inParens && $this->sassVersion === SassVersion::V1) {
                    $this->inParens = false;

                    if ($allowSlash) {
                        $this->count = $start;
                        $commas = null;
                        $spaces = null;
                        $operators = [];
                        $operands = [];
                        $cur = null;
                        $curSlash = false;
                        continue;
                    }
                }

                while ($operators) {
                    $this->sassResolveOperation($operators, $operands, $cur, $curSlash, $allowSlash, $curStart, $curEnd);
                }

                $spaces[] = $cur;
                $allowSlash = true;
            }

            $cur = $node;
            $curSlash = $nodeSlash;
            $curStart = $pos;
            $curEnd = $this->endOfToken($pos);
        }

        if ($bracketList) {
            if (! isset($buffer[$this->count]) || $buffer[$this->count] !== ']') {
                $this->noteError($cur === null ? 'Expected expression.' : 'expected "]".', $this->count);

                return false;
            }

            $this->count++;
        }

        if ($cur === null && ($commas === null || $operators || $spaces !== null || $slashes !== null)) {
            $this->noteError('Expected expression.', $this->count);

            return false;
        }

        while ($operators) {
            $this->sassResolveOperation($operators, $operands, $cur, $curSlash, $allowSlash, $curStart, $curEnd);
        }

        if ($spaces !== null) {
            $spaces[] = $cur;
            $cur = [Type::T_LIST, '', $spaces];
        }

        if ($slashes !== null) {
            $slashes[] = $cur;
            $cur = [Type::T_LIST, '/', $slashes];
        }

        if ($commas !== null) {
            $this->inParens = $wasInParens;

            if ($cur !== null) {
                $commas[] = $cur;
            }

            $cur = [Type::T_LIST, ',', $commas];
        }

        if ($bracketList) {
            if (! \is_array($cur) || ($commas === null && $slashes === null && $spaces === null)) {
                $cur = [Type::T_LIST, '', [$cur]];
            }
            $cur['enclosing'] = 'bracket';
        }

        assert($cur !== null);
        $out = $cur;

        return true;
    }

    /**
     * Builds the operation of the last operator with its two operands
     *
     * @param array<mixed>        $operators
     * @param array<mixed>        $operands
     * @param mixed        $cur        the right operand, replaced by the operation
     * @param bool         $curSlash   whether $cur may be an operand of a division written as it is
     * @param bool         $allowSlash
     * @param int          $curStart   where $cur starts, replaced by where the operation starts
     * @param int          $curEnd     where $cur ends
     * @param-out array<mixed> $cur
     *
     * @return void
     */
    private function sassResolveOperation(array &$operators, array &$operands, &$cur, &$curSlash, &$allowSlash, &$curStart, $curEnd)
    {
        list($operator, , $whiteBefore, $whiteAfter) = array_pop($operators);
        list($left, $leftSlash, $leftStart) = array_pop($operands);
        $rightStart = $curStart;
        // the operation starts where its left operand starts
        $curStart = $leftStart;

        if (($operator === '+' || $operator === '-') && $whiteBefore && ! $whiteAfter && ($this->keepsWarnings || $this->sassVersion === SassVersion::V2)) {
            // `a -b`: a sign rather than an operator?
            $leftText = rtrim(substr($this->buffer, $leftStart, $rightStart - 1 - $leftStart));
            $rightText = substr($this->buffer, $rightStart, $curEnd - $rightStart);

            if ($this->sassVersion === SassVersion::V2) {
                if ($left instanceof Number) {
                    $leftText = $left->output();
                }
                if ($cur instanceof Number) {
                    $rightText = $cur->output();
                }

                $this->seek($leftStart);
                throw $this->parseError(
                    "This operation could either be parsed as:\n\n"
                    . "    $leftText $operator $rightText\n\nor:\n\n"
                    . "    $leftText ($operator$rightText)\n\n"
                    . "Add a space after $operator to make it a binary operation or wrap it in parentheses to\n"
                    . "make it a unary operation.\n\n"
                    . 'More info and automated migrator: https://sass-lang.com/d/strict-unary'
                );
            }

            $this->warnAt(
                "This operation is parsed as:\n\n"
                . '    ' . $leftText . ' ' . $operator . ' ' . $rightText . "\n\n"
                . "but you may have intended it to mean:\n\n"
                . '    ' . $leftText . ' (' . $operator . $rightText . ")\n\n"
                . 'Add a space after ' . $operator . " to clarify that it's meant to be a binary operation, or wrap\n"
                . "it in parentheses to make it a unary operation. This will be an error in future\n"
                . "versions of Sass.\n\n"
                . 'More info and automated migrator: https://sass-lang.com/d/strict-unary',
                $leftStart,
                $curEnd,
                'strict-unary'
            );
        }

        if ($allowSlash && ! $this->inParens && $operator === '/' && $leftSlash && $curSlash) {
            $cur = [Type::T_EXPRESSION, '/', $left, $cur, false, $whiteBefore, $whiteAfter, true];
            $cur['span'] = [$leftStart, $curEnd, $this->sourceIndex];
            $curSlash = true;

            return;
        }

        $cur = [Type::T_EXPRESSION, $operator, $left, $cur, $this->inParens, $whiteBefore, $whiteAfter, false];

        if ($operator === '/') {
            $cur['span'] = [$leftStart, $curEnd, $this->sourceIndex];
        }

        $curSlash = false;
        $allowSlash = false;
    }

    /**
     * Parses one operand of an expression
     *
     * @param mixed $out
     * @param bool  $slash whether the operand is a number written as such
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassSingleExpression(&$out, &$slash)
    {
        $slash = false;

        if (! isset($this->buffer[$this->count])) {
            return false;
        }

        $c = $this->buffer[$this->count];
        $next = isset($this->buffer[$this->count + 1]) ? $this->buffer[$this->count + 1] : '';

        switch ($c) {
            case '(':
                return $this->sassParentheses($out);

            case '[':
                return $this->sassExpression($out, false, false, true);

            case '$':
                if (! $this->variable($out)) {
                    $this->noteError('Expected identifier.', $this->count + 1);

                    return false;
                }

                return true;

            case '&':
                $this->count++;
                $out = [Type::T_SELF];

                return true;

            case '"':
            case "'":
                return $this->string($out);

            case '#':
                return $this->sassHash($out);

            case '.':
                if ($next < '0' || $next > '9') {
                    if ($next !== '.') {
                        $this->noteError('Expected digit.', $this->count + 1);
                    }

                    return false;
                }

                $slash = true;

                return $this->sassNumber($out);

            case '+':
            case '-':
                if ($next === '.' || ($next >= '0' && $next <= '9')) {
                    $slash = true;

                    return $this->sassNumber($out);
                }

                if ($c === '-' && $this->lookingAtInterpolatedIdentifier()) {
                    return $this->sassIdentifierLike($out, $slash);
                }

                // no break
            case '/':
                $s = $this->count;
                $this->count++;
                $this->whitespace();
                $inner = null;
                $innerSlash = false;

                if (! $this->sassSingleExpression($inner, $innerSlash)) {
                    if ($c === '/') {
                        $this->noteError('Expected expression.', $this->count);
                    }
                    $this->seek($s);

                    return false;
                }

                $out = [Type::T_UNARY, $c, $inner, $this->inParens];

                return true;
        }

        if ($c >= '0' && $c <= '9') {
            $slash = true;

            return $this->sassNumber($out);
        }

        if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || $c === '\\' || $c >= "\x80") {
            if (($c === 'u' || $c === 'U') && $next === '+') {
                return $this->sassUnicodeRange($out);
            }

            return $this->sassIdentifierLike($out, $slash);
        }

        return false;
    }

    /**
     * The position after the token which was just parsed, without the spaces
     * following it
     *
     * @param int $start the position of the token
     *
     * @return int
     */
    private function endOfToken($start)
    {
        $end = $this->count;
        $buf = $this->buffer;

        while ($end > $start && $buf[$end - 1] <= ' ') {
            $ch = $buf[$end - 1];

            if ($ch !== ' ' && $ch !== "\n" && $ch !== "\t" && $ch !== "\r" && $ch !== "\f" && $ch !== "\v") {
                break;
            }

            $end--;
        }

        return $end;
    }

    /**
     * Whether an expression starts at the current position
     *
     * @return bool
     */
    private function lookingAtSassExpression()
    {
        if (! isset($this->buffer[$this->count])) {
            return false;
        }

        $c = $this->buffer[$this->count];
        $next = isset($this->buffer[$this->count + 1]) ? $this->buffer[$this->count + 1] : '';

        if ($c === '.') {
            return $next !== '.';
        }

        if ($c === '!') {
            return $next === '' || $next === 'i' || $next === 'I' || ctype_space($next);
        }

        return strpos('(/[\'"#+-\\$&%', $c) !== false
            || ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || $c >= "\x80"
            || ($c >= '0' && $c <= '9');
    }

    /**
     * Whether an identifier which may contain interpolation starts at the current position
     *
     * @return bool
     */
    private function lookingAtInterpolatedIdentifier()
    {
        $buffer = $this->buffer;
        $i = $this->count;

        if (! isset($buffer[$i])) {
            return false;
        }

        $c = $buffer[$i];

        if ($c === '-') {
            $i++;

            if (! isset($buffer[$i])) {
                return false;
            }

            $c = $buffer[$i];

            if ($c === '-') {
                return true;
            }
        }

        if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || $c === '\\' || $c >= "\x80") {
            return true;
        }

        return $c === '#' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '{';
    }

    /**
     * Parses what is in parentheses: a map, a list, or an expression
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassParentheses(&$out)
    {
        $s = $this->count;
        $wasInParens = $this->inParens;
        $untilComparison = $this->untilComparison;
        $this->inParens = true;
        $this->untilComparison = false;
        $ok = false;

        try {
            $ok = $this->sassParenthesesBody($out);
        } finally {
            $this->inParens = $wasInParens;
            $this->untilComparison = $untilComparison;

            if (! $ok) {
                $this->seek($s);
            }
        }

        return $ok;
    }

    /**
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassParenthesesBody(&$out)
    {
        if ($this->cssOnly) {
            // an expression in parentheses is only allowed in a calculation
            $inside = $this->count + 1 + strspn($this->buffer, " \t\n\r\f", $this->count + 1);
            $c = isset($this->buffer[$inside]) ? $this->buffer[$inside] : '';

            if ($c === ')' || $c === ',' || $c === '') {
                $this->seek($inside);

                throw $this->parseError('Expected expression.');
            }

            if (preg_match('/\G[a-zA-Z_-][a-zA-Z0-9_-]*(?=:)/', $this->buffer, $m, 0, $inside)) {
                $this->seek($inside + \strlen($m[0]));

                throw $this->parseError('expected ")".');
            }

            throw $this->parseError("Parentheses aren't allowed in plain CSS.");
        }

        $this->count++;
        $this->whitespace();

        if (! $this->lookingAtSassExpression()) {
            if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
                $this->noteError('expected ")".', $this->count);

                return false;
            }

            $this->count++;
            $out = [Type::T_LIST, '', []];
            $out['enclosing'] = 'parent';

            return true;
        }

        $first = null;

        if (! $this->sassExpression($first, true)) {
            return false;
        }

        $c = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

        if ($c === ':') {
            $this->count++;
            $this->whitespace();

            return $this->sassMap($first, $out);
        }

        if ($c === ')') {
            $this->count++;

            if (! $first instanceof Number && $first[0] === Type::T_LIST && empty($first['enclosing'])) {
                $first['enclosing'] = 'parent';
            } elseif ($first instanceof Number) {
                // the number as it is, written in parentheses
                $first = [Type::T_UNARY, '+', $first, true];
                $first['paren'] = true;
                $first['parenNumber'] = true;
            } elseif (
                $first[0] === Type::T_EXPRESSION || $first[0] === Type::T_UNARY
                || $first[0] === Type::T_FUNCTION_CALL || $first[0] === Type::T_VARIABLE
            ) {
                // written in parentheses, for the messages quoting the expression
                $first['paren'] = true;
            }

            $out = $first;

            return true;
        }

        if ($c !== ',') {
            $this->noteError('expected ")".', $this->count);

            return false;
        }

        $this->count++;
        $this->whitespace();
        $items = [$first];

        while ($this->lookingAtSassExpression()) {
            $item = null;

            if (! $this->sassExpression($item, true)) {
                return false;
            }

            $items[] = $item;

            if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ',') {
                break;
            }

            $this->count++;
            $this->whitespace();
        }

        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
            $this->noteError('expected ")".', $this->count);

            return false;
        }

        $this->count++;
        $out = [Type::T_LIST, ',', $items];
        $out['enclosing'] = 'parent';

        return true;
    }

    /**
     * Parses a map, after its first key and the colon
     *
     * @param array<mixed>|Number $first
     * @param mixed        $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function sassMap($first, &$out)
    {
        $keys = [$first];
        $values = [];
        $value = null;

        if (! $this->sassExpression($value, true)) {
            return false;
        }

        $values[] = $value;

        while (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === ',') {
            $this->count++;
            $this->whitespace();

            if (! $this->lookingAtSassExpression()) {
                break;
            }

            $key = null;
            $value = null;

            if (! $this->sassExpression($key, true)) {
                return false;
            }

            if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ':') {
                $this->noteError('expected ":".', $this->count);

                return false;
            }

            $this->count++;
            $this->whitespace();

            if (! $this->sassExpression($value, true)) {
                return false;
            }

            $keys[] = $key;
            $values[] = $value;
        }

        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
            $this->noteError('expected ")".', $this->count);

            return false;
        }

        $this->count++;

        // the keys which are written as they are cannot be there twice
        $seen = [];

        foreach ($keys as $key) {
            $id = null;

            if ($key instanceof Number) {
                $id = 'number:' . $key->output();
            } elseif ($key[0] === Type::T_KEYWORD && \is_string($key[1])) {
                $id = 'keyword:' . $key[1];
            } elseif ($key[0] === Type::T_STRING && \count($key[2]) === 1 && \is_string($key[2][0])) {
                $id = 'string:' . $key[2][0];
            }

            if ($id === null) {
                continue;
            }

            if (isset($seen[$id])) {
                throw $this->parseError('Duplicate key.');
            }

            $seen[$id] = true;
        }

        $out = [Type::T_MAP, $keys, $values];

        return true;
    }

    /**
     * Parses a number with its unit
     *
     * @param mixed $out
     * @param-out Number $out
     *
     * @return bool
     */
    private function sassNumber(&$out)
    {
        $buffer = $this->buffer;

        if (! preg_match('/\G[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?/', $buffer, $m, 0, $this->count)) {
            if (preg_match('/\G[+-]?\.(?!\.)/', $buffer, $m, 0, $this->count)) {
                $this->noteError('Expected digit.', $this->count + \strlen($m[0]));
            }

            return false;
        }

        $i = $this->count + \strlen($m[0]);
        $unit = '';
        $c = isset($buffer[$i]) ? $buffer[$i] : '';

        if ($c === '.' && (! isset($buffer[$i + 1]) || $buffer[$i + 1] !== '.')) {
            // a dot is followed by the decimals
            $this->noteError('Expected digit.', $i + 1);
        }

        if ($c === '%') {
            $unit = '%';
            $i++;
        } elseif (
            ($c !== '-' || ! isset($buffer[$i + 1]) || $buffer[$i + 1] !== '-')
            && preg_match(
                '/\G-?(?:[a-zA-Z_]|[^\x00-\x7f]|\\\\[0-9a-fA-F]{1,6}[ \t]?|\\\\[^\n\r\f])'
                . '(?:[a-zA-Z0-9_]|[^\x00-\x7f]|-(?![0-9.])|\\\\[0-9a-fA-F]{1,6}[ \t]?|\\\\[^\n\r\f])*/',
                $buffer,
                $u,
                0,
                $i
            )
        ) {
            $unit = $u[0];
            $i += \strlen($unit);

            if (strpos($unit, '\\') !== false) {
                // the unit is an identifier: its escapes are the characters they stand for
                $unit = (string) preg_replace_callback(
                    '/\\\\(?:([0-9a-fA-F]{1,6})[ \t]?|(.))/su',
                    function ($m) {
                        $char = isset($m[2]) ? $m[2] : Util::mbChr((int) hexdec($m[1]));

                        if (preg_match('/^(?:[a-zA-Z0-9_-]|[^\x00-\x7f])$/', $char)) {
                            return $char;
                        }

                        $code = \strlen($char) === 1 ? \ord($char) : 0x80;

                        return $code <= 0x1F || $code === 0x7F ? '\\' . dechex($code) . ' ' : '\\' . $char;
                    },
                    $unit
                );
            }
        }

        $this->count = $i;
        $text = $m[0];

        if ($text[0] === '+') {
            $text = substr($text, 1);
        }

        // Preserve the spelling of unsigned literals without an exponent.
        $literal = strpbrk($text, 'eE') === false && $text[0] !== '-' && is_numeric($text);
        $out = new Node\Number($literal ? $text : (float) $text, $unit);

        return true;
    }

    /**
     * Parses what starts with a hash: a color, an identifier or an interpolation
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassHash(&$out)
    {
        $slash = false;

        if (isset($this->buffer[$this->count + 1]) && $this->buffer[$this->count + 1] === '{') {
            return $this->sassIdentifierLike($out, $slash);
        }

        $first = isset($this->buffer[$this->count + 1]) ? $this->buffer[$this->count + 1] : '';
        $isColor = false;

        if ($first >= '0' && $first <= '9') {
            $isColor = $this->color($out);
        } elseif (
            // an identifier made of hexadecimal digits only
            preg_match('/\G#([0-9a-fA-F]{3,8})(?![a-zA-Z0-9_\\\\-]|[^\x00-\x7f]|#\{)/', $this->buffer, $m, 0, $this->count)
            && \in_array(\strlen($m[1]), [3, 4, 6, 8], true)
        ) {
            $this->count += \strlen($m[0]);
            $out = [Type::T_KEYWORD, $m[0]];
            $isColor = true;
        }

        if ($isColor) {
            $digits = \strlen($out[1]) - 1;

            if ($digits === 4 || $digits === 8) {
                // a color with an alpha channel is not written in hexadecimal
                $hex = substr($out[1], 1);

                if ($digits === 4) {
                    $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
                }

                $out = [
                    Type::T_COLOR,
                    hexdec(substr($hex, 0, 2)),
                    hexdec(substr($hex, 2, 2)),
                    hexdec(substr($hex, 4, 2)),
                    hexdec(substr($hex, 6, 2)) / 255,
                ];
            }

            return true;
        }

        $s = $this->count;
        $this->count++;
        $parts = $this->sassInterpolatedIdentifier();

        if ($parts === null) {
            $this->seek($s);

            return false;
        }

        if (\count($parts) === 1 && \is_string($parts[0])) {
            $out = [Type::T_KEYWORD, '#' . $parts[0]];
        } else {
            array_unshift($parts, '#');
            $out = [Type::T_STRING, '', $parts];
        }

        return true;
    }

    /** @internal Returns the canonical CSS identifier, or null for invalid syntax. */
    public static function canonicalIdentifier(string $text): ?string
    {
        if ($text === '' || str_contains($text, '#{')) {
            return null;
        }

        return (new self(__METHOD__))->readIdentifier($text);
    }

    private function readIdentifier(string $text): ?string
    {
        $this->buffer = $text;
        $this->count = 0;
        $parts = $this->sassInterpolatedIdentifier();

        return $this->count === \strlen($text) && isset($parts[0]) && \is_string($parts[0]) ? $parts[0] : null;
    }

    /**
     * Parses an identifier which may contain interpolation
     *
     * @return array<mixed>|null the parts of the identifier, null when there is none
     */
    private function sassInterpolatedIdentifier()
    {
        $buffer = $this->buffer;
        $s = $this->count;
        $i = $s;
        $parts = [];
        $text = '';
        $c = isset($buffer[$i]) ? $buffer[$i] : '';
        $inBody = false;

        if ($c === '-') {
            $text = '-';
            $i++;
            $c = isset($buffer[$i]) ? $buffer[$i] : '';

            if ($c === '-') {
                $text = '--';
                $i++;
                $inBody = true;
            }
        }

        while (true) {
            if ($inBody) {
                $length = strspn($buffer, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-', $i);

                if ($length) {
                    $text .= substr($buffer, $i, $length);
                    $i += $length;
                }
            }

            $c = isset($buffer[$i]) ? $buffer[$i] : '';

            if ($c >= "\x80" || (! $inBody && (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_'))) {
                $text .= $c;
                $i++;
            } elseif ($c === '\\') {
                $this->count = $i + 1;
                $escaped = $this->sassEscape($i, ! $inBody && ($text === '' || $text === '-'));

                if ($escaped !== null) {
                    $text .= $escaped;
                    $i = $this->count;
                } elseif ($inBody) {
                    break;
                } else {
                    $this->count = $s;

                    return null;
                }
            } elseif ($c === '#' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '{') {
                $this->count = $i;
                $oldWhite = $this->eatWhiteDefault;
                $this->eatWhiteDefault = false;
                $inter = null;

                try {
                    $isInterpolation = $this->interpolation($inter, false);
                } finally {
                    $this->eatWhiteDefault = $oldWhite;
                }

                if (! $isInterpolation) {
                    $this->count = $s;

                    return null;
                }

                if ($inter === [Type::T_SELF]) {
                    $inter = [Type::T_INTERPOLATE, $inter, false, false];
                }

                if ($text !== '') {
                    $parts[] = $text;
                    $text = '';
                }

                $parts[] = $inter;
                $i = $this->count;
            } elseif ($inBody) {
                break;
            } else {
                $this->count = $s;

                return null;
            }

            $inBody = true;
        }

        if ($text !== '') {
            $parts[] = $text;
        }

        $this->count = $i;

        return $parts;
    }

    /**
     * Reads the escape sequence at the given position of an identifier, and
     * moves after it
     *
     * @param int  $i               the position of the backslash
     * @param bool $identifierStart whether this is the first character of the identifier
     *
     * @return string|null the character, or its escape sequence when it cannot be part of an identifier as it is
     */
    private function sassEscape($i, $identifierStart)
    {
        $buffer = $this->buffer;

        if (! isset($buffer[$i + 1]) || $buffer[$i + 1] === "\n" || $buffer[$i + 1] === "\r" || $buffer[$i + 1] === "\f") {
            return null;
        }

        if (preg_match('/\G\\\\([0-9a-fA-F]{1,6})[ \t\n\r\f]?/', $buffer, $m, 0, $i)) {
            $code = (int) hexdec($m[1]);
            $this->count = $i + \strlen($m[0]);

            if ($code === 0 || ($code >= 0xD800 && $code <= 0xDFFF) || $code > 0x10FFFF) {
                // not a character: the replacement character stands for it
                $code = 0xFFFD;
            }

            $char = $code >= 0x80 ? Util::mbChr($code) : \chr($code);
        } else {
            $char = preg_match('/\G\\\\(.)/su', $buffer, $m, 0, $i) ? $m[1] : $buffer[$i + 1];
            $code = \strlen($char) === 1 ? \ord($char) : 0x80;
            $this->count = $i + 1 + \strlen($char);
        }

        $isDigit = $code >= 0x30 && $code <= 0x39;
        $isNameStart = $code >= 0x80 || $code === 0x5F || ($code >= 0x41 && $code <= 0x5A) || ($code >= 0x61 && $code <= 0x7A);

        if ($isNameStart || (! $identifierStart && ($isDigit || $code === 0x2D))) {
            return $char;
        }

        if ($code <= 0x1F || $code === 0x7F || ($identifierStart && $isDigit)) {
            return '\\' . dechex($code) . ' ';
        }

        return '\\' . $char;
    }

    /**
     * Parses what starts like an identifier: a keyword, a function call, the
     * member of a module, or a string made of identifiers and interpolations
     *
     * @param mixed $out
     * @param bool  $slash whether the result is a calculation
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function sassIdentifierLike(&$out, &$slash)
    {
        $buffer = $this->buffer;
        $s = $this->count;
        $slash = false;
        $plain = null;

        if (
            isset($buffer[$s + 1]) && $buffer[$s] === '\\' && $buffer[$s + 1] === '0'
            && preg_match('/\G\\\\0[ \t\n\r\f]?(?![a-zA-Z0-9_\\\\-]|[^\x00-\x7f]|#\{)/', $buffer, $m, 0, $s)
        ) {
            // `\0` alone, which hacks for old browsers use, is kept
            $this->count = $s + \strlen($m[0]);
            $out = [Type::T_KEYWORD, '\\0 '];

            return true;
        }

        if (preg_match('/\G-{0,2}[a-zA-Z_][a-zA-Z0-9_-]*/', $buffer, $m, 0, $s)) {
            $end = $s + \strlen($m[0]);
            $after = isset($buffer[$end]) ? $buffer[$end] : '';

            if (
                $after !== '\\' && $after < "\x80"
                && ($after !== '#' || ! isset($buffer[$end + 1]) || $buffer[$end + 1] !== '{')
            ) {
                $plain = $m[0];
                $this->count = $end;
            }
        }

        if ($plain === null) {
            $parts = $this->sassInterpolatedIdentifier();

            if ($parts === null) {
                return false;
            }

            if (\count($parts) === 1 && \is_string($parts[0])) {
                $plain = $parts[0];
            } else {
                return $this->sassInterpolatedIdentifierLike($parts, $out);
            }
        }

        if ($plain === 'not' && ! $this->cssOnly) {
            $this->whitespace();
            $inner = null;
            $innerSlash = false;
            $parenOperand = isset($buffer[$this->count]) && $buffer[$this->count] === '(';

            if (! $this->sassSingleExpression($inner, $innerSlash)) {
                $this->seek($s);

                return false;
            }

            $out = [Type::T_UNARY, 'not', $inner, $this->inParens];

            if ($parenOperand) {
                // for the messages quoting the expression
                $out['parenOperand'] = true;
            }

            return true;
        }

        $next = isset($buffer[$this->count]) ? $buffer[$this->count] : '';

        if (($next === '(' || $next === ':') && $this->specialFunction($plain, $s, $out)) {
            return true;
        }

        if ($next === '(') {
            if (strtolower($plain) === 'url' && $this->sassUrl($out)) {
                return true;
            }

            if ($this->func($plain, $out)) {
                // A calculation is written with the slash, unlike the result of a function:
                // min(), max(), round() and abs() are also Sass functions.
                $slash = $out[0] === Type::T_CALCULATION
                    && $out[1] !== 'min' && $out[1] !== 'max' && $out[1] !== 'round' && $out[1] !== 'abs';
                $out['span'] = [$s, $this->endOfToken($s), $this->sourceIndex];

                return true;
            }

            $this->seek($s);

            return false;
        }

        if ($next === ':' && strtolower($plain) === 'progid' && ! $this->cssOnly) {
            // `progid:` is followed by a name and its arguments
            $afterName = $this->count + 1
                + strspn($buffer, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ.', $this->count + 1);

            if (! isset($buffer[$afterName]) || $buffer[$afterName] !== '(') {
                $this->noteError('expected "(".', $afterName);
            }
        }

        if ($next === ':' && strtolower($plain) === 'progid') {
            $this->count = $s;

            if ($this->progid($out)) {
                return true;
            }

            $this->count = $s + \strlen($plain);
        }

        if ($next === '.' && isset($buffer[$this->count + 1]) && $buffer[$this->count + 1] !== '.') {
            // Namespaced module member access, e.g. `math.div(...)` or `math.$pi`.
            $ss = $this->count;
            $this->count++;
            $member = null;

            if ($this->matchChar('$', false) && $this->keyword($member, false)) {
                $this->assertPublicMember($member);

                if ($this->allowVars) {
                    $out = [Type::T_VARIABLE, $plain . '.' . $member];
                } else {
                    $out = [Type::T_KEYWORD, $plain . '.$' . $member];
                }

                return true;
            }

            $this->seek($ss);
            $this->count++;

            if ($this->keyword($member, false)) {
                $afterMember = $this->count;

                if ($this->func($plain . '.' . $member, $out)) {
                    $this->assertPublicMember($member);
                    $out['span'] = [$s, $this->endOfToken($s), $this->sourceIndex];

                    return true;
                }

                if (! $this->cssOnly) {
                    // the member of a module which is not a variable is a function
                    $this->noteError('expected "(".', $afterMember);
                }
            }

            $this->seek($ss);
        }

        $out = $plain === 'null' && ! $this->cssOnly ? [Type::T_NULL] : [Type::T_KEYWORD, $plain];

        return true;
    }

    /**
     * Builds the string of an identifier containing interpolation, which may be
     * the name of a plain CSS function
     *
     * @param array<mixed> $parts
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function sassInterpolatedIdentifierLike(array $parts, &$out)
    {
        foreach ($parts as $i => $part) {
            if (! \is_string($part) && $part[0] !== Type::T_INTERPOLATE) {
                $parts[$i] = [Type::T_INTERPOLATE, $part, false, false];
            }
        }

        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
            $s = $this->count;
            $this->count++;
            $this->whitespace();
            $args = [];

            $this->argValues($args);

            if ($this->matchChar(')', false)) {
                $values = [];

                foreach ($args as $arg) {
                    if (isset($arg[1])) {
                        $values[] = $arg[1];
                    }
                }

                $parts[] = '(';
                $parts[] = [Type::T_LIST, ',', $values];
                $parts[] = ')';
            } else {
                $this->seek($s);
                $this->count++;
                $str = null;

                if ($this->stringUntilClosingDelimiter('(', ')', $str, false)) {
                    $parts[] = '(';

                    if (! empty($str)) {
                        $parts[] = $str;
                    }

                    $parts[] = ')';
                } else {
                    $this->seek($s);
                }
            }
        }

        $out = [Type::T_STRING, '', $parts];

        return true;
    }

    /**
     * Parses the functions whose content is not made of expressions: `type()`,
     * `element()`, `expression()`, `progid:...()`, and with a vendor prefix
     * `calc()` and `url()`. The parser is after the name.
     *
     * @param string $name
     * @param int    $start where the name starts
     * @param mixed  $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function specialFunction($name, $start, &$out)
    {
        $lower = strtolower($name);
        $normalized = (string) preg_replace('/^-[^-]+-/', '', $lower);
        $vendored = $normalized !== $lower;
        $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';
        $s = $this->count;

        if ($vendored && $this->sassVersion === SassVersion::V2 && \in_array($normalized, ['url', 'expression', 'progid'], true)) {
            return false;
        }

        if ($normalized === 'progid') {
            if ($next !== ':' || ! preg_match('/\G:[a-zA-Z.]*\(/', $this->buffer, $m, 0, $this->count)) {
                return false;
            }

            $this->count += \strlen($m[0]);
            $value = $this->declarationValue(true, false, true);
            $this->expectIfChar(')');
            $out = [Type::T_STRING, '', array_merge([$lower . $m[0]], $value[2], [')'])];

            if ($vendored) {
                $this->warnAt(
                    'Vendor-prefixed progid:...() functions will no longer be supported in a future release of Dart '
                    . "Sass. To preserve current behavior:\n\n"
                    . '#{' . $this->quotedSource($lower . substr($this->buffer, $s, $this->count - $s)) . "}\n\n"
                    . 'More info: https://sass-lang.com/d/function-name',
                    $start,
                    $this->count,
                    'function-name'
                );
            }

            return true;
        }

        if ($next !== '(') {
            return false;
        }

        if ($normalized === 'url') {
            if (! $vendored) {
                return false;
            }

            // whether the content is an expression
            $this->count++;

            try {
                $argument = null;
                $this->whitespace();
                $invalidSassScript = ! $this->valueList($argument);
            } catch (ParserException $e) {
                $invalidSassScript = true;
            }

            $this->seek($s);

            if (! $this->sassUrl($out)) {
                $this->seek($s);

                return false;
            }

            if ($invalidSassScript) {
                $this->warnAt(
                    'Vendor-prefixed url() functions will no longer have special parsing in a future release of '
                    . 'Dart Sass. Once that happens, this argument will be parsed as SassScript. To preserve '
                    . "current behavior:\n\n"
                    // (Dart Sass writes the name it does not have)
                    . 'null(#{' . $this->quotedSource('url' . substr($this->buffer, $s, $this->count - $s)) . "})\n\n"
                    . 'More info: https://sass-lang.com/d/function-name',
                    $start,
                    $this->count,
                    'function-name'
                );
            }

            return true;
        }

        $whatWillHappen = null;

        if ($lower === 'type' && ! $this->cssOnly) {
            // the function of CSS, kept as it is written
        } elseif ($normalized === 'expression' && $vendored) {
            $this->count++;

            try {
                $argument = null;
                $this->whitespace();

                if (! $this->matchChar(')')) {
                    if ($this->valueList($argument) && isset($this->buffer[$this->count]) && $this->buffer[$this->count] === ')') {
                        $whatWillHappen = $this->isPlainCssExpression($argument) ? null : 'be parsed as SassScript';
                    } else {
                        $whatWillHappen = 'no longer be valid syntax';
                    }
                }
            } catch (ParserException $e) {
                $whatWillHappen = 'no longer be valid syntax';
            }

            $this->seek($s);
        } elseif (! (($normalized === 'calc' && $vendored) || $normalized === 'expression' || $normalized === 'element')) {
            return false;
        }

        $this->count++;
        $contentStart = $this->count;
        $value = $this->declarationValue(true, false, true);
        $contentEnd = $this->count;
        $this->expectIfChar(')');
        $out = [Type::T_STRING, '', array_merge([$lower . '('], $value[2], [')'])];

        if ($whatWillHappen !== null) {
            $this->warnAt(
                'Vendor-prefixed ' . $normalized . '() functions will no longer have special parsing in a future '
                . 'release of Dart Sass. Once that happens, this argument will ' . $whatWillHappen . '. To preserve '
                . "current behavior:\n\n"
                . $lower . '(#{' . $this->quotedSource(substr($this->buffer, $contentStart, $contentEnd - $contentStart)) . "})\n\n"
                . 'More info: https://sass-lang.com/d/function-name',
                $start,
                $this->count,
                'function-name'
            );
        }

        return true;
    }

    /**
     * A text as a quoted string of a stylesheet
     *
     * @param string $text
     *
     * @return string
     */
    private function quotedSource($text)
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $text) . '"';
    }

    /**
     * Whether an expression is one of plain CSS: without variable, operation
     * or anything else only Sass understands
     *
     * @param array<mixed>|Node\Number $node
     *
     * @return bool
     */
    private function isPlainCssExpression($node)
    {
        if ($node instanceof Node\Number) {
            return true;
        }

        switch ($node[0]) {
            case Type::T_KEYWORD:
            case Type::T_STRING:
            case Type::T_COLOR:
                return true;

            case Type::T_LIST:
                if (! empty($node['enclosing']) && $node['enclosing'] !== 'bracket') {
                    return false;
                }

                foreach ($node[2] as $item) {
                    if (! $this->isPlainCssExpression($item)) {
                        return false;
                    }
                }

                return true;

            case Type::T_FUNCTION_CALL:
                foreach (\is_array($node[2]) ? $node[2] : [] as $argument) {
                    if (! empty($argument[0]) || ! empty($argument[2]) || ! isset($argument[1]) || ! $this->isPlainCssExpression($argument[1])) {
                        return false;
                    }
                }

                return \is_string($node[1]) && strpos($node[1], '.') === false;

            case Type::T_EXPRESSION:
                return $node[1] === '/' && ! empty($node[7])
                    && $this->isPlainCssExpression($node[2]) && $this->isPlainCssExpression($node[3]);

            default:
                return false;
        }
    }

    /**
     * Parses the content of `url()` when it is not a quoted string or an expression
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function sassUrl(&$out)
    {
        $buffer = $this->buffer;
        $s = $this->count;
        $i = $s + 1;
        $i += strspn($buffer, " \t\n\r\f", $i);
        $parts = ['url('];
        $text = '';

        while (true) {
            if (! isset($buffer[$i])) {
                return false;
            }

            $c = $buffer[$i];

            if ($c === '\\' && isset($buffer[$i + 1])) {
                // an escape is written in its shortest form
                if (preg_match('/\G\\\\([0-9a-fA-F]{1,6})[ \t\n\r\f]?/', $buffer, $m, 0, $i)) {
                    $code = (int) hexdec($m[1]);
                    $char = Util::mbChr($code);
                    $i += \strlen($m[0]);
                } else {
                    $char = preg_match('/\G\\\\(.)/su', $buffer, $m, 0, $i) ? $m[1] : $buffer[$i + 1];
                    $code = \strlen($char) === 1 ? \ord($char) : 0x80;
                    $i += 1 + \strlen($char);
                }

                if ($code >= 0x80 || ctype_alnum($char) || $char === '_' || $char === '-') {
                    $text .= $char;
                } elseif ($code <= 0x1F || $code === 0x7F) {
                    $text .= '\\' . dechex($code) . ' ';
                } else {
                    $text .= '\\' . $char;
                }
            } elseif ($c === '#' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '{') {
                $this->count = $i;
                $oldWhite = $this->eatWhiteDefault;
                $this->eatWhiteDefault = false;
                $inter = null;

                try {
                    $isInterpolation = $this->interpolation($inter, false);
                } finally {
                    $this->eatWhiteDefault = $oldWhite;
                }

                if (! $isInterpolation) {
                    $this->count = $s;

                    return false;
                }

                if ($inter === [Type::T_SELF]) {
                    $inter = [Type::T_INTERPOLATE, $inter, false, false];
                }

                if ($text !== '') {
                    $parts[] = $text;
                    $text = '';
                }

                $parts[] = $inter;
                $i = $this->count;
            } elseif ($c === '!' || $c === '#' || $c === '%' || $c === '&' || ($c >= '*' && $c <= '~') || $c >= "\x80") {
                $text .= $c;
                $i++;
            } elseif ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\f") {
                $i += strspn($buffer, " \t\n\r\f", $i);

                if (! isset($buffer[$i]) || $buffer[$i] !== ')') {
                    $this->count = $s;

                    return false;
                }
            } elseif ($c === ')') {
                $i++;
                break;
            } else {
                $this->count = $s;

                return false;
            }
        }

        $parts[] = $text . ')';
        $this->count = $i;
        $out = [Type::T_STRING, '', $parts];

        return true;
    }

    /**
     * Parses a unicode range: `U+26`, `U+0-7F`, `U+4??`
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function sassUnicodeRange(&$out)
    {
        $buffer = $this->buffer;
        $s = $this->count;
        $i = $s + 2;
        $digits = strspn($buffer, '0123456789abcdefABCDEF', $i);
        $i += $digits;
        $marks = strspn($buffer, '?', $i);
        $i += $marks;

        if ($digits + $marks === 0) {
            throw $this->parseError('Expected hex digit or "?".');
        }

        if ($digits + $marks > 6) {
            throw $this->parseError('Expected at most 6 digits.');
        }

        if (! $marks && isset($buffer[$i]) && $buffer[$i] === '-') {
            $i++;
            $digits = strspn($buffer, '0123456789abcdefABCDEF', $i);
            $i += $digits;

            if ($digits === 0) {
                throw $this->parseError('Expected hex digit.');
            }

            if ($digits > 6) {
                throw $this->parseError('Expected at most 6 digits.');
            }
        }

        if (! $marks && isset($buffer[$i])) {
            $c = $buffer[$i];

            if (
                ctype_alnum($c) || $c === '_' || $c === '-' || $c === '\\' || $c >= "\x80"
                || ($c === '#' && isset($buffer[$i + 1]) && $buffer[$i + 1] === '{')
            ) {
                throw $this->parseError('Expected end of identifier.');
            }
        }

        $out = [Type::T_KEYWORD, substr($buffer, $s, $i - $s)];
        $this->count = $i;

        return true;
    }

    /**
     * Parse expression
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     *
     * @phpstan-impure
     */
    private function expression(&$out)
    {
        return $this->sassExpression($out, true);
    }

    /**
     * Parse left-hand side of subexpression
     *
     * @param array<mixed>|Number $lhs
     * @param int                 $minP
     *
     * @return array<mixed>|Number
     */
    private function expHelper($lhs, $minP)
    {
        $operators = static::$operatorPattern;

        $ss = $this->count;
        $whiteBefore = isset($this->buffer[$this->count - 1]) &&
            ctype_space($this->buffer[$this->count - 1]);

        while (
            ! (
                $this->untilComparison && isset($this->buffer[$this->count])
                && ($this->buffer[$this->count] === '<' || $this->buffer[$this->count] === '>')
            )
            && $this->match($operators, $m, false) && static::$precedence[strtolower($m[1])] >= $minP
        ) {
            $whiteAfter = isset($this->buffer[$this->count]) &&
                ctype_space($this->buffer[$this->count]);
            $varAfter = isset($this->buffer[$this->count]) &&
                $this->buffer[$this->count] === '$';

            $this->whitespace();

            $op = $m[1];

            if ($op[0] === 'a' || $op[0] === 'A' || $op[0] === 'o' || $op[0] === 'O') {
                // the operators `and` and `or` are case-sensitive
                if ($op !== 'and' && $op !== 'or') {
                    break;
                }

                // and they are not the beginning of an identifier (`original`)
                if (
                    ! $whiteAfter && isset($this->buffer[$this->count])
                    && preg_match('/[a-zA-Z0-9_\\\\-]|[^\x00-\x7f]/', $this->buffer[$this->count])
                ) {
                    break;
                }
            }

            // don't turn negative numbers into expressions
            if ($op === '-' && $whiteBefore && ! $whiteAfter && ! $varAfter) {
                break;
            }

            if (! $this->value($rhs) && ! $this->expression($rhs)) {
                break;
            }

            if ($op === '-' && ! $whiteAfter && $rhs[0] === Type::T_KEYWORD) {
                break;
            }

            // consume higher-precedence operators on the right-hand side
            $rhs = $this->expHelper($rhs, static::$precedence[strtolower($op)] + 1);

            $lhs = [Type::T_EXPRESSION, $op, $lhs, $rhs, $this->inParens, $whiteBefore, $whiteAfter];

            $ss = $this->count;
            $whiteBefore = isset($this->buffer[$this->count - 1]) &&
                ctype_space($this->buffer[$this->count - 1]);
        }

        $this->seek($ss);

        return $lhs;
    }

    /**
     * Parse value
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function value(&$out)
    {
        if (! isset($this->buffer[$this->count])) {
            return false;
        }

        $s = $this->count;
        $char = $this->buffer[$this->count];

        if (
            $this->literal('url(', 4) &&
            $this->match('data:([a-z]+)\/([a-z0-9.+-]+);base64,', $m, false)
        ) {
            $len = strspn(
                $this->buffer,
                'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwyxz0123456789+/=',
                $this->count
            );

            $this->count += $len;

            if ($this->matchChar(')')) {
                $content = substr($this->buffer, $s, $this->count - $s);
                $out = [Type::T_KEYWORD, $content];

                return true;
            }
        }

        $this->seek($s);

        if (
            $this->literal('url(', 4, false) &&
            $this->match('\s*(\/\/[^\s\)]+)\s*', $m)
        ) {
            $content = 'url(' . $m[1];

            if ($this->matchChar(')')) {
                $content .= ')';
                $out = [Type::T_KEYWORD, $content];

                return true;
            }
        }

        $this->seek($s);

        // not
        if ($char === 'n' && ! $this->cssOnly && substr($this->buffer, $this->count, 3) === 'not' && $this->literal('not', 3, false)) {
            if (
                $this->whitespace() &&
                $this->value($inner)
            ) {
                $out = [Type::T_UNARY, 'not', $inner, $this->inParens];

                return true;
            }

            $this->seek($s);

            if ($this->parenValue($inner)) {
                $out = [Type::T_UNARY, 'not', $inner, $this->inParens];

                return true;
            }

            $this->seek($s);
        }

        // addition
        if ($char === '+') {
            $this->count++;

            $follow_white = $this->whitespace();

            if ($this->value($inner)) {
                $out = [Type::T_UNARY, '+', $inner, $this->inParens];

                return true;
            }

            if ($follow_white) {
                $out = [Type::T_KEYWORD, $char];
                return  true;
            }

            $this->seek($s);

            return false;
        }

        // negation
        if ($char === '-') {
            if ($this->customProperty($out)) {
                return true;
            }

            $this->count++;

            $follow_white = $this->whitespace();

            if ($this->variable($inner) || $this->unit($inner) || $this->parenValue($inner)) {
                $out = [Type::T_UNARY, '-', $inner, $this->inParens];

                return true;
            }

            if (
                $this->keyword($inner) &&
                ! $this->func($inner, $out)
            ) {
                $out = [Type::T_UNARY, '-', [Type::T_KEYWORD, $inner], $this->inParens];

                return true;
            }

            if ($follow_white) {
                $out = [Type::T_KEYWORD, $char];

                return  true;
            }

            $this->seek($s);
        }

        // paren
        if ($char === '(' && $this->parenValue($out)) {
            return true;
        }

        if ($char === '#') {
            if ($this->interpolation($out) || $this->color($out)) {
                return true;
            }

            $this->count++;

            if ($this->keyword($keyword)) {
                $out = [Type::T_KEYWORD, '#' . $keyword];

                return true;
            }

            $this->count--;
        }

        if ($this->matchChar('&', true)) {
            $out = [Type::T_SELF];

            return true;
        }

        if ($char === '$' && $this->variable($out)) {
            return true;
        }

        if ($char === 'p' && $this->progid($out)) {
            return true;
        }

        if (($char === '"' || $char === "'") && $this->string($out)) {
            return true;
        }

        if ($this->unit($out)) {
            return true;
        }

        // unicode range with wildcards
        if (
            $this->literal('U+', 2) &&
            $this->match('\?+|([0-9A-F]+(\?+|(-[0-9A-F]+))?)', $m, false)
        ) {
            $unicode = explode('-', $m[0]);
            if (\strlen(reset($unicode)) <= 6 && \strlen(end($unicode)) <= 6) {
                $out = [Type::T_KEYWORD, 'U+' . $m[0]];

                return true;
            }
            $this->count -= \strlen($m[0]) + 2;
        }

        if ($this->keyword($keyword, false)) {
            // Namespaced module member access, e.g. `math.div(...)` or `math.$pi`.
            if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '.') {
                $ss = $this->count;
                $this->count++;

                if ($this->matchChar('$', false) && $this->keyword($member, false)) {
                    $this->assertPublicMember($member);

                    if ($this->allowVars) {
                        $out = [Type::T_VARIABLE, $keyword . '.' . $member];
                    } else {
                        $out = [Type::T_KEYWORD, $keyword . '.$' . $member];
                    }
                    $this->whitespace();

                    return true;
                }

                $this->seek($ss);
                $this->count++;

                if ($this->keyword($member, false) && $this->func($keyword . '.' . $member, $out)) {
                    $this->assertPublicMember($member);

                    return true;
                }

                $this->seek($ss);
            }

            if ($this->func($keyword, $out)) {
                return true;
            }

            $this->whitespace();

            if ($keyword === 'null') {
                $out = [Type::T_NULL];
            } else {
                $out = [Type::T_KEYWORD, $keyword];
            }

            return true;
        }

        return false;
    }

    /**
     * Parse parenthesized value
     *
     * @param mixed $out
     * @param-out array<mixed>|Number $out
     *
     * @return bool
     */
    private function parenValue(&$out)
    {
        $s = $this->count;

        $inParens = $this->inParens;
        $untilComparison = $this->untilComparison;

        if ($this->matchChar('(')) {
            if ($this->matchChar(')')) {
                $out = [Type::T_LIST, '', []];

                return true;
            }

            $this->inParens = true;
            $this->untilComparison = false;

            try {
                $isExpression = $this->expression($exp) && $this->matchChar(')');
            } finally {
                $this->untilComparison = $untilComparison;
            }

            if ($isExpression) {
                // a number in parentheses is not a number as it is written: see the division
                $out = $exp instanceof Number ? [Type::T_UNARY, '+', $exp, true] : $exp;
                $this->inParens = $inParens;

                return true;
            }
        }

        $this->inParens = $inParens;
        $this->seek($s);

        return false;
    }

    /**
     * Parse "progid:"
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function progid(&$out)
    {
        $s = $this->count;

        if (! preg_match('/\Gprogid:[a-zA-Z.]*\(/i', $this->buffer, $m, 0, $s)) {
            return false;
        }

        $this->count += \strlen($m[0]);
        $value = $this->declarationValue(true);

        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
            throw $this->parseError('expected ")".');
        }

        $this->count++;
        $out = [Type::T_STRING, '', array_merge([$m[0]], $value[2], [')'])];

        return true;
    }

    /**
     * Parse function call
     *
     * @param string $name
     * @param mixed  $func
     * @param-out array<mixed> $func
     *
     * @return bool
     */
    private function func($name, &$func)
    {
        $s = $this->count;

        if ($this->matchChar('(')) {
            $lowerName = strtolower($name);

            $calculationError = null;

            if (isset(self::CALCULATION_FUNCTIONS[$lowerName]) && $this->rawCalculations === 0) {
                // Calculations have their own syntax. What does not follow it is a
                // call of the function of that name: the Sass function for min(),
                // max(), round() and abs() (`min($list...)`), a function of the
                // stylesheet for the other ones.
                $ss = $this->count;
                $calculationArgs = [];
                $this->calculationError = null;

                if (
                    ($this->matchChar(')') || ($this->calculationArguments($calculationArgs) && $this->matchChar(')')))
                ) {
                    $end = $this->count;
                    $func = [Type::T_CALCULATION, $lowerName, $calculationArgs];
                    $func['span'] = [$s - \strlen($name), $end, $this->sourceIndex];

                    if (! $this->cssOnly) {
                        // a function of the stylesheet with that name is called instead
                        $this->seek($ss);
                        $callArgs = [];

                        try {
                            if (($this->matchChar(')') || ($this->argValues($callArgs) && $this->matchChar(')'))) && $this->count === $end) {
                                $func['call'] = $callArgs;
                            }
                        } catch (ParserException $e) {
                            // only a calculation
                        }

                        $this->seek($end);
                    }

                    return true;
                }

                $error = $this->calculationError;
                $this->calculationError = null;
                $this->seek($ss);

                if ($lowerName === 'calc' || $lowerName === 'clamp') {
                    if ($error !== null) {
                        throw $this->parseError($error);
                    }

                    throw $this->calculationSyntaxError($ss);
                }

                if (self::CALCULATION_FUNCTIONS[$lowerName] === false) {
                    // not a Sass function either: an error unless the stylesheet defines it
                    $calculationError = $error !== null ? $error : "This expression can't be used in a calculation.";
                }
            }

            if ($lowerName === 'if') {
                if ($name === 'if') {
                    // The function of Sass: `if($condition, $if-true, $if-false)`. What is
                    // not a list of arguments is the expression of CSS.
                    $ss = $this->count;
                    $args = [];

                    try {
                        $isLegacy = $this->matchChar(')') || ($this->argValues($args) && $this->matchChar(')'));
                    } catch (ParserException $e) {
                        $isLegacy = false;
                    }

                    if ($isLegacy) {
                        $func = [Type::T_FUNCTION_CALL, $name, $args];

                        if ($this->keepsWarnings && ! $this->cssOnly) {
                            // the compiler writes the message, with the expressions as it writes them
                            $start = $s - \strlen($name);
                            $this->parseWarnings[] = [null, $start, $this->endOfToken($start), 'if-function', $args];
                        }

                        return true;
                    }

                    $this->seek($ss);
                }

                $this->cssIfExpression($func);

                return true;
            }

            if ($name === 'alpha' && $this->argumentList($args)) {
                $func = [Type::T_FUNCTION, $name, [Type::T_STRING, '', $args]];

                return true;
            }

            if ($name !== 'expression' && ! preg_match('/^(-[a-z]+-)?calc$/', $name)) {
                $ss = $this->count;

                // the conditions of plain CSS imports are kept as they are written
                $isSupportsCondition = $lowerName === 'supports';
                $this->rawCalculations += $isSupportsCondition ? 1 : 0;

                $inVarFunction = $this->inVarFunction;
                $this->inVarFunction = $lowerName === 'var';

                try {
                    $hasArgs = $this->argValues($args);
                } finally {
                    $this->rawCalculations -= $isSupportsCondition ? 1 : 0;
                    $this->inVarFunction = $inVarFunction;
                }

                if (
                    $hasArgs &&
                    $this->matchChar(')')
                ) {
                    if (
                        $lowerName === 'var' && \count($args) === 2 && $args[1][0] === Type::T_NULL
                        && empty($args[0][0]) && empty($args[0][2])
                    ) {
                        // `var(--name, )` has an empty fallback
                        $args[1] = [null, [Type::T_STRING, '', ['']], false];
                    }

                    $func = [Type::T_FUNCTION_CALL, $name, $args];

                    if ($calculationError !== null) {
                        $func['calculationError'] = $calculationError;
                    }

                    return true;
                }

                if (
                    $this->sassVersion === SassVersion::V2
                    && preg_match('/^-[^-]+-(?:url|expression)$/', $lowerName)
                    && ($this->buffer[$this->count] ?? '') !== ')'
                ) {
                    throw $this->parseError('expected ")".');
                }

                $this->seek($ss);

                if (
                    $lowerName === 'var'
                    && isset($this->buffer[$this->count]) && $this->buffer[$this->count] !== ')'
                    && ! $this->hasCalculationInterpolation()
                ) {
                    throw $this->cssOnly ? $this->parseError('Expected expression.') : $this->notedOr('expected ")".');
                }
            }

            if ($this->matchChar(')')) {
                // no argument
                $func = [Type::T_FUNCTION_CALL, $name, []];

                return true;
            }

            // Only the special functions of CSS have a content which is not made of
            // expressions; `min()`, `max()` and `clamp()` when they use interpolation.
            if (preg_match('/^(?:-[a-z]+-)?(?:calc|element|expression)$/', $lowerName)) {
                // anything with matching brackets
                $value = $this->declarationValue(true);

                if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
                    throw $this->parseError('expected ")".');
                }

                $this->count++;
                $this->whitespace();
                $func = [Type::T_FUNCTION_CALL, $name, $value[2] ? [[null, $value]] : []];

                return true;
            }

            if (
                preg_match('/^(?:-[a-z]+-)?(?:env|var)$|^(?:min|max|clamp|url)$/', $lowerName) &&
                // (not what an expression of the arguments was found to be wrong with)
                ! (($lowerName === 'min' || $lowerName === 'max') && $this->softError !== null && $this->softError[0] > $s) &&
                $this->stringUntilClosingDelimiter('(', ')', $str)
            ) {
                $args = [];

                if (! empty($str)) {
                    $args[] = [null, [Type::T_STRING, '', [$str]]];
                }

                $func = [Type::T_FUNCTION_CALL, $name, $args];

                return true;
            }
        }

        $this->seek($s);

        return false;
    }

    /**
     * Parse function call argument list
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function argumentList(&$out)
    {
        $s = $this->count;
        $this->matchChar('(');

        $args = [];

        while ($this->keyword($var)) {
            if (
                // `alpha(opacity=50)`: the name is an identifier
                preg_match('/^[a-zA-Z]+$/', $var) &&
                $this->matchChar('=') &&
                $this->expression($exp)
            ) {
                $args[] = [Type::T_STRING, '', [$var . '=']];
                $arg = $exp;
            } else {
                break;
            }

            $args[] = $arg;

            if (! $this->matchChar(',')) {
                break;
            }

            $args[] = [Type::T_STRING, '', [', ']];
        }

        if (! $this->matchChar(')') || ! $args) {
            $this->seek($s);

            return false;
        }

        $out = $args;

        return true;
    }

    /**
     * Parse mixin/function definition  argument list
     *
     * @param mixed $out
     * @param-out list<array{string, array<mixed>|Number|null, bool}> $out
     *
     * @return bool
     */
    private function argumentDef(&$out)
    {
        $s = $this->count;
        $hasParens = $this->matchChar('(');

        $args = [];

        $names = [];

        while ($this->variable($var)) {
            $arg = [$var[1], null, false];
            $parameterName = str_replace('_', '-', $var[1]);

            if (isset($names[$parameterName])) {
                throw $this->parseError('Duplicate parameter.');
            }

            $names[$parameterName] = true;

            $ss = $this->count;

            if (
                $this->matchChar(':') &&
                $this->genericList($defaultVal, 'expression', '', true)
            ) {
                $arg[1] = $defaultVal;
            } else {
                $this->seek($ss);
            }

            $ss = $this->count;

            if ($this->literal('...', 3)) {
                $sss = $this->count;

                // a comma may follow the last parameter
                $this->matchChar(',');

                if (! $this->matchChar(')')) {
                    throw $this->notedOr('expected ")".');
                }

                $arg[2] = true;

                $this->seek($sss);
            } else {
                $this->seek($ss);
            }

            $args[] = $arg;

            if (! $this->matchChar(',')) {
                break;
            }
        }

        if (! $this->matchChar(')')) {
            if ($hasParens) {
                throw $this->notedOr('expected ")".');
            }

            $this->seek($s);

            return false;
        }

        $out = $args;

        return true;
    }

    /**
     * Parse map
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function map(&$out)
    {
        $s = $this->count;

        if (! $this->matchChar('(')) {
            return false;
        }

        $keys = [];
        $values = [];

        while (
            $this->genericList($key, 'expression', '', true) &&
            $this->matchChar(':') &&
            $this->genericList($value, 'expression', '', true)
        ) {
            $keys[] = $key;
            $values[] = $value;

            if (! $this->matchChar(',')) {
                break;
            }
        }

        if (! $keys || ! $this->matchChar(')')) {
            $this->seek($s);

            return false;
        }

        // the keys which are written as they are cannot be there twice
        $seen = [];

        foreach ($keys as $key) {
            $id = null;

            if ($key instanceof Number) {
                $id = 'number:' . $key->output();
            } elseif ($key[0] === Type::T_KEYWORD && \is_string($key[1])) {
                $id = 'keyword:' . $key[1];
            } elseif ($key[0] === Type::T_STRING && \count($key[2]) === 1 && \is_string($key[2][0])) {
                $id = 'string:' . $key[2][0];
            }

            if ($id === null) {
                continue;
            }

            if (isset($seen[$id])) {
                throw $this->parseError('Duplicate key.');
            }

            $seen[$id] = true;
        }

        $out = [Type::T_MAP, $keys, $values];

        return true;
    }

    /**
     * Parse color
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function color(&$out)
    {
        $s = $this->count;

        if ($this->match('(#([0-9a-f]+)\b)', $m)) {
            if (\in_array(\strlen($m[2]), [3,4,6,8])) {
                $out = [Type::T_KEYWORD, $m[0]];

                return true;
            }

            $this->seek($s);

            return false;
        }

        return false;
    }

    /**
     * Parse number with unit
     *
     * @param mixed $unit
     * @param-out Number $unit
     *
     * @return bool
     */
    private function unit(&$unit)
    {
        $s = $this->count;

        if ($this->match('([0-9]*(\.)?[0-9]+)([%a-zA-Z]+)?', $m, false)) {
            if (\strlen($this->buffer) === $this->count || ! ctype_digit($this->buffer[$this->count])) {
                $this->whitespace();

                $unit = new Node\Number($m[1], empty($m[3]) ? '' : $m[3]);

                return true;
            }

            $this->seek($s);
        }

        return false;
    }

    /**
     * Parse string
     *
     * @param mixed $out
     * @param bool  $keepDelimWithInterpolation
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function string(&$out, $keepDelimWithInterpolation = false)
    {
        $s = $this->count;

        if ($this->matchChar('"', false)) {
            $delim = '"';
        } elseif ($this->matchChar("'", false)) {
            $delim = "'";
        } else {
            return false;
        }

        $content = [];
        $oldWhite = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;
        $hasInterpolation = false;

        while ($this->matchString($m, $delim)) {
            if ($m[1] !== '') {
                $content[] = $m[1];
            }

            if ($m[2] === '#{') {
                $this->count -= \strlen($m[2]);

                if ($this->interpolation($inter, false)) {
                    $content[] = $inter;
                    $hasInterpolation = true;
                } else {
                    $this->count += \strlen($m[2]);
                    $content[] = '#{'; // ignore it
                }
            } elseif ($m[2] === "\r" || $m[2] === "\n" || $m[2] === "\f") {
                // a string ends on its line
                $this->count -= 1;

                throw $this->parseError('Expected ' . $delim . '.');
            } elseif ($m[2] === '\\') {
                if (
                    $this->literal("\r\n", 2, false) ||
                    $this->matchChar("\r", false) ||
                    $this->matchChar("\n", false) ||
                    $this->matchChar("\f", false)
                ) {
                    // this is a continuation escaping, to be ignored
                } elseif ($this->matchEscapeCharacter($c)) {
                    $content[] = $c;
                } else {
                    throw $this->parseError('Unterminated escape sequence');
                }
            } else {
                $this->count -= \strlen($delim);
                break; // delim
            }
        }

        $this->eatWhiteDefault = $oldWhite;

        if ($this->literal($delim, \strlen($delim))) {
            if ($hasInterpolation && ! $keepDelimWithInterpolation) {
                $delim = '"';
            }

            $out = [Type::T_STRING, $delim, $content];

            return true;
        }

        $this->seek($s);

        return false;
    }

    /**
     * @param string $out
     * @param bool   $inKeywords
     *
     * @return bool
     */
    private function matchEscapeCharacter(&$out, $inKeywords = false)
    {
        $s = $this->count;
        if ($this->match('[a-f0-9]', $m, false)) {
            $hex = $m[0];

            for ($i = 5; $i--;) {
                if ($this->match('[a-f0-9]', $m, false)) {
                    $hex .= $m[0];
                } else {
                    break;
                }
            }

            // CSS allows Unicode escape sequences to be followed by a delimiter space
            // (necessary in some cases for shorter sequences to disambiguate their end)
            $this->matchChar(' ', false);

            $value = (int) hexdec($hex);

            if (!$inKeywords && ($value == 0 || ($value >= 0xD800 && $value <= 0xDFFF) || $value > 0x10FFFF)) {
                $out = "\xEF\xBF\xBD"; // "\u{FFFD}" but with a syntax supported on PHP 5
            } elseif ($value < 0x20) {
                $out = Util::mbChr($value);
            } else {
                $out = Util::mbChr($value);
            }

            return true;
        }

        if ($this->match('.', $m, false)) {
            if ($inKeywords && \in_array($m[0], ["'",'"','@','&',' ','\\',':','/','%'])) {
                $this->seek($s);
                return false;
            }
            $out = $m[0];

            return true;
        }

        return false;
    }

    /**
     * Parse keyword or interpolation
     *
     * @param array<mixed> $out
     * @param bool  $restricted
     *
     * @return bool
     */
    private function mixedKeyword(&$out, $restricted = false)
    {
        $parts = [];

        $oldWhite = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;

        for (;;) {
            if ($restricted ? $this->restrictedKeyword($key) : $this->keyword($key)) {
                $parts[] = $key;
                continue;
            }

            if ($this->interpolation($inter)) {
                $parts[] = $inter;
                continue;
            }

            break;
        }

        $this->eatWhiteDefault = $oldWhite;

        if (! $parts) {
            return false;
        }

        if ($this->eatWhiteDefault) {
            $this->whitespace();
        }

        $out = $parts;

        return true;
    }

    /**
     * The contents may be empty, but the closing delimiter is required.
     *
     * @param mixed $out
     */
    private function stringUntilClosingDelimiter(string $open, string $close, &$out, ?bool $eatWhitespace = null): bool
    {
        $this->openString($close, $out, $open);

        return $this->matchChar($close, $eatWhitespace);
    }

    /**
     * Parse an unbounded string stopped by $end
     *
     * @param string $end
     * @param mixed  $out
     * @param string $nestOpen
     * @param string $nestClose
     * @param bool   $rtrim
     * @param string $disallow
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function openString($end, &$out, $nestOpen = null, $nestClose = null, $rtrim = true, $disallow = null)
    {
        $oldWhite = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;

        if ($nestOpen && ! $nestClose) {
            $nestClose = $end;
        }

        $patt = ($disallow ? '[^' . $this->pregQuote($disallow) . ']' : '.');
        $patt = '(' . $patt . '*?)([\'"]|#\{|'
            . $this->pregQuote($end) . '|'
            . (($nestClose && $nestClose !== $end) ? $this->pregQuote($nestClose) . '|' : '')
            . ($this->rawValueOfAtRule ? '\/\/|' : '')
            . ($this->rawValueOfAtRule === 2 ? '\s*\z|' : '')
            . static::$commentPattern . ')';

        $rawValueOfAtRule = $this->rawValueOfAtRule;
        $nestingLevel = 0;
        $afterSilentComment = false;
        $raw = '';

        $content = [];

        while ($this->match($patt, $m, false)) {
            if ($rawValueOfAtRule && ! $this->inMozDocument && isset($m[1]) && strpos($m[1], ' ') !== false) {
                // Several spaces are one, except in the indentation of a line.
                $m[1] = (string) preg_replace_callback(
                    '/(?<![ \t\n\r\f])[ \t]+(?=([ \t\n\r\f])?)/',
                    function ($spaces) {
                        if (isset($spaces[1])) {
                            return '';
                        }

                        return substr($spaces[0], -1);
                    },
                    $m[1]
                );
            }

            if (isset($m[1]) && $m[1] !== '') {
                if ($afterSilentComment && $content && \is_string(end($content))) {
                    $content[\count($content) - 1] .= $m[1];
                } else {
                    $content[] = $m[1];
                }

                if ($nestOpen) {
                    $nestingLevel += substr_count($m[1], $nestOpen);
                }
            }

            $afterSilentComment = false;
            $tok = $m[2];

            if ($rawValueOfAtRule) {
                // what was read, to know whether a URL is being read
                $raw .= $m[1] . ($tok === '#{' ? 'x' : '');
            }

            $this->count -= \strlen($tok);

            if ($tok === $end && ! $nestingLevel) {
                break;
            }

            if ($rawValueOfAtRule) {
                $inUrl = $tok === '//' && preg_match(
                    '/(?:(?:u|\\\\0{0,4}[57]5\s?)(?:r|\\\\0{0,4}[57]2\s?)(?:l|\\\\0{0,4}[46]c\s?)|url-prefix'
                    . ($this->inMozDocument ? '|domain' : '') . ')\([^)\s]*$/i',
                    $raw
                );

                if ($tok === '//' && ! $inUrl) {
                    // a silent comment, up to the end of its line
                    $this->count += strcspn($this->buffer, "\n\r\f", $this->count);
                    $afterSilentComment = true;
                    continue;
                }

                if ($rawValueOfAtRule === 2 && trim($tok) === '') {
                    // the end of the stylesheet ends the value
                    $tok = $end;
                    break;
                }
            }

            if ($tok === $nestClose) {
                $nestingLevel--;
            }

            if (($tok === "'" || $tok === '"') && $this->string($str, true)) {
                $content[] = $str;
                continue;
            }

            if ($tok === '#{' && $this->interpolation($inter)) {
                $content[] = $inter;
                continue;
            }

            $content[] = $tok;
            $this->count += \strlen($tok);
        }

        $this->eatWhiteDefault = $oldWhite;

        if (! $content || $tok !== $end) {
            return false;
        }

        // trim the end
        if ($rtrim && \is_string(end($content))) {
            $content[\count($content) - 1] = rtrim(end($content));
        }

        $out = [Type::T_STRING, '', $content];

        return true;
    }

    /**
     * Parser interpolation
     *
     * @param mixed $out
     * @param bool  $lookWhite save information about whitespace before and after
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function interpolation(&$out, $lookWhite = true)
    {
        $oldWhite = $this->eatWhiteDefault;
        $allowVars = $this->allowVars;
        $this->allowVars = true;
        $this->eatWhiteDefault = true;

        $s = $this->count;
        $untilComparison = $this->untilComparison;
        $this->untilComparison = false;
        $value = null;

        try {
            $isInterpolation = false;

            if ($this->literal('#{', 2)) {
                $expressionStart = $this->count;

                if ($this->valueList($value)) {
                    $expressionEnd = $this->endOfToken($expressionStart);
                    $isInterpolation = $this->matchChar('}', false);

                    if (! $isInterpolation) {
                        $this->noteError('expected "}".', $this->count);
                    }
                } else {
                    $this->noteError('Expected expression.', $expressionStart);
                }
            }
        } finally {
            $this->untilComparison = $untilComparison;
        }

        if ($isInterpolation) {
            if ($value === [Type::T_SELF] && ! $this->interpolatedSelfIsValue) {
                $out = $value;
            } else {
                if ($lookWhite) {
                    $left = ($s > 0 && preg_match('/\s/', $this->buffer[$s - 1])) ? ' ' : '';
                    $right = (
                        ! empty($this->buffer[$this->count]) &&
                        preg_match('/\s/', $this->buffer[$this->count])
                    ) ? ' ' : '';
                } else {
                    $left = $right = false;
                }

                $out = [Type::T_INTERPOLATE, $value, $left, $right];
                // where the expression is written, for the warnings about its value
                $out['span'] = [$expressionStart, $expressionEnd, $this->sourceIndex];
            }

            $this->eatWhiteDefault = $oldWhite;
            $this->allowVars = $allowVars;

            if ($this->eatWhiteDefault) {
                $this->whitespace();
            }

            return true;
        }

        $this->seek($s);

        $this->eatWhiteDefault = $oldWhite;
        $this->allowVars = $allowVars;

        return false;
    }

    /**
     * Parse property name (as an array of parts or a string)
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function propertyName(&$out)
    {
        $parts = [];

        $oldWhite = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;

        for (;;) {
            if ($this->interpolation($inter)) {
                $parts[] = $inter;
                continue;
            }

            if ($this->keyword($text)) {
                $parts[] = $text;
                continue;
            }

            if (! $parts && $this->match('[:.#]', $m, false)) {
                // css hacks
                $parts[] = $m[0];
                continue;
            }

            break;
        }

        $this->eatWhiteDefault = $oldWhite;

        if (! $parts) {
            return false;
        }

        // match comment hack
        if (preg_match(static::$whitePattern, $this->buffer, $m, 0, $this->count)) {
            if (! empty($m[0])) {
                $parts[] = $m[0];
                $this->count += \strlen($m[0]);
            }
        }

        $this->whitespace(); // get any extra whitespace

        $out = [Type::T_STRING, '', $parts];

        return true;
    }

    /**
     * Parse custom property name (as an array of parts or a string)
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function customProperty(&$out)
    {
        $s = $this->count;

        if (! $this->literal('--', 2, false)) {
            return false;
        }

        $parts = ['--'];

        $oldWhite = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;

        for (;;) {
            if ($this->interpolation($inter)) {
                $parts[] = $inter;
                continue;
            }

            if ($this->matchChar('&', false)) {
                $parts[] = [Type::T_SELF];
                continue;
            }

            if ($this->variable($var)) {
                $parts[] = $var;
                continue;
            }

            if ($this->keyword($text)) {
                $parts[] = $text;
                continue;
            }

            break;
        }

        $this->eatWhiteDefault = $oldWhite;

        if (\count($parts) == 1) {
            $this->seek($s);

            return false;
        }

        $this->whitespace(); // get any extra whitespace

        $out = [Type::T_STRING, '', $parts];

        return true;
    }

    /**
     * Whether the compound selector which was just parsed ended where an
     * element name could follow it without whitespace (`[a]b`)
     *
     * @var bool
     */
    private $adjacentCompound = false;

    /**
     * Parse comma separated selector list
     *
     * @param array<mixed> $out
     * @param string|bool $subSelector
     *
     * @return bool
     */
    private function selectors(&$out, $subSelector = false)
    {
        $s = $this->count;
        $selectors = [];
        $interpolatedSelfIsValue = $this->interpolatedSelfIsValue;
        $this->interpolatedSelfIsValue = true;

        // The selectors which are not on the line of the previous one: they are
        // written on a line of their own.
        $lineBreaks = null;
        $lineStart = $s;

        try {
            while ($this->selector($sel, $subSelector)) {
                $selectors[] = $sel;

                if (! $this->matchChar(',', true)) {
                    break;
                }

                while ($this->matchChar(',', true)) {
                    ; // ignore extra
                }

                $newLine = strpos($this->buffer, "\n", $lineStart);

                if ($newLine !== false && $newLine < $this->count) {
                    $lineBreaks[\count($selectors)] = true;
                    $lineStart = $this->count;
                }
            }
        } finally {
            $this->interpolatedSelfIsValue = $interpolatedSelfIsValue;
        }

        if (! $selectors) {
            $this->seek($s);

            return false;
        }

        if ($subSelector === false) {
            $this->selectorLineBreaks = $lineBreaks;
        }

        $out = $selectors;

        return true;
    }

    /**
     * Parse whitespace separated selector list
     *
     * @param array<mixed>          $out
     * @param string|bool $subSelector
     *
     * @return bool
     */
    private function selector(&$out, $subSelector = false)
    {
        $selector = [];

        $discardComments = $this->discardComments;
        $this->discardComments = true;
        $adjacent = null;

        for (;;) {
            $s = $this->count;

            if ($this->match('[>+~]+', $m, true)) {
                if (
                    $subSelector && \is_string($subSelector) && strpos($subSelector, 'nth-') === 0 &&
                    $m[0] === '+' && $this->match("(\d+|n\b)", $counter)
                ) {
                    $this->seek($s);
                } else {
                    $selector[] = [$m[0]];
                    continue;
                }
            }

            if ($this->selectorSingle($part, $subSelector)) {
                if ($adjacent !== null && $adjacent[1] === $s) {
                    $suggestion = substr($this->buffer, $adjacent[0], $s - $adjacent[0]) . ' '
                        . substr($this->buffer, $s, $this->count - $s);

                    if ($this->sassVersion === SassVersion::V2) {
                        $this->seek($adjacent[0]);
                        throw $this->parseError(
                            "Adjacent compound selectors must be separated by whitespace.\n\n"
                            . $suggestion . "\n\n"
                            . 'More info: https://sass-lang.com/d/adjacent-compounds'
                        );
                    }

                    $this->warnAt(
                        'Adjacent compound selectors must be separated by whitespace. '
                        . "This will be an error in Dart Sass 2.0.0. Suggestion:\n\n"
                        . $suggestion . "\n\n"
                        . 'More info: https://sass-lang.com/d/adjacent-compounds',
                        $adjacent[0],
                        $this->count,
                        'adjacent-compounds'
                    );
                }

                $selector[] = $part;
                // where a compound selector which another one follows directly starts and ends
                $adjacent = $this->adjacentCompound ? [$s, $this->count] : null;
                $this->adjacentCompound = false;
                $this->whitespace();
                continue;
            }

            break;
        }

        $this->discardComments = $discardComments;

        if (! $selector) {
            return false;
        }

        if (
            $this->cssOnly && ! $subSelector && isset($this->buffer[$this->count])
            && ($this->buffer[$this->count] === '{' || $this->buffer[$this->count] === ',')
        ) {
            $last = end($selector);

            if (\count($last) === 1 && \is_string($last[0]) && strspn($last[0], '>+~') === \strlen($last[0])) {
                // a selector of plain CSS does not end with a combinator
                throw $this->parseError('expected selector.');
            }
        }

        $out = $selector;

        return true;
    }

    /**
     * Parse the parts that make up a selector
     *
     * {@internal
     *     div[yes=no]#something.hello.world:nth-child(-2n+1)%placeholder
     * }}
     *
     * @param array<mixed>          $out
     * @param string|bool $subSelector
     *
     * @return bool
     */
    private function selectorSingle(&$out, $subSelector = false)
    {
        $oldWhite = $this->eatWhiteDefault;
        $this->eatWhiteDefault = false;

        $parts = [];

        if ($this->matchChar('*', false)) {
            $parts[] = '*';
        }

        for (;;) {
            if (! isset($this->buffer[$this->count])) {
                break;
            }

            $s = $this->count;
            $char = $this->buffer[$this->count];

            // see if we can stop early
            if ($char === '{' || $char === ',' || $char === ';' || $char === '}' || $char === '@') {
                break;
            }

            // parsing a sub selector in () stop with the closing )
            if ($subSelector && $char === ')') {
                break;
            }

            //self
            switch ($char) {
                case '&':
                    $parts[] = Compiler::$selfSelector;
                    $this->count++;

                    if (
                        $this->cssOnly && isset($this->buffer[$this->count])
                        && preg_match('/\G[a-zA-Z0-9_\\\\\x80-\xff-]/', $this->buffer, $m, 0, $this->count)
                    ) {
                        throw $this->parseError("Parent selectors can't have suffixes in plain CSS.");
                    }

                    continue 2;

                case '.':
                    $parts[] = '.';
                    $this->count++;
                    continue 2;

                case '|':
                    $parts[] = '|';
                    $this->count++;
                    continue 2;
            }

            // handling of escaping in selectors : get the escaped char
            if ($char === '\\') {
                $last = end($parts);
                $escaped = $this->sassEscape($s, ! \is_array($last));

                if ($escaped !== null) {
                    $parts[] = $escaped;
                    continue;
                }
            }

            if ($char === '%') {
                $this->count++;

                if ($this->placeholder($placeholder)) {
                    if ($this->cssOnly) {
                        $this->seek($s);

                        throw $this->parseError("Placeholder selectors aren't allowed in plain CSS.");
                    }

                    $parts[] = '%';
                    $parts[] = $placeholder;
                    continue;
                }

                // its name follows
                $this->noteError('Expected identifier.', $this->count);

                break;
            }

            if ($char === '#') {
                if ($this->interpolation($inter)) {
                    $parts[] = $inter;
                    ! $this->cssOnly || $this->assertPlainCssValid(false, $s);
                    continue;
                }

                $parts[] = '#';
                $this->count++;
                continue;
            }

            // a pseudo selector
            if ($char === ':') {
                if ($this->buffer[$this->count + 1] === ':') {
                    $this->count += 2;
                    $part = '::';
                } else {
                    $this->count++;
                    $part = ':';
                }

                if ($this->mixedKeyword($nameParts, true)) {
                    $parts[] = $part;

                    foreach ($nameParts as $sub) {
                        $parts[] = $sub;
                    }

                    $ss = $this->count;

                    if (
                        $nameParts === ['not'] ||
                        $nameParts === ['is'] ||
                        $nameParts === ['matches'] ||
                        $nameParts === ['any'] ||
                        $nameParts === ['current'] ||
                        $nameParts === ['host'] ||
                        $nameParts === ['host-context'] ||
                        $nameParts === ['has'] ||
                        $nameParts === ['where'] ||
                        $nameParts === ['slotted'] ||
                        $nameParts === ['nth-child'] ||
                        $nameParts === ['nth-last-child'] ||
                        $nameParts === ['nth-of-type'] ||
                        $nameParts === ['nth-last-of-type']
                    ) {
                        if (! $this->matchChar('(', true)) {
                            $this->seek($ss);
                            continue;
                        }

                        $this->selectors($subs, reset($nameParts));

                        if ($this->matchChar(')')) {
                            $parts[] = '(';

                            if (! \is_array($subs)) {
                                throw $this->parseError('Expected "n".');
                            }

                            while ($sub = array_shift($subs)) {
                                while ($ps = array_shift($sub)) {
                                    foreach ($ps as &$p) {
                                        $parts[] = $p;
                                    }

                                    if (\count($sub) && reset($sub)) {
                                        $parts[] = ' ';
                                    }
                                }

                                if (\count($subs) && reset($subs)) {
                                    $parts[] = ', ';
                                }
                            }

                            $parts[] = ')';
                        } else {
                            $this->seek($ss);
                        }
                    } elseif (
                        $this->matchChar('(', true) &&
                        $this->stringUntilClosingDelimiter('(', ')', $str)
                    ) {
                        $parts[] = '(';

                        if (! empty($str)) {
                            $parts[] = $str;
                        }

                        $parts[] = ')';
                    } else {
                        $this->seek($ss);
                    }

                    continue;
                }
            }

            $this->seek($s);

            // 2n+1
            if ($subSelector && \is_string($subSelector) && strpos($subSelector, 'nth-') === 0) {
                if ($this->match("(\s*(\+\s*|\-\s*)?(\d+|n|\d+n))+", $counter)) {
                    $parts[] = $counter[0];
                    //$parts[] = str_replace(' ', '', $counter[0]);
                    continue;
                }
            }

            $this->seek($s);

            // attribute selector
            if (
                $char === '[' &&
                $this->matchChar('[') &&
                $this->stringUntilClosingDelimiter('[', ']', $str)
            ) {
                $parts[] = '[';

                if (! empty($str)) {
                    $parts[] = $str;
                }

                $parts[] = ']';
                continue;
            }

            $this->seek($s);

            // for keyframes
            if ($this->unit($unit)) {
                // the whitespace after it is not part of it: it may be a combinator
                while ($this->count > $s && ctype_space($this->buffer[$this->count - 1])) {
                    $this->count--;
                }

                $parts[] = $unit;
                continue;
            }

            if ($parts && (($last = end($parts)) === ']' || $last === ')')) {
                // an element name does not follow in the same compound selector
                $this->adjacentCompound = true;
                break;
            }

            if ($this->restrictedKeyword($name, false)) {
                $parts[] = $name;
                continue;
            }

            break;
        }

        $this->eatWhiteDefault = $oldWhite;

        if (! $parts) {
            return false;
        }

        $out = $parts;

        return true;
    }

    /**
     * Parse a variable
     *
     * @param mixed $out
     * @param-out array{Type::*, string} $out
     *
     * @return bool
     */
    private function variable(&$out)
    {
        $s = $this->count;

        if (! isset($this->buffer[$s]) || $this->buffer[$s] !== '$') {
            return false;
        }

        $this->count = $s + 1;

        if ($this->keyword($name)) {
            if ($this->allowVars) {
                $out = [Type::T_VARIABLE, $name];
            } else {
                $out = [Type::T_KEYWORD, '$' . $name];
            }

            return true;
        }

        $this->count = $s;

        return false;
    }

    /**
     * Parse the name of an included mixin, which may be the member of a module
     * (`namespace.mixin`)
     *
     * @param mixed $name
     * @param-out string $name
     *
     * @return bool
     */
    private function mixinName(&$name)
    {
        $s = $this->count;

        if (! $this->keyword($name, false)) {
            $this->seek($s);

            return false;
        }

        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '.') {
            $ss = $this->count;
            $this->count++;

            if ($this->keyword($member, false)) {
                $this->assertPublicMember($member);
                $name .= '.' . $member;
            } elseif (! $this->cssOnly) {
                throw $this->parseError('Expected identifier.');
            } else {
                $this->seek($ss);
            }
        }

        $this->whitespace();

        return true;
    }

    /**
     * Whether the calculation being parsed uses interpolation outside of
     * parentheses, in which case it is not parsed
     *
     * @return bool
     */
    private function hasCalculationInterpolation()
    {
        $depth = 0;
        $length = \strlen($this->buffer);

        for ($i = $this->count; $i < $length; $i++) {
            $char = $this->buffer[$i];

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                if ($depth === 0) {
                    return false;
                }

                $depth--;
            } elseif ($char === '/' && isset($this->buffer[$i + 1]) && $this->buffer[$i + 1] === '*') {
                // skip the comment
                $end = strpos($this->buffer, '*/', $i + 2);

                if ($end === false) {
                    return false;
                }

                $i = $end + 1;
            } elseif ($char === '"' || $char === "'") {
                // skip the string
                for ($i++; $i < $length && $this->buffer[$i] !== $char; $i++) {
                    if ($this->buffer[$i] === '\\') {
                        $i++;
                    }
                }
            } elseif ($char === '#' && isset($this->buffer[$i + 1]) && $this->buffer[$i + 1] === '{') {
                if ($depth === 0) {
                    return true;
                }

                // skip the interpolation
                $braces = 0;

                for ($i++; $i < $length; $i++) {
                    if ($this->buffer[$i] === '{') {
                        $braces++;
                    } elseif ($this->buffer[$i] === '}' && --$braces === 0) {
                        break;
                    }
                }
            } elseif ($char === ';') {
                return false;
            }
        }

        return false;
    }

    /**
     * Parses the `if()` expression of CSS, after its opening parenthesis:
     * `if(sass($a): b; css(c): d; else: e)`
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return void
     */
    private function cssIfExpression(&$out)
    {
        $this->whitespace();
        $branches = [];

        while (isset($this->buffer[$this->count]) && $this->buffer[$this->count] !== ')') {
            $condition = $this->scanIfWord('else') ? null : $this->ifCondition();
            $this->whitespace();

            if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ':') {
                throw $this->parseError('expected ":".');
            }

            $this->count++;
            $this->whitespace();
            $value = null;

            if (! $this->valueList($value)) {
                throw $this->parseError('Expected expression.');
            }

            $branches[] = [$condition, $value];
            $this->whitespace();

            if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ';') {
                break;
            }

            $this->count++;
            $this->whitespace();
        }

        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== ')') {
            throw $this->parseError('expected ")".');
        }

        $this->count++;
        $this->whitespace();
        $out = [Type::T_IF_EXPRESSION, $branches];
    }

    /**
     * Matches a word of the conditions of `if()`, whatever its case, when it
     * is not the beginning of a longer name
     *
     * @param string $word
     * @param bool   $caseSensitive
     *
     * @return bool
     */
    private function scanIfWord($word, $caseSensitive = false)
    {
        $length = \strlen($word);

        if (substr_compare($this->buffer, $word, $this->count, $length, ! $caseSensitive) !== 0) {
            return false;
        }

        $next = isset($this->buffer[$this->count + $length]) ? $this->buffer[$this->count + $length] : '';

        if ($next !== '' && (strspn($next, self::ASCII_NAME_CHARS) === 1 || $next === '\\' || $next >= "\x80" || $next === '#')) {
            return false;
        }

        $this->count += $length;

        return true;
    }

    /**
     * Parses a condition of `if()`
     *
     * @return array<mixed>
     */
    private function ifCondition()
    {
        if ($this->scanIfWord('not')) {
            $this->assertIfWordSpace('not');
            $this->whitespace();

            return ['not', $this->ifGroup()];
        }

        $groups = [$this->ifGroup()];
        $op = null;
        $this->whitespace();

        for (;;) {
            $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($op !== 'or' && $this->scanIfWord('and')) {
                $this->assertIfWordSpace('and');
                $this->whitespace();
                $op = 'and';
                $groups[] = $this->ifGroup();
            } elseif ($op !== 'and' && $this->scanIfWord('or')) {
                $this->assertIfWordSpace('and');
                $this->whitespace();
                $op = 'or';
                $groups[] = $this->ifGroup();
            } elseif ($next !== '' && $next !== ')' && $next !== ':' && $this->isArbitrarySubstitution(end($groups))) {
                return $this->ifConditionRaw(\count($groups) === 1 ? $groups[0] : ['op', $op, $groups], $this->ifGroup());
            } elseif (($substitution = $this->tryArbitrarySubstitution()) !== null) {
                return $this->ifConditionRaw(\count($groups) === 1 ? $groups[0] : ['op', $op, $groups], $substitution);
            } else {
                break;
            }

            $this->whitespace();
        }

        return \count($groups) === 1 ? $groups[0] : ['op', $op, $groups];
    }

    /**
     * @param string $word
     *
     * @return void
     */
    private function assertIfWordSpace($word)
    {
        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(') {
            throw $this->parseError('Whitespace is required between "' . $word . '" and "("');
        }
    }

    /**
     * Whether a condition of `if()` is a function CSS replaces with anything:
     * `var()`, `attr()`, `if()`, a custom function or an interpolation
     *
     * @param array<mixed>|false $condition
     *
     * @return bool
     */
    private function isArbitrarySubstitution($condition)
    {
        if ($condition === false) {
            return false;
        }

        if ($condition[0] === 'raw') {
            return true;
        }

        if ($condition[0] !== 'fn' || \count($condition[1]) !== 1 || ! \is_string($condition[1][0])) {
            return false;
        }

        $name = strtolower($condition[1][0]);

        return $name === 'if' || $name === 'var' || $name === 'attr' || strncmp($name, '--', 2) === 0;
    }

    /**
     * The text of a condition of `if()`, with its interpolations
     *
     * @param array<mixed> $condition
     *
     * @return array<int, mixed>
     */
    private function ifConditionParts(array $condition)
    {
        switch ($condition[0]) {
            case 'paren':
                return array_merge(['('], $this->ifConditionParts($condition[1]), [')']);

            case 'not':
                return array_merge(['not '], $this->ifConditionParts($condition[1]));

            case 'op':
                $parts = [];

                foreach ($condition[2] as $i => $expression) {
                    if ($i > 0) {
                        $parts[] = ' ' . $condition[1] . ' ';
                    }

                    $parts = array_merge($parts, $this->ifConditionParts($expression));
                }

                return $parts;

            case 'fn':
                return array_merge($condition[1], ['('], $condition[2], [')']);

            case 'sass':
                throw $this->parseError(
                    'if() conditions with arbitrary substitutions may not contain sass() expressions.'
                );

            default:
                return $condition[1];
        }
    }

    /**
     * Parses the rest of a condition of `if()` which is text for the browser,
     * because a function CSS replaces with anything stands where an operator
     * or a condition is expected
     *
     * @param array<mixed> $preceding
     * @param array<mixed> $next
     *
     * @return array<mixed>
     */
    private function ifConditionRaw(array $preceding, array $next)
    {
        $parts = array_merge($this->ifConditionParts($preceding), [' '], $this->ifConditionParts($next));
        $lastGroup = $next;
        $op = $preceding[0] === 'op' ? $preceding[1] : null;
        $this->whitespace();

        for (;;) {
            $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($op !== 'or' && $this->scanIfWord('and')) {
                $this->assertIfWordSpace('and');
                $this->whitespace();
                $op = 'and';
                $parts = array_merge($parts, [' and '], $this->ifConditionParts($this->ifGroup()));
            } elseif ($op !== 'and' && $this->scanIfWord('or')) {
                $this->assertIfWordSpace('or');
                $this->whitespace();
                $op = 'or';
                $lastGroup = $this->ifGroup();
                $this->whitespace();
                $parts = array_merge($parts, [' or '], $this->ifConditionParts($lastGroup));
            } elseif ($char !== '' && $char !== ')' && $char !== ':' && $this->isArbitrarySubstitution($lastGroup)) {
                $lastGroup = $this->ifGroup();
                $parts = array_merge($parts, [' '], $this->ifConditionParts($lastGroup));
            } elseif (($substitution = $this->tryArbitrarySubstitution()) !== null) {
                $lastGroup = $substitution;
                $parts = array_merge($parts, [' '], $this->ifConditionParts($lastGroup));
            } else {
                break;
            }

            $this->whitespace();
        }

        return ['raw', $parts];
    }

    /**
     * Parses one condition of `if()`: a function, `sass()`, or a condition
     * between parentheses
     *
     * @return array<mixed>
     */
    private function ifGroup()
    {
        $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

        if ($char === '(') {
            $this->count++;
            $this->whitespace();
            $condition = $this->ifCondition();
            $this->whitespace();
            $this->expectIfChar(')');

            return ['paren', $condition];
        }

        $s = $this->count;

        if ($this->scanIfWord('sass', true)) {
            $this->expectIfChar('(');
            $this->whitespace();
            $expression = null;

            if (! $this->valueList($expression)) {
                throw $this->parseError('Expected expression.');
            }

            $this->whitespace();
            $this->expectIfChar(')');

            if ($this->cssOnly) {
                $this->seek($s);

                throw $this->parseError("sass() conditions aren't allowed in plain CSS");
            }

            return ['sass', $expression];
        }

        $identifier = $this->ifIdentifier();
        $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

        if (\count($identifier) === 1 && ! \is_string($identifier[0]) && $char !== '(') {
            return ['raw', $identifier];
        }

        if (
            \count($identifier) === 1 && \is_string($identifier[0]) && $char === '('
            && \in_array(strtolower($identifier[0]), ['and', 'or', 'not'], true)
        ) {
            throw $this->parseError('Whitespace is required between "' . $identifier[0] . '" and "("');
        }

        $this->expectIfChar('(');
        $this->whitespace();
        $arguments = $this->declarationValue(true, true);
        $this->whitespace();
        $this->expectIfChar(')');

        return ['fn', $identifier, $arguments[2]];
    }

    /**
     * @param string $char
     *
     * @return void
     */
    private function expectIfChar($char)
    {
        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== $char) {
            throw $this->parseError('expected "' . $char . '".');
        }

        $this->count++;
    }

    /**
     * The name of a function in a condition of `if()`, with its interpolations
     *
     * @return array<int, mixed>
     */
    private function ifIdentifier()
    {
        if ($this->cssOnly && strpos(substr($this->buffer, $this->count, 2), '#{') === 0) {
            throw $this->parseError('Interpolation isn\'t allowed in plain CSS.');
        }

        $parts = $this->sassInterpolatedIdentifier();

        if ($parts === null) {
            throw $this->parseError('Expected identifier.');
        }

        foreach ($parts as $i => $part) {
            if (! \is_string($part) && $part[0] !== Type::T_INTERPOLATE) {
                $parts[$i] = [Type::T_INTERPOLATE, $part, false, false];
            }
        }

        return $parts;
    }

    /**
     * Parses a function CSS replaces with anything, or an interpolation, when
     * one is there
     *
     * @return array<mixed>|null
     */
    private function tryArbitrarySubstitution()
    {
        $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

        if ($char === '#' && isset($this->buffer[$this->count + 1]) && $this->buffer[$this->count + 1] === '{') {
            return ['raw', $this->ifIdentifier()];
        }

        $s = $this->count;
        $name = null;

        foreach (['if', 'var', 'attr'] as $word) {
            if ($this->scanIfWord($word)) {
                $name = [$word];
                break;
            }
        }

        if ($name === null && substr($this->buffer, $this->count, 2) === '--') {
            $name = $this->ifIdentifier();
        }

        if ($name === null) {
            return null;
        }

        if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== '(') {
            $this->seek($s);

            return null;
        }

        $this->count++;
        $arguments = $this->declarationValue(true, true);
        $this->expectIfChar(')');

        return ['fn', $name, $arguments[2]];
    }

    /**
     * Parse the arguments of a calculation
     *
     * @param array<mixed> $out
     *
     * @return bool
     */
    private function calculationArguments(&$out)
    {
        $out = [];

        do {
            if ($out && isset($this->buffer[$this->count]) && $this->buffer[$this->count] === ')') {
                // a trailing comma
                break;
            }

            if (! $this->calculationList($argument)) {
                return false;
            }

            $out[] = $argument;
        } while ($this->matchChar(','));

        return true;
    }

    /**
     * Parse values of a calculation separated by spaces. More than one stand
     * for an unquoted string: `calc(1 var(--operator-and-number))`.
     *
     * @param mixed $out
     *
     * @return bool
     */
    private function calculationList(&$out)
    {
        if (! $this->calculationSum($out)) {
            return false;
        }

        $elements = null;
        $signed = [];

        for (;;) {
            $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($char === '' || $char === ')' || $char === ',' || $char === ';' || $char === '}' || $char === '{') {
                break;
            }

            if (! $this->calculationSum($element)) {
                return false;
            }

            if ($elements === null) {
                $elements = [$out];
            }

            if ($char === '+') {
                // `1 +1`: written with its sign
                $signed[\count($elements)] = true;
            }

            $elements[] = $element;
        }

        if ($elements !== null) {
            $out = [Type::T_CALCULATION, 'list', $elements];

            if ($signed) {
                $out['signed'] = $signed;
            }
        }

        return true;
    }

    /**
     * Parse a sum (or a difference) in a calculation
     *
     * @param mixed $out
     *
     * @return bool
     */
    private function calculationSum(&$out)
    {
        $start = $this->count;

        if (! $this->calculationProduct($out)) {
            return false;
        }

        for (;;) {
            $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($char !== '+' && $char !== '-') {
                return true;
            }

            // these operators have to be surrounded by whitespace
            $spaceBefore = $this->count > 0 && (ctype_space($this->buffer[$this->count - 1]) || $this->buffer[$this->count - 1] === '/');
            $spaceAfter = isset($this->buffer[$this->count + 1])
                && (ctype_space($this->buffer[$this->count + 1]) || $this->buffer[$this->count + 1] === '/');

            if ($spaceBefore && ! $spaceAfter) {
                if ($char === '+' && $this->sassVersion === SassVersion::V2 && ! $this->cssOnly) {
                    // Reparse as SassScript to report the ambiguous unary plus.
                    return false;
                }

                // a sign: the next value of a list of values
                return true;
            }

            if (! $spaceBefore || ! $spaceAfter) {
                $this->calculationError = '"+" and "-" must be surrounded by whitespace in calculations.';

                return false;
            }

            $this->count++;
            $this->whitespace();

            if (! $this->calculationProduct($right)) {
                return false;
            }

            $out = [Type::T_CALCULATION_OPERATION, $char, $out, $right];
            $out['span'] = [$start, $this->endOfToken($start), $this->sourceIndex];
        }
    }

    /**
     * Parse a product (or a division) in a calculation
     *
     * @param mixed $out
     *
     * @return bool
     */
    private function calculationProduct(&$out)
    {
        if (! $this->calculationValue($out)) {
            return false;
        }

        for (;;) {
            if ($this->matchChar('*')) {
                $operator = '*';
            } elseif ($this->matchChar('/')) {
                $operator = '/';
            } else {
                $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

                if ($char === '%' || $char === '<' || $char === '>' || $char === '=') {
                    $this->calculationError = "This operation can't be used in a calculation.";

                    return false;
                }

                return true;
            }

            if (! $this->calculationValue($right)) {
                return false;
            }

            $out = [Type::T_CALCULATION_OPERATION, $operator, $out, $right];
        }
    }

    /**
     * Parse a value in a calculation: a number, a variable, a function call,
     * an identifier, an interpolation or a calculation between parentheses
     *
     * @param mixed $out
     *
     * @return bool
     */
    private function calculationValue(&$out)
    {
        $s = $this->count;
        $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

        if ($char === '(') {
            $this->count++;
            $this->whitespace();

            if ($this->calculationList($inner) && $this->matchChar(')')) {
                // the parentheses are kept around what is not known: `var()`, an identifier...
                $out = [Type::T_CALCULATION, 'parens', [$inner]];

                return true;
            }

            $this->seek($s);

            return false;
        }

        if ($this->match('([+-]?(?:[0-9]*\.)?[0-9]+(?:e[+-]?[0-9]+)?)(%|[a-z_][a-z0-9_-]*)?', $m, false)) {
            $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if ($next !== '.' && $next !== '(' && $next !== '$' && $next !== '#') {
                $number = $m[1] + 0;

                if ($number == 0 && $m[1][0] === '-') {
                    // the negative zero
                    $number = -0.0;
                }

                $out = new Node\Number($number, empty($m[2]) ? '' : $m[2]);
                $this->whitespace();

                return true;
            }

            $this->seek($s);

            return false;
        }

        if ($char === '$') {
            if ($this->cssOnly) {
                throw $this->parseError('Sass variables aren\'t allowed in plain CSS.');
            }

            if ($this->variable($out)) {
                return true;
            }

            $this->seek($s);

            return false;
        }

        if ($char === '"' || $char === "'") {
            return false;
        }

        // whether the name has an interpolation
        $hasInterpolation = substr($this->buffer, $this->count + strspn($this->buffer, self::ASCII_NAME_CHARS, $this->count), 2) === '#{';

        if (! $hasInterpolation && $this->keyword($keyword, false)) {
            $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

            if (! preg_match('/^(?:--|-?(?:[a-zA-Z_]|[^\x00-\x7f]|\\\\.))/', $keyword)) {
                // not a name: a sign before parentheses, for instance
                $this->seek($s);

                return false;
            }

            if ($next === '.') {
                if ($this->cssOnly) {
                    throw $this->parseError('Module namespaces aren\'t allowed in plain CSS.');
                }

                $this->count++;

                if ($this->matchChar('$', false) && $this->keyword($member)) {
                    $this->assertPublicMember($member);
                    $out = [Type::T_VARIABLE, $keyword . '.' . $member];

                    return true;
                }

                if ($this->keyword($member, false) && $this->func($keyword . '.' . $member, $out)) {
                    $this->assertPublicMember($member);
                    $this->whitespace();

                    return true;
                }
            } elseif ($next === '(') {
                if ($this->func($keyword, $out)) {
                    if (! isset($out['span'])) {
                        $out['span'] = [$s, $this->count, $this->sourceIndex];
                    }

                    $this->whitespace();

                    return true;
                }
            } elseif (preg_match('/^-?(?:[a-zA-Z_]|-|[^\x00-\x7f]|\\\\.)/', $keyword)) {
                // an identifier: a constant such as `pi`, or what CSS makes of it
                $out = [Type::T_KEYWORD, $keyword];
                $this->whitespace();

                return true;
            }

            $this->seek($s);

            return false;
        }

        if ($hasInterpolation) {
            // an identifier with interpolation: `#{$a}`, `--#{$name}`, `#{$n}px`
            $parts = [];

            for (;;) {
                $char = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

                if ($char === '#' && isset($this->buffer[$this->count + 1]) && $this->buffer[$this->count + 1] === '{') {
                    if ($this->cssOnly) {
                        throw $this->parseError('Interpolation isn\'t allowed in plain CSS.');
                    }

                    $eatWhiteDefault = $this->eatWhiteDefault;
                    $this->eatWhiteDefault = false;

                    try {
                        if (! $this->interpolation($interpolation, false)) {
                            $this->seek($s);

                            return false;
                        }
                    } finally {
                        $this->eatWhiteDefault = $eatWhiteDefault;
                    }

                    $parts[] = $interpolation;
                    continue;
                }

                $len = strspn($this->buffer, self::ASCII_NAME_CHARS, $this->count);

                if ($len === 0) {
                    break;
                }

                $text = substr($this->buffer, $this->count, $len);

                if (! $parts && ! preg_match('/^-?(?:[a-zA-Z_]|-|$)/', $text)) {
                    break;
                }

                $parts[] = $text;
                $this->count += $len;
            }

            if ($parts && ! (\count($parts) === 1 && \is_string($parts[0]) && isset($this->buffer[$this->count]) && $this->buffer[$this->count] === '(')) {
                if (\count($parts) === 1 && \is_string($parts[0])) {
                    $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

                    if ($next !== '.') {
                        $out = [Type::T_KEYWORD, $parts[0]];
                        $this->whitespace();

                        return true;
                    }
                } else {
                    $out = [Type::T_STRING, '', $parts];
                    $this->whitespace();

                    return true;
                }
            }

            $this->seek($s);

            if ($this->keyword($keyword, false)) {
                $next = isset($this->buffer[$this->count]) ? $this->buffer[$this->count] : '';

                if ($next === '.') {
                    if ($this->cssOnly) {
                        throw $this->parseError('Module namespaces aren\'t allowed in plain CSS.');
                    }

                    $this->count++;

                    if ($this->matchChar('$', false) && $this->keyword($member)) {
                        $this->assertPublicMember($member);
                        $out = [Type::T_VARIABLE, $keyword . '.' . $member];

                        return true;
                    }

                    if ($this->keyword($member, false) && $this->func($keyword . '.' . $member, $out)) {
                        $this->assertPublicMember($member);
                        $this->whitespace();

                        return true;
                    }
                } elseif ($next === '(' && $this->func($keyword, $out)) {
                    $this->whitespace();

                    return true;
                }
            }
        }

        $this->seek($s);

        return false;
    }

    /**
     * Check that the member of a module being accessed is not private
     *
     * @param string $name
     *
     * @return void
     *
     * @throws ParserException
     */
    private function assertPublicMember($name)
    {
        if (isset($name[0]) && ($name[0] === '-' || $name[0] === '_')) {
            throw $this->parseError('Private members can\'t be accessed from outside their modules.');
        }
    }

    /**
     * Check that a `@use` or a `@forward` rule is allowed at the current position
     *
     * @param string $rule
     *
     * @return void
     *
     * @throws ParserException
     */
    private function assertModuleRuleAllowed($rule)
    {
        if ($this->env !== null && $this->env->parent !== null) {
            throw $this->parseError('This at-rule is not allowed here.');
        }

        if ($this->hasRootRules) {
            throw $this->parseError($rule . ' rules must be written before any other rules.');
        }
    }

    /**
     * Parse the `with (...)` clause of a `@use` or a `@forward` rule
     *
     * @param array<mixed> $out          list of [name, value, is guarded by !default]
     * @param bool  $allowDefault
     *
     * @return bool
     */
    private function moduleConfiguration(&$out, $allowDefault)
    {
        $s = $this->count;
        $out = [];

        if (! $this->literal('with', 4)) {
            $this->seek($s);

            return false;
        }

        if (! $this->matchChar('(')) {
            throw $this->parseError('expected "(".');
        }

        $names = [];

        for (;;) {
            $this->whitespace();
            $variableStart = $this->count;

            if (! isset($this->buffer[$this->count]) || $this->buffer[$this->count] !== '$') {
                throw $this->parseError('expected "$".');
            }

            if (! $this->variable($variable)) {
                $this->count++;

                throw $this->parseError('Expected identifier.');
            }

            if (isset($variable[1][0]) && ($variable[1][0] === '-' || $variable[1][0] === '_')) {
                if ($this->sassVersion === SassVersion::V2) {
                    $this->seek($variableStart);
                    throw $this->parseError("Private variables can't be configured.");
                }

                $this->warnAt(
                    "Configuring private variables is deprecated.\nThis will be an error in Dart Sass 2.0.0.",
                    $variableStart,
                    $this->endOfToken($variableStart),
                    'with-private'
                );
            }

            if (! $this->matchChar(':')) {
                throw $this->parseError('expected ":".');
            }

            if (! $this->spaceList($value)) {
                throw $this->parseError('Expected expression.');
            }

            $isDefault = false;
            $flags = $this->stripAssignmentFlags($value);

            foreach ($flags as $flag) {
                if ($flag === '!default' && $allowDefault) {
                    $isDefault = true;
                } else {
                    throw $this->parseError('expected ")".');
                }
            }

            $name = str_replace('_', '-', $variable[1]);

            if (isset($names[$name])) {
                throw $this->parseError('The same variable may only be configured once.');
            }

            $names[$name] = true;
            $out[] = [$variable[1], $value, $isDefault];

            if (! $this->matchChar(',')) {
                break;
            }

            // a comma may follow the last variable
            if (! $this->lookingAtSassExpression()) {
                break;
            }
        }

        if (! $this->matchChar(')')) {
            throw $this->parseError('expected ")".');
        }

        return true;
    }

    /**
     * Whether a character comes next: an error otherwise, apart from a plain
     * CSS file, where the rule is something else
     *
     * @param string|null $char    null when what is expected is not a character
     * @param string      $message
     *
     * @return bool
     */
    private function expectChar($char, $message = 'Expected identifier.')
    {
        if ($char !== null) {
            if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === $char) {
                return true;
            }

            if ($this->cssOnly) {
                return false;
            }

            throw $this->parseError(sprintf('expected "%s".', $char));
        }

        throw $this->parseError($message);
    }

    /**
     * The URL of `@use` or `@forward` is not a string: an error in Sass, an
     * unknown at-rule in a plain CSS file
     *
     * @return bool false
     */
    private function moduleUrlExpected()
    {
        if (! $this->cssOnly) {
            throw $this->parseError('Expected string.');
        }

        return false;
    }

    /**
     * Parse the list of members of a `show` or `hide` clause of a `@forward` rule
     *
     * @return array{variables: array<string, true>, members: array<string, true>}
     */
    private function moduleMemberList()
    {
        $list = ['variables' => [], 'members' => []];

        do {
            if ($this->matchChar('$', false)) {
                if (! $this->lookingAtPlainIdentifier() || ! $this->keyword($name)) {
                    throw $this->parseError('Expected variable, mixin, or function name');
                }

                $list['variables'][str_replace('_', '-', $name)] = true;
            } elseif ($this->lookingAtPlainIdentifier() && $this->keyword($name)) {
                $list['members'][str_replace('_', '-', $name)] = true;
            } else {
                throw $this->parseError('Expected variable, mixin, or function name');
            }
        } while ($this->matchChar(','));

        return $list;
    }

    /**
     * Parse a keyword
     *
     * @param mixed $word
     * @param bool  $eatWhitespace
     * @param-out string $word
     *
     * @return bool
     */
    private function keyword(&$word, $eatWhitespace = null)
    {
        $s = $this->count;

        // A name made of ASCII letters, digits, hyphens and underscores needs no
        // regular expression, as long as nothing which continues a name follows.
        $len = strspn($this->buffer, self::ASCII_NAME_CHARS, $s);

        if ($len > 0) {
            $next = isset($this->buffer[$s + $len]) ? $this->buffer[$s + $len] : '';

            if ($next !== '\\' && $next !== '"' && $next !== "'" && $next < "\x80") {
                $word = substr($this->buffer, $s, $len);
                $this->count = $s + $len;

                if ($eatWhitespace ?? $this->eatWhiteDefault) {
                    $this->whitespace();
                }

                return true;
            }
        } elseif (isset($this->buffer[$s])) {
            $first = $this->buffer[$s];

            if (
                $first < "\x80" && $first !== '*' && $first !== '!' && $first !== '"' && $first !== "'"
                && $first !== '\\'
            ) {
                // punctuation: no name starts here
                return false;
            }
        }

        $match = $this->match(
            '(([\pL\w\x{00A0}-\x{10FFFF}_\-\*!"\']|\\\\[a-f0-9]{6} ?|\\\\[a-f0-9]{1,5}(?![a-f0-9]) ?|[\\\\].)([\pL\w\x{00A0}-\x{10FFFF}\-_"\']|\\\\[a-f0-9]{6} ?|\\\\[a-f0-9]{1,5}(?![a-f0-9]) ?|[\\\\].)*)',
            $m,
            false
        );

        if ($match) {
            $word = $m[1];

            // handling of escaping in keyword : get the escaped char
            if (strpos($word, '\\') !== false) {
                $send = $this->count;
                $escapedWord = [];
                $out = '';
                $this->seek($s);
                $previousEscape = false;
                while ($this->count < $send) {
                    $char = $this->buffer[$this->count];
                    $this->count++;
                    if (
                        $this->count < $send
                        && $char === '\\'
                        && !$previousEscape
                        && (
                            ($out = $this->sassEscape(
                                $this->count - 1,
                                ! $escapedWord || $escapedWord === ['-']
                            )) !== null
                        )
                    ) {
                        $escapedWord[] = $out;
                    } else {
                        if ($previousEscape) {
                            $previousEscape = false;
                        } elseif ($char === '\\') {
                            $previousEscape = true;
                        }
                        $escapedWord[] = $char;
                    }
                }

                $word = implode('', $escapedWord);
            }

            if ($eatWhitespace ?? $this->eatWhiteDefault) {
                $this->whitespace();
            }

            return true;
        }

        return false;
    }

    /**
     * Parse a keyword that should not start with a number
     *
     * @param string $word
     * @param bool   $eatWhitespace
     *
     * @return bool
     */
    private function restrictedKeyword(&$word, $eatWhitespace = null)
    {
        $s = $this->count;

        if ($this->keyword($word, $eatWhitespace) && (\ord($word[0]) > 57 || \ord($word[0]) < 48)) {
            return true;
        }

        $this->seek($s);

        return false;
    }

    /**
     * Parse a placeholder
     *
     * @param string|array<mixed> $placeholder
     *
     * @return bool
     */
    private function placeholder(&$placeholder)
    {
        $match = $this->match(
            '([\pL\w\-_]+)',
            $m
        );

        if ($match) {
            $placeholder = $m[1];

            return true;
        }

        if ($this->interpolation($placeholder)) {
            return true;
        }

        return false;
    }

    /**
     * Parse a url
     *
     * @param mixed $out
     * @param-out array<mixed> $out
     *
     * @return bool
     */
    private function url(&$out)
    {
        if ($this->literal('url(', 4)) {
            $s = $this->count;

            if (
                ($this->string($inner) || $this->spaceList($inner)) &&
                $this->matchChar(')')
            ) {
                $out = [Type::T_STRING, '', ['url(', $inner, ')']];

                return true;
            }

            $this->seek($s);

            if (
                $this->openString(')', $out) &&
                $this->matchChar(')')
            ) {
                $out = [Type::T_STRING, '', ['url(', $out, ')']];

                return true;
            }
        }

        return false;
    }

    /**
     * Consume an end of statement delimiter
     * @param bool $eatWhitespace
     *
     * @return bool
     */
    private function end($eatWhitespace = null)
    {
        if (isset($this->buffer[$this->count]) && $this->buffer[$this->count] === ';') {
            // the comments following the statement are kept
            $this->inStatement = false;
        }

        if ($this->matchChar(';', $eatWhitespace)) {
            return true;
        }

        if ($this->count === \strlen($this->buffer) || $this->buffer[$this->count] === '}') {
            // if there is end of file or a closing block next then we don't need a ;
            return true;
        }

        return false;
    }

    /**
     * Strip assignment flag from the list
     *
     * @param array<mixed>|Number $value
     *
     * @return string[]
     */
    private function stripAssignmentFlags(&$value)
    {
        $flags = [];

        for ($token = &$value; $token[0] === Type::T_LIST && ($s = \count($token[2])); $token = &$lastNode) {
            $lastNode = &$token[2][$s - 1];

            while ($lastNode[0] === Type::T_KEYWORD && \in_array($lastNode[1], ['!default', '!global'])) {
                array_pop($token[2]);

                $node     = end($token[2]);
                $token    = $this->flattenList($token);
                $flags[]  = $lastNode[1];
                $lastNode = $node;
            }
        }

        return $flags;
    }

    /**
     * Strip optional flag from selector list
     *
     * @param array $selectors
     *
     * @return bool
     *
     * @phpstan-param SelectorList $selectors
     */
    private function stripOptionalFlag(&$selectors)
    {
        $optional = false;
        $selector = end($selectors) ?: [];
        $part     = end($selector);

        if ($part === ['!optional']) {
            array_pop($selectors[\count($selectors) - 1]);

            $optional = true;
        }

        return $optional;
    }

    /**
     * Turn list of length 1 into value type
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function flattenList($value)
    {
        if ($value[0] === Type::T_LIST && \count($value[2]) === 1) {
            return $this->flattenList($value[2][0]);
        }

        return $value;
    }

    /**
     * Quote regular expression
     *
     * @param string $what
     *
     * @return string
     */
    private function pregQuote($what)
    {
        return preg_quote($what, '/');
    }

    /**
     * Extract line numbers from buffer
     *
     * @param string $buffer
     *
     * @return void
     */
    private function extractLineNumbers($buffer)
    {
        $this->sourcePositions = [0 => 0];
        $prev = 0;

        while (($pos = strpos($buffer, "\n", $prev)) !== false) {
            $this->sourcePositions[] = $pos;
            $prev = $pos + 1;
        }

        $this->sourcePositions[] = \strlen($buffer);

        if (substr($buffer, -1) !== "\n") {
            $this->sourcePositions[] = \strlen($buffer) + 1;
        }
    }

    /**
     * Get source line number and column (given character position in the buffer)
     *
     * @param int $pos
     *
     * @return array
     * @phpstan-return array{int, int}
     */
    private function getSourcePosition($pos)
    {
        $low = 0;
        $high = \count($this->sourcePositions);

        while ($low < $high) {
            $mid = (int) (($high + $low) / 2);

            if ($pos < $this->sourcePositions[$mid]) {
                $high = $mid - 1;
                continue;
            }

            if ($pos >= $this->sourcePositions[$mid + 1]) {
                $low = $mid + 1;
                continue;
            }

            return [$mid + 1, $pos - $this->sourcePositions[$mid]];
        }

        return [$low + 1, $pos - $this->sourcePositions[$low]];
    }
}
