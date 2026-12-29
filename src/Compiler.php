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

use Shyim\ScssPhp\Block\CallableBlock;
use Shyim\ScssPhp\Block\ContentBlock;
use Shyim\ScssPhp\Block\EachBlock;
use Shyim\ScssPhp\Block\ElseBlock;
use Shyim\ScssPhp\Block\ElseifBlock;
use Shyim\ScssPhp\Block\ForBlock;
use Shyim\ScssPhp\Block\IfBlock;
use Shyim\ScssPhp\Block\WhileBlock;
use Shyim\ScssPhp\Compiler\Builtin;
use Shyim\ScssPhp\Compiler\ColorSpaces;
use Shyim\ScssPhp\Compiler\Configuration;
use Shyim\ScssPhp\Compiler\Environment;
use Shyim\ScssPhp\Compiler\Module;
use Shyim\ScssPhp\Compiler\ModuleScope;
use Shyim\ScssPhp\Compiler\Part;
use Shyim\ScssPhp\Compiler\StylesheetResolver;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Exception\InvalidStylesheetPathException;
use Shyim\ScssPhp\Exception\SassException;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Filesystem\FilesystemInterface;
use Shyim\ScssPhp\Filesystem\LocalFilesystem;
use Shyim\ScssPhp\Filesystem\SourceFile;
use Shyim\ScssPhp\Formatter\Compressed;
use Shyim\ScssPhp\Formatter\Expanded;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Logger\LoggerInterface;
use Shyim\ScssPhp\Logger\QuietLogger;
use Shyim\ScssPhp\Logger\StreamLogger;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Selector\SelectorParser;
use Shyim\ScssPhp\SourceMap\SourceMapGenerator;
use Shyim\ScssPhp\Util\IndentedSyntax;
use Shyim\ScssPhp\Util\Path;

/**
 * The scss compiler and parser.
 *
 * Converting SCSS to CSS is a three stage process. The incoming file is parsed
 * by `Parser` into a syntax tree, then it is compiled into another tree
 * representing the CSS structure by `Compiler`. The CSS tree is fed into a
 * formatter, like `Formatter` which then outputs CSS as a string.
 *
 * During the first compile, all values are *reduced*, which means that their
 * types are brought to the lowest form before being dump as strings. This
 * handles math equations, variable dereferences, and the like.
 *
 * The `compile` function of `Compiler` is the entry point.
 *
 * In summary:
 *
 * The `Compiler` class creates an instance of the parser, feeds it SCSS code,
 * then transforms the resulting tree to a CSS tree. This class also holds the
 * evaluation context, such as all available mixins and variables at any given
 * time.
 *
 * The `Parser` class is only concerned with parsing its input.
 *
 * The `Formatter` takes a CSS tree, and dumps it to a formatted string,
 * handling things like indentation.
 */

/**
 * SCSS compiler
 *
 * @author Leaf Corcoran <leafot@gmail.com>
 *
 *
 * @phpstan-import-type SassKeyword from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassString from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassList from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassMap from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassColor from \Shyim\ScssPhp\Type
 */
final class Compiler
{
    use Builtin\Calculations;
    use Builtin\MetaFunctions;
    use Builtin\SelectorBuiltins;
    use Part\AtRules;
    use Part\Diagnostics;
    use Part\FunctionCalls;
    use Part\GeneratedCode;
    use Part\Imports;
    use Part\Modules;
    use Part\Scopes;
    use Part\Selectors;
    use Part\Values;

    const SOURCE_MAP_NONE   = 0;
    const SOURCE_MAP_INLINE = 1;
    const SOURCE_MAP_FILE   = 2;

    /**
     * @var array<string, string>
     */
    private static $namespaces = [
        'special'  => '%',
        'mixin'    => '@',
        'function' => '^',
    ];

    /**
     * @var array{Type::T_KEYWORD, 'true'}
     */
    public static $true         = [Type::T_KEYWORD, 'true'];
    /**
     * @var array{Type::T_KEYWORD, 'false'}
     */
    public static $false        = [Type::T_KEYWORD, 'false'];
    /**
     * @var array{Type::T_NULL}
     */
    public static $null         = [Type::T_NULL];
    /**
     * @internal
     *
     * @var array{Type::T_STRING, '', array{}}
     */
    public static $nullString   = [Type::T_STRING, '', []];
    /**
     * @internal
     *
     * @var array{Type::T_KEYWORD, ''}
     */
    public static $defaultValue = [Type::T_KEYWORD, ''];
    /**
     * @internal
     *
     * @var array{Type::T_SELF}
     */
    public static $selfSelector = [Type::T_SELF];
    /**
     * @var array{Type::T_LIST, '', array{}}
     */
    public static $emptyList    = [Type::T_LIST, '', []];
    /**
     * @var array{Type::T_MAP, array{}, array{}}
     */
    public static $emptyMap     = [Type::T_MAP, [], []];
    /**
     * @var array{Type::T_STRING, '"', array{}}
     */
    public static $emptyString  = [Type::T_STRING, '"', []];
    /**
     * @internal
     *
     * @var array{Type::T_KEYWORD, 'with'}
     */
    public static $with         = [Type::T_KEYWORD, 'with'];
    /**
     * @internal
     *
     * @var array{Type::T_KEYWORD, 'without'}
     */
    public static $without      = [Type::T_KEYWORD, 'without'];
    /**
     * @internal
     *
     * @var array{Type::T_LIST, '', array{}, array{}}
     */
    public static $emptyArgumentList = [Type::T_LIST, '', [], []];

    /**
     * @var array<int, string|callable>
     */
    private $importPaths = [];
    /**
     * @var array<string, Block>
     */
    private $importCache = [];

    /**
     * @var string[]
     */
    private $importedFiles = [];

    /**
     * @var array
     * @phpstan-var array<string, array{0: \Closure, 1: string[]}>
     */
    private $userFunctions = [];
    /**
     * The modules the stylesheet being evaluated has access to.
     *
     * @var ModuleScope|null
     */
    private $moduleScope;

    /**
     * The module of the entrypoint of the compilation.
     *
     * @var Module|null
     */
    private $entryModule;

    /**
     * The modules loaded during the compilation, indexed by canonical url.
     *
     * @var array<string, Module>
     */
    private $modules = [];

    /**
     * The canonical urls of the modules being loaded, to detect loops.
     *
     * @var array<string, true>
     */
    private $activeModules = [];

    /**
     * @var int
     */
    private $moduleCount = 0;

    /**
     * The id of the module whose CSS is being generated.
     *
     * @var int
     */
    private $cssModuleId = 0;

    /**
     * The configuration of the module being loaded.
     *
     * @var Configuration|null
     */
    private $configuration;

    /**
     * Whether the current compilation uses the module system (`@use` or
     * `@forward`). Nothing related to modules is done until it does.
     *
     * @var bool
     */
    private $usesModules = false;

    private StylesheetResolver $resolver;
    private SassVersion $sassVersion = SassVersion::V1;

    /** @var array<string, string> Canonical identities by logical filename. */
    private array $sourceIds = [];

    /** @var array<string, string> Original input before indented syntax conversion. */
    private array $sourceContents = [];

    /**
     * The blocks (by object id) which were split by splitOutputBlocks(): what
     * they contained was written before them.
     *
     * @var array<int, true>
     */
    private $splitOutputBlockIds = [];

    /**
     * Whether a declaration of a `@supports` condition is being evaluated: its
     * calculations are not simplified.
     *
     * @var bool
     */
    private $inSupportsDeclaration = false;

    /**
     * Counter giving their rank to the blocks and to the `@extend` rules.
     *
     * @var int
     */
    private $evaluationOrder = 0;

    /**
     * The mixin or function of another module about to be called: its scope
     * is entered once the arguments of the call are evaluated.
     *
     * @var array{0: CallableBlock, 1: string}|null
     */
    private $pendingCallee;
    /**
     * @var array<string, array<mixed>|Number>
     */
    private $registeredVars = [];
    /**
     * @var array<string, bool>
     */
    private $registeredFeatures = [
        'extend-selector-pseudoclass' => true,
        'custom-property'             => true,
        'at-error'                    => true,
        'units-level-3'               => true,
        'global-variable-shadowing'   => true,
    ];

    /**
     * The text of the stylesheets, by their index in the source names
     *
     * @var array<int, string>
     */
    private $sourceTexts = [];

    /**
     * Where the function call being evaluated is written: its start, its end
     * and the index of its stylesheet
     *
     * @var array{int, int, int}|null
     */
    private $callSpan;

    /**
     * The style rule being evaluated: its block and its output block
     *
     * @var array{Block, OutputBlock}|null
     */
    private $currentRule;

    /**
     * Where the lists assigned to variables are written, by variable name
     *
     * @var array<string, array{int, int, int}>
     */
    private $variableSpans = [];

    /**
     * The frame of the function or of the mixin whose arguments are being
     * prepared: its default values are evaluated in it
     *
     * @var string|null
     */
    private $calleeFrame;

    /**
     * Whether the selector being evaluated is the one of a style rule: a color
     * in its interpolations is probably a mistake
     *
     * @var bool
     */
    private $warnsAboutSelectorColors = false;

    /**
     * The warnings already logged about a part of a stylesheet
     *
     * @var array<string, true>
     */
    private $warningsEmitted = [];

    /**
     * Whether the warnings are not logged: they are not built then
     *
     * @var bool
     */
    private $isQuiet = false;

    /**
     * Whether global built-in function deprecation warnings are active
     *
     * @var bool
     */
    private $warnGlobalBuiltIn = true;

    /**
     * Cached escaped keyword strings (formatter-independent, non-PUA strings only)
     *
     * @internal
     *
     * @var array<string, string>
     */
    public static $escapedKeywords = [];

    /**
     * Cached keyword text for non-color keywords, or false when the keyword is a color
     * (formatter-independent, non-PUA strings only)
     *
     * @internal
     *
     * @var array<string, string|false>
     */
    public static $keywordKeyCache = [];

    /**
     * Value types that reduce() always returns unchanged
     *
     * @var array<string, true>
     */
    private const FINAL_TYPES = [
        Type::T_KEYWORD => true,
        Type::T_NULL => true,
        Type::T_COLOR => true,
        Type::T_FUNCTION => true,
        Type::T_FUNCTION_REFERENCE => true,
        Type::T_MIXIN_REFERENCE => true,
        Type::T_MODULE_REFERENCE => true,
    ];

    /**
     * Cached dash-to-underscore normalized variable/function names
     *
     * @internal
     *
     * @var array<string, string>
     */
    public static $normalizedNames = [];

    /**
     * Cached built-in function references bound to this compiler instance
     *
     * @var array<string, array<mixed>>
     */
    private $builtinFunctionRefs = [];

    /**
     * The name of the function being called, as it is written
     *
     * @var string|null
     */
    private $callName;

    /**
     * Whether the rules being evaluated are in an `@at-root` rule which leaves
     * the style rule out
     *
     * @var bool
     */
    private $atRootExcludesRule = false;

    /**
     * The selectors of the style rule being evaluated: the value of `&`
     *
     * @var array<mixed>|null
     */
    private $selfSelectors;

    /**
     * The selectors of that rule which are written on a line of their own,
     * by their position
     *
     * @var array<int, true>|null
     */
    private $selfLineBreaks;

    /**
     * Whether the statements being evaluated are in a rule of a plain CSS file
     * which stays nested in another rule: the at-rules are written where they
     * are, rather than outside of the style rules.
     *
     * @var bool
     */
    private $inNestedCss = false;

    /**
     * The selectors of the last result of multiplySelectors() which are written
     * on a line of their own, by their position
     *
     * @internal
     *
     * @var array<int, true>|null
     */
    public $multipliedLineBreaks;

    /**
     * Whether the rules being evaluated are the blocks of a `@keyframes` rule
     *
     * @var bool
     */
    private $inKeyframes = false;

    /**
     * What the generated code is bound to, once there is some
     *
     * @var \Shyim\ScssPhp\CodeCache\Runtime|null
     */
    private $runtime;

    /**
     * The beginning of the names of the declarations, in nested properties
     *
     * @var string
     */
    private $declarationPrefix = '';

    /**
     * @var int
     * @phpstan-var self::SOURCE_MAP_*
     */
    private $sourceMap = self::SOURCE_MAP_NONE;

    /**
     * @var array
     * @phpstan-var array{sourceRoot?: string, sourceMapFilename?: string|null, sourceMapURL?: string|null, sourceMapWriteTo?: string|null, outputSourceFiles?: bool, sourceMapRootpath?: string, sourceMapBasepath?: string}
     */
    private $sourceMapOptions = [];

    /**
     * @var bool
     */
    private $charset = true;

    /**
     * @var Formatter
     */
    private $formatter;

    /**
     * @var string
     * @phpstan-var class-string<Formatter>
     */
    private $configuredFormatter = Expanded::class;

    /**
     * @var Environment
     */
    private $rootEnv;
    /**
     * @var OutputBlock|null
     */
    private $rootBlock;

    /**
     * The current scope: there is none between two compilations
     *
     * @var Environment|null
     */
    private $env;
    /**
     * @var OutputBlock|null
     */
    private $scope;
    /**
     * @var Environment|null
     */
    private $storeEnv;
    /**
     * @var array<int, string|null>
     */
    private $sourceNames;

    /**
     * @var Cache|null
     */
    private $cache;

    /**
     * @var int
     */
    private $indentLevel;

    /**
     * The members of the modules
     *
     * @var Compiler\ModuleMembers
     */
    private $moduleMembers;

    /**
     * The CSS of the modules of the stylesheet being compiled
     *
     * @var Compiler\ModuleCss
     */
    private $moduleCss;

    /**
     * The `@extend` rules of the stylesheet being compiled
     *
     * @var Compiler\ExtendRules
     */
    private $extendRules;

    /**
     * @var Parser|null
     */
    private $parser;
    /**
     * @var int|null
     */
    private $sourceIndex;
    /**
     * @var int|null
     */
    private $sourceLine;
    /**
     * @var int|null
     */
    private $sourceColumn;
    /**
     * @var bool|null
     */
    private $shouldEvaluate;

    /**
     * @var array<int, array<mixed>>
     */
    private $callStack = [];

    /**
     * Normalized names of the functions defined with `@function` during the
     * current compilation, in any scope.
     *
     * @var array<string, true>
     */
    private $definedFunctions = [];

    /**
     * The method name and the prototype of the built-in functions, and the
     * property holding the object they are a method of (null for the compiler
     * itself), indexed by the name they are called with.
     *
     * @var array<string, array{0: string, 1: array<mixed>|null, 2: string|null}>
     */
    private static $builtinFunctions = [];

    /**
     * Whether results of side-effect free `@function` calls may be memoized
     * during the current compilation.
     *
     * @see Compiler::callScssFunction()
     *
     * @var bool
     */
    private $memoizeFunctions = false;

    /**
     * The stylesheets being imported, by path: a stylesheet importing itself,
     * directly or not, is an error.
     *
     * @var array<string, true>
     */
    private $importsInProgress = [];

    /**
     * The last map or list read from the variable of each name which was found
     * to hold nothing but final values.
     *
     * @var array<string, array<mixed>>
     */
    private $finalContainers = [];

    /**
     * Memoization state per `@function`, indexed by the object id of its block:
     * 0 when the function cannot be memoized, 1 while it is being tried and 2
     * once it proved to be called repeatedly with the same arguments (and -1
     * during its analysis).
     *
     * @var array<int, int>
     */
    private $functionMemoState = [];

    /**
     * The function blocks having a memoization state. Holding them guarantees
     * that their object ids are not reused by another block.
     *
     * @var array<int, CallableBlock>
     */
    private $functionMemoBlocks = [];

    /**
     * Memoized function results, indexed by function and by serialized arguments.
     *
     * @var array<int, array<string, array{0: array<mixed>|Number, 1: int|null, 2: int|null, 3: int|null}>>
     */
    private $functionMemo = [];

    /**
     * Number of memoized results per function.
     *
     * @var array<int, int>
     */
    private $functionMemoSize = [];

    /**
     * Names of the global variables a memoizable function (or the functions it
     * calls) may read. Their values are part of the memoization key.
     *
     * @var array<int, list<string>>
     */
    private $functionMemoGlobals = [];

    /**
     * Normalized names of the functions a memoizable function may call, directly
     * or not.
     *
     * @var array<int, array<string, true>>
     */
    private $functionMemoCallees = [];

    /**
     * Functions found to be memoizable by the analysis in progress, or null
     * when no analysis is in progress.
     *
     * @var list<int>|null
     */
    private $memoAnalysisPending;

    /**
     * Whether the analysis in progress met a recursive call.
     *
     * @var bool
     */
    private $memoAnalysisIsCyclic = false;

    /**
     * Whether the analysis in progress rejected a function.
     *
     * @var bool
     */
    private $memoAnalysisHasFailure = false;

    /**
     * The key part standing for the current value of global variables, along
     * with the value it was computed from.
     *
     * @var array<string, array{0: mixed, 1: string}>
     */
    private $serializedGlobals = [];

    /**
     * Identifiers given to the distinct (serialized) values of global variables,
     * used to keep the memoization keys short without any risk of collision.
     *
     * @var array<string, int>
     */
    private $globalValueIds = [];

    /**
     * Number of messages sent to the logger. Used to detect function calls
     * that emitted a warning, as these must not be memoized.
     *
     * @var int
     */
    private $loggedMessages = 0;

    /**
     * Whether the stylesheet starts with a comment which is not written (the
     * URL of a source map): the output starts with the line it would be on
     *
     * @var bool
     */
    private $startsWithEmptyLine = false;

    /**
     * Whether function references (the result of `get-function()`) were created
     * during the current compilation. Arguments have to be checked for them
     * before being used as a memoization key.
     *
     * @var bool
     */
    private $hasFunctionReferences = false;

    /**
     * @var array<string, string> Logical filenames in first-use order, keyed by canonical identity.
     */
    private $includedFiles = [];

    /**
     * The directory of the currently processed file
     *
     * @var string|null
     */
    private $currentDirectory;

    /**
     * The directory of the input file
     *
     * @var string
     */
    private $rootDirectory;

    /**
     * @var bool
     */
    private $legacyCwdImportPath = false;

    /**
     * @var Logger\DeprecationProcessingLogger
     */
    private $logger;

    /**
     * Constructor
     *
     * @param array|null $cacheOptions
     * @phpstan-param array{cacheDir: string, prefix?: string}|null $cacheOptions
     */
    public function __construct($cacheOptions = null)
    {
        $this->setFilesystem(new LocalFilesystem());
        $this->sourceNames = [];
        $this->extendRules = new Compiler\ExtendRules($this);
        $this->moduleCss = new Compiler\ModuleCss($this);
        $this->moduleMembers = new Compiler\ModuleMembers($this);
        $this->colorFunctions = new Builtin\ColorFunctions($this);
        $this->listFunctions = new Builtin\ListFunctions($this);
        $this->mapFunctions = new Builtin\MapFunctions($this);
        $this->mathFunctions = new Builtin\MathFunctions($this);
        $this->stringFunctions = new Builtin\StringFunctions($this);

        // Run the test suite against the same cache used by applications.
        if ($cacheOptions === null) {
            $directory = getenv('SCSS_NEXT_TREE_CACHE');
            if ($directory !== false && $directory !== '') {
                $cacheOptions = ['cacheDir' => $directory];
            }
        }
        if ($cacheOptions) {
            $this->cache = new Cache($cacheOptions);
        }

        $stderr = fopen('php://stderr', 'w');
        $this->logger = new Logger\DeprecationProcessingLogger(
            $stderr !== false ? new StreamLogger($stderr, true) : new QuietLogger()
        );
    }

    /**
     * @var Builtin\ColorFunctions
     *
     * @internal
     */
    public $colorFunctions;

    /**
     * @var Builtin\ListFunctions
     *
     * @internal
     */
    public $listFunctions;

    /**
     * @var Builtin\MapFunctions
     *
     * @internal
     */
    public $mapFunctions;

    /**
     * @var Builtin\MathFunctions
     *
     * @internal
     */
    public $mathFunctions;

    /**
     * @var Builtin\StringFunctions
     *
     * @internal
     */
    public $stringFunctions;

    /**
     * The methods which are built-in functions (and any other method), by their
     * exact PHP name: the property holding the object they are a method of
     * (null for the compiler itself), and their name.
     *
     * @var array<string, array{string|null, string}>|null
     */
    private static $builtinMethods;

    /**
     * @param string $method the exact name of a method
     *
     * @return array{string|null, string}|null
     */
    private static function builtinMethod($method)
    {
        if (self::$builtinMethods === null) {
            $methods = [];

            foreach (get_class_methods(self::class) as $name) {
                $methods[$name] = [null, $name];
            }

            $libraries = [
                'colorFunctions' => Builtin\ColorFunctions::class,
                'listFunctions' => Builtin\ListFunctions::class,
                'mapFunctions' => Builtin\MapFunctions::class,
                'mathFunctions' => Builtin\MathFunctions::class,
                'stringFunctions' => Builtin\StringFunctions::class,
            ];

            foreach ($libraries as $property => $class) {
                foreach (get_class_methods($class) as $name) {
                    if ($name !== '__construct') {
                        $methods[$name] = [$property, $name];
                    }
                }
            }

            self::$builtinMethods = $methods;
        }

        return self::$builtinMethods[$method] ?? null;
    }

    /**
     * The list of the parameters of a built-in function
     *
     * @internal
     *
     * @param object $owner  the object the function is a method of
     * @param string $method
     *
     * @return array<mixed>|null
     */
    public static function builtinPrototype($owner, $method)
    {
        $class = \get_class($owner);

        return isset($class::$$method) ? $class::$$method : null;
    }

    /**
     * Whether the built-in function being called was called as a global
     * function, and not as the member of a module
     *
     * @internal
     *
     * @return bool
     */
    public function isGlobalBuiltInCall()
    {
        return $this->globalBuiltInCall;
    }

    /**
     * Where the call being evaluated is written, for the warnings of the
     * built-in functions
     *
     * @return array{int, int, int}|null
     *
     * @internal
     */
    public function getCallSpan()
    {
        return $this->callSpan;
    }

    /**
     * Whether the bodies of the functions are evaluated as generated PHP code
     * (experimental): true to generate the code of the functions which come
     * without it, false to never use generated code, null to use the code the
     * stylesheets cached as PHP code come with.
     *
     * @var bool|null
     */
    private $generateFunctionCode;

    /**
     * The parts of selectors found to be valid names of classes and ids
     *
     * @var array<string, true>
     */
    private static $validSelectorNames = [];

    /**
     * The selectors parsed again once their interpolations were evaluated, by
     * their text
     *
     * @var array<string, array<mixed>>
     */
    private $parsedSelectors = [];

    /**
     * The parser of these selectors
     *
     * @var Parser|null
     */
    private $selectorParser;

    /**
     * Whether the position of the next statement to evaluate is already the
     * current one: see compileChild()
     *
     * @var bool
     */
    private $positionIsSet = false;

    /**
     * How many bodies of functions were evaluated as generated code, and how
     * many by the compiler itself, during the last compilation; then the same
     * for the bodies of mixins, and for the stylesheets
     *
     * @var array{int, int, int, int, int, int}
     *
     * @internal
     */
    public $generatedCodeCalls = [0, 0, 0, 0, 0, 0];

    /**
     * Whether the bodies of the functions are evaluated as generated PHP code
     * (experimental): true to generate the code of the functions which come
     * without it, whether the stylesheets are cached or not, false to never
     * use generated code, null to use the code the stylesheets cached as PHP
     * code come with (the default).
     *
     * @param bool|null $enabled
     *
     * @return void
     *
     * @internal
     */
    public function setFunctionCodeGeneration($enabled)
    {
        $this->generateFunctionCode = $enabled === null ? null : (bool) $enabled;
    }


    /**
     * The built-in functions the generated code calls directly, by their name
     * in the stylesheet (false for the names which need the regular call): the
     * method, its parameters as [name, default value, whether it has one], and
     * how many arguments are required, its normalized name and the name of the
     * parameter taking the other arguments, if any.
     *
     * @var array<string, array{array<mixed>, list<array{string, mixed, bool}>, int, string, string|null, array{string, string|null}|null}|false>
     */
    private $directBuiltIns = [];

    /**
     * Whether the built-in function being called was called as a global
     * function, and not as the member of a module
     *
     * @var bool
     */
    private $globalBuiltInCall = false;

    /**
     * Whether the last module asked for was evaluated then, and not before
     *
     * @var bool
     */
    private $moduleWasJustLoaded = false;

    /**
     * The module being evaluated whose CSS is not written, as `meta.load()`
     * loaded it: it keeps the error writing its CSS would give
     *
     * @var Module|null
     */
    private $cssErrorModule;

    /**
     * Whether the statements being evaluated are the ones of a block of `@keyframes`
     *
     * @var bool
     */
    private $inKeyframeBlock = false;


    /**
     * Sets an alternative logger.
     *
     * Changing the logger in the middle of the compilation is not
     * supported and will result in an undefined behavior.
     *
     * @param LoggerInterface $logger
     *
     * @return void
     */
    public function setLogger(LoggerInterface $logger)
    {
        $this->logger->inner = $logger;
    }

    /**
     * Sets the deprecations no warning is logged for.
     *
     * @api
     *
     * @param list<string> $deprecations the identifiers Dart Sass gives them: `import`, `global-builtin`,
     *                                   `slash-div`, `color-functions`...
     *
     * @return void
     */
    public function setSilenceDeprecations(array $deprecations)
    {
        $this->logger->silenced = array_fill_keys($deprecations, true);
    }

    /**
     * Whether every deprecation warning is logged. By default, as in Dart
     * Sass, a deprecation is logged five times per compilation, and a last
     * warning says how many were left out.
     *
     * @api
     *
     * @param bool $verbose
     *
     * @return void
     */
    public function setVerbose($verbose)
    {
        $this->logger->verbose = (bool) $verbose;
    }

    public function setSassVersion(SassVersion $version): void
    {
        $this->sassVersion = $version;
        $this->builtinFunctionRefs = [];
    }

    public function getSassVersion(): SassVersion
    {
        return $this->sassVersion;
    }

    /** Select the filesystem for entry points, import paths and dependencies. */
    public function setFilesystem(FilesystemInterface $filesystem): void
    {
        $this->resolver = new StylesheetResolver($filesystem);
    }

    /**
     * Compiles the provided scss file into CSS.
     *
     * @param string $path
     *
     * @return CompilationResult
     *
     * @throws SassException when the source fails to compile
     */
    public function compileFile($path)
    {
        return $this->compileSource(null, $path);
    }

    /**
     * Compiles the provided scss source code into CSS.
     *
     * If provided, the path is considered to be the path from which the source code comes
     * from, which will be used to resolve relative imports.
     *
     * @param string      $source
     * @param string|null $path   The path for the source, used to resolve relative imports
     *
     * @return CompilationResult
     *
     * @throws SassException when the source fails to compile
     */
    public function compileString($source, $path = null)
    {
        return $this->compileSource($source, $path);
    }

    private function compileSource(?string $source, ?string $path): CompilationResult
    {
        $this->resolver->reset();
        try {
            $entry = $path !== null ? $this->resolver->resolve($path) : null;
            if ($source === null) {
                if ($entry === null) {
                    throw new \RuntimeException('Could not read stylesheet: ' . $path);
                }

                $source = $entry->read();
            }

            if ($entry !== null) {
                $path = $this->resolver->nativePaths ? $entry->canonicalId : $entry->path;
            } elseif ($path !== null && !$this->resolver->nativePaths) {
                $path = Path::logical($path);
            }

            return $this->evaluateSource($source, $path, $entry);
        } finally {
            $this->resolver->reset();
            $this->sourceIds = [];
            $this->sourceContents = [];
        }
    }

    private function evaluateSource(string $source, ?string $path, ?SourceFile $entry): CompilationResult
    {
        $this->indentLevel    = -1;
        $this->extendRules->reset();
        $this->sourceIndex    = null;
        $this->sourceLine     = null;
        $this->sourceColumn   = null;
        $this->env            = null;
        $this->scope          = null;
        $this->storeEnv       = null;
        $this->shouldEvaluate = null;
        $this->sourceNames = [];
        $this->sourceTexts = [];
        $this->callStack = [];
        $this->callSpan = null;
        $this->importCache = [];
        $this->importedFiles = [];
        $this->includedFiles = [];
        $this->moduleScope = null;
        $this->entryModule = null;
        $this->modules = [];
        $this->activeModules = [];
        $this->moduleCount = 0;
        $this->cssModuleId = 0;
        $this->configuration = null;
        $this->usesModules = false;
        $this->moduleCss->reset();
        $this->pendingCallee = null;
        $this->evaluationOrder = 0;
        $this->splitOutputBlockIds = [];
        $this->definedFunctions = [];
        $this->resetFunctionMemoization();
        // Child classes can change the behavior of any part of the evaluation,
        // so the memoization is restricted to the stock compiler.
        $this->finalContainers = [];
        $this->mapFunctions->reset();
        $this->importsInProgress = [];
        $this->directBuiltIns = [];
        $this->positionIsSet = false;
        $this->parsedSelectors = [];
        $this->selectorParser = null;
        $this->generatedCodeCalls = [0, 0, 0, 0, 0, 0];
        $this->memoizeFunctions = true;
        $this->hasFunctionReferences = false;
        $this->startsWithEmptyLine = false;
        $this->cssErrorModule = null;

        if ($path !== null && ($entry !== null || !$this->resolver->nativePaths)) {
            $this->currentDirectory = dirname($path);
            $this->rootDirectory = $this->currentDirectory;
            $this->sourceIds[$path] = $entry->canonicalId ?? $path;
            $this->activeModules[$this->sourceIds[$path]] = true;
        } else {
            $this->currentDirectory = null;
            $this->rootDirectory = $this->resolver->nativePaths ? (getcwd() ?: '') : '';
        }

        $this->sourceContents[$path ?? '(stdin)'] = $source;

        try {
            if ($path !== null && substr($path, -5) === '.sass') {
                $source = IndentedSyntax::toScss($source, $path);
            }

            $this->parser = $this->parserFactory($path);
            $this->sourceTexts[\count($this->sourceNames) - 1] = $source;
            $tree         = $this->parser->parse($source);
            $parseWarnings = $this->parser->parseWarnings;
            $rootSourceIndex = \count($this->sourceNames) - 1;
            $this->parser = null;

            $this->formatter = new $this->configuredFormatter();
            $this->rootBlock = null;
            $this->rootEnv   = $this->pushEnv($tree);

            $this->entryModule = new Module(0, $path !== null ? $path : '(stdin)');
            $this->entryModule->env = $this->rootEnv;
            $this->entryModule->configuration = new Configuration();
            $this->moduleScope = new ModuleScope($this->entryModule, $this->rootEnv);

            $this->isQuiet = $this->logger->inner instanceof QuietLogger;
            $this->warnGlobalBuiltIn = ! $this->isQuiet && ! isset($this->logger->silenced['global-builtin']);
            $this->logger->reset();
            $this->warningsEmitted = [];
            $this->variableSpans = [];

            $this->logParseWarnings($parseWarnings, $rootSourceIndex);

            $warnCallback = function ($message, $deprecation) {
                // the warning of a function: with the call and the stack trace
                $this->warnWithTrace($message, $deprecation, $this->callSpan);
            };
            $previousWarnCallback = Warn::setCallback($warnCallback);

            try {
                $this->injectVariables($this->registeredVars);
                $this->compileRoot($tree);
                $this->popEnv();
            } finally {
                Warn::setCallback($previousWarnCallback);
            }

            $sourceMapGenerator = null;

            if ($this->sourceMap) {
                $sourceMapGenerator = new SourceMapGenerator($this->sourceMapOptions, $this->sourceContents);
            }
            assert($this->scope !== null);

            $out = $this->formatter->format($this->scope, $sourceMapGenerator);

            $prefix = '';

            if ($this->startsWithEmptyLine && $out !== '' && $this->configuredFormatter === Expanded::class) {
                $prefix = "\n";
            }

            if ($this->charset && \strlen($out) !== Util::mbStrlen($out)) {
                $prefix = '@charset "UTF-8";' . "\n" . $prefix;
            }

            $out = $prefix . $out;

            $sourceMap = null;

            if (! empty($out) && $this->sourceMap !== self::SOURCE_MAP_NONE && $this->sourceMap) {
                assert($sourceMapGenerator !== null);
                $sourceMap = $sourceMapGenerator->generateJson($prefix);
                $sourceMapUrl = null;

                switch ($this->sourceMap) {
                    case self::SOURCE_MAP_INLINE:
                        $sourceMapUrl = sprintf('data:application/json,%s', Util::encodeURIComponent($sourceMap));
                        break;

                    case self::SOURCE_MAP_FILE:
                        if (isset($this->sourceMapOptions['sourceMapURL'])) {
                            $sourceMapUrl = $this->sourceMapOptions['sourceMapURL'];
                        }
                        break;
                }

                if ($sourceMapUrl !== null) {
                    $out .= sprintf('/*# sourceMappingURL=%s */', $sourceMapUrl);
                }
            }
        } catch (SassScriptException $e) {
            throw new CompilerException($this->addLocationToMessage($e->getMessage()), 0, $e);
        }

        $this->logger->summarize();

        $result = new CompilationResult($out, $sourceMap, array_values($this->includedFiles));

        $this->includedFiles = [];
        $this->importedFiles = [];
        $this->importCache = [];

        return $result;
    }

    /**
     * @internal
     *
     * Instantiate parser
     *
     * @param string|null $path
     *
     * @return \Shyim\ScssPhp\Parser
     */
    public function parserFactory($path)
    {
        // https://sass-lang.com/documentation/at-rules/import
        // CSS files imported by Sass don’t allow any special Sass features.
        // In order to make sure authors don’t accidentally write Sass in their CSS,
        // all Sass features that aren’t also valid CSS will produce errors.
        // Otherwise, the CSS will be rendered as-is. It can even be extended!
        $cssOnly = false;

        if ($path !== null && substr($path, -4) === '.css') {
            $cssOnly = true;
        }

        $parser = new Parser(
            $path,
            \count($this->sourceNames),
            $this->cache,
            $cssOnly,
            $this->logger,
            $this->sassVersion
        );

        $this->sourceNames[] = $path;

        return $parser;
    }


    /**
     * Make output block
     *
     * @param string|null   $type
     * @param string[]|null $selectors
     *
     * @return \Shyim\ScssPhp\Formatter\OutputBlock
     */
    private function makeOutputBlock($type, $selectors = null)
    {
        $out = new OutputBlock();
        $out->type      = $type;
        $out->lines     = [];
        $out->children  = [];
        $out->parent    = $this->scope;
        $out->selectors = $selectors;
        $env = $this->env;
        \assert($env !== null);
        $out->depth     = $env->depth;
        $out->moduleId  = $this->cssModuleId;
        $out->order     = ++$this->evaluationOrder;

        if ($env->block instanceof Block) {
            $out->sourceName   = $env->block->sourceName;
            $out->sourceLine   = $env->block->sourceLine;
            $out->sourceColumn = $env->block->sourceColumn;
        } else {
            $out->sourceName = $this->sourceNameAt($this->sourceIndex) ?? '(stdin)';
            $out->sourceLine = $this->sourceLine;
            $out->sourceColumn = $this->sourceColumn;
        }

        return $out;
    }

    /**
     * Compile root
     *
     * @param \Shyim\ScssPhp\Block $rootBlock
     *
     * @return void
     */
    private function compileRoot(Block $rootBlock)
    {
        $this->rootBlock = $this->scope = $this->makeOutputBlock(Type::T_ROOT);

        $this->compileTreeStatements($rootBlock, $this->scope);
        assert($this->scope !== null);

        $entryModule = $this->entryModule;
        $scope = $this->scope;

        if ($this->usesModules && $entryModule !== null) {
            $entryModule->css = $scope;
            $this->moduleCss->markEnd($rootBlock, $scope);
            $this->moduleCss->combine($entryModule);
            $this->moduleCss->separate($scope);
        }

        assert($this->scope !== null);

        $rootScope = $this->scope;

        $this->extendRules->apply(
            $rootScope,
            $this->usesModules,
            $this->entryModule,
            $this->getModulesById(),
            $this->moduleCss->getGroups()
        );
    }


    /**
     * Recursively compiles a block.
     *
     * A block is analogous to a CSS block in most cases. A single SCSS document
     * is encapsulated in a block when parsed, but it does not have parent tags
     * so all of its children appear on the root level when compiled.
     *
     * Blocks are made up of selectors and children.
     *
     * The children of a block are just all the blocks that are defined within.
     *
     * Compiling the block involves pushing a fresh environment on the stack,
     * and iterating through the props, compiling each one.
     *
     * @see Compiler::compileChild()
     *
     * @param \Shyim\ScssPhp\Block $block
     *
     * @return void
     */
    private function compileBlock(Block $block, ?OutputBlock $parent = null)
    {
        $env = $this->pushEnv($block);
        /** @var array<mixed> $blockSelectors */
        $blockSelectors = $block->selectors;

        // A selector without interpolation is evaluated and checked once, however
        // many times the rule is (in a mixin, in a loop).
        $known = $block->selectorInfo;

        if ($known === null) {
            $known = $block->selectorInfo = self::selectorsAreWrittenAsTheyAre($blockSelectors) ? true : false;
        }

        $lineBreaks = $block->selectorLineBreaks;

        if (\is_array($known) && ! $this->inKeyframes) {
            list($env->selectors, $hasSelf, $hasTopLevelSelf) = $known;
            $env->selectorLineBreaks = $lineBreaks;
            $checked = [];
        } else {
            $this->warnsAboutSelectorColors = ! $this->isQuiet;

            try {
                $checked = $this->evalSelectors($blockSelectors, $lineBreaks);
                $env->selectors = $checked;
                $env->selectorLineBreaks = $lineBreaks;
            } finally {
                $this->warnsAboutSelectorColors = false;
            }

            // the parent selector is the first part of a compound selector, and it needs a parent
            $hasSelf = false;
            $hasTopLevelSelf = false;
        }

        foreach ($checked as $selector) {
            $isEmpty = true;

            foreach ($selector as $compound) {
                if (! \is_array($compound)) {
                    $isEmpty = $isEmpty && trim((string) $compound) === '';
                    continue;
                }

                // the parent selector may also be in the argument of a pseudo-class
                $depth = 0;

                foreach ($compound as $i => $part) {
                    if (\is_array($part)) {
                        $isEmpty = false;

                        if ($part[0] === Type::T_SELF) {
                            $hasSelf = true;
                            $hasTopLevelSelf = $hasTopLevelSelf || $depth <= 0;

                            if ($i > 0 && $depth <= 0 && ! $block->isPlainCss) {
                                throw $this->error('"&" may only used at the beginning of a compound selector.');
                            }
                        }
                    } else {
                        $part = (string) $part;

                        if ($isEmpty && (($part !== '' && $part[0] > ' ') || trim($part) !== '')) {
                            $isEmpty = false;
                        }

                        if (! $this->inKeyframes && $depth <= 0 && $part !== '') {
                            if ($i === 0 && $part[0] >= '0' && $part[0] <= '9') {
                                throw $this->error('expected selector.');
                            }

                            if (
                                ($part === '.' || $part === '#')
                                && isset($compound[$i + 1]) && \is_string($compound[$i + 1])
                                && $compound[$i + 1] !== ''
                                && (
                                    ($compound[$i + 1][0] >= 'a' && $compound[$i + 1][0] <= 'z')
                                    || ($compound[$i + 1][0] >= 'A' && $compound[$i + 1][0] <= 'Z')
                                    || $compound[$i + 1][0] === '_'
                                )
                                && strpbrk($compound[$i + 1], '#.') === false
                            ) {
                                // plain ASCII class/id like `.m-0` or `#nav`: guaranteed valid
                            } elseif (strpbrk($part, '#.') !== false && strpbrk($part, '([\'"') === false) {
                                // the same names come again and again: each one is checked once
                                $name = $part
                                    . (isset($compound[$i + 1]) && \is_string($compound[$i + 1]) ? $compound[$i + 1] : '');

                                if (! isset(self::$validSelectorNames[$name])) {
                                    if (
                                        preg_match(
                                            '/(?:^|[^\\\\])[#.](?!--|-?(?:[a-zA-Z_\\\\]|[^\x00-\x7f]))/',
                                            $name
                                        )
                                    ) {
                                        throw $this->error('Expected identifier.');
                                    }

                                    if (\count(self::$validSelectorNames) >= 20000) {
                                        self::$validSelectorNames = [];
                                    }

                                    self::$validSelectorNames[$name] = true;
                                }
                            }
                        }

                        if (($i > 0 || isset($compound[1])) && $part !== '.' && $part !== '#' && strpbrk($part, '()') !== false) {
                            $depth += substr_count($part, '(') - substr_count($part, ')');
                        }
                    }
                }
            }

            if ($isEmpty) {
                throw $this->error('expected selector.');
            }
        }

        if ($this->sassVersion === SassVersion::V2 && ! $this->inKeyframes && $this->selectorsMayBeBogus($env->selectors)) {
            $selectors = $hasSelf ? $this->replaceSelfSelector($env->selectors, '&') : $env->selectors;
            foreach ($this->bogusComplexSelectors($selectors, null) as [$complex]) {
                if ($this->isUselessSelector($complex)) {
                    throw $this->error('expected selector.');
                }
            }
        }

        if ($known === true && ! $this->inKeyframes) {
            $block->selectorInfo = [$env->selectors, $hasSelf, $hasTopLevelSelf];
        }

        $hasParentSelectors = false;

        // A rule of a plain CSS file which is in another one, or which has a parent
        // selector, stays nested in the rule it is in: it is written as it is.
        $isNestedCss = $block->isPlainCss && $parent !== null && $this->currentRule !== null && $block->selectors
            && ($hasSelf || $this->currentRule[0]->isPlainCss);

        if ($block->isPlainCss && ! $isNestedCss && $block->selectors) {
            foreach ($env->selectors as $selector) {
                if (isset($selector[0][0]) && \in_array($selector[0][0], ['>', '+', '~'], true)) {
                    throw $this->error("Top-level leading combinators aren't allowed in plain CSS.");
                }
            }
        }

        if ($isNestedCss && $hasSelf) {
            $env->selectors = self::parentSelectorsAsText($env->selectors);
            $hasSelf = false;
            $hasTopLevelSelf = false;
        }

        if ($hasSelf) {
            for ($parentEnv = $env->parent; $parentEnv !== null; $parentEnv = $parentEnv->parent) {
                if (! empty($parentEnv->selectors)) {
                    $hasParentSelectors = true;
                    break;
                }
            }

            if (! $hasParentSelectors && empty($block->selfParent->selectors) && $this->selfSelectors === null) {
                // At the top level, the parent selector is the one of CSS: it is
                // written as it is.
                foreach ($env->selectors as $s => $selector) {
                    foreach ($selector as $c => $compound) {
                        if (! \is_array($compound)) {
                            continue;
                        }

                        foreach ($compound as $p => $part) {
                            if (! \is_array($part) || $part[0] !== Type::T_SELF) {
                                continue;
                            }

                            $next = $compound[$p + 1] ?? null;

                            if (\is_string($next) && $next !== '' && strpbrk($next[0], '.#:[') === false && ! ctype_space($next[0])) {
                                throw $this->error('A top-level selector may not contain a parent selector with a suffix.');
                            }

                            $env->selectors[$s][$c][$p] = '&';
                        }
                    }
                }

                $hasSelf = false;
                $hasTopLevelSelf = false;
            }

            if ($hasSelf && ! $hasParentSelectors && empty($block->selfParent->selectors)) {
                if ($this->selfSelectors === null) {
                    throw $this->error('Top-level selectors may not contain the parent selector "&".');
                }

                // The rule is not written in a style rule, but it is evaluated in one
                // (the block passed to a mixin): its parent is this one.
                $dynamicParent = new Block();
                $dynamicParent->selectors = $this->selfSelectors;
                $dynamicParent->selectorLineBreaks = $this->selfLineBreaks;
                $block = clone $block;
                $block->selfParent = $dynamicParent;
            }
        }

        $out = $this->makeOutputBlock(null);
        $out->fromPlainCss = $block->isPlainCss;

        if ($isNestedCss) {
            /** @var OutputBlock $parent */
            $out->parent = $parent;
            $parent->children[] = $out;
        } else {
            /** @var OutputBlock $scope */
            $scope = $this->scope;
            $scope->children[] = $out;
        }

        if ($isNestedCss) {
            $out->selectors = $env->selectors;
            $out->selectorLineBreaks = $env->selectorLineBreaks;
            $out->isNestedCss = true;

            $previousSelfSelectors = $this->selfSelectors;
            $previousSelfLineBreaks = $this->selfLineBreaks;
            $previousRule = $this->currentRule;
            $inNestedCss = $this->inNestedCss;
            $this->selfSelectors = $out->selectors;
            $this->selfLineBreaks = $out->selectorLineBreaks;
            $this->currentRule = [$block, $out];
            $this->inNestedCss = true;

            try {
                $this->compileChildrenNoReturn($block->children, $out);
            } finally {
                $this->selfSelectors = $previousSelfSelectors;
                $this->selfLineBreaks = $previousSelfLineBreaks;
                $this->currentRule = $previousRule;
                $this->inNestedCss = $inNestedCss;
            }
        } elseif (\count($block->children)) {
            $resolvedSelectors = null;

            if ($hasSelf && ! $hasTopLevelSelf && $this->selfSelectors !== null && \count($this->selfSelectors) > 1) {
                // The parent selector is only in the argument of pseudo-classes: the
                // selector list in there is the one with each parent, `:not(.a-c, .b-c)`.
                $resolvedSelectors = $this->resolveNestedParentSelectors($env->selectors, $this->selfSelectors);
            }

            if ($resolvedSelectors !== null) {
                // (a selector whose parent selectors are all in pseudo-classes is never on a line of its own)
                $out->selectors = $resolvedSelectors;
            } else {
                $out->selectors = $this->multiplySelectors($env, $block->selfParent, $hasSelf);
                $out->selectorLineBreaks = $this->multipliedLineBreaks;
            }

            if ($hasSelf && ! $hasParentSelectors) {
                // in `@at-root`: the parent selector is not one of the enclosing rules anymore
                $env->selectors = $out->selectors;
                $env->selectorLineBreaks = $out->selectorLineBreaks;
            }

            // propagate selfParent to the children where they still can be useful
            $selfParentSelectors = null;
            $selfParentLineBreaks = null;
            $hasSelfParentSelectors = false;

            if (isset($block->selfParent->selectors)) {
                $hasSelfParentSelectors = true;
                $selfParentSelectors = $block->selfParent->selectors;
                $selfParentLineBreaks = $block->selfParent->selectorLineBreaks;
                $block->selfParent->selectors = $out->selectors;
                $block->selfParent->selectorLineBreaks = $out->selectorLineBreaks;
            }

            // the value of the parent selector in the rule
            $previousSelfSelectors = $this->selfSelectors;
            $previousSelfLineBreaks = $this->selfLineBreaks;
            $excludesRule = $this->atRootExcludesRule;
            $previousRule = $this->currentRule;
            $this->selfSelectors = $out->selectors ?: $previousSelfSelectors;
            $this->selfLineBreaks = $out->selectors ? $out->selectorLineBreaks : $previousSelfLineBreaks;
            $this->atRootExcludesRule = $out->selectors ? false : $excludesRule;
            $this->currentRule = $out->selectors ? [$block, $out] : $previousRule;

            try {
                $this->compileChildrenNoReturn($block->children, $out, $block->selfParent);
            } finally {
                $this->selfSelectors = $previousSelfSelectors;
                $this->selfLineBreaks = $previousSelfLineBreaks;
                $this->atRootExcludesRule = $excludesRule;
                $this->currentRule = $previousRule;
            }

            if ($out->lines && $out->selectors && $this->selectorsMayBeBogus($out->selectors)) {
                $this->warnAboutBogusRule($block, $out);
            }

            // and revert for the following children of the same block
            if ($hasSelfParentSelectors) {
                /** @var Block $selfParent */
                $selfParent = $block->selfParent;
                $selfParent->selectors = $selfParentSelectors;
                $selfParent->selectorLineBreaks = $selfParentLineBreaks;
            }
        }

        $this->popEnv();
    }


    /**
     * The selectors with their parent selectors as text: the parent selector
     * of CSS, which is written as it is.
     *
     * @param array<mixed> $selectors
     *
     * @return array<mixed>
     */
    private static function parentSelectorsAsText(array $selectors)
    {
        foreach ($selectors as $s => $selector) {
            foreach ($selector as $c => $compound) {
                if (! \is_array($compound)) {
                    continue;
                }

                foreach ($compound as $p => $part) {
                    if (\is_array($part) && $part[0] === Type::T_SELF) {
                        $selectors[$s][$c][$p] = '&';
                    }
                }
            }
        }

        return $selectors;
    }

    /**
     * Compile the value of a comment that can have interpolation
     *
     * @param array<mixed> $value
     * @param bool         $pushEnv
     *
     * @return string
     */
    private function compileCommentValue($value, $pushEnv = false)
    {
        $c = $value[1];

        if (isset($value[2])) {
            if ($pushEnv) {
                $this->pushEnv();
            }

            try {
                $c = $this->compileValue($value[2]);
            } finally {
                if ($pushEnv) {
                    $this->popEnv();
                }
            }
        }

        return $c;
    }

    /**
     * Compile root level comment
     *
     * @param array<mixed> $block
     *
     * @return void
     */
    private function compileComment($block)
    {
        assert($this->scope !== null);
        $line = $this->compileCommentValue($block, true);

        if (! empty($block['trailing']) && $this->attachTrailingComment($this->scope, $line, $block['after'])) {
            return;
        }

        $out = $this->makeOutputBlock(Type::T_COMMENT);
        $out->lines[] = $line;

        $this->scope->children[] = $out;
    }

    /**
     * Writes a comment on the line of what it follows in the source: a
     * declaration, the opening or the closing bracket of a rule, a comment
     *
     * @param OutputBlock $out
     * @param string      $comment
     * @param string      $after   the character the comment follows
     *
     * @return bool false when the comment is to be written on its own line
     */
    private function attachTrailingComment(OutputBlock $out, $comment, $after)
    {
        if ($this->configuredFormatter !== Expanded::class || strpos($comment, "\n") !== false) {
            return false;
        }

        if ($out->children) {
            $last = end($out->children);

            if ($last->selectors === null) {
                // the lines following a nested rule
                if ($after === '}' || $last->children || ! $last->lines) {
                    return false;
                }

                $last->lines[\count($last->lines) - 1] .= ' ' . $comment;

                return true;
            }

            if ($after !== '}' || ($out->type !== Type::T_ROOT && $out->type !== Type::T_MEDIA && $out->type !== Type::T_DIRECTIVE)) {
                // a nested style rule is not written where it is
                return false;
            }

            if ($last->type !== Type::T_MEDIA && $last->type !== Type::T_DIRECTIVE && ($last->children || ! $last->lines)) {
                return false;
            }

            $last->trailingComment = isset($last->trailingComment)
                ? $last->trailingComment . ' ' . $comment
                : $comment;

            return true;
        }

        if ($after === '}') {
            return false;
        }

        if ($out->lines) {
            $out->lines[\count($out->lines) - 1] .= ' ' . $comment;

            return true;
        }

        if ($after === '{' && $out->selectors !== null) {
            $out->openComment = $comment;

            return true;
        }

        if ($after === '/' && isset($out->openComment)) {
            $out->openComment .= ' ' . $comment;

            return true;
        }

        return false;
    }


    /**
     * @param string $name
     *
     * @return void
     */
    private function pushCallStack($name = '')
    {
        $this->callStack[] = [
          'n' => $name,
          Parser::SOURCE_INDEX => $this->sourceIndex,
          Parser::SOURCE_LINE => $this->sourceLine,
          Parser::SOURCE_COLUMN => $this->sourceColumn,
          'span' => $this->callSpan
        ];

        // infinite calling loop
        if (\count($this->callStack) > 25000) {
            throw $this->error('Infinite calling loop');
        }
    }

    /**
     * @return void
     */
    private function popCallStack()
    {
        array_pop($this->callStack);
    }

    /**
     * Compile children and return result
     *
     * @param array<int, array<mixed>>                                    $stms
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     * @param string                                   $traceName
     * @param \Shyim\ScssPhp\Block|null            $selfParent
     *
     * @return array<mixed>|Number|null
     */
    private function compileChildren($stms, OutputBlock $out, $traceName = '', $selfParent = null)
    {
        // Inlined pushCallStack(): this runs for every loop iteration and
        // conditional branch of the compiled stylesheet.
        $this->callStack[] = [
          'n' => $traceName,
          Parser::SOURCE_INDEX => $this->sourceIndex,
          Parser::SOURCE_LINE => $this->sourceLine,
          Parser::SOURCE_COLUMN => $this->sourceColumn,
          'span' => $this->callSpan
        ];

        if (\count($this->callStack) > 25000) {
            throw $this->error('Infinite calling loop');
        }

        foreach ($stms as $stm) {
            if ($selfParent === null) {
                $ret = $this->compileChild($stm, $out);
            } elseif (isset($stm[1]) && \is_object($stm[1]) && $stm[1] instanceof Block) {
                // in `@at-root`: the parent selector of the rules is the one of the rule it is in
                $oldSelfParent = $stm[1]->selfParent;
                $stm[1]->selfParent = $selfParent;

                try {
                    $ret = $this->compileChild($stm, $out);
                } finally {
                    $stm[1]->selfParent = $oldSelfParent;
                }
            } else {
                if ($stm[0] === Type::T_INCLUDE || $stm[0] === Type::T_EXTEND || $stm[0] === Type::T_GENERATED) {
                    $stm['selfParent'] = $selfParent;
                }

                $ret = $this->compileChild($stm, $out);
            }

            if (isset($ret)) {
                array_pop($this->callStack);

                return $ret;
            }
        }

        array_pop($this->callStack);

        return null;
    }

    /**
     * Compile children and throw exception if unexpected at-return
     *
     * @param array<int, array<mixed>>                                $stms
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     * @param \Shyim\ScssPhp\Block                 $selfParent
     * @param string                                 $traceName
     *
     * @return void
     *
     * @throws \Exception
     */
    private function compileChildrenNoReturn($stms, OutputBlock $out, $selfParent = null, $traceName = '')
    {
        $this->callStack[] = [
            'n' => $traceName,
            Parser::SOURCE_INDEX => $this->sourceIndex,
            Parser::SOURCE_LINE => $this->sourceLine,
            Parser::SOURCE_COLUMN => $this->sourceColumn,
            'span' => $this->callSpan,
        ];

        if (\count($this->callStack) > 25000) {
            throw $this->error('Infinite calling loop');
        }

        foreach ($stms as $stm) {
            if ($selfParent && isset($stm[1]) && \is_object($stm[1]) && $stm[1] instanceof Block) {
                $oldSelfParent = $stm[1]->selfParent;
                $stm[1]->selfParent = $selfParent;
                $ret = $this->compileChild($stm, $out);
                $stm[1]->selfParent = $oldSelfParent;
            } elseif (
                $selfParent
                && ($stm[0] === Type::T_INCLUDE || $stm[0] === Type::T_EXTEND || $stm[0] === Type::T_GENERATED)
            ) {
                $stm['selfParent'] = $selfParent;
                $ret = $this->compileChild($stm, $out);
            } else {
                $ret = $this->compileChild($stm, $out);
            }

            if (isset($ret)) {
                throw $this->error('This at-rule is not allowed here.');
            }
        }

        array_pop($this->callStack);
    }


    /**
     * The functions of the built-in modules which are also available as global
     * functions, indexed by module then by name in the module.
     *
     * @internal
     */
    public const BUILTIN_MODULES = [
        'color' => [
            'adjust' => 'adjust-color', 'alpha' => 'alpha', 'blue' => 'blue',
            'opacity' => 'opacity',
            'change' => 'change-color', 'complement' => 'complement', 'grayscale' => 'grayscale',
            'green' => 'green', 'hue' => 'hue', 'ie-hex-str' => 'ie-hex-str',
            'invert' => 'invert', 'lightness' => 'lightness', 'mix' => 'mix', 'red' => 'red',
            'saturation' => 'saturation', 'scale' => 'scale-color',
        ],
        'list' => [
            'append' => 'append', 'index' => 'index', 'is-bracketed' => 'is-bracketed', 'join' => 'join',
            'length' => 'length', 'separator' => 'list-separator', 'nth' => 'nth', 'set-nth' => 'set-nth',
            'zip' => 'zip',
        ],
        'map' => [
            'get' => 'map-get', 'has-key' => 'map-has-key', 'keys' => 'map-keys', 'merge' => 'map-merge',
            'remove' => 'map-remove', 'values' => 'map-values',
        ],
        'math' => [],
        'meta' => [
            'call' => 'call', 'content-exists' => 'content-exists', 'feature-exists' => 'feature-exists',
            'function-exists' => 'function-exists', 'get-function' => 'get-function',
            'global-variable-exists' => 'global-variable-exists', 'inspect' => 'inspect',
            'keywords' => 'keywords', 'mixin-exists' => 'mixin-exists',
            'variable-exists' => 'variable-exists',
        ],
        'selector' => [
            'is-superselector' => 'is-superselector', 'append' => 'selector-append',
            'extend' => 'selector-extend', 'nest' => 'selector-nest', 'parse' => 'selector-parse',
            'replace' => 'selector-replace', 'unify' => 'selector-unify',
            'simple-selectors' => 'simple-selectors',
        ],
        'string' => [
            'quote' => 'quote', 'index' => 'str-index', 'insert' => 'str-insert', 'length' => 'str-length',
            'slice' => 'str-slice', 'to-upper-case' => 'to-upper-case', 'to-lower-case' => 'to-lower-case',
            'unique-id' => 'unique-id', 'unquote' => 'unquote',
        ],
    ];

    /**
     * The global functions Dart Sass deprecates in favour of a built-in
     * module, by the name of their method: the module, and the name in it.
     * Without a name, the function decides whether the call is deprecated.
     *
     * @internal
     */
    public const GLOBAL_BUILTIN_MODULES = [
        'libRed' => ['color', 'red'],
        'libGreen' => ['color', 'green'],
        'libBlue' => ['color', 'blue'],
        'libMix' => ['color', 'mix'],
        'libHue' => ['color', 'hue'],
        'libSaturation' => ['color', 'saturation'],
        'libLightness' => ['color', 'lightness'],
        'libComplement' => ['color', 'complement'],
        'libAdjustHue' => ['color', 'adjust'],
        'libLighten' => ['color', 'adjust'],
        'libDarken' => ['color', 'adjust'],
        'libDesaturate' => ['color', 'adjust'],
        'libOpacify' => ['color', 'adjust'],
        'libFadeIn' => ['color', 'adjust'],
        'libTransparentize' => ['color', 'adjust'],
        'libFadeOut' => ['color', 'adjust'],
        'libAdjustColor' => ['color', 'adjust'],
        'libScaleColor' => ['color', 'scale'],
        'libChangeColor' => ['color', 'change'],
        'libInvert' => ['color', null],
        'libGrayscale' => ['color', null],
        'libSaturate' => ['color', null],
        'libOpacity' => ['color', null],
        'libAlpha' => ['color', null],
        'libCeil' => ['math', 'ceil'],
        'libFloor' => ['math', 'floor'],
        'libMax' => ['math', 'max'],
        'libMin' => ['math', 'min'],
        'libPercentage' => ['math', 'percentage'],
        'libRandom' => ['math', null],
        'libRound' => ['math', 'round'],
        'libUnit' => ['math', 'unit'],
        'libComparable' => ['math', 'compatible'],
        'libUnitless' => ['math', 'is-unitless'],
        'libAbs' => ['math', null],
        'libUnquote' => ['string', 'unquote'],
        'libQuote' => ['string', 'quote'],
        'libToUpperCase' => ['string', 'to-upper-case'],
        'libToLowerCase' => ['string', 'to-lower-case'],
        'libUniqueId' => ['string', 'unique-id'],
        'libStrLength' => ['string', 'length'],
        'libStrInsert' => ['string', 'insert'],
        'libStrIndex' => ['string', 'index'],
        'libStrSlice' => ['string', 'slice'],
        'libLength' => ['list', 'length'],
        'libNth' => ['list', 'nth'],
        'libSetNth' => ['list', 'set-nth'],
        'libJoin' => ['list', 'join'],
        'libAppend' => ['list', 'append'],
        'libZip' => ['list', 'zip'],
        'libIndex' => ['list', 'index'],
        'libIsBracketed' => ['list', 'is-bracketed'],
        'libListSeparator' => ['list', 'separator'],
        'libMapGet' => ['map', 'get'],
        'libMapMerge' => ['map', 'merge'],
        'libMapRemove' => ['map', 'remove'],
        'libMapKeys' => ['map', 'keys'],
        'libMapValues' => ['map', 'values'],
        'libMapHasKey' => ['map', 'has-key'],
        'libIsSuperselector' => ['selector', 'is-superselector'],
        'libSimpleSelectors' => ['selector', 'simple-selectors'],
        'libSelectorParse' => ['selector', 'parse'],
        'libSelectorNest' => ['selector', 'nest'],
        'libSelectorAppend' => ['selector', 'append'],
        'libSelectorExtend' => ['selector', 'extend'],
        'libSelectorReplace' => ['selector', 'replace'],
        'libSelectorUnify' => ['selector', 'unify'],
        'libFeatureExists' => ['meta', 'feature-exists'],
        'libInspect' => ['meta', 'inspect'],
        'libTypeOf' => ['meta', 'type-of'],
        'libKeywords' => ['meta', 'keywords'],
        'libGlobalVariableExists' => ['meta', 'global-variable-exists'],
        'libVariableExists' => ['meta', 'variable-exists'],
        'libFunctionExists' => ['meta', 'function-exists'],
        'libMixinExists' => ['meta', 'mixin-exists'],
        'libContentExists' => ['meta', 'content-exists'],
        'libGetFunction' => ['meta', 'get-function'],
        'libCall' => ['meta', 'call'],
    ];

    /**
     * The functions which only exist in a built-in module: the method
     * implementing them and their prototype, indexed by module then by name.
     *
     * @internal
     */
    public const BUILTIN_MODULE_FUNCTIONS = [
        'color' => [
            'hwb' => [
                'colorModuleHwb',
                [['hue', 'whiteness', 'blackness', 'alpha:1'], ['channels']],
            ],
            'whiteness' => ['colorModuleWhiteness', ['color']],
            'blackness' => ['colorModuleBlackness', ['color']],
            'space' => ['colorModuleSpace', ['color']],
            'is-legacy' => ['colorModuleIsLegacy', ['color']],
            'to-space' => ['colorModuleToSpace', ['color', 'space']],
            'channel' => ['colorModuleChannel', ['color', 'channel', 'space:null']],
            'same' => ['colorModuleSame', ['color1', 'color2']],
            'is-in-gamut' => ['colorModuleIsInGamut', ['color', 'space:null']],
            'to-gamut' => ['colorModuleToGamut', ['color', 'space:null', 'method:null']],
            'is-missing' => ['colorModuleIsMissing', ['color', 'channel']],
            'is-powerless' => ['colorModuleIsPowerless', ['color', 'channel', 'space:null']],
            // the functions which are no longer in the module
            'adjust-hue' => ['colorModuleAdjustHue', ['color', 'amount']],
            'lighten' => ['colorModuleLighten', ['color', 'amount']],
            'darken' => ['colorModuleDarken', ['color', 'amount']],
            'saturate' => ['colorModuleSaturate', ['color', 'amount']],
            'desaturate' => ['colorModuleDesaturate', ['color', 'amount']],
            'opacify' => ['colorModuleOpacify', ['color', 'amount']],
            'fade-in' => ['colorModuleFadeIn', ['color', 'amount']],
            'transparentize' => ['colorModuleTransparentize', ['color', 'amount']],
            'fade-out' => ['colorModuleFadeOut', ['color', 'amount']],
        ],
        'map' => [
            'deep-merge' => ['mapModuleDeepMerge', ['map1', 'map2']],
            'deep-remove' => ['mapModuleDeepRemove', ['map', 'key', 'keys...']],
            'set' => ['mapModuleSet', [['map', 'key', 'value'], ['map', 'args...']]],
        ],
        'list' => [
            'slash' => ['listModuleSlash', ['elements...']],
        ],
        'string' => [
            'split' => ['stringModuleSplit', ['string', 'separator', 'limit:null']],
        ],
        'meta' => [
            'module-variables' => ['metaModuleVariables', ['module']],
            'module-functions' => ['metaModuleFunctions', ['module']],
            'module-mixins' => ['metaModuleMixins', ['module']],
            'get-mixin' => ['metaGetMixin', ['name', 'module:null']],
            'get-module' => ['metaGetModule', ['module']],
            'load' => ['metaLoad', ['url', 'with:null']],
            'accepts-content' => ['metaAcceptsContent', ['mixin']],
            'calc-name' => ['metaCalcName', ['calc']],
            'calc-args' => ['metaCalcArgs', ['calc']],
            'type-of' => ['metaTypeOf', ['value']],
        ],
    ];


    /**
     * Append a root directive like @import or @charset as near as the possible from the source code
     * (keeping before comments, @import and @charset coming before in the source code)
     *
     * @param string                                 $line
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     * @param string[]                                  $allowed
     *
     * @return void
     */
    private function appendRootDirective($line, $out, $allowed = [Type::T_COMMENT])
    {
        $root = $out;

        while ($root->parent) {
            $root = $root->parent;
        }

        $i = 0;

        while ($i < \count($root->children)) {
            if (! isset($root->children[$i]->type) || ! \in_array($root->children[$i]->type, $allowed)) {
                break;
            }

            $i++;
        }

        // remove incompatible children from the bottom of the list
        $saveChildren = [];

        while ($i < \count($root->children)) {
            $saveChildren[] = array_pop($root->children);
        }

        // insert the directive as a comment
        $child = $this->makeOutputBlock(Type::T_COMMENT);
        $child->lines[]      = $line;
        $child->sourceName   = $this->sourceNameAt($this->sourceIndex) ?: '(stdin)';
        $child->sourceLine   = $this->sourceLine;
        $child->sourceColumn = $this->sourceColumn;

        $root->children[] = $child;

        // repush children
        while (\count($saveChildren)) {
            $root->children[] = array_pop($saveChildren);
        }
    }

    /**
     * What follows a nested rule is not written before it: it is in a copy of
     * the rule, after the nested rule.
     *
     * @param OutputBlock $out  the block of the rule
     * @param OutputBlock $last the last block written next to it, which is another one
     *
     * @return OutputBlock the block the declarations go to
     */
    private function blockAfterNestedRules(OutputBlock $out, OutputBlock $last)
    {
        if ($out->copyAfterNested !== null && $last === $out->copyAfterNested) {
            return $last;
        }

        assert($out->parent !== null);
        $copy = $this->makeOutputBlock(null, $out->selectors);
        $copy->selectorLineBreaks = $out->selectorLineBreaks;
        $copy->parent = $out->parent;
        $copy->depth = $out->depth;
        $copy->sourceName = $out->sourceName;
        $copy->sourceLine = $out->sourceLine;
        $copy->sourceColumn = $out->sourceColumn;
        $copy->isCopyAfterNested = true;
        $out->parent->children[] = $copy;
        $out->copyAfterNested = $copy;

        return $copy;
    }

    /**
     * Append lines to the current output block:
     * directly to the block or through a child if necessary
     *
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     * @param string                                 $type
     * @param string                                 $line
     *
     * @return void
     */
    private function appendOutputLine(OutputBlock $out, $type, $line)
    {
        if ($out->selectors && $out->parent !== null && ! $this->inKeyframes && ! $out->isCopyAfterNested) {
            // (without copying the list of the siblings)
            $lastKey = array_key_last($out->parent->children);

            if ($lastKey !== null && $out->parent->children[$lastKey] !== $out) {
                $out = $this->blockAfterNestedRules($out, $out->parent->children[$lastKey]);
            }
        }

        $outWrite = &$out;

        // check if it's a flat output or not
        if (\count($out->children)) {
            $lastChild = &$out->children[\count($out->children) - 1];

            if (
                $lastChild->depth === $out->depth &&
                \is_null($lastChild->selectors) &&
                ! \count($lastChild->children)
            ) {
                $outWrite = $lastChild;
            } else {
                $nextLines = $this->makeOutputBlock($type);
                $nextLines->parent = $out;
                $nextLines->depth  = $out->depth;

                $out->children[] = $nextLines;
                $outWrite = &$nextLines;
            }
        }

        $outWrite->lines[] = $line;
    }

    /**
     * Compile child; returns a value to halt execution
     *
     * @internal
     *
     * @param array<mixed>                                    $child
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     *
     * @return array<mixed>|Number|null
     */
    public function compileChild($child, OutputBlock $out)
    {
        if ($child[0] === Type::T_GENERATED) {
            // the statements of a block as generated code, which keeps track of where it is
            $child[1]($out, isset($child['selfParent']) ? $child['selfParent'] : null);

            return null;
        }

        if ($this->positionIsSet) {
            // by the generated code giving the statement, before it evaluated its expressions
            $this->positionIsSet = false;

            if ($child[0] === Type::T_INCLUDE && isset($child[Parser::SOURCE_LINE])) {
                // the functions its arguments called are somewhere else: the rule is here
                $this->sourceIndex  = isset($child[Parser::SOURCE_INDEX]) ? $child[Parser::SOURCE_INDEX] : null;
                $this->sourceLine   = $child[Parser::SOURCE_LINE];
                $this->sourceColumn = isset($child[Parser::SOURCE_COLUMN]) ? $child[Parser::SOURCE_COLUMN] : -1;
            }
        } elseif (isset($child[Parser::SOURCE_LINE])) {
            $this->sourceIndex  = isset($child[Parser::SOURCE_INDEX]) ? $child[Parser::SOURCE_INDEX] : null;
            $this->sourceLine   = $child[Parser::SOURCE_LINE];
            $this->sourceColumn = isset($child[Parser::SOURCE_COLUMN]) ? $child[Parser::SOURCE_COLUMN] : -1;
        } elseif (\is_array($child) && isset($child[1]->sourceLine) && $child[1] instanceof Block) {
            $this->sourceIndex  = $child[1]->sourceIndex;
            $this->sourceLine   = $child[1]->sourceLine;
            $this->sourceColumn = $child[1]->sourceColumn;
        } elseif (! empty($out->sourceLine) && ! empty($out->sourceName)) {
            $this->sourceLine   = $out->sourceLine;
            $sourceIndex  = array_search($out->sourceName, $this->sourceNames);
            $this->sourceColumn = $out->sourceColumn;

            if ($sourceIndex === false) {
                $sourceIndex = null;
            }
            $this->sourceIndex = $sourceIndex;
        }

        switch ($child[0]) {
            case Type::T_SCSSPHP_IMPORT_ONCE:
                $rawPath = $this->reduce($child[1]);

                $this->compileImport($rawPath, $out, true);
                break;

            case Type::T_IMPORT:
                $rawPath = $this->reduce($child[1]);

                $this->compileImport($rawPath, $out);
                break;

            case Type::T_USE:
                $this->compileUse($child[1], isset($child[2]) ? $child[2] : null, isset($child[3]) ? $child[3] : []);
                break;

            case Type::T_FORWARD:
                $this->compileForward($child[1], $child[2], $child[3], $child[4], $child[5]);
                break;

            case Type::T_DIRECTIVE:
                $this->compileDirective($child[1], $out);
                break;

            case Type::T_AT_ROOT:
                $this->compileAtRoot($child[1]);
                break;

            case Type::T_MEDIA:
                $this->compileMedia($child[1], $out);
                break;

            case Type::T_BLOCK:
                if ($this->inKeyframes && $child[1]->selectors) {
                    if ($this->inKeyframeBlock) {
                        throw $this->error('Style rules may not be used within keyframe blocks.');
                    }

                    $this->compileKeyframeRule($child[1], $out);
                    break;
                }

                $this->compileBlock($child[1], $out);
                break;

            case Type::T_CHARSET:
                break;

            case Type::T_CUSTOM_PROPERTY:
                $this->compileCustomProperty($child, $out);
                break;

            case Type::T_ASSIGN:
                list(, $name, $value) = $child;

                if ($name[0] === Type::T_VARIABLE) {
                    if (isset($child['valueSpan'])) {
                        $this->variableSpans[$this->normalizeName($name[1])] = $child['valueSpan'];
                    }

                    if (empty($child[3])) {
                        // plain assignment without `!default` / `!global` flag
                        if ($this->usesModules && $this->assignGlobalModuleVariable($name[1], $value)) {
                            break;
                        }

                        $reduced = $value instanceof Number ? $value : $this->reduce($value);

                        if (
                            $reduced instanceof Number
                            && (
                                $value instanceof Number || $value[0] !== Type::T_EXPRESSION
                                || $value[1] === '/' || $value[1] === 'and' || $value[1] === 'or'
                            )
                            && $reduced->getSlash() !== null
                        ) {
                            // a number written as a division is a plain number from then on
                            // (the arithmetic operations and the comparisons never give such a number)
                            $reduced = $this->withoutSlash($reduced, $value);
                        }

                        $rawVar = $name[1];
                        $normVar = self::$normalizedNames[$rawVar]
                            ?? (self::$normalizedNames[$rawVar] = strpos($rawVar, '-') !== false ? str_replace('-', '_', $rawVar) : $rawVar);
                        /** @var Environment $curEnv */
                        $curEnv = $this->storeEnv ?? $this->env;

                        if (isset($curEnv->store[$normVar])) {
                            $curEnv->store[$normVar] = $reduced;

                            if ($value) {
                                $curEnv->storeUnreduced[$normVar] = $value;
                            }
                        } else {
                            $this->assignLocalVariable($rawVar, $reduced, $value);
                        }
                        break;
                    }

                    $this->assignFlaggedVariable(
                        $name[1],
                        $value,
                        $child[3],
                        isset($child['span']) ? $child['span'] : null
                    );
                    break;
                }

                if ($out->type !== Type::T_BLOCK && $out->type !== null) {
                    $this->assertDeclarationAllowed($out);
                }

                $compiledName = $this->declarationPrefix . $this->compileValue($name);

                // a declaration whose value is null is not written
                $value = $this->reduce($value);

                if (! $value instanceof Number && ($value[0] === Type::T_NULL || $value === static::$nullString)) {
                    break;
                }

                if (
                    ! $value instanceof Number
                    && (
                        $value[0] === Type::T_LIST || $value[0] === Type::T_MAP
                        || $value[0] === Type::T_FUNCTION_REFERENCE || $value[0] === Type::T_MIXIN_REFERENCE
                        || $value[0] === Type::T_MODULE_REFERENCE
                    )
                ) {
                    $this->assertValidCssValue($value);
                }

                $compiledValue = $this->compileReducedValue($value);

                if (strpos($compiledValue, "\n") !== false) {
                    // a new line in an unquoted string is written as a space
                    $compiledValue = (string) preg_replace('/\n */', ' ', $compiledValue);
                }

                // ignore empty value
                if (\strlen($compiledValue)) {
                    $line = $this->formatter->property(
                        $compiledName,
                        $compiledValue
                    );
                    $this->appendOutputLine($out, Type::T_ASSIGN, $line);
                }
                break;

            case Type::T_COMMENT:
                if (
                    \is_string($child[1]) && isset($child[1][3]) && $child[1][2] === '#'
                    && preg_match('~^/\*# source(?:Mapping)?URL=~', $child[1])
                ) {
                    // the comment a tool wrote for the source map of the stylesheet, which
                    // is not the one of the CSS
                    if ($out->type === Type::T_ROOT && ! $out->lines && ! $out->children && $out->parent === null) {
                        // Dart Sass writes nothing for it, but the line it would be on
                        $this->startsWithEmptyLine = true;
                    }

                    break;
                }

                if ($out->type === Type::T_ROOT) {
                    $this->compileComment($child);
                    break;
                }

                $line = $this->compileCommentValue($child, true);

                if (empty($child['trailing']) || ! $this->attachTrailingComment($out, $line, $child['after'])) {
                    $this->appendOutputLine($out, Type::T_COMMENT, $line);
                }
                break;

            case Type::T_MIXIN:
            case Type::T_FUNCTION:
                $this->defineCallable($child);
                break;

            case Type::T_EXTEND:
                $this->compileExtend($child, $out);
                break;

            case Type::T_IF:
                /** @var IfBlock $if */
                list(, $if) = $child;

                $branch = null;

                $condValue = $this->reduce($if->cond, true);

                if ($condValue !== static::$false && $condValue !== static::$null) {
                    $branch = $if;
                } else {
                    foreach ($if->cases as $case) {
                        if (
                            $case instanceof ElseBlock ||
                            $case instanceof ElseifBlock && $this->isTruthy($this->reduce($case->cond))
                        ) {
                            $branch = $case;
                            break;
                        }
                    }
                }

                if ($branch === null) {
                    break;
                }

                if (! $this->declaresVariables($branch)) {
                    if ($if->selfParent !== null) {
                        return $this->compileChildren($branch->children, $out, '', $if->selfParent);
                    }

                    // no frame on the call stack for the branch: it has no name
                    foreach ($branch->children as $stm) {
                        $ret = $this->compileChild($stm, $out);

                        if (isset($ret)) {
                            return $ret;
                        }
                    }

                    return null;
                }

                // the variables declared in the branch are local to it
                /** @var Environment $frameEnv */
                $frameEnv = $this->storeEnv ?? $this->env;
                $previousFrame = $frameEnv->controlFrame;
                $frameEnv->controlFrame = [];

                try {
                    return $this->compileChildren($branch->children, $out, '', $if->selfParent);
                } finally {
                    $this->closeControlFrame($frameEnv, $previousFrame);
                }

            case Type::T_EACH:
                return $this->compileEach($child, $out);

            case Type::T_WHILE:
                return $this->compileWhile($child, $out);

            case Type::T_FOR:
                return $this->compileFor($child, $out);

            case Type::T_RETURN:
                return $this->reduceWithoutSlash($child[1]);

            case Type::T_NESTED_PROPERTY:
                $this->compileNestedPropertiesBlock($child[1], $out);
                break;

            case Type::T_INCLUDE:
                $this->compileInclude($child, $out);
                break;

            case Type::T_MIXIN_CONTENT:
                $this->compileContent($child, $out);
                break;

            case Type::T_DEBUG:
                list(, $value) = $child;

                $this->debugOfRule($this->sourceIndex, $this->sourceLine, $this->reduce($value));
                break;

            case Type::T_WARN:
                list(, $value) = $child;

                $this->warnWithTrace($this->compileDebugValue($value));
                break;

            case Type::T_ERROR:
                list(, $value) = $child;

                throw $this->errorOfRule($this->sourceIndex, $this->sourceLine, $this->reduce($value, true));

            default:
                throw $this->error("unknown child type: $child[0]");
        }

        return null;
    }

    /**
     * An assignment of a variable with `!default` or `!global`
     *
     * @param string                     $name
     * @param array<mixed>|Number        $value the expression
     * @param string[]                   $flags
     * @param array{int, int, int}|null  $span  where the assignment is written
     *
     * @return void
     */
    private function assignFlaggedVariable($name, $value, array $flags, $span)
    {
        $isDefault = \in_array('!default', $flags);
        $isGlobal  = \in_array('!global', $flags);

        if (\in_array('!module', $flags)) {
            if ($isGlobal) {
                throw $this->error('!global isn\'t allowed for variables in other modules.');
            }

            $this->assignModuleVariable($name, $value, $isDefault);

            return;
        }

        if ($isDefault && $this->configuration !== null && $this->getStoreEnv() === $this->rootEnv) {
            // variable configured by the stylesheet loading the module
            $override = $this->configuration->remove($this->normalizeName($name));

            if ($override !== null && $override !== static::$null) {
                if (! $this->assignGlobalModuleVariable($name, $override, false, true)) {
                    $this->set($name, $override, true, $this->rootEnv);
                }

                return;
            }
        }

        if ($this->usesModules && $this->assignGlobalModuleVariable($name, $value, $isDefault, $isGlobal)) {
            return;
        }

        if ($isGlobal) {
            if ($isDefault) {
                $current = $this->get($name, false, $this->rootEnv);

                if ($current !== null && $current !== static::$null) {
                    return;
                }
            }

            if (! $this->has($name, $this->rootEnv)) {
                if ($this->sassVersion === SassVersion::V2) {
                    throw $this->error('!global assignments may not declare new variables.');
                }

                $storeEnv = $this->getStoreEnv();
                $atRoot = $storeEnv === $this->rootEnv && $storeEnv->controlFrame === null;

                $this->warnWithTrace(
                    "As of Dart Sass 2.0.0, !global assignments won't be able to declare new variables.\n\n"
                    . ($atRoot
                        ? "Since this assignment is at the root of the stylesheet, the !global flag is\n"
                            . 'unnecessary and can safely be removed.'
                        : 'Recommendation: add `$' . $name . ': null` at the stylesheet root.'),
                    'new-global',
                    $span
                );
            }

            $this->set($name, $this->reduceWithoutSlash($value), false, $this->rootEnv, $value);

            return;
        }

        $shouldSet = $isDefault &&
            (\is_null($result = $this->get($name, false)) ||
            $result === static::$null);

        if (! $isDefault || $shouldSet) {
            $this->assignLocalVariable($name, $this->reduceWithoutSlash($value), $value);
        }
    }

    /**
     * A declaration of a custom property
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return void
     */
    private function compileCustomProperty($child, OutputBlock $out)
    {
        list(, $name, $value) = $child;

        if ($this->declarationPrefix !== '') {
            throw $this->error('Declarations whose names begin with "--" may not be nested.');
        }

        if ($out->type !== Type::T_BLOCK && $out->type !== null) {
            $this->assertDeclarationAllowed($out);
        }

        $compiledName = $this->compileValue($name);
        $compiledValue = $this->compileValue($value);

        $line = $this->formatter->customProperty(
            $compiledName,
            $this->reindentCustomProperty($compiledValue, isset($child['column']) ? $child['column'] : 0)
        );

        $this->appendOutputLine($out, Type::T_ASSIGN, $line);
    }

    /**
     * A `@mixin` or `@function` rule: the mixin or function is declared in the current scope
     *
     * @param array<mixed> $child the statement
     *
     * @return void
     */
    private function defineCallable($child)
    {
        /** @var CallableBlock $block */
        list(, $block) = $child;
        if ($this->usesModules && $block->parentEnv !== null && $block->parentEnv !== $this->getStoreEnv()) {
            // The same stylesheet can be loaded several times, as different modules
            // or by `@import`: each definition is bound to its own scope.
            $block = clone $block;
        }

        // the block need to be able to go up to it's parent env to resolve vars
        $block->parentEnv = $this->getStoreEnv();
        $block->moduleScope = $this->moduleScope;
        /** @var string $blockType */
        $blockType = $block->type;
        $this->set(static::$namespaces[$blockType] . $block->name, $block, true);

        if ($child[0] === Type::T_FUNCTION) {
            $this->definedFunctions[$this->normalizeName($block->name)] = true;

            // A new definition can change which function a name resolves to.
            $this->invalidateFunctionMemoization($block->name);

            if ($block->parentEnv !== $this->rootEnv) {
                // Functions are resolved through the scope of their caller. Once
                // some of them are not global, the same call can resolve to
                // different functions depending on where it happens.
                $this->memoizeFunctions = false;
            }
        }
    }

    /**
     * An `@extend` rule
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return void
     */
    private function compileExtend($child, OutputBlock $out)
    {
        foreach ($child[1] as $sel) {
            // the parent selector may be used in an interpolation, as a value
            foreach ($sel as $compound) {
                foreach ((array) $compound as $part) {
                    if ($part === static::$selfSelector) {
                        throw $this->error('Parent selectors aren\'t allowed here.');
                    }
                }
            }

            $results = $this->evalSelectors([$sel]);

            foreach ($results as $result) {
                if (\count($result) !== 1) {
                    throw $this->error('complex selectors may not be extended.');
                }

                foreach ($result[0] as $k => $part) {
                    if ($part instanceof Number) {
                        // what follows an escape may be read as a number: `.\31 2u`
                        $result[0][$k] = $this->compileValue($part);
                    } elseif (! \is_string($part)) {
                        // the parent selector, from an interpolation
                        throw $this->error('Parent selectors aren\'t allowed here.');
                    }
                }

                // only use the first one: simple selectors
                /** @var array<int, string> $result */
                $result = $result[0];
                // a block of `@keyframes` is not a style rule: the rule is the one around
                $selectors = $this->inKeyframes ? null : $out->selectors;

                if (! $selectors && ! $this->atRootExcludesRule && $this->selfSelectors !== null) {
                    // in `@at-root` keeping the style rule
                    $selectors = $this->selfSelectors;
                }

                if (! $selectors) {
                    throw $this->error('@extend may only be used within style rules.');
                }

                if ($this->selectorsMayBeBogus($selectors)) {
                    $this->warnAboutBogusExtender($selectors, $child);
                }

                if (\count($result) > 1) {
                    try {
                        $extended = SelectorParser::parse(implode('', $result));
                    } catch (\InvalidArgumentException $e) {
                        $extended = null;
                    }

                    if (
                        $extended !== null && \count($extended) === 1 && \count($extended[0][1]) === 1
                        && \count($extended[0][1][0][0]) > 1
                    ) {
                        throw $this->error(
                            "compound selectors may no longer be extended.\nConsider `@extend %s` instead.\n"
                            . "See https://sass-lang.com/d/extend-compound for details.\n",
                            implode(', ', array_map('strval', $extended[0][1][0][0]))
                        );
                    }
                }

                $this->extendRules->add(
                    $result,
                    $selectors,
                    $child,
                    $out,
                    $this->usesModules ? $this->cssModuleId : null,
                    ++$this->evaluationOrder
                );
            }
        }
    }

    /**
     * An `@each` rule
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return array<mixed>|Number|null a value to halt the execution with
     */
    private function compileEach($child, OutputBlock $out)
    {
        /** @var EachBlock $each */
        list(, $each) = $child;

        $list = $this->coerceList($this->reduce($each->list));
        // where the list is written: where the variable was declared, for a variable
        $listNode = ['span' => $each->listSpan];

        if (
            ! $each->list instanceof Number && $each->list[0] === Type::T_VARIABLE
            && isset($this->variableSpans[$this->normalizeName($each->list[1])])
        ) {
            $listNode['span'] = $this->variableSpans[$this->normalizeName($each->list[1])];
        }

        $this->pushEnv()->isControlFlow = true;

        foreach ($list[2] as $item) {
            if (\count($each->vars) === 1) {
                $this->set($each->vars[0], $this->withoutSlash($item, $listNode), true);
            } else {
                list(, , $values) = $this->coerceList($item);

                foreach ($each->vars as $i => $var) {
                    $value = isset($values[$i]) ? $values[$i] : static::$null;
                    $this->set($var, $this->withoutSlash($value, $listNode), true);
                }
            }

            $ret = $this->compileChildren($each->children, $out, '', $each->selfParent);

            if ($ret) {
                $this->popEnv();

                return $ret;
            }
        }

        // the variables declared in the loop are local to it
        $this->popEnv();

        return null;
    }

    /**
     * A `@while` rule
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return array<mixed>|Number|null a value to halt the execution with
     */
    private function compileWhile($child, OutputBlock $out)
    {
        /** @var WhileBlock $while */
        list(, $while) = $child;

        if (! $this->declaresVariables($while)) {
            return $this->runWhile($while, $out);
        }

        // the variables declared in the loop are local to it
        /** @var Environment $frameEnv */
        $frameEnv = $this->storeEnv ?? $this->env;
        $previousFrame = $frameEnv->controlFrame;
        $frameEnv->controlFrame = [];

        try {
            return $this->runWhile($while, $out);
        } finally {
            $this->closeControlFrame($frameEnv, $previousFrame);
        }
    }

    /**
     * The iterations of a `@while` rule
     *
     * @param WhileBlock  $while
     * @param OutputBlock $out
     *
     * @return array<mixed>|Number|null a value to halt the execution with
     */
    private function runWhile(WhileBlock $while, OutputBlock $out)
    {
        if ($while->selfParent !== null) {
            while ($this->isTruthy($this->reduce($while->cond, true))) {
                $ret = $this->compileChildren($while->children, $out, '', $while->selfParent);

                if ($ret) {
                    return $ret;
                }
            }

            return null;
        }

        // The body of a loop is evaluated without a frame of its own on
        // the call stack: it has no name, and loops like the ones of the
        // division polyfills of CSS frameworks run thousands of times.
        $cond = $while->cond;
        $children = $while->children;

        if (! $this->usesModules) {
            $this->runSubtractionLoop($while);
        }

        for (;;) {
            $condValue = $this->reduce($cond, true);

            if ($condValue === static::$false || $condValue === static::$null) {
                break;
            }

            foreach ($children as $stm) {
                if (
                    $stm[0] === Type::T_ASSIGN && empty($stm[3]) && ! $this->usesModules
                    && $stm[1][0] === Type::T_VARIABLE && isset($stm[Parser::SOURCE_LINE])
                    && ! isset($stm['valueSpan'])
                ) {
                    // a plain assignment, as compileChild() does it
                    $this->sourceIndex  = isset($stm[Parser::SOURCE_INDEX])
                        ? $stm[Parser::SOURCE_INDEX]
                        : null;
                    $this->sourceLine   = $stm[Parser::SOURCE_LINE];
                    $this->sourceColumn = isset($stm[Parser::SOURCE_COLUMN])
                        ? $stm[Parser::SOURCE_COLUMN]
                        : -1;

                    $value = $stm[2];
                    $reduced = $value instanceof Number ? $value : $this->reduce($value);

                    if (
                        $reduced instanceof Number
                        && (
                            $value instanceof Number || $value[0] !== Type::T_EXPRESSION
                            || $value[1] === '/' || $value[1] === 'and' || $value[1] === 'or'
                        )
                        && $reduced->getSlash() !== null
                    ) {
                        $reduced = $this->withoutSlash($reduced, $value);
                    }

                    $rawVar = $stm[1][1];
                    $normVar = self::$normalizedNames[$rawVar]
                        ?? (self::$normalizedNames[$rawVar] = strpos($rawVar, '-') !== false ? str_replace('-', '_', $rawVar) : $rawVar);
                    /** @var Environment $curEnv */
                    $curEnv = $this->storeEnv ?? $this->env;

                    if (isset($curEnv->store[$normVar])) {
                        $curEnv->store[$normVar] = $reduced;

                        if ($value) {
                            $curEnv->storeUnreduced[$normVar] = $value;
                        }
                    } else {
                        $this->assignLocalVariable($rawVar, $reduced, $value);
                    }
                    continue;
                }

                $ret = $this->compileChild($stm, $out);

                if (isset($ret)) {
                    return $ret;
                }
            }
        }

        return null;
    }

    /**
     * A `@for` rule
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return array<mixed>|Number|null a value to halt the execution with
     */
    private function compileFor($child, OutputBlock $out)
    {
        /** @var ForBlock $for */
        list(, $for) = $child;

        $startNumber = $this->assertNumber($this->reduce($for->start, true));
        $endNumber = $this->assertNumber($this->reduce($for->end, true));

        $start = $this->assertInteger($startNumber);

        $numeratorUnits = $startNumber->getNumeratorUnits();
        $denominatorUnits = $startNumber->getDenominatorUnits();

        $end = $this->assertInteger($endNumber->coerce($numeratorUnits, $denominatorUnits));

        $d = $start < $end ? 1 : -1;

        $this->pushEnv()->isControlFlow = true;

        for (;;) {
            if (
                (! $for->until && $start - $d == $end) ||
                ($for->until && $start == $end)
            ) {
                break;
            }

            $this->set($for->var, new Number($start, $numeratorUnits, $denominatorUnits), true);
            $start += $d;

            $ret = $this->compileChildren($for->children, $out, '', $for->selfParent);

            if ($ret) {
                $this->popEnv();

                return $ret;
            }
        }

        // the variables declared in the loop are local to it
        $this->popEnv();

        return null;
    }

    /**
     * An `@include` rule
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return void
     */
    private function compileInclude($child, OutputBlock $out)
    {
        // including a mixin
        list(, $name, $argValues, $content, $argUsing) = $child;

        if (! \is_string($name)) {
            // mixin value included by `meta.apply()`
            $mixin = $name[2];
            $name = $name[1];
        } elseif (strpos($name, '.') !== false) {
            $mixin = $this->getModuleMixin($name);
        } else {
            $mixin = $this->get(static::$namespaces['mixin'] . $name, false);
        }

        if (! $mixin) {
            throw $this->error('Undefined mixin.');
        }

        if (\is_array($mixin)) {
            // mixin of a built-in module
            if (isset($content) && $mixin[1] !== 'apply') {
                throw $this->error("Mixin doesn't accept a content block.");
            }

            $this->includeBuiltinMixin($mixin[1], $argValues, $child, $out);

            return;
        }

        /** @var CallableBlock $mixin */

        if (isset($content)) {
            if ($mixin->hasContent === null) {
                $mixin->hasContent = $this->hasContentRule($mixin->children);
            }

            if (! $mixin->hasContent) {
                throw $this->error("Mixin doesn't accept a content block.");
            }
        }

        $callingScope = $this->getStoreEnv();
        $callingModuleScope = $this->moduleScope;

        // push scope, apply args
        $callEnv = $this->pushEnv();
        $callEnv->depth--;

        // Find the parent selectors in the env to be able to know what '&' refers to in the mixin
        // and assign this fake parent to childs
        $selfParent = null;

        if (isset($child['selfParent']) && $child['selfParent'] instanceof Block && isset($child['selfParent']->selectors)) {
            $selfParent = $child['selfParent'];
        } else {
            $parentSelectors = $this->multiplySelectors($callEnv);

            if ($parentSelectors) {
                $parent = new Block();
                $parent->selectors = $parentSelectors;
                $parent->selectorLineBreaks = $this->multipliedLineBreaks;

                foreach ($mixin->children as $k => $child) {
                    if (isset($child[1]) && $child[1] instanceof Block) {
                        $mixin->children[$k][1]->parent = $parent;
                    }
                }
            }
        }

        // clone the stored content to not have its scope spoiled by a further call to the same mixin
        // i.e., recursive @include of the same mixin
        if (isset($content)) {
            \assert($content instanceof ContentBlock);
            $copyContent = clone $content;
            $copyContent->scope = $callingScope;
            $copyContent->moduleScope = $callingModuleScope;

            $this->setRaw(static::$namespaces['special'] . 'content', $copyContent, $callEnv);
        } else {
            $this->setRaw(static::$namespaces['special'] . 'content', null, $callEnv);
        }

        // save the "using" argument list for applying it to when "@content" is invoked
        if (isset($argUsing)) {
            $this->setRaw(static::$namespaces['special'] . 'using', $argUsing, $callEnv);
        } else {
            $this->setRaw(static::$namespaces['special'] . 'using', null, $callEnv);
        }

        if ($mixin->moduleScope !== $callingModuleScope && $mixin->moduleScope !== null) {
            $this->pendingCallee = [$mixin, 'mixin'];
        }

        if (isset($mixin->args) || $argValues) {
            // (a mixin declared without parameters takes no argument)
            $this->calleeFrame = 'mixin ' . $name;
            $sourceIndex = $this->sourceIndex;
            $sourceLine = $this->sourceLine;
            $sourceColumn = $this->sourceColumn;
            $callSpan = $this->callSpan;
            $this->applyArguments($mixin->args ?? [], $argValues);
            $this->calleeFrame = null;
            // the functions called by the arguments are somewhere else: the rule is here
            $this->sourceIndex = $sourceIndex;
            $this->sourceLine = $sourceLine;
            $this->sourceColumn = $sourceColumn;
            $this->callSpan = $callSpan;
        }

        if ($this->pendingCallee !== null) {
            $this->enterCalleeScope();
        }

        $callEnv->marker = 'mixin';

        if (! empty($mixin->parentEnv)) {
            $callEnv->declarationScopeParent = $mixin->parentEnv;
        } else {
            throw $this->error("@mixin $name() without parentEnv");
        }

        $body = $this->generateFunctionCode !== false
            && ($mixin->compiled !== null ? $mixin->compiled !== false : $this->generateFunctionCode)
            ? $this->generatedBody($mixin)
            : null;

        if ($body !== null) {
            // the frame compileChildrenNoReturn() adds for the statements of the mixin
            $this->generatedCodeCalls[2]++;
            $this->pushCallStack($callEnv->marker . ' ' . $name);
            $body($callEnv->store, $out, $selfParent);
            $this->popCallStack();
        } else {
            $this->generatedCodeCalls[3]++;
            $this->compileChildrenNoReturn($mixin->children, $out, $selfParent, $callEnv->marker . ' ' . $name);
        }

        $this->popEnv();

        if ($this->moduleScope !== $callingModuleScope && $callingModuleScope !== null) {
            $this->moduleScope = $callingModuleScope;
            $this->rootEnv = $callingModuleScope->rootEnv;
        }
    }

    /**
     * A `@content` rule: the block given to the mixin is evaluated in the scope it was written in
     *
     * @param array<mixed> $child the statement
     * @param OutputBlock  $out
     *
     * @return void
     */
    private function compileContent($child, OutputBlock $out)
    {
        $env        = isset($this->storeEnv) ? $this->storeEnv : $this->env;
        $content    = $this->get(static::$namespaces['special'] . 'content', false, $env);
        $argUsing   = $this->get(static::$namespaces['special'] . 'using', false, $env);
        $argContent = $child[1];

        if (! $content) {
            return;
        }

        $storeEnv = $this->storeEnv;
        $varsUsing = [];

        if (isset($argUsing)) {
            // Get the arguments provided for the content with the names provided in the "using" argument list:
            // they are evaluated where the rule is, which may be another content block
            $varsUsing = $this->applyArguments($argUsing, isset($argContent) ? $argContent : [], false);
        } elseif (! empty($argContent)) {
            $count = 0;

            foreach ($argContent as $argument) {
                $count += $argument === static::$null ? 0 : 1;
            }

            if ($count > 0) {
                throw $this->error(
                    'Only 0 arguments allowed, but %d %s passed.',
                    $count,
                    $count === 1 ? 'was' : 'were'
                );
            }
        }

        // The block is evaluated in a scope of its own, in the scope it was
        // written in: it assigns the variables of that one, and declares its own.
        $contentEnv = new Environment();
        $contentEnv->parent = $content->scope;
        $contentEnv->store = [];
        $contentEnv->block = isset($content->scope->block) ? $content->scope->block : null;
        $contentEnv->depth = isset($content->scope->depth) ? $content->scope->depth + 1 : 0;
        $this->storeEnv = $contentEnv;

        $moduleScope = $this->moduleScope;

        if ($content instanceof ContentBlock && $content->moduleScope !== null && $content->moduleScope !== $moduleScope) {
            $this->moduleScope = $content->moduleScope;
            $this->rootEnv = $content->moduleScope->rootEnv;
        }

        // append the vars from using if any
        foreach ($varsUsing as $name => $val) {
            $this->set($name, $val, true, $this->storeEnv);
        }

        $this->compileChildrenNoReturn($content->children, $out);

        $this->storeEnv = $storeEnv;

        if ($this->moduleScope !== $moduleScope && $moduleScope !== null) {
            $this->moduleScope = $moduleScope;
            $this->rootEnv = $moduleScope->rootEnv;
        }
    }


    /**
     * Is truthy?
     *
     * @param array<mixed>|Number $value
     *
     * @return bool
     */
    public function isTruthy($value)
    {
        return $value !== static::$false && $value !== static::$null;
    }


    /**
     * Should $value cause its operand to eval
     *
     * @param array<mixed> $value
     *
     * @return bool
     */
    private function shouldEval($value)
    {
        switch ($value[0]) {
            case Type::T_EXPRESSION:
                if ($value[1] === '/') {
                    return $this->shouldEval($value[2]) || $this->shouldEval($value[3]);
                }

                // no break
            case Type::T_VARIABLE:
            case Type::T_FUNCTION_CALL:
                return true;
        }

        return false;
    }

    /**
     * @internal
     *
     * Reduce value
     *
     * @param array<mixed>|Number $value
     * @param bool                $inExp
     *
     * @return array<mixed>|Number
     */
    public function reduce($value, $inExp = false)
    {
        if ($value instanceof Number) {
            return $value;
        }

        switch ($value[0]) {
            case Type::T_EXPRESSION:
                list(, $op, $left, $right) = $value;

                // Operands are most often plain variables or numbers: resolve
                // them inline rather than through a recursive reduce() call.
                if (! ($left instanceof Number)) {
                    if ($left[0] === Type::T_VARIABLE) {
                        $rawName = $left[1];
                        $norm = self::$normalizedNames[$rawName]
                            ?? (self::$normalizedNames[$rawName] = strpos($rawName, '-') !== false ? str_replace('-', '_', $rawName) : $rawName);
                        /** @var Environment $curEnv */
                        $curEnv = $this->storeEnv ?? $this->env;

                        if (isset($curEnv->store[$norm])) {
                            $left = $curEnv->store[$norm];
                        } else {
                            $nextEnv = isset($curEnv->marker)
                                ? ($curEnv->declarationScopeParent ?: $this->rootEnv)
                                : ($curEnv->parentStore ?? $curEnv->parent);
                            $left = ($nextEnv !== null && isset($nextEnv->store[$norm]))
                                ? $nextEnv->store[$norm]
                                : $this->get($rawName);
                        }

                        if (! ($left instanceof Number)) {
                            $lt = $left[0];
                            if (
                                ! isset(self::FINAL_TYPES[$lt])
                                && ! ($lt === Type::T_STRING && (\count($left[2]) === 0 || (\count($left[2]) === 1 && \is_string($left[2][0]))))
                                && ! (($lt === Type::T_MAP || $lt === Type::T_LIST) && isset($this->finalContainers[$norm]) && $this->finalContainers[$norm] === $left)
                            ) {
                                $left = $this->reduce($left);
                            }
                        }
                    } else {
                        $lt = $left[0];
                        if (
                            ! isset(self::FINAL_TYPES[$lt])
                            && ! ($lt === Type::T_STRING && (\count($left[2]) === 0 || (\count($left[2]) === 1 && \is_string($left[2][0]))))
                        ) {
                            $left = $this->reduce($left);
                        }
                    }
                }

                if ($op === 'and') {
                    return $left === static::$false || $left === static::$null ? $left : $this->reduce($right);
                }

                if ($op === 'or') {
                    return $left === static::$false || $left === static::$null ? $this->reduce($right) : $left;
                }

                if (! ($right instanceof Number)) {
                    if ($right[0] === Type::T_VARIABLE) {
                        $rawName = $right[1];
                        $norm = self::$normalizedNames[$rawName]
                            ?? (self::$normalizedNames[$rawName] = strpos($rawName, '-') !== false ? str_replace('-', '_', $rawName) : $rawName);
                        /** @var Environment $curEnv */
                        $curEnv = $this->storeEnv ?? $this->env;

                        if (isset($curEnv->store[$norm])) {
                            $right = $curEnv->store[$norm];
                        } else {
                            $nextEnv = isset($curEnv->marker)
                                ? ($curEnv->declarationScopeParent ?: $this->rootEnv)
                                : ($curEnv->parentStore ?? $curEnv->parent);
                            $right = ($nextEnv !== null && isset($nextEnv->store[$norm]))
                                ? $nextEnv->store[$norm]
                                : $this->get($rawName);
                        }

                        if (! ($right instanceof Number)) {
                            $rt = $right[0];
                            if (
                                ! isset(self::FINAL_TYPES[$rt])
                                && ! ($rt === Type::T_STRING && (\count($right[2]) === 0 || (\count($right[2]) === 1 && \is_string($right[2][0]))))
                                && ! (($rt === Type::T_MAP || $rt === Type::T_LIST) && isset($this->finalContainers[$norm]) && $this->finalContainers[$norm] === $right)
                            ) {
                                $right = $this->reduce($right);
                            }
                        }
                    } else {
                        $rt = $right[0];
                        if (
                            ! isset(self::FINAL_TYPES[$rt])
                            && ! ($rt === Type::T_STRING && (\count($right[2]) === 0 || (\count($right[2]) === 1 && \is_string($right[2][0]))))
                        ) {
                            $right = $this->reduce($right);
                        }
                    }
                }

                // Fast path for arithmetic and comparisons between two numbers,
                // by far the most common kind of expression.
                if ($left instanceof Number && $right instanceof Number) {
                    switch ($op) {
                        case '+':
                            return $left->plus($right);

                        case '-':
                            return $left->minus($right);

                        case '*':
                            return $left->times($right);

                        case '<':
                            return $left->lessThan($right) ? static::$true : static::$false;

                        case '>':
                            return $left->greaterThan($right) ? static::$true : static::$false;

                        case '<=':
                            return $left->lessThanOrEqual($right) ? static::$true : static::$false;

                        case '>=':
                            return $left->greaterThanOrEqual($right) ? static::$true : static::$false;

                        case '/':
                            if (! empty($value[7])) {
                                // two numbers written as such: still written with the slash
                                return $this->opDivNumberNumber($left, $right)->withSlash($left, $right);
                            }

                            if (! $this->isQuiet) {
                                $this->warnAboutDivision($value);
                            }

                            return $this->opDivNumberNumber($left, $right);

                        case '%':
                            return $this->opModNumberNumber($left, $right);

                        case '==':
                            return $this->opEqNumberNumber($left, $right);

                        case '!=':
                            return $this->opNeqNumberNumber($left, $right);
                    }
                }

                // Equality works on all Sass types (including calculations and modules)
                // and sassEquals() already handles color coercion.
                if ($op === '==') {
                    return $this->sassEquals($left, $right) ? static::$true : static::$false;
                }

                if ($op === '!=') {
                    return $this->sassEquals($left, $right) ? static::$false : static::$true;
                }

                // Fast path for string/keyword/number concatenation (`+`), the most
                // common non-numeric expression in CSS frameworks.
                if ($op === '+') {
                    $leftText = null;
                    $leftQuote = null;
                    $rightText = null;
                    $rightQuote = null;

                    if (! $left instanceof Number) {
                        if ($left[0] === Type::T_STRING) {
                            $lc = \count($left[2]);

                            if ($lc === 0) {
                                $leftText = '';
                                $leftQuote = $left[1];
                            } elseif ($lc === 1 && \is_string($left[2][0])) {
                                $leftText = $left[2][0];
                                $leftQuote = $left[1];
                            }
                        } elseif ($left[0] === Type::T_KEYWORD) {
                            $kt = self::$keywordKeyCache[$left[1]] ?? $this->keywordTextOrColor($left[1]);

                            if ($kt !== false) {
                                $leftText = $kt;
                                $leftQuote = '';
                            }
                        }
                    }

                    if (! $right instanceof Number) {
                        if ($right[0] === Type::T_STRING) {
                            $rc = \count($right[2]);

                            if ($rc === 0) {
                                $rightText = '';
                                $rightQuote = $right[1];
                            } elseif ($rc === 1 && \is_string($right[2][0])) {
                                $rightText = $right[2][0];
                                $rightQuote = $right[1];
                            }
                        } elseif ($right[0] === Type::T_KEYWORD) {
                            $kt = self::$keywordKeyCache[$right[1]] ?? $this->keywordTextOrColor($right[1]);

                            if ($kt !== false) {
                                $rightText = $kt;
                                $rightQuote = '';
                            }
                        }
                    }

                    if ($leftText !== null && $rightText !== null) {
                        return [Type::T_STRING, $leftQuote, [$leftText . $rightText]];
                    }

                    if ($leftText !== null && $right instanceof Number) {
                        return [Type::T_STRING, $leftQuote, [$leftText . $right->output($this)]];
                    }

                    if ($left instanceof Number && $rightText !== null) {
                        return [Type::T_STRING, $rightQuote, [$left->output($this) . $rightText]];
                    }
                }

                if (
                    (! $left instanceof Number && $left[0] === Type::T_FUNCTION && $this->getCalculationName($left) !== null)
                    || (! $right instanceof Number && $right[0] === Type::T_FUNCTION && $this->getCalculationName($right) !== null)
                ) {
                    // Calculations only support the equality operators, and being
                    // concatenated to strings.
                    $isConcatenation = $op === '+' && (
                        (! $left instanceof Number && $left[0] === Type::T_STRING)
                        || (! $right instanceof Number && $right[0] === Type::T_STRING)
                    );

                    if ($isConcatenation) {
                        $quote = '';

                        foreach ([$left, $right] as $operand) {
                            if (! $operand instanceof Number && $operand[0] === Type::T_STRING && $operand[1]) {
                                $quote = $operand[1];
                            }
                        }

                        $text = '';

                        foreach ([$left, $right] as $operand) {
                            $text .= ! $operand instanceof Number && $operand[0] === Type::T_STRING
                                ? $this->compileStringContent($operand)
                                : $this->compileValue($operand);
                        }

                        return [Type::T_STRING, $quote, [$text]];
                    }

                    if (\in_array($op, ['+', '-', '*', '%', '<', '>', '<=', '>='], true)) {
                        throw $this->error(
                            'Undefined operation "%s %s %s".',
                            $this->compileValue($left),
                            $op,
                            $this->compileValue($right)
                        );
                    }
                }

                $writtenLeft = $left;
                $writtenRight = $right;

                if (
                    $op !== '='
                    && ((! $left instanceof Number && $left[0] === Type::T_MODULE_REFERENCE)
                        || (! $right instanceof Number && $right[0] === Type::T_MODULE_REFERENCE))
                ) {
                    // a module has no operation
                    throw $this->error(
                        'Undefined operation "%s %s %s".',
                        $this->valueToText($left),
                        $op,
                        $this->valueToText($right)
                    );
                }

                $left  = $this->coerceForExpression($left);
                $right = $this->coerceForExpression($right);

                $leftIsColor = ! $left instanceof Number && $left[0] === Type::T_COLOR;
                $rightIsColor = ! $right instanceof Number && $right[0] === Type::T_COLOR;

                // Only numbers have arithmetic and an order: the other values are
                // written one after the other.
                $isUndefined = ($op !== '+' && $op !== '-' && $op !== '/' && $op !== '=')
                    || ($op !== '=' && (
                        ($leftIsColor && ($rightIsColor || $right instanceof Number))
                        || ($rightIsColor && $left instanceof Number && $op !== '/')
                    ));

                if ($isUndefined) {
                    throw $this->error(
                        'Undefined operation "%s %s %s".',
                        $this->valueToText($writtenLeft),
                        $op,
                        $this->valueToText($writtenRight)
                    );
                }

                if ($op === '+') {
                    $leftIsString = ! $left instanceof Number
                        && ($left[0] === Type::T_STRING || $left[0] === Type::T_KEYWORD);
                    $rightIsString = ! $right instanceof Number
                        && ($right[0] === Type::T_STRING || $right[0] === Type::T_KEYWORD);

                    if ($leftIsString) {
                        $quote = $left[0] === Type::T_STRING ? $left[1] : '';
                    } elseif ($rightIsString) {
                        $quote = $right[0] === Type::T_STRING ? $right[1] : '';
                    } else {
                        $quote = '';
                    }

                    $text = ($leftIsString ? $this->stringText($left) : $this->operandToCss($writtenLeft))
                        . ($rightIsString ? $this->stringText($right) : $this->operandToCss($writtenRight));

                    return [Type::T_STRING, $quote, [$text]];
                }

                return [
                    Type::T_STRING,
                    '',
                    [$this->operandToCss($writtenLeft) . $op . $this->operandToCss($writtenRight)]
                ];

            case Type::T_UNARY:
                list(, $op, $exp) = $value;

                $exp = $this->reduce($exp);

                if (
                    ($op === '+' || $op === '-') && ! $exp instanceof Number
                    && $exp[0] === Type::T_FUNCTION && $this->getCalculationName($exp) !== null
                ) {
                    throw $this->error('Undefined operation "%s%s".', $op, $this->compileValue($exp));
                }

                if ($op !== 'not' && ! $exp instanceof Number && $exp[0] === Type::T_MODULE_REFERENCE) {
                    // (written as Dart Sass writes these operations)
                    throw $this->error(
                        $op === '-' ? 'Undefined operation "-(%s)".' : 'Undefined operation "' . $op . '%s".',
                        $this->valueToText($exp)
                    );
                }

                if ($exp instanceof Number) {
                    switch ($op) {
                        case '+':
                            return $exp;

                        case '-':
                            $slash = $exp->getSlash();

                            if ($slash !== null) {
                                // `-1/2` is the division of `-1` by `2`
                                return $exp->unaryMinus()->withSlash($slash[0]->unaryMinus(), $slash[1]);
                            }

                            return $exp->unaryMinus();
                    }
                }

                if ($op === 'not') {
                    if ($exp === static::$false || $exp === static::$null) {
                        return static::$true;
                    }

                    return static::$false;
                }

                return [Type::T_STRING, '', [$op . $this->operandToCss($exp)]];

            case Type::T_VARIABLE:
                $rawName = $value[1];
                $norm = self::$normalizedNames[$rawName]
                    ?? (self::$normalizedNames[$rawName] = strpos($rawName, '-') !== false ? str_replace('-', '_', $rawName) : $rawName);
                /** @var Environment $curEnv */
                $curEnv = $this->storeEnv ?? $this->env;

                if (isset($curEnv->store[$norm])) {
                    $variableValue = $curEnv->store[$norm];
                } else {
                    $nextEnv = isset($curEnv->marker)
                        ? ($curEnv->declarationScopeParent ?: $this->rootEnv)
                        : ($curEnv->parentStore ?? $curEnv->parent);
                    $variableValue = ($nextEnv !== null && isset($nextEnv->store[$norm]))
                        ? $nextEnv->store[$norm]
                        : $this->get($rawName);
                }

                // A Number is already fully reduced, so reduce() would just return
                // it unchanged. Variables resolve to a Number very frequently (most
                // of the variable lookups in arithmetic-heavy stylesheets), so this
                // short-circuit removes a large number of redundant reduce() calls.
                if ($variableValue instanceof Number) {
                    return $variableValue;
                }

                $vt = $variableValue[0];

                if (isset(self::FINAL_TYPES[$vt])) {
                    return $variableValue;
                }

                if ($vt === Type::T_STRING && (\count($variableValue[2]) === 0 || (\count($variableValue[2]) === 1 && \is_string($variableValue[2][0])))) {
                    return $variableValue;
                }

                if ($vt === Type::T_MAP || $vt === Type::T_LIST) {
                    // A map or a list holding nothing but final values is returned as it
                    // is, which takes a walk through all of it to find out. The big maps of
                    // CSS frameworks are read thousands of times between two assignments:
                    // the last value found to be final is remembered for each name (the
                    // comparison of an array with itself costs nothing).
                    if (isset($this->finalContainers[$norm]) && $this->finalContainers[$norm] === $variableValue) {
                        return $variableValue;
                    }

                    $reduced = $this->reduce($variableValue);

                    if ($reduced === $variableValue) {
                        $this->finalContainers[$norm] = $variableValue;
                    }

                    return $reduced;
                }

                return $this->reduce($variableValue);

            case Type::T_LIST:
                if ($value[2] === [] && (! isset($value[3]) || $value[3] === [])) {
                    return $value;
                }

                // Single-pass reduction without `&$item`, so already-final lists
                // incur zero copy-on-write duplication and leaf items skip reduce().
                $changed = false;
                $items = $value[2];

                foreach ($items as $k => $item) {
                    if ($item instanceof Number) {
                        continue;
                    }

                    $it = $item[0];

                    if (
                        isset(self::FINAL_TYPES[$it])
                        || ($it === Type::T_STRING && (\count($item[2]) === 0 || (\count($item[2]) === 1 && \is_string($item[2][0]))))
                    ) {
                        continue;
                    }

                    $reduced = $this->reduce($item);

                    if ($reduced !== $item) {
                        $items[$k] = $reduced;
                        $changed = true;
                    }
                }

                if ($changed) {
                    $value[2] = $items;
                }

                if (isset($value[3]) && \is_array($value[3])) {
                    $kwChanged = false;
                    $kwargs = $value[3];

                    foreach ($kwargs as $k => $item) {
                        if ($item instanceof Number) {
                            continue;
                        }

                        $it = $item[0];

                        if (
                            isset(self::FINAL_TYPES[$it])
                            || ($it === Type::T_STRING && (\count($item[2]) === 0 || (\count($item[2]) === 1 && \is_string($item[2][0]))))
                        ) {
                            continue;
                        }

                        $reduced = $this->reduce($item);

                        if ($reduced !== $item) {
                            $kwargs[$k] = $reduced;
                            $kwChanged = true;
                        }
                    }

                    if ($kwChanged) {
                        $value[3] = $kwargs;
                    }
                }

                return $value;

            case Type::T_MAP:
                $keysChanged = false;
                $hasDynamicKey = false;
                $keys = $value[1];

                foreach ($keys as $k => $item) {
                    if ($item instanceof Number) {
                        continue;
                    }

                    $it = $item[0];

                    if (
                        isset(self::FINAL_TYPES[$it])
                        || ($it === Type::T_STRING && (\count($item[2]) === 0 || (\count($item[2]) === 1 && \is_string($item[2][0]))))
                    ) {
                        continue;
                    }

                    $reduced = $this->reduce($item);

                    if ($reduced !== $item) {
                        $keys[$k] = $reduced;
                        $keysChanged = true;
                        $hasDynamicKey = true;
                    } elseif ($it !== Type::T_LIST && $it !== Type::T_MAP) {
                        $hasDynamicKey = true;
                    }
                }

                if ($keysChanged) {
                    $value[1] = $keys;
                }

                $valsChanged = false;
                $vals = $value[2];

                foreach ($vals as $k => $item) {
                    if ($item instanceof Number) {
                        continue;
                    }

                    $it = $item[0];

                    if (
                        isset(self::FINAL_TYPES[$it])
                        || ($it === Type::T_STRING && (\count($item[2]) === 0 || (\count($item[2]) === 1 && \is_string($item[2][0]))))
                    ) {
                        continue;
                    }

                    $reduced = $this->reduce($item);

                    if ($reduced !== $item) {
                        $vals[$k] = $reduced;
                        $valsChanged = true;
                    }
                }

                if ($valsChanged) {
                    $value[2] = $vals;
                }

                if ($hasDynamicKey && \count($value[1]) > 1) {
                    $this->assertDistinctMapKeys($value[1]);
                }

                return $value;

            case Type::T_STRING:
                $parts = $value[2];
                $partCount = \count($parts);

                if ($partCount === 0 || ($partCount === 1 && \is_string($parts[0]))) {
                    return $value;
                }

                $changed = false;

                foreach ($parts as $k => $item) {
                    if (! \is_array($item)) {
                        continue;
                    }

                    $it = $item[0];

                    if (
                        isset(self::FINAL_TYPES[$it])
                        || ($it === Type::T_STRING && (\count($item[2]) === 0 || (\count($item[2]) === 1 && \is_string($item[2][0]))))
                    ) {
                        continue;
                    }

                    $reduced = $this->reduce($item);

                    if ($reduced !== $item) {
                        $parts[$k] = $reduced;
                        $changed = true;
                    }
                }

                if ($changed) {
                    $value[2] = $parts;
                }

                return $value;

            case Type::T_INTERPOLATE:
                if ($this->inSupportsDeclaration) {
                    // an interpolation is evaluated as anywhere else
                    $this->inSupportsDeclaration = false;

                    try {
                        return $this->reduce($value, $inExp);
                    } finally {
                        $this->inSupportsDeclaration = true;
                    }
                }

                $value[1] = $this->reduce($value[1]);

                if ($inExp) {
                    return [Type::T_KEYWORD, $this->compileValue($value, false)];
                }

                return $value;

            case Type::T_FUNCTION_CALL:
                if (isset($value['calculationError']) && \is_string($value[1]) && ! $this->hasStylesheetFunction($value[1])) {
                    // the name of a calculation, with arguments which are not the ones of a calculation
                    throw $this->error($value['calculationError']);
                }

                $callSpan = $this->callSpan;
                $callName = $this->callName;
                $this->callSpan = isset($value['span']) ? $value['span'] : null;
                $this->callName = \is_string($value[1]) ? $value[1] : null;

                try {
                    $result = $this->fncall($value[1], $value[2]);
                } finally {
                    $this->callSpan = $callSpan;
                    $this->callName = $callName;
                }

                // the result of a function is a plain number, not a division
                return $result instanceof Number && $result->getSlash() !== null
                    ? $this->withoutSlash($result, $value)
                    : $result;

            case Type::T_IF_EXPRESSION:
                return $this->evaluateIfExpression($value);

            case Type::T_CALCULATION:
                if (! isset($value['span'])) {
                    return $this->evaluateCalculation($value);
                }

                // the warnings are about the calculation
                $callSpan = $this->callSpan;
                $this->callSpan = $value['span'];

                try {
                    return $this->evaluateCalculation($value);
                } finally {
                    $this->callSpan = $callSpan;
                }

            case Type::T_SELF:
                if ($this->selfSelectors !== null) {
                    // the selector of the rule being evaluated
                    $selfSelector = $this->selfSelectors;
                } else {
                    $env = $this->env;
                    \assert($env !== null);
                    $selfParent = ! empty($env->block->selfParent) ? $env->block->selfParent : null;
                    $selfSelector = $this->multiplySelectors($env, $selfParent);
                }

                if (! $selfSelector) {
                    // no parent selector at the root of the stylesheet
                    return static::$null;
                }

                $selfSelector = $this->collapseSelectorsAsList($selfSelector);

                return $selfSelector;

            default:
                return $value;
        }
    }

    /**
     * Removes the indentation the lines of the value of a custom property have
     * in common: they are indented again when they are written
     *
     * @param string $value
     * @param int    $column the column of the name of the property
     *
     * @return string
     */
    private function reindentCustomProperty($value, $column)
    {
        if (strpos($value, "\n") === false) {
            return $value;
        }

        $lines = explode("\n", $value);
        $minimum = null;

        foreach (\array_slice($lines, 1) as $line) {
            $indentation = strspn($line, " \t");

            if ($indentation === \strlen($line)) {
                continue;
            }

            $minimum = $minimum === null ? $indentation : min($minimum, $indentation);
        }

        if ($minimum === null) {
            // nothing after the first line
            return rtrim($value) . ' ';
        }

        $minimum = min($minimum, $column);
        $result = array_shift($lines);
        $count = \count($lines);

        foreach ($lines as $i => $line) {
            if (strspn($line, " \t") === \strlen($line)) {
                // an empty line, or the spaces the value ends with
                $result .= $i === $count - 1 ? ' ' : "\n";
                continue;
            }

            $result .= "\n" . substr($line, $minimum);
        }

        return $result;
    }


    /**
     * Checks that a declaration is evaluated in a style rule or an unknown at-rule
     *
     * @param OutputBlock $out
     *
     * @return void
     */
    private function assertDeclarationAllowed(OutputBlock $out)
    {
        for ($block = $out; $block !== null; $block = $block->parent) {
            if ($block->type === Type::T_ROOT) {
                break;
            }

            if ($block->type === Type::T_MEDIA || $block->type === Type::T_NESTED_PROPERTY) {
                continue;
            }

            if (
                $block->type === Type::T_DIRECTIVE && \is_array($block->selectors) && isset($block->selectors[0])
                && strncmp($block->selectors[0], '@supports', 9) === 0
            ) {
                continue;
            }

            if ($block->type === Type::T_COMMENT && $block->selectors === null) {
                // the lines following a nested rule
                continue;
            }

            return;
        }

        throw $this->error('Declarations may only be used within style rules.');
    }


    /**
     * @internal
     *
     * Normalize name
     *
     * @param string $name
     *
     * @return string
     */
    public function normalizeName($name)
    {
        // Names repeat heavily while the distinct set is tiny, so memoize the
        // dash-to-underscore normalization rather than running str_replace each
        // time. Also skips the call entirely when there is no dash.
        if (isset(self::$normalizedNames[$name])) {
            return self::$normalizedNames[$name];
        }

        return self::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name;
    }

    /**
     * Normalize value
     *
     * @internal
     *
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>|Number
     */
    public function normalizeValue($value)
    {
        $value = $this->coerceForExpression($this->reduce($value));

        if ($value instanceof Number) {
            return $value;
        }

        switch ($value[0]) {
            case Type::T_LIST:
                $value = $this->extractInterpolation($value);

                if ($value[0] !== Type::T_LIST) {
                    return [Type::T_KEYWORD, $this->compileValue($value)];
                }

                foreach ($value[2] as $key => $item) {
                    $value[2][$key] = $this->normalizeValue($item);
                }

                if (! empty($value['enclosing'])) {
                    unset($value['enclosing']);
                }

                if ($value[1] === '' && \count($value[2]) > 1) {
                    $value[1] = ' ';
                }

                return $value;

            case Type::T_STRING:
                return [$value[0], '"', [$this->compileStringContent($value)]];

            case Type::T_INTERPOLATE:
                return [Type::T_KEYWORD, $this->compileValue($value)];

            default:
                return $value;
        }
    }


    /**
     * Cast to boolean
     *
     * @api
     *
     * @param bool $thing
     *
     * @return array
     *
     * @phpstan-return SassKeyword
     */
    public function toBool($thing)
    {
        return $thing ? static::$true : static::$false;
    }

    /**
     * Escape non printable chars in strings output as in dart-sass
     *
     * @internal
     *
     * @param string $string
     * @param bool   $inKeyword
     *
     * @return string
     */
    public function escapeNonPrintableChars($string, $inKeyword = false)
    {
        if ($inKeyword && isset(self::$escapedKeywords[$string])) {
            return self::$escapedKeywords[$string];
        }

        if (strpbrk($string, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\xee\xef\xf3\xf4") === false) {
            if ($inKeyword && \strlen($string) <= 64 && \count(self::$escapedKeywords) < 4096) {
                self::$escapedKeywords[$string] = $string;
            }

            return $string;
        }

        $orig = $string;
        $hasPuaLead = strpbrk($string, "\xEE\xEF\xF3\xF4") !== false;

        if ($hasPuaLead && $this->configuredFormatter !== Compressed::class) {
            // The characters of the private use areas are written as escapes:
            // nothing useful can be shown for them, often the glyphs of an icon font.
            $escaped = preg_replace_callback(
                '/([\x{E000}-\x{F8FF}\x{F0000}-\x{10FFFF}])(.?)/us',
                function ($match) {
                    $next = $match[2];

                    return '\\' . dechex(Util::mbOrd($match[1]))
                        . ($next !== '' && (ctype_xdigit($next) || $next === ' ' || $next === "\t") ? ' ' : '') . $next;
                },
                $string
            );

            // (two characters in a row: the second one was not matched)
            while ($escaped !== null && $escaped !== $string) {
                $string = $escaped;
                $escaped = preg_replace_callback(
                    '/([\x{E000}-\x{F8FF}\x{F0000}-\x{10FFFF}])(.?)/us',
                    function ($match) {
                        $next = $match[2];

                        return '\\' . dechex(Util::mbOrd($match[1]))
                            . ($next !== '' && (ctype_xdigit($next) || $next === ' ' || $next === "\t") ? ' ' : '') . $next;
                    },
                    $string
                );
            }
        }

        // Fast path: the vast majority of strings contain no control characters
        // (code points < 32), so skip the expensive multi-needle str_replace.
        if (strcspn($string, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f") === \strlen($string)) {
            if ($inKeyword && ! $hasPuaLead && \strlen($orig) <= 64 && \count(self::$escapedKeywords) < 4096) {
                self::$escapedKeywords[$orig] = $string;
            }

            return $string;
        }

        static $replacement = [];
        if (empty($replacement[$inKeyword])) {
            for ($i = 0; $i < 32; $i++) {
                if ($i !== 9 || $inKeyword) {
                    $replacement[$inKeyword][chr($i)] = '\\' . dechex($i) . ($inKeyword ? ' ' : chr(0));
                }
            }
        }
        $string = str_replace(array_keys($replacement[$inKeyword]), array_values($replacement[$inKeyword]), $string);
        // chr(0) is not a possible char from the input, so any chr(0) comes from our escaping replacement
        if (strpos($string, chr(0)) !== false) {
            if (substr($string, -1) === chr(0)) {
                $string = substr($string, 0, -1);
            }
            $string = str_replace(
                [chr(0) . '\\',chr(0) . ' '],
                [ '\\', ' '],
                $string
            );
            if (strpos($string, chr(0)) !== false) {
                $parts = explode(chr(0), $string);
                $string = array_shift($parts);
                while (\count($parts)) {
                    $next = array_shift($parts);
                    if (strpos("0123456789abcdefABCDEF" . chr(9), $next[0]) !== false) {
                        $string .= " ";
                    }
                    $string .= $next;
                }
            }
        }

        if ($inKeyword && ! $hasPuaLead && \strlen($orig) <= 64 && \count(self::$escapedKeywords) < 4096) {
            self::$escapedKeywords[$orig] = $string;
        }

        return $string;
    }

    /**
     * Returns the escaped string text for a non-color keyword, or false if the
     * keyword represents a color (cached across compilations for non-PUA strings).
     *
     * @internal
     *
     * @param string $raw
     *
     * @return string|false
     */
    public function keywordTextOrColor($raw)
    {
        if (isset(self::$keywordKeyCache[$raw])) {
            return self::$keywordKeyCache[$raw];
        }

        if ($this->coerceColor([Type::T_KEYWORD, $raw])) {
            if (\strlen($raw) <= 64 && \count(self::$keywordKeyCache) < 4096) {
                self::$keywordKeyCache[$raw] = false;
            }

            return false;
        }

        $text = self::$escapedKeywords[$raw] ?? $this->escapeNonPrintableChars($raw, true);

        if (
            \strlen($raw) <= 64
            && \count(self::$keywordKeyCache) < 4096
            && strpbrk($raw, "\xEE\xEF\xF3\xF4") === false
        ) {
            self::$keywordKeyCache[$raw] = $text;
        }

        return $text;
    }

    /**
     * Compiles a primitive value into a CSS property value.
     *
     * Values in scssphp are typed by being wrapped in arrays, their format is
     * typically:
     *
     *     array(type, contents [, additional_contents]*)
     *
     * The input is expected to be reduced. This function will not work on
     * things like expressions and variables.
     *
     * @api
     *
     * @param array<mixed>|Number $value
     * @param bool                $quote
     *
     * @return string
     */
    public function compileValue($value, $quote = true)
    {
        if ($value instanceof Number) {
            return $value->output($this);
        }

        $type = $value[0];

        if ($type === Type::T_INTERPOLATE && ! $this->inSupportsDeclaration) {
            // The interpolation of a variable or of a value which is a number or a
            // text, by far the most common ones (the parts of the selectors and of
            // the names of the properties written in loops): written directly.
            $inner = $value[1];

            if (! $inner instanceof Number && $inner[0] === Type::T_VARIABLE) {
                $rawName = $inner[1];
                $norm = self::$normalizedNames[$rawName]
                    ?? (self::$normalizedNames[$rawName] = strpos($rawName, '-') !== false ? str_replace('-', '_', $rawName) : $rawName);
                /** @var Environment $curEnv */
                $curEnv = $this->storeEnv ?? $this->env;

                if (isset($curEnv->store[$norm])) {
                    $inner = $curEnv->store[$norm];
                } else {
                    $nextEnv = isset($curEnv->marker)
                        ? ($curEnv->declarationScopeParent ?: $this->rootEnv)
                        : ($curEnv->parentStore ?? $curEnv->parent);
                    $inner = ($nextEnv !== null && isset($nextEnv->store[$norm]))
                        ? $nextEnv->store[$norm]
                        : $this->get($rawName);
                }
            }

            if ($inner instanceof Number) {
                if ($inner->getSlash() === null) {
                    return $inner->output($this);
                }
            } elseif ($inner[0] === Type::T_KEYWORD) {
                return self::$escapedKeywords[$inner[1]] ?? $this->escapeNonPrintableChars($inner[1], true);
            } elseif ($inner[0] === Type::T_STRING) {
                $parts = $inner[2];
                if (\count($parts) === 1 && \is_string($parts[0])) {
                    return $parts[0];
                }

                $text = '';

                foreach ($parts as $part) {
                    if (! \is_string($part)) {
                        $text = null;
                        break;
                    }

                    $text .= $part;
                }

                if ($text !== null) {
                    return $text;
                }
            } elseif ($inner[0] === Type::T_COLOR) {
                return $this->compileColorValue($inner);
            } elseif ($inner[0] === Type::T_NULL) {
                return '';
            }
        }

        if ($type === Type::T_KEYWORD) {
            return self::$escapedKeywords[$value[1]] ?? $this->escapeNonPrintableChars($value[1], true);
        }

        // T_STRING parts are compiled via compileValue() (which reduces them), and
        // T_INTERPOLATE reduces its inner value inside compileInterpolation().
        if (
            ! isset(self::FINAL_TYPES[$type])
            && $type !== Type::T_STRING
            && $type !== Type::T_INTERPOLATE
        ) {
            $value = $this->reduce($value);

            if ($value instanceof Number) {
                return $value->output($this);
            }
        }

        return $this->compileReducedValue($value, $quote);
    }

    /**
     * Compiles a value that has already been reduced into CSS text.
     *
     * @param array<mixed>|Number $value
     * @param bool                $quote
     *
     * @return string
     */
    private function compileReducedValue($value, $quote = true)
    {
        if ($value instanceof Number) {
            return $value->output($this);
        }

        switch ($value[0]) {
            case Type::T_KEYWORD:
                return self::$escapedKeywords[$value[1]] ?? $this->escapeNonPrintableChars($value[1], true);

            case Type::T_COLOR:
                return $this->compileColorValue($value);

            case Type::T_STRING:
                $content = $this->compileStringContent($value, $quote);

                if ($value[1] && $quote) {
                    $content = str_replace('\\', '\\\\', $content);

                    $content = $this->escapeNonPrintableChars($content);

                    // force double quote as string quote for the output in certain cases
                    if (
                        $value[1] === "'" &&
                        (strpos($content, '"') === false or strpos($content, "'") !== false)
                    ) {
                        $value[1] = '"';
                    } elseif (
                        $value[1] === '"' &&
                        (strpos($content, '"') !== false and strpos($content, "'") === false)
                    ) {
                        $value[1] = "'";
                    }

                    $content = str_replace($value[1], '\\' . $value[1], $content);
                }

                return $value[1] . $content . $value[1];

            case Type::T_FUNCTION:
                if ($this->getCalculationName($value) !== null) {
                    return $this->compileCalculation($value);
                }

                if (! empty($value[3]) && $quote) {
                    // a plain CSS function: each argument is written, even when it is empty
                    $texts = [];

                    foreach ($value[2][2] as $item) {
                        $texts[] = $this->operandToCss($item);
                    }

                    return $value[1] . '(' . implode(', ', $texts) . ')';
                }

                $args = ! empty($value[2]) ? $this->compileValue($value[2], $quote) : '';

                if (
                    strtolower($value[1]) === 'var'
                    && isset($value[2][2]) && \is_array($value[2][2]) && \count($value[2][2]) === 2
                    && $this->compileValue($value[2][2][1], $quote) === ''
                ) {
                    // empty fallback: `var(--name, )`
                    $args = rtrim($this->compileValue($value[2][2][0], $quote)) . ', ';
                }

                return "$value[1]($args)";

            case Type::T_FUNCTION_REFERENCE:
                $name = ! empty($value[2]) ? $value[2] : '';

                return 'get-function(' . $this->compileValue([Type::T_STRING, '"', [$name]]) . ')';

            case Type::T_MIXIN_REFERENCE:
                return 'get-mixin(' . $this->compileValue([Type::T_STRING, '"', [$value[1]]]) . ')';

            case Type::T_MODULE_REFERENCE:
                // the namespace `@use` gives the module, when its URL makes one
                $url = $value[1]->builtin !== null ? $value[1]->builtin : basename($value[1]->url);
                $namespace = preg_replace('/^_|\..*$/', '', $url);

                return preg_match('/^(?:--|-?[a-zA-Z_\x80-\xff])[a-zA-Z0-9_\x80-\xff-]*$/', (string) $namespace)
                    ? 'get-module("' . $namespace . '")'
                    : 'get-module()';

            case Type::T_CALCULATION:
                return $this->compileValue($this->evaluateCalculation($value), $quote);

            case Type::T_CALCULATION_OPERATION:
                return $this->compileCalculationOperation($value);

            case Type::T_LIST:
                return $this->compileListValue($value, $quote);

            case Type::T_MAP:
                $keys     = $value[1];
                $values   = $value[2];
                $filtered = [];

                for ($i = 0, $s = \count($keys); $i < $s; $i++) {
                    $filtered[$this->compileValue($keys[$i], $quote)] = $this->compileValue($values[$i], $quote);
                }

                array_walk($filtered, function (&$value, $key) {
                    $value = $key . ': ' . $value;
                });

                return '(' . implode(', ', $filtered) . ')';

            case Type::T_INTERPOLATED:
                // node created by extractInterpolation
                list(, $interpolate, $left, $right) = $value;
                list(, , $whiteLeft, $whiteRight) = $interpolate;

                $delim = $left[1];

                if ($delim && $delim !== ' ' && ! $whiteLeft) {
                    $delim .= ' ';
                }

                $left = \count($left[2]) > 0
                    ? $this->compileValue($left, $quote) . $delim . $whiteLeft
                    : '';

                $delim = $right[1];

                if ($delim && $delim !== ' ') {
                    $delim .= ' ';
                }

                $right = \count($right[2]) > 0 ?
                    $whiteRight . $delim . $this->compileValue($right, $quote) : '';

                return $left . $this->compileValue($interpolate, $quote) . $right;

            case Type::T_SUPPORTS_DECLARATION:
                $inSupportsDeclaration = $this->inSupportsDeclaration;
                $this->inSupportsDeclaration = true;

                try {
                    $name = $this->compileValue($value[1]);

                    if ($value[3] !== null) {
                        // custom property: the value is kept as it is written
                        $text = $this->compileValue([Type::T_STRING, '', $value[3]]);

                        if (strpos($text, "\n") !== false) {
                            // an unquoted string is written on one line
                            $text = (string) preg_replace('/\n *+/', ' ', $text);
                        }

                        return '(' . $name . ':' . $text . ')';
                    }

                    return '(' . $name . ': ' . $this->compileValue($value[2]) . ')';
                } finally {
                    $this->inSupportsDeclaration = $inSupportsDeclaration;
                }

                // no break
            case Type::T_INTERPOLATE:
                return $this->compileInterpolation($value, $quote);

            case Type::T_NULL:
                return 'null';

            case Type::T_COMMENT:
                return $this->compileCommentValue($value);

            default:
                throw $this->error('unknown value type: ' . json_encode($value));
        }
    }

    /**
     * A color as CSS, as the serializer of Dart Sass writes it
     *
     * @internal
     *
     * @param array<mixed> $value
     * @param bool         $inspect whether the color is written for `meta.inspect()` and the messages:
     *                              in its own space and as it is, even when it is not valid CSS
     *
     * @return string
     */
    public function compileColorValue(array $value, $inspect = false)
    {
        $space = $value['space'] ?? 'rgb';
        $channel0 = $value[1];
        $channel1 = $value[2];
        $channel2 = $value[3];
        $alpha = \array_key_exists(4, $value) ? $value[4] : 1;
        $compressed = $this->configuredFormatter === Compressed::class;

        switch ($space) {
            case 'rgb':
            case 'hsl':
            case 'hwb':
                if ($channel0 !== null && $channel1 !== null && $channel2 !== null && $alpha !== null) {
                    return $this->compileLegacyColor($value, $inspect, $compressed);
                }

                if ($space === 'rgb') {
                    return 'rgb(' . $this->compileColorChannel($channel0) . ' ' . $this->compileColorChannel($channel1)
                        . ' ' . $this->compileColorChannel($channel2) . $this->compileSlashAlpha($alpha, $compressed) . ')';
                }

                return $space . '(' . $this->compileColorChannel($channel0, $compressed ? '' : 'deg') . ' '
                    . $this->compileColorChannel($channel1, '%') . ' ' . $this->compileColorChannel($channel2, '%')
                    . $this->compileSlashAlpha($alpha, $compressed) . ')';

            case 'lab':
            case 'lch':
            case 'oklab':
            case 'oklch':
                $polar = $space === 'lch' || $space === 'oklch';
                $max = $space === 'lab' || $space === 'lch' ? 100 : 1;

                if (
                    ! $inspect && (
                        (! ColorSpaces::fuzzyInRange($channel0 ?? 0, 0, $max) && $channel1 !== null && $channel2 !== null)
                        || ($polar && ColorSpaces::fuzzyLessThan($channel1 ?? 0, 0) && $channel0 !== null && $channel1 !== null)
                    )
                ) {
                    // color-mix() is currently more widely supported than relative color
                    // syntax, so it is used to serialize out-of-gamut colors in a way that
                    // maintains the color space defined in Sass while (per spec) not
                    // clamping their values. The XYZ space has no gamut restrictions, so
                    // it is used to represent the out-of-gamut color.
                    return 'color-mix(in ' . $space . ($compressed ? ',' : ', ')
                        . $this->compileColorFunction(ColorSpaces::toSpace($value, 'xyz'), $compressed)
                        . ($compressed ? '' : ' ') . '100%' . ($compressed ? ',' : ', ')
                        . ($compressed ? 'red' : 'black') . ')';
                }

                $out = $space . '(';

                // color-mix() can't represent out-of-bounds colors with missing
                // channels, so in this case the less-supported but more-expressive
                // relative color syntax is used instead. It never clamps channels.
                if (
                    ! $inspect && (
                        ! ColorSpaces::fuzzyInRange($channel0 ?? 0, 0, 100)
                        || ($polar && ColorSpaces::fuzzyLessThan($channel1 ?? 0, 0))
                    )
                ) {
                    $out .= 'from ' . ($compressed ? 'red' : 'black') . ' ';
                }

                if (! $compressed && $channel0 !== null) {
                    $out .= $this->compileColorChannel($channel0 * 100 / $max, '%', true);
                } else {
                    $out .= $this->compileColorChannel($channel0);
                }

                return $out . ' ' . $this->compileColorChannel($channel1) . ' '
                    . $this->compileColorChannel($channel2, $polar && ! $compressed ? 'deg' : '')
                    . $this->compileSlashAlpha($alpha, $compressed) . ')';

            default:
                return $this->compileColorFunction($value, $compressed);
        }
    }

    /**
     * A channel of a color as CSS
     *
     * @param float|int|null $channel
     * @param string         $unit
     * @param bool           $unitAfterCalc whether the unit of a number which is not finite is written
     *                                      after its calculation
     *
     * @return string
     */
    private function compileColorChannel($channel, $unit = '', $unitAfterCalc = false)
    {
        if ($channel === null) {
            return 'none';
        }

        if (! is_finite($channel) && $unitAfterCalc) {
            return (new Number($channel, ''))->output($this) . $unit;
        }

        return (new Number($channel, $unit))->output($this);
    }

    /**
     * @param float|int|null $alpha
     * @param bool           $compressed
     *
     * @return string
     */
    private function compileSlashAlpha($alpha, $compressed)
    {
        if ($alpha !== null && ColorSpaces::fuzzyEquals($alpha, 1)) {
            return '';
        }

        return ($compressed ? '/' : ' / ') . $this->compileColorChannel($alpha);
    }

    /**
     * A color written with the `color()` function
     *
     * @param array<mixed> $color
     * @param bool         $compressed
     *
     * @return string
     */
    private function compileColorFunction(array $color, $compressed)
    {
        return 'color(' . ($color['space'] ?? 'rgb') . ' ' . $this->compileColorChannel($color[1]) . ' '
            . $this->compileColorChannel($color[2]) . ' ' . $this->compileColorChannel($color[3])
            . $this->compileSlashAlpha(\array_key_exists(4, $color) ? $color[4] : 1, $compressed) . ')';
    }

    /**
     * A color of the RGB, HSL or HWB space without missing channel, as CSS
     *
     * @param array<mixed> $color
     * @param bool         $inspect
     * @param bool         $compressed
     *
     * @return string
     */
    private function compileLegacyColor(array $color, $inspect, $compressed)
    {
        $space = $color['space'] ?? 'rgb';
        $alpha = \array_key_exists(4, $color) ? $color[4] : 1;
        $opaque = ColorSpaces::fuzzyEquals($alpha, 1);

        // Out-of-gamut colors can only be represented accurately as HSL, because
        // only HSL isn't clamped at parse time (except negative saturation, which
        // isn't necessary anyway).
        if (! $inspect && ! ColorSpaces::isInGamut($color)) {
            return $this->compileHslColor($color, $compressed);
        }

        // In compressed mode, the colors are written in the shortest representation possible.
        if ($compressed) {
            $rgb = ColorSpaces::toSpace($color, 'rgb');

            if ($opaque && ($hex = $this->compileHexOrNamedColor($rgb, true)) !== null) {
                return $hex;
            }

            $rgbString = $this->compileRgbColor($rgb, true);
            $hslString = $this->compileHslColor($rgb, true);

            // Two characters are added for HSL for the %s on saturation and lightness.
            return \strlen($rgbString) <= \strlen($hslString) + 2 ? $rgbString : $hslString;
        }

        if ($space === 'hsl') {
            return $this->compileHslColor($color, false);
        }

        if ($inspect && $space === 'hwb') {
            $hwb = $color;

            return 'hwb(' . $this->compileColorChannel($hwb[1]) . ' ' . $this->compileColorChannel($hwb[2], '%', true)
                . ' ' . $this->compileColorChannel($hwb[3], '%', true)
                . ($opaque ? '' : ' / ' . $this->compileColorChannel($alpha)) . ')';
        }

        if (isset($color['format']) && $color['format'] === 'rgb') {
            return $this->compileRgbColor($color, false);
        }

        if ($opaque) {
            $rgb = ColorSpaces::toSpace($color, 'rgb');

            if (($hex = $this->compileHexOrNamedColor($rgb, false)) !== null) {
                return $hex;
            }
        }

        // An HWB color which can't be represented as a hex color is written as
        // HSL rather than RGB, since that more clearly captures the author's intent.
        return $space === 'hwb' ? $this->compileHslColor($color, false) : $this->compileRgbColor($color, false);
    }

    /**
     * The name or the hexadecimal notation of an opaque RGB color, when its
     * channels are integers
     *
     * @param array<mixed> $rgb
     * @param bool         $compressed
     *
     * @return string|null
     */
    private function compileHexOrNamedColor(array $rgb, $compressed)
    {
        $channels = [];

        for ($i = 1; $i <= 3; $i++) {
            $channel = $rgb[$i];

            if (
                ! is_finite($channel) || ! ColorSpaces::fuzzyEquals($channel, round($channel))
                || ! ColorSpaces::fuzzyGreaterThanOrEquals($channel, 0) || ! ColorSpaces::fuzzyLessThan($channel, 256)
            ) {
                return null;
            }

            $channels[] = (int) round($channel);
        }

        list($red, $green, $blue) = $channels;
        $name = Colors::RGBaToColorName($red, $green, $blue);

        if (! $compressed) {
            return $name !== null ? $name : sprintf('#%02x%02x%02x', $red, $green, $blue);
        }

        $shortHex = ($red & 0xF) === $red >> 4 && ($green & 0xF) === $green >> 4 && ($blue & 0xF) === $blue >> 4;

        if ($name !== null && \strlen($name) <= ($shortHex ? 4 : 7)) {
            return $name;
        }

        return $shortHex
            ? sprintf('#%x%x%x', $red & 0xF, $green & 0xF, $blue & 0xF)
            : sprintf('#%02x%02x%02x', $red, $green, $blue);
    }

    /**
     * @param array<mixed> $color
     * @param bool         $compressed
     *
     * @return string
     */
    private function compileRgbColor(array $color, $compressed)
    {
        $alpha = \array_key_exists(4, $color) ? $color[4] : 1;
        $opaque = ColorSpaces::fuzzyEquals($alpha, 1);
        $rgb = ColorSpaces::toSpace($color, 'rgb');
        $comma = $compressed ? ',' : ', ';
        $integers = [];

        for ($i = 1; $i <= 3; $i++) {
            $channel = $rgb[$i];

            // an integer, and not a number close to one
            if (! is_finite($channel) || round($channel) != $channel) {
                $integers = null;
                break;
            }

            $integers[] = (new Number(round($channel), ''))->output($this);
        }

        if ($integers !== null) {
            $channels = implode($comma, $integers);
        } else {
            $channels = $this->compileColorChannel($rgb[1] * 100 / 255, '%') . $comma
                . $this->compileColorChannel($rgb[2] * 100 / 255, '%') . $comma
                . $this->compileColorChannel($rgb[3] * 100 / 255, '%');
        }

        return ($opaque ? 'rgb(' : 'rgba(') . $channels
            . ($opaque ? '' : $comma . $this->compileColorChannel($alpha)) . ')';
    }

    /**
     * @param array<mixed> $color
     * @param bool         $compressed
     *
     * @return string
     */
    private function compileHslColor(array $color, $compressed)
    {
        $alpha = \array_key_exists(4, $color) ? $color[4] : 1;
        $opaque = ColorSpaces::fuzzyEquals($alpha, 1);
        $hsl = ColorSpaces::toSpace($color, 'hsl');
        $comma = $compressed ? ',' : ', ';

        return ($opaque ? 'hsl(' : 'hsla(') . $this->compileColorChannel($hsl[1] ?? 0) . $comma
            . $this->compileColorChannel($hsl[2] ?? 0, '%') . $comma . $this->compileColorChannel($hsl[3] ?? 0, '%')
            . ($opaque ? '' : $comma . $this->compileColorChannel($alpha)) . ')';
    }

    /**
     * A list as CSS
     *
     * @param array<mixed> $value
     * @param bool         $quote
     *
     * @return string
     */
    private function compileListValue(array $value, $quote)
    {
        $value = $this->extractInterpolation($value);

        if ($value[0] !== Type::T_LIST) {
            return $this->compileValue($value, $quote);
        }

        list(, $delim, $items) = $value;
        $pre = $post = '';

        if (! empty($value['enclosing'])) {
            switch ($value['enclosing']) {
                case 'parent':
                    //$pre = '(';
                    //$post = ')';
                    break;
                case 'forced_parent':
                    $pre = '(';
                    $post = ')';
                    break;
                case 'bracket':
                case 'forced_bracket':
                    $pre = '[';
                    $post = ']';
                    break;
            }
        }

        $separator = $delim === '/' ? ' /' : $delim;

        $prefix_value = '';

        if ($delim !== ' ') {
            $prefix_value = ' ';
        }

        $filtered = [];

        $same_string_quote = null;
        foreach ($items as $item) {
            $isNum = $item instanceof Number;

            if ($same_string_quote === null) {
                $same_string_quote = false;
                if (! $isNum && $item[0] === Type::T_STRING) {
                    $same_string_quote = $item[1];
                    foreach ($items as $ii) {
                        if ($ii instanceof Number || $ii[0] !== Type::T_STRING) {
                            $same_string_quote = false;
                            break;
                        }
                    }
                }
            }
            if (! $isNum && $item[0] === Type::T_NULL) {
                continue;
            }
            if ($same_string_quote === '"' && ! $isNum && $item[0] === Type::T_STRING && $item[1]) {
                $item[1] = $same_string_quote;
            }

            $compiled = $this->compileReducedValue($item, $quote);

            if ($prefix_value && \strlen($compiled)) {
                $compiled = $prefix_value . $compiled;
            }

            $filtered[] = $compiled;
        }

        return $pre . substr(implode($separator, $filtered), \strlen($prefix_value)) . $post;
    }

    /**
     * An interpolation as CSS
     *
     * @param array<mixed> $value
     * @param bool         $quote
     *
     * @return string
     */
    private function compileInterpolation(array $value, $quote)
    {
        if ($this->inSupportsDeclaration) {
            // an interpolation is evaluated as anywhere else
            $this->inSupportsDeclaration = false;

            try {
                return $this->compileValue($value, $quote);
            } finally {
                $this->inSupportsDeclaration = true;
            }
        }

        // strip quotes if it's a string
        $reduced = $this->reduce($value[1]);

        if ($reduced instanceof Number) {
            $this->assertValidCssValue($reduced);

            return $this->compileReducedValue($reduced, $quote);
        }

        switch ($reduced[0]) {
            case Type::T_LIST:
                $reduced = $this->extractInterpolation($reduced);

                if ($reduced[0] !== Type::T_LIST) {
                    break;
                }

                list(, $delim, $items) = $reduced;

                if ($delim === '/') {
                    $delim = ' / ';
                } elseif ($delim !== ' ') {
                    $delim .= ' ';
                }

                $filtered = [];

                foreach ($items as $item) {
                    if ($item instanceof Number) {
                        $filtered[] = $item->output($this);
                        continue;
                    }

                    if ($item[0] === Type::T_NULL) {
                        continue;
                    }

                    if ($item[0] === Type::T_STRING) {
                        $filtered[] = $this->compileStringContent($item, false);
                    } elseif ($item[0] === Type::T_KEYWORD) {
                        $filtered[] = $item[1];
                    } else {
                        // the strings of the nested lists are written without quotes too
                        $filtered[] = $this->compileValue($this->withoutQuotes($item), false);
                    }
                }

                $text = implode("$delim", $filtered);

                if (isset($reduced['enclosing']) && $reduced['enclosing'] === 'bracket') {
                    $text = '[' . $text . ']';
                }

                if (strpos($text, "\n") !== false) {
                    // the strings are written as unquoted ones are: their line breaks are spaces
                    $text = (string) preg_replace('/\n *+/', ' ', $text);
                }

                $reduced = [Type::T_KEYWORD, $text];
                break;

            case Type::T_STRING:
                $reduced = [Type::T_STRING, '', [$this->compileStringContent($reduced)]];
                break;

            case Type::T_NULL:
                $reduced = [Type::T_KEYWORD, ''];
        }

        return $this->compileReducedValue($reduced, $quote);
    }


    /**
     * Gets the text of a Sass string
     *
     * Calling this method on anything else than a SassString is unsupported. Use {@see assertString} first
     * to ensure that the value is indeed a string.
     *
     * @param array<mixed> $value
     *
     * @return string
     */
    public function getStringText(array $value)
    {
        if ($value[0] !== Type::T_STRING) {
            throw new \InvalidArgumentException('The argument is not a sass string. Did you forgot to use "assertString"?');
        }

        return $this->compileStringContent($value);
    }


    /**
     * Runs the iterations of a loop subtracting a number from another one for
     * as long as it is not smaller, while counting: a `while` loop with the
     * condition `$remainder >= $divisor` and the statements
     *
     *     $remainder: $remainder - $divisor;
     *     $quotient: $quotient + 1;
     *
     * This is how the division functions written before `math.div()` find each
     * digit, and the integer part of the quotient: a thousand iterations to
     * divide `1000px` by `1px`. The numbers are computed here with the same
     * operations in the same order, then assigned once: the result is the same
     * one, without evaluating each statement of each iteration.
     *
     * The loop is left as it would be after these iterations: its condition is
     * evaluated again by the caller, which also takes care of anything unusual
     * (numbers with other units, a subtraction which changes nothing...).
     *
     * @internal
     *
     * @param WhileBlock $while
     *
     * @return void
     */
    public function runSubtractionLoop(WhileBlock $while)
    {
        $plan = $while->subtractionLoop;

        if ($plan === null) {
            $plan = $while->subtractionLoop = $this->findSubtractionLoop($while);
        }

        if ($plan === false) {
            return;
        }

        list($minuendName, $subtrahendName, $counterName, $step, $statements) = $plan;

        /** @var Environment $curEnv */
        $curEnv = $this->storeEnv ?? $this->env;
        $store = $curEnv->store;
        $minuend = $store[$minuendName] ?? $this->get($minuendName, false);
        $subtrahend = $store[$subtrahendName] ?? $this->get($subtrahendName, false);
        $counter = $store[$counterName] ?? $this->get($counterName, false);

        if (
            ! $minuend instanceof Number || ! $subtrahend instanceof Number || ! $counter instanceof Number
            || $minuend->getNumeratorUnits() !== $subtrahend->getNumeratorUnits()
            || $minuend->getDenominatorUnits() !== $subtrahend->getDenominatorUnits()
            || $counter->getNumeratorUnits() !== [] || $counter->getDenominatorUnits() !== []
        ) {
            return;
        }

        $x = $minuend->getDimension();
        $y = $subtrahend->getDimension();
        $count = $counter->getDimension();
        $increment = $step->getDimension();
        $iterations = 0;

        // the operations of Number::greaterThanOrEqual(), Number::minus() and Number::plus()
        while ($x >= $y) {
            $difference = $x - $y;

            if ($difference === $x) {
                // nothing changes anymore
                break;
            }

            $x = $difference;
            $count = $count + $increment;
            $iterations++;
        }

        if ($iterations === 0) {
            return;
        }

        $minNum = $minuend->getNumeratorUnits();
        $minDen = $minuend->getDenominatorUnits();

        foreach ($statements as list($statement, $isCounter)) {
            $this->sourceIndex  = isset($statement[Parser::SOURCE_INDEX]) ? $statement[Parser::SOURCE_INDEX] : null;
            $this->sourceLine   = $statement[Parser::SOURCE_LINE];
            $this->sourceColumn = isset($statement[Parser::SOURCE_COLUMN]) ? $statement[Parser::SOURCE_COLUMN] : -1;

            $normName = $isCounter ? $counterName : $minuendName;
            $newVal = $isCounter ? new Number($count, [], []) : new Number($x, $minNum, $minDen);

            if (\array_key_exists($normName, $curEnv->store)) {
                $curEnv->store[$normName] = $newVal;
                $curEnv->storeUnreduced[$normName] = $statement[2];
            } else {
                $this->assignLocalVariable($normName, $newVal, $statement[2]);
            }
        }
    }

    /**
     * Whether a loop is the one of {@see runSubtractionLoop}
     *
     * @param WhileBlock $while
     *
     * @return array{string, string, string, Number, list<array{mixed, bool}>}|false
     */
    private function findSubtractionLoop(WhileBlock $while)
    {
        $cond = $while->cond;

        if (
            $while->selfParent !== null || \count($while->children) !== 2
            || ! \is_array($cond) || $cond[0] !== Type::T_EXPRESSION || $cond[1] !== '>='
            || ! \is_array($cond[2]) || $cond[2][0] !== Type::T_VARIABLE
            || ! \is_array($cond[3]) || $cond[3][0] !== Type::T_VARIABLE
        ) {
            return false;
        }

        $minuendName = $cond[2][1];
        $subtrahendName = $cond[3][1];

        if (! \is_string($minuendName) || ! \is_string($subtrahendName)) {
            return false;
        }

        $counterName = null;
        $step = null;
        $statements = [];
        $hasSubtraction = false;

        foreach ($while->children as $statement) {
            if (
                $statement[0] !== Type::T_ASSIGN || ! empty($statement[3]) || isset($statement['valueSpan'])
                || ! isset($statement[Parser::SOURCE_LINE])
                || ! \is_array($statement[1]) || $statement[1][0] !== Type::T_VARIABLE
                || ! \is_array($statement[2]) || $statement[2][0] !== Type::T_EXPRESSION
                || ! \is_array($statement[2][2]) || $statement[2][2][0] !== Type::T_VARIABLE
                || $statement[2][2][1] !== $statement[1][1]
            ) {
                return false;
            }

            $value = $statement[2];

            if (
                ! $hasSubtraction && $statement[1][1] === $minuendName && $value[1] === '-'
                && \is_array($value[3]) && $value[3][0] === Type::T_VARIABLE && $value[3][1] === $subtrahendName
            ) {
                $hasSubtraction = true;
                $statements[] = [$statement, false];
            } elseif (
                $counterName === null && \is_string($statement[1][1])
                && $value[1] === '+' && $value[3] instanceof Number
                && $value[3]->getNumeratorUnits() === [] && $value[3]->getDenominatorUnits() === []
                && $value[3]->getSlash() === null
            ) {
                $counterName = $statement[1][1];
                $step = $value[3];
                $statements[] = [$statement, true];
            } else {
                return false;
            }
        }

        if (! $hasSubtraction || $counterName === null || $step === null) {
            return false;
        }

        // three different variables, none of them the one of a module
        $names = [];

        foreach ([$minuendName, $subtrahendName, $counterName] as $name) {
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/D', $name)) {
                return false;
            }

            $names[$this->normalizeName($name)] = true;
        }

        if (\count($names) !== 3) {
            return false;
        }

        return [
            $this->normalizeName($minuendName),
            $this->normalizeName($subtrahendName),
            $this->normalizeName($counterName),
            $step,
            $statements,
        ];
    }


    /**
     * Get variable
     *
     * @internal
     *
     * @param string                                $name
     * @param bool                                  $shouldThrow
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     * @param bool                                  $unreduced
     *
     * @return mixed|null
     */
    public function get($name, $shouldThrow = true, ?Environment $env = null, $unreduced = false)
    {
        // Variable names repeat heavily (hundreds of lookups per name in a large
        // stylesheet) while the distinct set is tiny. Decode the raw name once
        // (module-variable flag, normalized form, namespace flag) and memoize it
        // so each lookup avoids the repeated strpos()/str_replace()/char checks.
        static $nameCache = [];
        if (isset($nameCache[$name])) {
            list($isModuleVariable, $normalizedName, $hasNamespace) = $nameCache[$name];
        } else {
            $firstChar = isset($name[0]) ? $name[0] : '';
            $hasNamespace = $firstChar === '^' || $firstChar === '@' || $firstChar === '%';
            // Namespaced module variable, e.g. `math.$pi` (parsed as `math.pi`).
            $isModuleVariable = !$hasNamespace && \is_string($name) && strpos($name, '.') !== false;
            $normalizedName = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name;
            $nameCache[$name] = [$isModuleVariable, $normalizedName, $hasNamespace];
        }

        if ($isModuleVariable) {
            return $this->getModuleVariable($name, $shouldThrow);
        }

        if ($env === null) {
            /** @var Environment $env */
            $env = $this->storeEnv ?? $this->env;
        }

        $maxDepth = 10000;

        for (;;) {
            if ($maxDepth-- <= 0) {
                break;
            }

            if (\array_key_exists($normalizedName, $env->store)) {
                if ($unreduced && isset($env->storeUnreduced[$normalizedName])) {
                    return $env->storeUnreduced[$normalizedName];
                }

                return $env->store[$normalizedName];
            }

            // The mixins and functions of another module than their caller see
            // nothing of its scopes, not even its mixins and functions.
            if (isset($env->marker) && (! $hasNamespace || isset($env->isolated))) {
                $env = ! empty($env->declarationScopeParent) ? $env->declarationScopeParent : $this->rootEnv;
                continue;
            }

            if (isset($env->parentStore)) {
                $env = $env->parentStore;
            } elseif (isset($env->parent)) {
                $env = $env->parent;
            } else {
                break;
            }
        }

        // Members of the modules loaded without namespace (`@use "..." as *`).
        if ($this->usesModules) {
            $member = $this->getGlobalModuleMember($normalizedName);

            if ($member !== null) {
                return $member;
            }
        }

        if ($shouldThrow) {
            throw $this->error('Undefined variable.');
        }

        // found nothing
        return null;
    }


    /**
     * Replaces variables.
     *
     * @param array<string, mixed> $variables
     */
    public function replaceVariables(array $variables): void
    {
        self::validateVariables($variables);
        $this->registeredVars = $variables;
    }

    /**
     * Adds or updates variables.
     *
     * @param array<string, mixed> $variables
     */
    public function addVariables(array $variables): void
    {
        self::validateVariables($variables);
        $this->registeredVars = array_replace($this->registeredVars, $variables);
    }

    /**
     * @param array<string, mixed> $variables
     * @phpstan-assert array<string, array<mixed>|Number> $variables
     */
    private static function validateVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            if (!self::isSassValue($value)) {
                throw new \InvalidArgumentException(sprintf(
                    'Variable "%s" must be a Sass value. Use ValueConverter::parseValue() or ValueConverter::fromPhp().',
                    $name
                ));
            }
        }
    }

    /** @phpstan-assert-if-true array<mixed>|Number $value */
    private static function isSassValue(mixed $value): bool
    {
        return $value instanceof Number || (\is_array($value) && \is_string($value[0] ?? null));
    }

    /**
     * Unset variable
     *
     * @api
     *
     * @param string $name
     *
     * @return void
     */
    public function unsetVariable($name)
    {
        unset($this->registeredVars[$name]);
    }

    /**
     * Returns list of variables
     *
     * @api
     *
     * @return array<string, array<mixed>|Number>
     */
    public function getVariables()
    {
        return $this->registeredVars;
    }

    /**
     * Add import path
     *
     * @api
     *
     * @param string|callable $path
     *
     * @return void
     */
    public function addImportPath($path)
    {
        if (! \in_array($path, $this->importPaths)) {
            $this->importPaths[] = $path;
        }
    }

    /**
     * Set import paths
     *
     * @api
     *
     * @param string|array<string|callable> $path
     *
     * @return void
     */
    public function setImportPaths($path)
    {
        $paths = (array) $path;
        $actualImportPaths = array_filter($paths, function ($path) {
            return $path !== '';
        });

        $this->legacyCwdImportPath = \count($actualImportPaths) !== \count($paths);

        if ($this->legacyCwdImportPath) {
            @trigger_error('Passing an empty string in the import paths to refer to the current working directory is deprecated. If that\'s the intended behavior, the value of "getcwd()" should be used directly instead. If this was used for resolving relative imports of the input alongside "chdir" with the source directory, the path of the input file should be passed to "compileString()" instead.', E_USER_DEPRECATED);
        }

        $this->importPaths = $actualImportPaths;
    }

    /**
     * Sets the output style.
     *
     * @api
     *
     * @param string $style One of the OutputStyle constants
     *
     * @return void
     *
     * @phpstan-param OutputStyle::* $style
     */
    public function setOutputStyle($style)
    {
        switch ($style) {
            case OutputStyle::EXPANDED:
                $this->configuredFormatter = Expanded::class;
                break;

            case OutputStyle::COMPRESSED:
                $this->configuredFormatter = Compressed::class;
                break;

            default:
                throw new \InvalidArgumentException(sprintf('Invalid output style "%s".', $style));
        }
    }

    /**
     * Configures the handling of non-ASCII outputs.
     *
     * If $charset is `true`, this will include a `@charset` declaration or a
     * UTF-8 [byte-order mark][] if the stylesheet contains any non-ASCII
     * characters. Otherwise, it will never include a `@charset` declaration or a
     * byte-order mark.
     *
     * [byte-order mark]: https://en.wikipedia.org/wiki/Byte_order_mark#UTF-8
     *
     * @param bool $charset
     *
     * @return void
     */
    public function setCharset($charset)
    {
        $this->charset = $charset;
    }

    /**
     * Enable/disable source maps
     *
     * @api
     *
     * @param int $sourceMap
     *
     * @return void
     *
     * @phpstan-param self::SOURCE_MAP_* $sourceMap
     */
    public function setSourceMap($sourceMap)
    {
        $this->sourceMap = $sourceMap;
    }

    /**
     * Set source map options
     *
     * @api
     *
     * @param array $sourceMapOptions
     *
     * @phpstan-param  array{sourceRoot?: string, sourceMapFilename?: string|null, sourceMapURL?: string|null, sourceMapWriteTo?: string|null, outputSourceFiles?: bool, sourceMapRootpath?: string, sourceMapBasepath?: string} $sourceMapOptions
     *
     * @return void
     */
    public function setSourceMapOptions($sourceMapOptions)
    {
        $this->sourceMapOptions = $sourceMapOptions;
    }

    /**
     * Register a PHP callback that receives one array of Sass arguments.
     *
     * @api
     *
     * @param string[] $argumentDeclaration
     */
    public function registerFunction(string $name, callable $callback, array $argumentDeclaration): void
    {
        if (self::isNativeFunction($name)) {
            throw new \InvalidArgumentException(sprintf('Cannot override the built-in Sass function "%s".', $name));
        }

        $function = \Closure::fromCallable($callback);
        if ((new \ReflectionFunction($function))->getNumberOfRequiredParameters() > 1) {
            throw new \InvalidArgumentException('Custom functions receive a single array of Sass arguments.');
        }

        $this->userFunctions[$this->normalizeName($name)] = [$function, $argumentDeclaration];
        $this->resetFunctionMemoization();
    }


    /**
     * Unregister function
     *
     * @api
     *
     * @param string $name
     *
     * @return void
     */
    public function unregisterFunction($name)
    {
        unset($this->userFunctions[$this->normalizeName($name)]);
        $this->resetFunctionMemoization();
    }


    /**
     * Detects whether the import is a CSS import.
     *
     * @param string $url
     *
     * @return bool
     */
    public static function isCssImport($url)
    {
        return 1 === preg_match('~\.css$|^https?://|^//~', $url);
    }

    /**
     * Return the file path for an import url if it exists
     *
     * @internal
     *
     * @param string      $url
     * @param string|null $currentDir
     *
     * @return string|null
     */
    public function findImport($url, $currentDir = null)
    {
        return $this->findImportSource($url, $currentDir)?->path;
    }

    private function findImportSource(string $url, ?string $currentDir): ?SourceFile
    {
        return self::isCssImport($url) ? null : $this->findStylesheet($url, $currentDir, true);
    }

    private function importerFile(string $path): SourceFile
    {
        try {
            $file = $this->resolver->resolve($path);
        } catch (InvalidStylesheetPathException $e) {
            throw $this->error('%s', $e->getMessage());
        }

        return $file
            ?? throw $this->error('Could not read the stylesheet "%s".', $this->getPrettyPath($path));
    }

    private function findStylesheet(string $url, ?string $currentDir, bool $import): SourceFile
    {
        if ($currentDir === null && !$this->resolver->nativePaths && str_starts_with($url, '/')) {
            $currentDir = '/';
        }

        if ($currentDir !== null) {
            $relative = $this->resolveImportPath($url, $currentDir, $import);
            if ($relative !== null) {
                return $relative;
            }
        }

        foreach ($this->importPaths as $dir) {
            if (\is_string($dir)) {
                $file = $this->resolveImportPath($url, $dir, $import);
                if ($file !== null) {
                    return $file;
                }
            } elseif (\is_callable($dir)) {
                $path = $dir($url);
                if ($path !== null) {
                    return $this->importerFile($path);
                }
            }
        }

        $workingDirectory = $import && $this->resolver->nativePaths && $this->legacyCwdImportPath ? getcwd() : false;
        if ($workingDirectory !== false) {
            $path = $this->resolveImportPath($url, $workingDirectory, true);

            if ($path !== null) {
                @trigger_error('Resolving imports relatively to the current working directory is deprecated. If that\'s the intended behavior, the value of "getcwd()" should be added as an import path explicitly instead. If this was used for resolving relative imports of the input alongside "chdir" with the source directory, the path of the input file should be passed to "compileString()" instead.', E_USER_DEPRECATED);

                return $path;
            }
        }

        throw $this->error("Can't find stylesheet to import.");
    }


    /**
     * Build an error (exception) for a line of the stylesheet being compiled
     *
     * @internal
     *
     * @param int    $line
     * @param string $msg
     *
     * @return CompilerException
     */
    public function errorAtLine($line, $msg)
    {
        $this->sourceLine = $line;

        return $this->error($msg);
    }

    /**
     * Build an error (exception)
     *
     * @internal
     *
     * @param string                     $msg Message with optional sprintf()-style vararg parameters
     * @param bool|float|int|string|null ...$args
     *
     * @return CompilerException
     */
    public function error($msg, ...$args)
    {
        if ($args) {
            $msg = sprintf($msg, ...$args);
        }

        $msg = $this->addLocationToMessage($msg);

        return new CompilerException($msg);
    }


    /**
     * Maximum length of the serialized arguments of a memoized function call.
     */
    private const FUNCTION_MEMO_MAX_KEY_LENGTH = 4096;

    /**
     * Maximum number of memoized results per function.
     */
    private const FUNCTION_MEMO_MAX_ENTRIES = 4096;

    /**
     * Number of distinct calls after which the memoization of a function is
     * dropped when none of them was ever repeated.
     */
    private const FUNCTION_MEMO_PROBATION = 256;

    /**
     * Built-in functions (by normalized name) whose result depends on nothing
     * but their arguments and which have no side effect.
     *
     * Functions inspecting the state of the compilation (`variable-exists()`,
     * `function-exists()`, the selector functions...), creating function
     * references (`get-function()`, `call()`) or returning a different value on
     * each call (`random()`, `unique-id()`) must not be listed here.
     */
    private const PURE_NATIVE_FUNCTIONS = [
        'if' => true, 'index' => true, 'rgb' => true, 'rgba' => true, 'adjust_color' => true,
        'change_color' => true, 'scale_color' => true, 'ie_hex_str' => true, 'red' => true, 'green' => true,
        'blue' => true, 'alpha' => true, 'opacity' => true, 'mix' => true, 'hsl' => true, 'hsla' => true,
        'hue' => true, 'saturation' => true, 'lightness' => true, 'hwb' => true, 'whiteness' => true,
        'blackness' => true, 'adjust_hue' => true, 'lighten' => true, 'darken' => true, 'saturate' => true,
        'desaturate' => true, 'grayscale' => true, 'complement' => true, 'invert' => true, 'opacify' => true,
        'fade_in' => true, 'transparentize' => true, 'fade_out' => true, 'unquote' => true, 'quote' => true,
        'percentage' => true, 'round' => true, 'floor' => true, 'ceil' => true, 'abs' => true, 'min' => true,
        'max' => true, 'length' => true, 'list_separator' => true, 'nth' => true, 'set_nth' => true,
        'map_get' => true, 'map_keys' => true, 'map_values' => true, 'map_remove' => true,
        'map_has_key' => true, 'map_merge' => true, 'is_bracketed' => true, 'join' => true, 'append' => true,
        'zip' => true, 'type_of' => true, 'unit' => true, 'unitless' => true, 'comparable' => true,
        'str_index' => true, 'str_insert' => true, 'str_length' => true, 'str_slice' => true,
        'to_lower_case' => true, 'to_upper_case' => true, 'inspect' => true,
    ];


    /**
     * Normalize native function name
     *
     * @internal
     *
     * @param string $name
     *
     * @return string
     */
    public static function normalizeNativeFunctionName($name)
    {
        $name = str_replace("-", "_", $name);
        $libName = 'lib' . preg_replace_callback(
            '/_(.)/',
            function ($m) {
                return ucfirst($m[1]);
            },
            ucfirst($name)
        );
        return $libName;
    }

    /**
     * Check if a function is a native built-in scss function, for css parsing
     *
     * @internal
     *
     * @param string $name
     *
     * @return bool
     */
    public static function isNativeFunction($name)
    {
        return self::nativeFunctionMethod($name) !== null;
    }

    /** @return array{string|null, string}|null */
    private static function nativeFunctionMethod(string $name): ?array
    {
        // These functions also accept the case-insensitive CSS spelling.
        $lower = strtolower($name);
        if (\in_array($lower, ['min', 'max', 'rgb', 'rgba', 'hsl', 'hsla'], true)) {
            $name = $lower;
        } elseif ($name !== $lower || str_starts_with($name, '-') || str_starts_with($name, '_')) {
            return null;
        }

        return self::builtinMethod(self::normalizeNativeFunctionName($name));
    }


    /**
     * Assert value is a string
     *
     * This method deals with internal implementation details of the value
     * representation where unquoted strings can sometimes be stored under
     * other types.
     * The returned value is always using the T_STRING type.
     *
     * @api
     *
     * @param array<mixed>|Number $value
     * @param string|null         $varName
     *
     * @return array
     *
     * @phpstan-return SassString
     *
     * @throws SassScriptException
     */
    public function assertString($value, $varName = null)
    {
        // case of url(...) parsed a a function
        if ($value[0] === Type::T_FUNCTION) {
            $value = $this->coerceString($value);
        }

        if (
            ! \in_array($value[0], [Type::T_STRING, Type::T_KEYWORD])
            // the name of a color is a color
            || ($value[0] === Type::T_KEYWORD && $this->coerceColor($value) !== null)
        ) {
            $value = $this->valueToText($value);
            throw SassScriptException::forArgument("$value is not a string.", $varName);
        }

        return $this->coerceString($value);
    }

    /**
     * Assert value is a map
     *
     * @api
     *
     * @param array<mixed>|Number $value
     * @param string|null         $varName
     *
     * @return array
     *
     * @phpstan-return SassMap
     *
     * @throws SassScriptException
     */
    public function assertMap($value, $varName = null)
    {
        $map = $this->tryMap($value);

        if ($map === null) {
            $value = $this->valueToText($value);

            throw SassScriptException::forArgument("$value is not a map.", $varName);
        }

        return $map;
    }

    /**
     * Assert value is a list
     *
     * @api
     *
     * @param array<mixed>|Number $value
     *
     * @return array
     *
     * @phpstan-return SassList
     *
     * @throws \Exception
     */
    public function assertList($value)
    {
        if ($value[0] !== Type::T_LIST) {
            throw $this->error('expecting list, %s received', $value[0]);
        }
        assert(\is_array($value));

        /** @var SassList $value */
        return $value;
    }

    /**
     * Gets the keywords of an argument list.
     *
     * Keys in the returned array are normalized names (underscores are replaced with dashes)
     * without the leading `$`.
     * Calling this helper with anything that an argument list received for a rest argument
     * of the function argument declaration is not supported.
     *
     * @param array<mixed>|Number $value
     *
     * @return array<string, array<mixed>|Number>
     */
    public function getArgumentListKeywords($value)
    {
        if ($value[0] !== Type::T_LIST || !isset($value[3]) || !\is_array($value[3])) {
            throw new \InvalidArgumentException('The argument is not a sass argument list.');
        }

        return $value[3];
    }

    /**
     * Assert value is a color
     *
     * @api
     *
     * @param array<mixed>|Number $value
     * @param string|null         $varName
     *
     * @return array
     *
     * @phpstan-return SassColor
     *
     * @throws SassScriptException
     */
    public function assertColor($value, $varName = null)
    {
        if ($color = $this->coerceColor($value)) {
            return $color;
        }

        $value = $this->valueToText($value);

        throw SassScriptException::forArgument("$value is not a color.", $varName);
    }

    /**
     * Assert value is a number
     *
     * @api
     *
     * @param array<mixed>|Number $value
     * @param string|null         $varName
     *
     * @return Number
     *
     * @throws SassScriptException
     */
    public function assertNumber($value, $varName = null)
    {
        if (!$value instanceof Number) {
            $value = $this->valueToText($value);
            throw SassScriptException::forArgument("$value is not a number.", $varName);
        }

        return $value;
    }

    /**
     * Assert value is a integer
     *
     * @api
     *
     * @param array<mixed>|Number $value
     * @param string|null         $varName
     *
     * @return int
     *
     * @throws SassScriptException
     */
    public function assertInteger($value, $varName = null)
    {
        $number = $this->assertNumber($value, $varName);
        $value = $number->getDimension();
        if (round($value - \intval($value), Number::PRECISION) > 0) {
            throw SassScriptException::forArgument("$number is not an int.", $varName);
        }

        return intval($value);
    }
}
