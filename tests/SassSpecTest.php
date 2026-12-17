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
use Shyim\ScssPhp\Exception\SassException;
use Shyim\ScssPhp\Logger\StreamLogger;
use Shyim\ScssPhp\SassVersion;

/**
 * Sass Spec Test - extracts tests from https://github.com/sass/sass-spec
 *
 * @author Cerdic <cedric@yterium.com>
 */
class SassSpecTest extends TestCase
{
    private static $exclusionList;
    private static $warningExclusionList;

    private static $fileExclusionList = __DIR__ . '/specs/sass-spec-exclude.txt';
    private static $fileWarningExclusionList = __DIR__ . '/specs/sass-spec-exclude-warning.txt';
    private $dirToClean;

    protected function tearDown(): void
    {
        if (!$this->dirToClean) {
            return;
        }

        self::removeDirectory($this->dirToClean);
    }

    protected static function sassSpecDir()
    {
        return dirname(__DIR__) . '/vendor/sass/sass-spec/spec';
    }

    /**
     * List of excluded tests if not in TEST_SASS_SPEC mode
     *
     * @return string
     */
    protected function getExclusionList()
    {
        if (is_null(self::$exclusionList)) {
            if (!file_exists(self::$fileExclusionList)) {
                self::$exclusionList = [];
            } else {
                self::$exclusionList = file(self::$fileExclusionList);
                self::$exclusionList = array_map('trim', self::$exclusionList);
                self::$exclusionList = array_filter(self::$exclusionList);
            }
        }

        return self::$exclusionList;
    }

    /**
     * Remove order/total. prefix from testName
     * @param $testName
     */
    protected function canonicalTestName($testName)
    {
        $testName = preg_replace(",^\d+/\d+\.\s*,", "", $testName);
        return trim($testName);
    }

    /**
     * Check the presence of a test in an exclusion list
     * @param $testName
     * @param $exclusionList
     * @return bool
     */
    protected function matchExclusionList($testName, $exclusionList)
    {
        if (in_array($this->canonicalTestName($testName), $exclusionList)) {
            return true;
        }
        return false;
    }

    /**
     * List of tests excluding the assertion on warnings if not in TEST_SASS_SPEC mode
     *
     * @return array
     */
    protected function getWarningExclusionList()
    {
        if (is_null(self::$warningExclusionList)) {
            if (!file_exists(self::$fileWarningExclusionList)) {
                self::$warningExclusionList = [];
            } else {
                self::$warningExclusionList = file(self::$fileWarningExclusionList);
                self::$warningExclusionList = array_map('trim', self::$warningExclusionList);
                self::$warningExclusionList = array_filter(self::$warningExclusionList);
            }
        }

        return self::$warningExclusionList;
    }

    /**
     * Normalizes the line breaks of warnings, as the runner of sass-spec does
     *
     * @param string $warning
     *
     * @return string
     */
    public static function normalizeWarning($warning)
    {
        $warning = (string) preg_replace('/(\r?\n)+/', "\n", (string) $warning);

        // the paths of the input files are normalized too
        return rtrim((string) preg_replace('/[-_\/a-zA-Z0-9]+(input\.s[ca]ss)/', '$1', $warning));
    }

    /**
     * The message of an error of Dart Sass: what follows `Error: ` in the
     * expected output, up to the excerpt of the stylesheet. The warnings
     * written before the error are left out.
     *
     * @param string $error the expected error output of a spec
     *
     * @return string
     */
    public static function errorMessage($error)
    {
        $lines = explode("\n", (string) $error);

        foreach ($lines as $i => $line) {
            if (strncmp($line, 'Error: ', 7) === 0) {
                $lines = \array_slice($lines, $i);
                break;
            }
        }

        $message = [];

        foreach ($lines as $i => $line) {
            if ($i === 0) {
                $message[] = (string) preg_replace('/^Error: /', '', $line);
                continue;
            }

            if (preg_match('/^\s*(?:,|\d+ \||[\x{2577}\x{2502}])/u', $line) || preg_match('/^  \S.* \d+:\d+  /', $line)) {
                break;
            }

            $message[] = $line;
        }

        return rtrim(implode("\n", $message));
    }

    /**
     * Whether the options of a spec say that Dart Sass does not have to pass it
     *
     * @param string $options the content of options.yml
     *
     * @return bool
     */
    public static function isNotForDartSass($options)
    {
        return (bool) preg_match('/^:(?:ignore_for|todo):\s*(?:\n\s*-\s*\S+)*\n\s*-\s*(?:sass\/)?dart-sass(?:#\d+)?\s*$/m', (string) $options);
    }

    /**
     * RAZ the file that lists excluded tests
     *
     * @return array
     */
    protected static function resetExclusionList()
    {
        self::$exclusionList = [];
        self::$warningExclusionList = [];
        file_put_contents(self::$fileExclusionList, '');
        file_put_contents(self::$fileWarningExclusionList, '');

        return self::$exclusionList;
    }

    /**
     * Append a test name to the list of excluded tests
     *
     * @return array
     */
    protected function appendToExclusionList($testName)
    {
        self::$exclusionList[] = $this->canonicalTestName($testName);
        file_put_contents(self::$fileExclusionList, implode("\n", self::$exclusionList) . "\n");

        return self::$exclusionList;
    }

    /**
     * Append a test name to the list of excluded tests
     *
     * @return array
     */
    protected function appendToWarningExclusionList($testName)
    {
        self::$warningExclusionList[] = $this->canonicalTestName($testName);
        file_put_contents(self::$fileWarningExclusionList, implode("\n", self::$warningExclusionList) . "\n");

        return self::$warningExclusionList;
    }

    /**
     * Do some normalization on css output, for comparison purpose
     * @param string $css
     * @return string
     */
    protected function normalizeCssOutput($css)
    {
        // short colors are expanded for comparison purpose
        $css = preg_replace(",#([0-9a-f])([0-9a-f])([0-9a-f])\b,i", "#\\1\\1\\2\\2\\3\\3", $css);

        // As the runner of sass-spec does, the empty lines are not compared. The
        // expected output went through reformatOutput(): the output of the
        // compiler gets the same treatment.
        $css = preg_replace("/\n{2,}/", "\n", $css);

        return rtrim($css);
    }

    /**
     * Check if two CSS outputs are equivalent
     * ie equals (or differing only by quotes if $disallowQuoteDifference=false)
     * @param string $computed
     * @param string $spec
     * @param bool $disallowQuoteDifference
     * @return bool
     */
    protected function checkCssEqual(&$computed, $spec, $disallowQuoteDifference = false)
    {

        if ($computed === $spec) {
            return true;
        }

        if (!$disallowQuoteDifference) {
            if (strlen($computed) !== strlen($spec)) {
                return false;
            }

            $diffLeft = $diffRight = [];
            for ($i = 0; $i < strlen($computed); $i++) {
                if ($computed[$i] === $spec[$i]) {
                    continue;
                }
                if (!in_array($computed[$i], ["'", '"']) or !in_array($spec[$i], ["'", '"'])) {
                    return false;
                }
                if (
                    count($diffLeft)  and end($diffLeft) === $computed[$i]
                    and count($diffRight) and end($diffRight) === $spec[$i]
                ) {
                    array_pop($diffLeft);
                    array_pop($diffRight);
                } else {
                    $diffLeft[] = $computed[$i];
                    $diffRight[] = $spec[$i];
                }
            }

            if (!count($diffLeft) && !count($diffRight)) {
                $computed = $spec;
                return true;
            }
        }

        return false;
    }

    #[DataProvider('provideTests')]
    public function testTests($name, $input, $output)
    {
        // Increase the memory_limit to at least 256M to run these tests.
        // This code takes care of not lowering it.
        $memoryLimit = trim(ini_get('memory_limit'));
        if ($memoryLimit != -1) {
            $unit = strtolower(substr($memoryLimit, -1, 1));
            $memoryInBytes = (int) $memoryLimit;

            switch ($unit) {
                case 'g':
                    $memoryInBytes *= 1024;
                    // no break (cumulative multiplier)
                case 'm':
                    $memoryInBytes *= 1024;
                    // no break (cumulative multiplier)
                case 'k':
                    $memoryInBytes *= 1024;
            }

            if ($memoryInBytes < 256 * 1024 * 1024) {
                @ini_set('memory_limit', "256M");
            }
        }

        $compiler = new Compiler();
        $compiler->setSassVersion(SassVersion::V2);
        $compiler->setVerbose(true);

        list($options, $scss, $includes, $inputDir) = $input;
        list($css, $warning, $error, $alternativeCssOutputs, $alternativeWarnings) = $output;

        if (self::isNotForDartSass($options)) {
            $this->markTestSkipped('This spec is ignored or marked as todo for Dart Sass, the reference implementation.');
        }

        if (! getenv('TEST_SASS_SPEC') && $this->matchExclusionList($name, $this->getExclusionList())) {
            $this->markTestSkipped('Define TEST_SASS_SPEC=1 to enable all sass-spec compatibility tests');

            return;
        }

        // normalize css for comparison purpose
        $css = $this->normalizeCssOutput($css);

        // build a dir with files and set the ImportPaths
        $basedir = sys_get_temp_dir() . '/sass-spec/' . preg_replace(",^\d+/\d+\.\s*,", "", $name);
        $this->dirToClean = $basedir;

        foreach ($includes as $f => $c) {
            $f = $basedir . '/' . $f;

            if (! is_dir(dirname($f))) {
                mkdir(dirname($f), 0777, true);
            }

            file_put_contents($f, $c);
        }
        if ($inputDir) {
            $basedir .= '/' . $inputDir;
        }
        if (!is_dir($basedir)) {
            mkdir($basedir, 0777, true);
        }

        $inputPath = $basedir . '/input.scss';
        file_put_contents($inputPath, $scss);

        // SassSpec use @import "core_functions/.../..."
        $compiler->addImportPath($this->sassSpecDir());
        $compiler->addImportPath(self::createArchiveImporter(
            isset($input[4]) ? $input[4] : '',
            $inputDir,
            $includes,
            $this->dirToClean
        ));

        $fp_err_stream = fopen("php://memory", 'r+');
        $compiler->setLogger(new StreamLogger($fp_err_stream));

        if (! strlen($error)) {
            if (getenv('BUILD')) {
                try {
                    $actual = $compiler->compileString($scss, $inputPath)->getCss();
                } catch (\Exception $e) {
                    $this->appendToExclusionList($name);
                    fclose($fp_err_stream);
                    $this->assertNull(null);
                    return;
                } catch (\Throwable $e) {
                    $this->appendToExclusionList($name);
                    fclose($fp_err_stream);
                    $this->assertNull(null);
                    return;
                    //throwException($e);
                }
            } else {
                $actual = $compiler->compileString($scss, $inputPath)->getCss();
            }

            // normalize css for comparison purpose
            $actual = $this->normalizeCssOutput($actual);

            // Get the warnings/errors
            rewind($fp_err_stream);
            $output = stream_get_contents($fp_err_stream);
            fclose($fp_err_stream);

            $disallowQuoteDifference = getenv('DISALLOW_QUOTE_DIFFERENCE');

            // The output of LibSass (`output-libsass.css`) is not an alternative: the
            // expected output is the one of Dart Sass, the reference implementation.
            $this->checkCssEqual($actual, $css, $disallowQuoteDifference);

            // As the runner of sass-spec does, the line breaks are normalized: the
            // empty lines of the expected warnings are not reliable. The warnings of
            // LibSass (`warning-libsass`) are not an alternative.
            $output = self::normalizeWarning($output);
            $warning = self::normalizeWarning($warning);

            if (getenv('BUILD')) {
                if ($css !== $actual) {
                    $this->appendToExclusionList($name);
                } elseif (rtrim($output) !== rtrim($warning)) {
                    $this->appendToWarningExclusionList($name);
                }
                $this->assertNull(null);
            } else {
                $this->assertEquals($css, $actual, $name);

                if (
                    getenv('TEST_SASS_SPEC') ||
                    ! $this->matchExclusionList($name, $this->getWarningExclusionList())
                ) {
                    $this->assertEquals(rtrim($warning), rtrim($output));
                }
            }
        } else {
            if (getenv('BUILD')) {
                try {
                    $compiler->compileString($scss, $inputPath);
                    throw new \Exception('Expecting a SassException for error tests');
                } catch (SassException $e) {
                    if (strpos($e->getMessage(), self::errorMessage($error)) === false) {
                        // not the message of Dart Sass
                        $this->appendToExclusionList($name);
                    }
                } catch (\Exception $e) {
                    $this->appendToExclusionList($name);
                } catch (\Throwable $e) {
                    $this->appendToExclusionList($name);
                }
                $this->assertNull(null);
            } else {
                try {
                    $compiler->compileString($scss, $inputPath);
                    $this->fail('Expecting a SassException for error tests');
                } catch (SassException $e) {
                    // the message is the one of Dart Sass; where it is and its code frame are not compared
                    $this->assertStringContainsString(self::errorMessage($error), $e->getMessage());
                }
            }

            fclose($fp_err_stream);
        }
    }

    /**
     * Creates an importer for the stylesheets a test refers to with the path
     * they have in sass-spec, while the test runs in a temporary directory:
     * the files of its archive loaded with their full path
     * (`@use "path/of/the/archive/file"`), and the files next to the archive
     * loaded with a relative path (`@use "../file"`).
     *
     * @param string               $archive   path of the archive in sass-spec, without extension
     * @param string               $inputDir  directory of the input in the archive
     * @param array<string,string> $includes  the other files of the archive
     * @param string               $directory the directory the files of the archive were written in
     *
     * @return callable(string): (string|null)
     */
    public static function createArchiveImporter($archive, $inputDir, array $includes, $directory)
    {
        $specDir = self::sassSpecDir();

        return function ($url) use ($archive, $inputDir, $includes, $directory, $specDir) {
            if (preg_match('/^[a-z]+:/i', $url)) {
                return null;
            }

            $variants = function ($path) {
                $dir = dirname($path) === '.' ? '' : dirname($path) . '/';
                $name = basename($path);

                if (preg_match('/\.(scss|sass|css)$/', $name)) {
                    return [$dir . '_' . $name, $dir . $name];
                }

                return [
                    $dir . '_' . $name . '.scss', $dir . $name . '.scss', $dir . $name . '.css',
                    $dir . $name . '/_index.scss', $dir . $name . '/index.scss',
                ];
            };

            if ($archive !== '' && strpos($url, $archive . '/') === 0) {
                foreach ($variants(substr($url, strlen($archive) + 1)) as $candidate) {
                    if (isset($includes[$candidate])) {
                        return $directory . '/' . $candidate;
                    }
                }
            }

            $base = $specDir . '/' . $archive . ($inputDir ? '/' . $inputDir : '');

            foreach ($variants($url) as $candidate) {
                $path = $base . '/' . $candidate;
                // resolve the ".." segments, as the directories of the archive do not exist
                while (preg_match('#/[^/.][^/]*/\.\./#', $path)) {
                    $path = preg_replace('#/[^/.][^/]*/\.\./#', '/', $path, 1);
                }

                if (is_file($path)) {
                    return $path;
                }
            }

            return null;
        };
    }

    protected static function reformatOutput($css)
    {
        $css = str_replace("}\n\n", "}\n", $css);

        return $css;
    }

    private static function prepareWarning($warning, $baseTestName, $baseDir)
    {
        // Remove normalized absolute paths present in some warnings and errors
        // due to https://github.com/sass/libsass/issues/2861
        // Our own implementation always uses the expected relative path.
        $baseTestDir = dirname($baseTestName);
        $baseTestDir = preg_replace(
            '/(^|\/)libsass-[a-z]+-issues(\/|$)/',
            '$1libsass-issues$2',
            $baseTestDir
        );
        $warning = str_replace(
            rtrim("/sass/spec/$baseTestDir/$baseDir", '/') . '/',
            '',
            $warning
        );

        // Normalize paths in the output, as done by the official runner
        return preg_replace('/[-_\/a-zA-Z0-9]+(input\.s[ca]ss)/', '$1', $warning);
    }

    /**
     * @return array
     */
    public static function provideTests()
    {
        $dir    = self::sassSpecDir();
        $specs  = [];
        $subdir = '';

        if (getenv('BUILD')) {
            self::resetExclusionList();
        }

        for ($depth = 0; $depth < 7; $depth++) {
            $specs = array_merge($specs, glob($dir . $subdir . '/*.hrx'));
            $subdir .= '/*';
        }

        $tests = [];
        $skippedTests = [];

        foreach ($specs as $fileName) {
            $spec         = file_get_contents($fileName);
            $fileDir      = dirname($fileName);
            $fileName     = substr($fileName, strlen($dir) + 1);
            $baseTestName = substr($fileName, 0, -4);
            $subTests     = explode(
                '================================================================================',
                $spec
            );

            $generalOptions = '';

            if (file_exists($f = $fileDir . '/options.yml') || file_exists($f = dirname($fileDir) . '/options.yml')) {
                $generalOptions = file_get_contents($f);
            }
            $globalIncludes  = [];

            foreach ($subTests as $subTest) {
                $subNname  = '';
                $input     = '';
                $includes  = [];
                $output    = '';
                $alternativeOutputs = [];
                $options   = '';
                $error     = '';
                $warning   = '';
                $alternativeWarnings = [];
                $hasInput  = false;
                $hasOutput = false;
                $baseDir = '';
                $hasSupportedInput = false;

                $parts = explode('<===>', $subTest);

                foreach ($parts as $part) {
                    $part   = explode("\n", $part);
                    $first  = array_shift($part);
                    $first  = ltrim($first, ' ');
                    $part   = implode("\n", $part);
                    $subDir = dirname($first);

                    if ($subDir == '.') {
                        $subDir = '';
                    }

                    $what = basename($first);

                    switch ($what) {
                        case 'options.yml':
                            if (! $subNname && $subDir) {
                                $subNname = '/' . $subDir;
                            }

                            $options = $part;
                            break;

                        case 'input.scss':
                        case 'input.sass':
                            if (! $subNname && $subDir) {
                                $subNname = '/' . $subDir;
                            }
                            if ($hasInput) {
                                echo "{$baseTestName}{$subNname} double input.scss ? Skipping...\n";
                                continue 3; // 1 switch + 2 foreach
                            }

                            $baseDir = $subDir;
                            $hasInput = true;
                            $hasSupportedInput = $what === 'input.scss';
                            $input = $part;
                            break;

                        case 'output.css':
                            if (! $hasOutput) {
                                $output = self::reformatOutput($part);
                                $hasOutput = true;
                            }
                            break;

                        case 'output-libsass.css':
                            $alternativeOutputs['libsass'] = self::reformatOutput($part);
                            break;

                        case 'output-dart-sass.css':
                            $alternativeOutputs['dart-sass'] = self::reformatOutput($part);
                            break;

                        case 'error':
                            $error = $part;
                            break;

                        case 'warning':
                            $warning = self::prepareWarning($part, $baseTestName, $baseDir);
                            break;

                        case 'warning-libsass':
                            $alternativeWarnings['libsass'] = self::prepareWarning($part, $baseTestName, $baseDir);
                            break;

                        case 'warning-dart-sass':
                            $alternativeWarnings['dart-sass'] = self::prepareWarning($part, $baseTestName, $baseDir);
                            break;

                        default:
                            if ($what && (substr($what, -5) === '.scss' || substr($what, -5) === '.sass' || substr($what, -4) === '.css')) {
                                if (strpos($first, '/') !== false) {
                                    $includes[$first] = $part;
                                } else {
                                    $globalIncludes[$first] = $part;
                                }
                            }
                            break;
                    }
                }

                $includes = array_merge($globalIncludes, $includes);

                if (!$hasOutput and count($alternativeOutputs)) {
                    $output = array_shift($alternativeOutputs);
                    $hasOutput = true;
                }

                if ($output && !empty($alternativeOutputs['dart-sass'])) {
                    $alternativeOutputs['default'] = $output;
                    $output = $alternativeOutputs['dart-sass'];
                    unset($alternativeOutputs['dart-sass']);
                }

                if (!$options && $generalOptions) {
                    $options = $generalOptions;
                }

                $sizeLimit = 1024 * 1024;
                $test = [
                    $baseTestName . $subNname,
                    [$options, $input, $includes, $baseDir, $baseTestName],
                    [$output, $warning, $error, $alternativeOutputs, $alternativeWarnings]
                ];

                if ($hasInput && !$hasSupportedInput) {
                    // this is a test using the sass indented syntax for the input
                    $skippedTests[] = $test;
                } elseif (
                    ! $hasInput ||
                    (! $hasOutput && ! $error) ||
                    strlen($input) > $sizeLimit
                ) {
                    $skippedTests[] = $test;
                    // this is probably a include only section, so move them all to globalIncludes
                    $globalIncludes = $includes;
                } else {
                    $tests[$baseTestName . $subNname] = $test;
                }
            }
        }

        $nb_tests = count($tests);
        ksort($tests);
        $tests = array_values($tests);

        $testCases = array();

        foreach ($tests as $k => $test) {
            $testName = ($k + 1) . '/' . $nb_tests . '. ' . $test[0];
            $test[0] = $testName;
            $testCases[$testName] = $test;
        }

        //var_dump($skippedTests);
        return $testCases;
    }

    private static function removeDirectory($dir)
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;

            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
