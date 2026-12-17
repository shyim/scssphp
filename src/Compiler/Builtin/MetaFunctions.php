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

use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Block\IfBlock;
use Shyim\ScssPhp\Compiler\Configuration;
use Shyim\ScssPhp\Compiler\Module;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Parser;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * The built-in functions about the stylesheet itself: the global ones and the ones of `sass:meta`.
 *
 * A part of the compiler: the functions are methods of it, named after
 * the function (`map-get()` is `libMapGet()`), next to the list of their
 * parameters.
 *
 * @internal
 */
trait MetaFunctions
{
    /** @var list<string> */
    private static $libCall = ['function', 'args...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libCall($args)
    {
        $functionReference = $args[0];

        if (in_array($functionReference[0], [Type::T_STRING, Type::T_KEYWORD])) {
            if ($this->sassVersion === SassVersion::V2) {
                throw SassScriptException::forArgument(
                    $this->valueToText($functionReference) . " is not a function reference.\n"
                    . 'Call meta.get-function() to get a reference for a function name.',
                    'function'
                );
            }

            $name = $this->compileStringContent($this->coerceString($functionReference));
            $this->warnWithTrace(
                "Passing a string to call() is deprecated and will be illegal in Dart Sass 2.0.0.\n\n"
                . 'Recommendation: call(get-function(' . $this->compileValue($functionReference) . '))',
                'call-string',
                $this->callSpan
            );
            $functionReference = $this->getFunctionReference($name, true);

            if ($functionReference === static::$null) {
                // not a Sass function: a plain CSS function
                $functionReference = [Type::T_FUNCTION, $name, [Type::T_LIST, ',', []]];
            }
        }

        if ($functionReference === static::$null) {
            return static::$null;
        }

        if (! in_array($functionReference[0], [Type::T_FUNCTION_REFERENCE, Type::T_FUNCTION])) {
            throw SassScriptException::forArgument(
                $this->valueToText($functionReference) . ' is not a function reference.',
                'function'
            );
        }

        $callArgs = [
            [null, $args[1], true]
        ];

        $call = [Type::T_FUNCTION_CALL, $functionReference, $callArgs];

        if ($this->callSpan !== null) {
            // what the function warns about is the call of `call()`
            $call['span'] = $this->callSpan;
        }

        return $this->reduce($call);
    }

    /** @var list<string> */
    private static $libGetFunction = ['name', 'css:false', 'module:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libGetFunction($args)
    {
        $nameArg = array_shift($args);
        $name = $this->identifierArgument($this->assertString($nameArg, 'name'), 'get-function');
        $isCss = false;

        if (count($args)) {
            $isCss = array_shift($args);
            $isCss = (($isCss === static::$true) ? true : false);
        }

        $module = count($args) ? array_shift($args) : null;

        if ($isCss) {
            if ($module !== null && $module !== static::$null) {
                throw new SassScriptException('$css and $module may not both be passed at once.');
            }

            return [Type::T_FUNCTION, $name, [Type::T_LIST, ',', []]];
        }

        // Function references are values embedding the function block and its
        // whole scope, which cannot be used as part of a memoization key.
        $this->hasFunctionReferences = true;

        if ($module !== null && $module !== static::$null) {
            $function = $this->moduleMembers->getModuleMember(
                $this->getModuleArgument($module),
                static::$namespaces['function'] . $this->normalizeName($name)
            );

            if ($function === null) {
                throw $this->error('Function not found: ' . $this->valueToText($nameArg));
            }

            return \is_array($function) ? $function : [Type::T_FUNCTION_REFERENCE, 'scss', $name, clone $function];
        }

        $reference = $this->getFunctionReference($name, true);

        if ($reference === static::$null) {
            throw $this->error('Function not found: ' . $this->valueToText($nameArg));
        }

        return $reference;
    }

    /**
     * Returns the module designated by the `$module` argument of a function.
     *
     * @param array<mixed>|Number $namespace
     *
     * @return Module
     *
     * @throws CompilerException
     */
    private function getModuleArgument($namespace, string $caller = '')
    {
        if (! $namespace instanceof Number && $namespace[0] === Type::T_MODULE_REFERENCE) {
            return $namespace[1];
        }

        if ($namespace instanceof Number || ($namespace[0] !== Type::T_STRING && $namespace[0] !== Type::T_KEYWORD)) {
            throw SassScriptException::forArgument(
                $this->compileValue($this->inspectFormatValue($namespace)) . ' is neither a string nor a module reference.',
                'module'
            );
        }

        $namespace = $this->identifierArgument($this->assertString($namespace, 'module'), $caller);

        if ($this->moduleScope === null || ! isset($this->moduleScope->namespaces[$namespace])) {
            throw $this->error('There is no module with namespace "%s".', $namespace);
        }

        return $this->moduleScope->namespaces[$namespace];
    }

    /** @var list<string> */
    private static $libContentExists = [];

    /**
     * @return array<mixed>|Number|null
     */
    private function libContentExists()
    {
        // the function can only be used by a mixin: look for the closest one
        for ($env = $this->getStoreEnv(); $env !== null; $env = $env->parentStore !== null ? $env->parentStore : $env->parent) {
            if ($env->marker === 'mixin') {
                return $this->toBool(! empty($env->store[static::$namespaces['special'] . 'content']));
            }

            if ($env->marker === 'function') {
                break;
            }
        }

        throw new SassScriptException('content-exists() may only be called within a mixin.');
    }

    /**
     * Sass 2 uses a name as written. Warn when resolving CSS escapes in
     * Sass 3 would change its meaning. A null caller denotes a keyword map.
     *
     * @param array<mixed> $string
     * @param array{int, int, int}|null $span
     */
    private function identifierArgument(array $string, ?string $caller, ?array $span = null): string
    {
        $name = $this->compileStringContent($string);
        if ($this->sassVersion === SassVersion::V1 || $caller === '' || preg_match('/^(?:--|-?[a-zA-Z_])[a-zA-Z0-9_-]*$/D', $name)) {
            return $name;
        }

        $quoted = $string[1] !== '';
        $canonical = $quoted ? self::escapeIdentifier($name) : Parser::canonicalIdentifier($name);
        if ($canonical === $name || ($canonical === null && $caller === null)) {
            return $name;
        }

        $function = 'meta.' . $caller;
        if ($quoted) {
            $text = $this->compileValue($string);
            $message = $caller === null
                ? "Function calls will interpret the quoted\nstring $text as the semantic value of an argument name in Dart\nSass 3.0.0."
                : "$function() will interpret the\nquoted string $text as the semantic value of an identifier\nin Dart Sass 3.0.0.";
            $message .= ' For forwards-compatibility, use an unquoted string instead:';
        } elseif ($canonical === null) {
            $prefix = $function . '()';
            $message = "$prefix will throw an error or\nthe unquoted string `$name` in Dart Sass 3.0.0 because it\nisn't a valid CSS identifier.";
        } elseif ($caller === null) {
            $message = "Function calls will interpret the unquoted\nstring `$name` as its value with escapes resolved in Dart Sass\n"
                . "3.0.0. For forwards-compatibility, use an unquoted string in canonical form\ninstead:";
        } else {
            $message = "$function() will interpret the\nunquoted string `$name` as its value with escapes resolved in Dart Sass "
                . "3.0.0. For forwards-compatibility, use an unquoted string in canonical form instead:";
        }

        if ($canonical !== null) {
            $suggestion = match ($caller) {
                null => $canonical . ': ...',
                'load', 'load-css' => $function . '(..., $with: (' . $canonical . ': ...))',
                default => $function . '(' . $canonical . ')',
            };
            // Dart Sass includes an extra closing parenthesis for quoted identifiers.
            $message .= "\n\nSuggestion: " . $suggestion . ($quoted && $caller !== null ? ')' : '');
        }

        $this->warnWithTrace($message . "\n\nMore info: https://sass-lang.com/d/meta-escape", 'meta-escape', $span ?? $this->callSpan);

        return $name;
    }

    private static function escapeIdentifier(string $name): string
    {
        $escaped = '';
        for ($i = 0, $length = \strlen($name); $i < $length; $i++) {
            $char = $name[$i];
            if (\ord($char) < 32 || \ord($char) === 127 || (ctype_digit($char) && ($i === 0 || ($i === 1 && $name[0] === '-')))) {
                $escaped .= '\\' . dechex(\ord($char)) . ' ';
            } elseif ($char >= "\x80" || ctype_alnum($char) || $char === '_' || ($char === '-' && $length > 1)) {
                $escaped .= $char;
            } else {
                $escaped .= '\\' . $char;
            }
        }

        return $escaped;
    }

    /** @return array<mixed> */
    private function metaIdentifier(string $name): array
    {
        return [Type::T_STRING, $this->sassVersion === SassVersion::V2 ? '' : '"', [$name]];
    }

    /**
     * `meta.module-variables($module)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaModuleVariables($args)
    {
        $module = $this->getModuleArgument($args[0]);
        $map = [Type::T_MAP, [], []];

        foreach ($this->moduleMembers->getModuleMembers($module) as $key => $owner) {
            if ($key[0] === '^' || $key[0] === '@' || Module::isPrivate($key)) {
                continue;
            }

            $map[1][] = $this->metaIdentifier(str_replace('_', '-', $key));
            $map[2][] = $this->moduleMembers->getModuleMember($owner[0], $owner[1]);
        }

        return $map;
    }

    /**
     * `meta.module-functions($module)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaModuleFunctions($args)
    {
        $module = $this->getModuleArgument($args[0]);
        $map = [Type::T_MAP, [], []];

        foreach ($this->moduleMembers->getModuleMembers($module) as $key => $owner) {
            if ($key[0] !== '^' || Module::isPrivate(substr($key, 1))) {
                continue;
            }

            $name = str_replace('_', '-', substr($key, 1));
            $function = $this->moduleMembers->getModuleMember($owner[0], $owner[1]);

            $map[1][] = $this->metaIdentifier($name);
            $map[2][] = \is_array($function) ? $function : [Type::T_FUNCTION_REFERENCE, 'scss', $name, $function];
        }

        $this->hasFunctionReferences = true;

        return $map;
    }

    /**
     * `meta.module-mixins($module)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaModuleMixins($args)
    {
        $module = $this->getModuleArgument($args[0]);
        $map = [Type::T_MAP, [], []];

        foreach ($this->moduleMembers->getModuleMembers($module) as $key => $owner) {
            if ($key[0] !== '@' || Module::isPrivate(substr($key, 1))) {
                continue;
            }

            $name = str_replace('_', '-', substr($key, 1));

            $map[1][] = $this->metaIdentifier($name);
            $map[2][] = [Type::T_MIXIN_REFERENCE, $name, $this->moduleMembers->getModuleMember($owner[0], $owner[1])];
        }

        $this->hasFunctionReferences = true;

        return $map;
    }

    /**
     * `meta.get-mixin($name, $module: null)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaGetMixin($args)
    {
        $name = $this->identifierArgument($this->assertString($args[0], 'name'), 'get-mixin');
        $key = static::$namespaces['mixin'] . $this->normalizeName($name);

        if (isset($args[1]) && $args[1] !== static::$null) {
            $mixin = $this->moduleMembers->getModuleMember($this->getModuleArgument($args[1]), $key);
        } else {
            $mixin = $this->get(static::$namespaces['mixin'] . $name, false);
        }

        if (! $mixin) {
            throw $this->error('Mixin not found: ' . $this->valueToText($args[0]));
        }

        // values embedding the mixin and its whole scope: see libGetFunction()
        $this->hasFunctionReferences = true;

        return [Type::T_MIXIN_REFERENCE, $name, $mixin];
    }

    /**
     * `meta.get-module($module)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaGetModule($args)
    {
        // a value embedding the module and its whole scope: see libGetFunction()
        $this->hasFunctionReferences = true;

        return [Type::T_MODULE_REFERENCE, $this->getModuleArgument($args[0], 'get-module')];
    }

    /**
     * `meta.load($url, $with: null)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaLoad($args)
    {
        $this->hasFunctionReferences = true;

        return [Type::T_MODULE_REFERENCE, $this->loadModuleForSassScript($args[0], $args[1] ?? null, 'load')];
    }

    /**
     * Loads a module for `meta.load()` and `meta.load-css()`
     *
     * @param array<mixed>|Number      $urlArg
     * @param array<mixed>|Number|null $withArg
     * @param string                   $caller  the name of the function or mixin, for the messages
     *
     * @return Module
     */
    private function loadModuleForSassScript($urlArg, $withArg, $caller)
    {
        $url = $this->compileStringContent($this->assertString($urlArg, 'url'));
        $values = [];

        if ($withArg !== null && $withArg !== static::$null) {
            $with = $this->assertMap($withArg, 'with');
            $privateDeprecation = false;

            foreach ($with[1] as $i => $key) {
                $originalName = $this->identifierArgument($this->assertString($key, 'with key'), $caller);
                $variable = $this->normalizeName($originalName);

                if (isset($values[$variable])) {
                    throw $this->error('The variable $%s was configured twice.', $originalName);
                }

                if (Module::isPrivate($variable) && ! $privateDeprecation) {
                    if ($this->sassVersion === SassVersion::V2) {
                        throw $this->error("Private variable \$%s can't be configured.", str_replace('_', '-', $variable));
                    }

                    $privateDeprecation = true;
                    $this->warnWithTrace(
                        'Configuring private variables (such as $' . $originalName . ") is deprecated.\n"
                        . 'This will be an error in Dart Sass 2.0.0.',
                        'with-private',
                        $this->callSpan
                    );
                }

                $values[$variable] = $with[2][$i];
            }
        }

        $this->enableModules();

        // the url is relative to the stylesheet of the call
        $currentDirectory = $this->currentDirectory;

        $sourceName = $this->sourceIndex !== null && isset($this->sourceNames[$this->sourceIndex])
            ? $this->sourceNames[$this->sourceIndex]
            : null;

        if ($sourceName !== null && isset($this->sourceIds[$sourceName])) {
            $this->currentDirectory = dirname($sourceName);
        }

        try {
            $configuration = new Configuration($values, $values !== []);
            $module = $this->loadModule($url, $configuration, $caller . '()', true);
            $this->moduleMembers->assertConfigurationIsEmpty($configuration, true);
        } finally {
            $this->currentDirectory = $currentDirectory;
        }

        return $module;
    }

    /**
     * `meta.accepts-content($mixin)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaAcceptsContent($args)
    {
        $mixin = $args[0];

        if ($mixin instanceof Number || $mixin[0] !== Type::T_MIXIN_REFERENCE) {
            throw new SassScriptException('$mixin: ' . $this->compileValue($mixin) . ' is not a mixin reference.');
        }

        if (\is_array($mixin[2])) {
            // built-in mixins: only `meta.apply()` passes its content along
            return $this->toBool($mixin[2][1] === 'apply');
        }

        return $this->toBool($this->hasContentRule($mixin[2]->children));
    }

    /**
     * Whether statements have a `@content` rule, at any depth.
     *
     * @param array<mixed> $children
     *
     * @return bool
     */
    private function hasContentRule(array $children)
    {
        foreach ($children as $child) {
            if ($child[0] === Type::T_MIXIN_CONTENT) {
                return true;
            }

            if (
                $child[0] === Type::T_INCLUDE && isset($child[3]) && $child[3] instanceof Block
                && $this->hasContentRule($child[3]->children)
            ) {
                // passed along in the content block of another mixin
                return true;
            }

            if (! isset($child[1]) || ! $child[1] instanceof Block) {
                continue;
            }

            if ($child[1]->children && $this->hasContentRule($child[1]->children)) {
                return true;
            }

            if ($child[1] instanceof IfBlock) {
                foreach ($child[1]->cases as $case) {
                    if ($this->hasContentRule($case->children)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * `meta.calc-name($calc)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaCalcName($args)
    {
        $name = $this->getCalculationName($args[0]);

        if ($name === null) {
            throw new SassScriptException('$calc: ' . $this->compileValue($args[0]) . ' is not a calculation.');
        }

        return $this->metaIdentifier($name);
    }

    /**
     * `meta.calc-args($calc)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaCalcArgs($args)
    {
        if ($this->getCalculationName($args[0]) === null) {
            throw new SassScriptException('$calc: ' . $this->compileValue($args[0]) . ' is not a calculation.');
        }

        $list = [Type::T_LIST, ',', []];
        $arguments = isset($args[0][2][2]) && \is_array($args[0][2][2]) ? $args[0][2][2] : [];

        foreach ($arguments as $argument) {
            if ($argument instanceof Number || $this->getCalculationName($argument) !== null) {
                $list[2][] = $argument;
            } else {
                // anything which is neither a number nor a calculation is an unquoted string
                $list[2][] = [Type::T_STRING, '', [$this->compileValue($argument)]];
            }
        }

        return $list;
    }

    /**
     * `meta.type-of($value)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function metaTypeOf($args)
    {
        return [Type::T_KEYWORD, $this->getTypeOf($args[0])];
    }

    /**
     * Include a mixin of a built-in module.
     *
     * @param string            $name
     * @param array<mixed>|null $argValues
     * @param array<mixed>      $child     the `@include` statement
     * @param OutputBlock       $out
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function includeBuiltinMixin($name, $argValues, array $child, OutputBlock $out)
    {
        if ($name === 'apply') {
            // `meta.apply($mixin, $args...)`: include the mixin with the other arguments
            $args = $argValues !== null ? array_values($argValues) : [];
            $mixin = null;

            if (isset($args[0]) && ! empty($args[0][2]) && empty($args[0][0])) {
                // `meta.apply($rest...)`: the mixin is the first item of the list, or
                // the item of the map with its name
                $rest = $this->reduce($args[0][1], true);
                $spread = [];

                if (! $rest instanceof Number && $rest[0] === Type::T_MAP) {
                    foreach ($rest[1] as $k => $key) {
                        $spread[] = [
                            [Type::T_VARIABLE, $this->compileStringContent($this->coerceString($key))],
                            $rest[2][$k],
                            false,
                        ];
                    }
                } elseif (! $rest instanceof Number && $rest[0] === Type::T_LIST) {
                    foreach ($rest[2] as $item) {
                        $spread[] = [null, $item, false];
                    }

                    if (isset($rest[3]) && \is_array($rest[3])) {
                        foreach ($this->getArgumentListKeywords($rest) as $keyword => $item) {
                            $spread[] = [[Type::T_VARIABLE, $keyword], $item, false];
                        }
                    }
                } else {
                    $spread[] = [null, $rest, false];
                }

                $args = array_merge($spread, \array_slice($args, 1));
            }

            foreach ($args as $i => $arg) {
                if ($arg === static::$null) {
                    continue;
                }

                if (empty($arg[0]) && empty($arg[2]) && $i === 0) {
                    $mixin = $this->reduce($arg[1], true);
                    unset($args[$i]);
                    break;
                }

                if (! empty($arg[0]) && $this->normalizeName($arg[0][1]) === 'mixin') {
                    $mixin = $this->reduce($arg[1], true);
                    unset($args[$i]);
                    break;
                }
            }

            if ($mixin === null) {
                throw $this->error('Missing argument $mixin.');
            }

            if ($mixin instanceof Number || $mixin[0] !== Type::T_MIXIN_REFERENCE) {
                throw $this->error('$mixin: %s is not a mixin reference.', $this->compileValue($mixin));
            }

            $child[1] = $mixin;
            $child[2] = array_values($args);

            $this->compileChild($child, $out);

            return;
        }

        if ($name === 'css') {
            // `meta.css($module)`
            $sorted = $this->sortNativeFunctionArgs('css', ['module'], $argValues !== null ? $argValues : []);
            $module = $this->getModuleArgument($this->reduce($sorted[0], true));
        } else {
            assert($name === 'load-css');

            // `meta.load-css($url, $with: null)`
            $args = $this->sortNativeFunctionArgs('load-css', ['url', 'with:null'], $argValues !== null ? $argValues : []);

            $callSpan = $this->callSpan;
            $this->callSpan = $this->statementSpan($child) ?? $callSpan;

            try {
                $module = $this->loadModuleForSassScript(
                    $this->reduce($args[0], true),
                    $args[1] !== null ? $this->reduce($args[1], true) : null,
                    'load-css'
                );
            } finally {
                $this->callSpan = $callSpan;
            }
        }

        if ($module->builtin === null) {
            // the CSS of the module is included each time, like the content of a mixin
            $included = [];
            assert($this->scope !== null && $this->env !== null);
            $this->moduleCss->include(
                $module,
                $included,
                $this->moduleCss->createGroup($this->cssModuleId),
                $this->scope,
                $this->env,
                $this->currentRule !== null && ! $this->atRootExcludesRule ? $this->currentRule[1] : null
            );
        }
    }

    /** @var list<string> */
    private static $libIf = ['condition', 'if-true', 'if-false'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libIf($args)
    {
        list($cond, $t, $f) = $args;

        if (! $this->isTruthy($this->reduce($cond, true))) {
            return $this->reduceWithoutSlash($f);
        }

        return $this->reduceWithoutSlash($t);
    }

    /** @var list<string> */
    private static $libTypeOf = ['value'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function libTypeOf($args)
    {
        $value = $args[0];

        return [Type::T_KEYWORD, $this->getTypeOf($value)];
    }

    /**
     * @param array<mixed>|Number $value
     *
     * @return string
     */
    private function getTypeOf($value)
    {
        if ($value instanceof Number) {
            return Type::T_NUMBER;
        }

        switch ($value[0]) {
            case Type::T_KEYWORD:
                if ($value === static::$true || $value === static::$false) {
                    return 'bool';
                }

                $raw = $value[1];

                if (isset(self::$keywordKeyCache[$raw])) {
                    return self::$keywordKeyCache[$raw] === false ? 'color' : 'string';
                }

                if ($this->coerceColor($value)) {
                    return 'color';
                }

                return 'string';

            case Type::T_FUNCTION:
                return $this->getCalculationName($value) !== null ? 'calculation' : 'string';

            case Type::T_FUNCTION_REFERENCE:
                return 'function';

            case Type::T_MIXIN_REFERENCE:
                return 'mixin';

            case Type::T_MODULE_REFERENCE:
                return 'module';

            case Type::T_LIST:
                if (isset($value[3]) && \is_array($value[3])) {
                    return 'arglist';
                }

                return Type::T_LIST;

            default:
                return $value[0];
        }
    }

    /** @var list<string> */
    private static $libFeatureExists = ['feature'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libFeatureExists($args)
    {
        $string = $this->assertString($args[0], 'feature');
        $name = $this->compileStringContent($string);

        $this->warnWithTrace(
            "The feature-exists() function is deprecated.\n\nMore info: https://sass-lang.com/d/feature-exists",
            'feature-exists',
            $this->callSpan
        );

        return $this->toBool(
            \array_key_exists($name, $this->registeredFeatures) ? $this->registeredFeatures[$name] : false
        );
    }

    /** @var list<string> */
    private static $libFunctionExists = ['name', 'module:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libFunctionExists($args)
    {
        $name = $this->identifierArgument($this->assertString($args[0], 'name'), 'function-exists');

        if (isset($args[1]) && $args[1] !== static::$null) {
            $module = $this->getModuleArgument($args[1]);

            return $this->toBool(
                $this->moduleMembers->getModuleMember($module, static::$namespaces['function'] . $this->normalizeName($name)) !== null
            );
        }

        // user defined functions
        if ($this->has(static::$namespaces['function'] . $name)) {
            return self::$true;
        }

        $name = $this->normalizeName($name);

        if (isset($this->userFunctions[$name])) {
            return self::$true;
        }

        // built-in functions
        $f = $this->isRemovedGlobalFunction($name) ? null : $this->getBuiltinFunction($name);

        return $this->toBool(\is_callable($f));
    }

    /** @var list<string> */
    private static $libGlobalVariableExists = ['name', 'module:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libGlobalVariableExists($args)
    {
        $name = $this->identifierArgument($this->assertString($args[0], 'name'), 'global-variable-exists');

        if (isset($args[1]) && $args[1] !== static::$null) {
            $module = $this->getModuleArgument($args[1]);

            return $this->toBool($this->moduleMembers->getModuleMember($module, $this->normalizeName($name)) !== null);
        }

        return $this->toBool($this->has($name, $this->rootEnv));
    }

    /** @var list<string> */
    private static $libMixinExists = ['name', 'module:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libMixinExists($args)
    {
        $name = $this->identifierArgument($this->assertString($args[0], 'name'), 'mixin-exists');

        if (isset($args[1]) && $args[1] !== static::$null) {
            $module = $this->getModuleArgument($args[1]);

            return $this->toBool(
                $this->moduleMembers->getModuleMember($module, static::$namespaces['mixin'] . $this->normalizeName($name)) !== null
            );
        }

        return $this->toBool($this->has(static::$namespaces['mixin'] . $name));
    }

    /** @var list<string> */
    private static $libVariableExists = ['name'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libVariableExists($args)
    {
        $name = $this->identifierArgument($this->assertString($args[0], 'name'), 'variable-exists');

        return $this->toBool($this->has($name));
    }

    /** @var list<string> */
    private static $libCounter = ['args...'];

    /**
     * Workaround IE7's content counter bug.
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function libCounter($args)
    {
        $list = array_map([$this, 'compileValue'], $args[0][2]);

        return [Type::T_STRING, '', ['counter(' . implode(',', $list) . ')']];
    }

    /**
     * @internal
     *
     * A value as `meta.inspect()` writes it, to compile
     *
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>
     */
    public function inspectValue($value)
    {
        return $this->inspectFormatValue($value);
    }

    /**
     * @internal
     *
     * A value as Dart Sass writes it in its messages: as `meta.inspect()`
     * does, a list being in parentheses
     *
     * @param array<mixed>|Number $value
     *
     * @return string
     */
    public function valueToText($value)
    {
        $text = $this->compileValue($this->inspectFormatValue($value));

        if (
            ! $value instanceof Number && $value[0] === Type::T_LIST && $value[2]
            && (empty($value['enclosing']) || $value['enclosing'] !== 'bracket')
            && ! (\count($value[2]) === 1 && $value[1] === ',')
            && ! (isset($text[0]) && $text[0] === '(' && substr($text, -1) === ')' && ! empty($value['enclosing']))
        ) {
            return '(' . $text . ')';
        }

        return $text;
    }

    /**
     * @param array<mixed>|Number $value
     * @param bool                $force_enclosing_display
     *
     * @return array<mixed>
     */
    private function inspectFormatValue($value, $force_enclosing_display = false)
    {
        if ($value === static::$null) {
            $value = [Type::T_KEYWORD, 'null'];
        }

        $stringValue = [$value];

        if ($value instanceof Number) {
            return [Type::T_STRING, '', $stringValue];
        }

        if ($value[0] === Type::T_MAP) {
            $entries = [];

            foreach ($value[1] as $i => $key) {
                $parts = [];

                foreach ([$key, $value[2][$i]] as $part) {
                    $text = $this->compileValue($this->inspectFormatValue($part));

                    if (
                        ! $part instanceof Number && $part[0] === Type::T_LIST && $part[1] === ','
                        && (empty($part['enclosing']) || $part['enclosing'] === 'parent')
                    ) {
                        $text = "($text)";
                    }

                    $parts[] = $text;
                }

                $entries[] = $parts[0] . ': ' . $parts[1];
            }

            return [Type::T_STRING, '', ['(' . implode(', ', $entries) . ')']];
        }

        if ($value[0] === Type::T_LIST) {
            if (
                \count($value[2]) === 1 && ($value[1] === '' || $value[1] === ' ')
                && (empty($value['enclosing']) || $value['enclosing'] === 'parent')
            ) {
                $item = $value[2][0];
                $inspected = $this->inspectFormatValue($item, $force_enclosing_display);

                if (
                    ! $item instanceof Number && $item[0] === Type::T_LIST && \count($item[2]) > 1
                    && (empty($item['enclosing']) || $item['enclosing'] === 'parent')
                ) {
                    // a list in a list of one element
                    return [Type::T_STRING, '', ['(' . $this->compileValue($inspected) . ')']];
                }

                return $inspected;
            }

            if (\count($value[2]) === 1 && ($value[1] === ',' || $value[1] === '/')) {
                // a list of one element is written with its separator: `(1,)`
                $single = $this->compileValue($this->inspectFormatValue($value[2][0], true));
                $single .= $value[1];
                $bracket = isset($value['enclosing']) && $value['enclosing'] === 'bracket';

                return [Type::T_STRING, '', [$bracket ? "[$single]" : "($single)"]];
            }

            if (
                ! empty($value['enclosing']) &&
                ($force_enclosing_display ||
                    ($value['enclosing'] === 'bracket') ||
                    ! \count($value[2]))
            ) {
                $value['enclosing'] = 'forced_' . $value['enclosing'];
                $force_enclosing_display = true;
            } elseif (! \count($value[2])) {
                $value['enclosing'] = 'forced_parent';
            }

            // the separators, from the one binding the least
            $precedences = [',' => 0, '/' => 1, ' ' => 2, '' => 2];
            $precedence = isset($precedences[(string) $value[1]]) ? $precedences[(string) $value[1]] : 2;

            foreach ($value[2] as $k => $listelement) {
                $forceElement = $force_enclosing_display;

                if (
                    ! $listelement instanceof Number
                    && $listelement[0] === Type::T_LIST
                    && \count($listelement[2]) > 1
                    && (empty($listelement['enclosing']) || $listelement['enclosing'] === 'parent')
                    && \count($value[2]) > 1
                    && (isset($precedences[(string) $listelement[1]]) ? $precedences[(string) $listelement[1]] : 2) <= $precedence
                ) {
                    // a nested list needs parentheses when its separator does not bind
                    // more than the one of the list
                    $listelement['enclosing'] = 'parent';
                    $forceElement = true;
                }

                $value[2][$k] = $this->inspectFormatValue($listelement, $forceElement);
            }

            $stringValue = [$value];
        }

        return [Type::T_STRING, '', $stringValue];
    }

    /** @var list<string> */
    private static $libInspect = ['value'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libInspect($args)
    {
        $value = $args[0];

        return $this->inspectFormatValue($value);
    }

    /** @var list<string> */
    private static $libScssphpGlob = ['pattern'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libScssphpGlob($args)
    {
        @trigger_error(sprintf('The "scssphp-glob" function is deprecated an will be removed in ScssPhp 2.0. Register your own alternative through "%s::registerFunction', __CLASS__), E_USER_DEPRECATED);

        ++$this->loggedMessages;
        $this->logger->warn('The "scssphp-glob" function is deprecated an will be removed in ScssPhp 2.0.', true);

        $string = $this->assertString($args[0], 'pattern');
        $pattern = $this->compileStringContent($string);
        if (!$this->resolver->nativePaths) {
            throw $this->error('scssphp-glob() requires the default local filesystem.');
        }

        $matches = glob($pattern) ?: [];
        $listParts = [];

        foreach ($matches as $match) {
            if (! is_file($match)) {
                continue;
            }

            $listParts[] = [Type::T_STRING, '"', [$match]];
        }

        return [Type::T_LIST, ',', $listParts];
    }
}
