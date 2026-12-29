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
use Shyim\ScssPhp\Compiler\Configuration;
use Shyim\ScssPhp\Compiler\ModuleScope;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Exception\InvalidStylesheetPathException;
use Shyim\ScssPhp\Filesystem\SourceFile;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;
use Shyim\ScssPhp\Util\IndentedSyntax;

/**
 * The `@import` rule, and finding and loading the stylesheets.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 */
trait Imports
{
    /**
     * Compile import; returns true if the value was something that could be imported
     *
     * @param array<mixed>|Number                     $rawPath
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     * @param bool                                     $once
     *
     * @return bool
     */
    private function compileImport($rawPath, OutputBlock $out, $once = false)
    {
        if (\is_array($rawPath) && $rawPath[0] === Type::T_STRING) {
            $path = $this->compileStringContent($rawPath);

            if (strpos($path, 'url(') !== 0 && ($file = $this->findImportSource($path, $this->currentDirectory))) {
                $this->includedFiles[$file->canonicalId] ??= $file->path;

                if (! $once || ! \in_array($file->canonicalId, $this->importedFiles, true)) {
                    $callSpan = $this->callSpan;

                    if (isset($rawPath['span'])) {
                        // the frame of the stack trace is where the URL is written
                        $this->callSpan = $rawPath['span'];
                    }

                    try {
                        $this->importFile($file, $out);
                    } finally {
                        $this->callSpan = $callSpan;
                    }

                    $this->importedFiles[] = $file->canonicalId;
                }

                return true;
            }

            $this->appendPlainImport('@import ' . $this->compileImportPath($rawPath) . ';', $out);

            return false;
        }

        if ($rawPath[0] === Type::T_LIST) {
            if (\count($rawPath[2]) === 0) {
                return false;
            }

            if ($rawPath[1] === ',') {
                // each import of the list is a rule of its own
                foreach ($rawPath[2] as $path) {
                    $this->compileImport($path, $out, $once);
                }

                return true;
            }

            // a URL followed by its conditions
            $parts = [];

            foreach ($rawPath[2] as $i => $path) {
                $parts[] = $i === 0 ? $this->compileImportPath($path) : $this->compileValue($path);
            }

            $this->appendPlainImport('@import ' . implode(' ', $parts) . ';', $out);

            return false;
        }

        $this->appendPlainImport('@import ' . $this->compileImportPath($rawPath) . ';', $out);

        return false;
    }

    private function loadStylesheet(SourceFile $file): Block
    {
        $path = $file->path;
        $this->sourceIds[$path] = $file->canonicalId;
        if (isset($this->importCache[$file->canonicalId])) {
            return $this->importCache[$file->canonicalId];
        }

        $code = $file->read();
        $this->sourceContents[$path] = $code;

        if (substr($path, -5) === '.sass') {
            $code = IndentedSyntax::toScss($code, $path);
        }

        $parser = $this->parserFactory($path);
        $this->sourceTexts[\count($this->sourceNames) - 1] = $code;
        $tree = $parser->parse($code);
        $sourceIndex = \count($this->sourceNames) - 1;

        $this->logParseWarnings($parser->parseWarnings, $sourceIndex);

        return $this->importCache[$file->canonicalId] = $tree;
    }

    /**
     * @param array<mixed>|Number $rawPath
     * @return string
     * @throws CompilerException
     */
    private function compileImportPath($rawPath)
    {
        $path = $this->compileValue($rawPath);

        // case url() without quotes : suppress \r \n remaining in the path
        // if this is a real string there can not be CR or LF char
        if (strpos($path, 'url(') === 0) {
            $path = str_replace(array("\r", "\n"), array('', ' '), $path);
        } else {
            // if this is a file name in a string, spaces should be escaped
            $path = $this->reduce($rawPath);
            $path = $this->escapeImportPathString($path);
            $path = $this->compileValue($path);
        }

        return $path;
    }

    /**
     * @param array<mixed>|Number $path
     * @return array<mixed>|Number
     * @throws CompilerException
     */
    private function escapeImportPathString($path)
    {
        switch ($path[0]) {
            case Type::T_LIST:
                foreach ($path[2] as $k => $v) {
                    $path[2][$k] = $this->escapeImportPathString($v);
                }
                break;
            case Type::T_STRING:
                if ($path[1]) {
                    $delim = $path[1];
                    $path = $this->compileValue($path);

                    if (
                        $delim === "'" && \strlen($path) > 1 && $path[0] === '"'
                        && strpbrk(substr($path, 1, -1), "'\"\\") === false
                    ) {
                        // the URL of a plain CSS import is written with its quotes
                        $path = "'" . substr($path, 1, -1) . "'";
                    }

                    $path = str_replace(' ', '\\ ', $path);
                    $path = [Type::T_KEYWORD, $path];
                }
                break;
        }

        return $path;
    }

    /**
     * Writes a plain CSS import: with the other imports at the beginning of the
     * stylesheet, or where it is when it is nested in a rule
     *
     * @param string      $line
     * @param OutputBlock $out
     *
     * @return void
     */
    private function appendPlainImport($line, OutputBlock $out)
    {
        if ($out->type === Type::T_ROOT || $out->type === null && $out->selectors === null && $out->parent === null) {
            $this->appendRootDirective($line, $out);

            return;
        }

        for ($block = $out; $block !== null; $block = $block->parent) {
            if ($block->type === Type::T_ROOT) {
                break;
            }

            if ($block->selectors !== null) {
                // in a style rule or in an at-rule
                $this->appendOutputLine($out, Type::T_DIRECTIVE, $line);

                return;
            }
        }

        $this->appendRootDirective($line, $out);
    }

    private function importFile(SourceFile $file, OutputBlock $out): void
    {
        $path = $file->path;
        $canonicalId = $file->canonicalId;
        $this->pushCallStack('import ' . $this->getPrettyPath($path));

        if (isset($this->importsInProgress[$canonicalId]) || isset($this->activeModules[$canonicalId])) {
            // found right away, rather than when the nesting of the calls gets too deep
            throw $this->error('This file is already being loaded.');
        }

        if (isset($this->importCache[$canonicalId])) {
            $this->handleImportLoop($canonicalId);
        }

        $tree = $this->loadStylesheet($file);
        $this->importsInProgress[$canonicalId] = true;

        try {
            $this->importTree($tree, $path, $out);
        } finally {
            unset($this->importsInProgress[$canonicalId]);
        }

        $this->popCallStack();
    }

    /**
     * Evaluates an imported stylesheet
     *
     * @param \Shyim\ScssPhp\Block                  $tree
     * @param string                                 $path
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     *
     * @return void
     */
    private function importTree($tree, $path, OutputBlock $out)
    {
        $currentDirectory = $this->currentDirectory;
        $this->currentDirectory = dirname($path);

        $moduleScope = $this->moduleScope;

        if ($this->usesModules && $moduleScope !== null && ! \in_array($tree, $moduleScope->module->trees, true)) {
            $moduleScope->module->trees[] = $tree;
        }

        if ($moduleScope !== null && $this->loadsModules($tree)) {
            // The members of the stylesheet are the ones of the importing stylesheet,
            // but the modules it loads are its own.
            $importScope = ModuleScope::forImport($moduleScope);
            $this->moduleScope = $importScope;
            $this->enableModules();

            $configuration = $this->configuration;

            if ($this->hasForwardRule($tree)) {
                // The variables of the importing stylesheet configure the modules
                // forwarded by the imported one.
                $this->configuration = new Configuration($this->getVisibleVariables());
            }

            $this->compileTreeStatements($tree, $out);

            $this->configuration = $configuration;
            $this->moduleScope = $moduleScope;

            if ($importScope->importForwards) {
                $this->importForwardedMembers($moduleScope, $importScope->importForwards, $path);
            }
        } else {
            $this->compileTreeStatements($tree, $out);
        }

        $this->currentDirectory = $currentDirectory;
    }

    private function resolveImportPath(string $url, string $baseDir, bool $import): ?SourceFile
    {
        try {
            $files = $this->resolver->candidates($url, $baseDir, $import);
        } catch (InvalidStylesheetPathException $e) {
            throw $this->error('%s', $e->getMessage());
        }

        if (\count($files) > 1) {
            $paths = array_map(fn (SourceFile $file) => '  ' . $this->getPrettyPath($file->path), $files);
            throw $this->error("It's not clear which file to import. Found:\n" . implode("\n", $paths));
        }

        return $files[0] ?? null;
    }

    /**
     * Handle import loop
     *
     * @param string $name
     *
     * @return void
     *
     * @throws \Exception
     */
    private function handleImportLoop($name)
    {
        for ($env = $this->env; $env; $env = $env->parent) {
            if (! $env->block) {
                continue;
            }

            $file = $this->sourceNames[$env->block->sourceIndex];

            if ($file === null) {
                continue;
            }

            if (($this->sourceIds[$file] ?? null) === $name) {
                throw $this->error('An @import loop has been found: %s imports %s', $file, basename($file));
            }
        }
    }
}
