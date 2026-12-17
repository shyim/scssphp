<?php

namespace Shyim\ScssPhp\Tests;

use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\CodeCache\Runtime;
use Shyim\ScssPhp\Compiler;

/**
 * The generated PHP code uses the members of the compiler listed in
 * CodeCache\Runtime, and no other.
 */
class GeneratedCodeRuntimeTest extends TestCase
{
    public function testTheMembersOfTheListAreTheOnesOfTheRuntime()
    {
        $compiler = new \ReflectionClass(Compiler::class);
        $runtime = new \ReflectionClass(Runtime::class);
        $methods = [];

        foreach ($runtime->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isStatic() && ! $method->isConstructor()) {
                $methods[] = $method->name;
            }
        }

        $this->assertSame(Runtime::METHODS, $methods);

        foreach (Runtime::METHODS as $method) {
            $this->assertTrue($compiler->hasMethod($method), "Compiler::$method() exists.");
            $this->assertTrue($compiler->getMethod($method)->isPublic(), "Compiler::$method() is public.");
            $this->assertSame(
                $compiler->getMethod($method)->getNumberOfParameters(),
                $runtime->getMethod($method)->getNumberOfParameters(),
                "Runtime::$method() takes the arguments of Compiler::$method()."
            );
        }

        $properties = [];
        $statics = [];

        foreach ($runtime->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                $statics[] = $property->name;
            } else {
                $properties[] = $property->name;
            }
        }

        sort($statics);
        $expected = Runtime::STATICS;
        sort($expected);

        $this->assertSame(Runtime::PROPERTIES, $properties);
        $this->assertSame($expected, $statics);

        foreach (Runtime::PROPERTIES as $property) {
            $this->assertTrue($compiler->hasProperty($property), "Compiler::\$$property exists.");
        }

        foreach (Runtime::STATICS as $property) {
            $this->assertSame($compiler->getStaticPropertyValue($property), $runtime->getStaticPropertyValue($property));
        }
    }

    public function testTheGeneratedCodeDoesNotReachTheRestOfTheCompiler()
    {
        $code = \Closure::bind(function () {
            return $this->parserFactory('x');
        }, new Runtime(new Compiler()), Runtime::class);

        $this->expectException(\Error::class);

        $code();
    }

    public function testThePropertiesAreTheOnesOfTheCompiler()
    {
        $compiler = new Compiler();
        $compiler->setFunctionCodeGeneration(true);

        $css = $compiler->compileString('@function f($a) { @return $a * 2; } a { b: f(2); }');

        $this->assertSame("a {\n  b: 4;\n}", trim($css->getCss()));
    }

    public function testTheListHasNoDuplicate()
    {
        $this->assertSame(array_unique(Runtime::METHODS), Runtime::METHODS);
        $this->assertSame(array_unique(Runtime::PROPERTIES), Runtime::PROPERTIES);
        $this->assertSame(array_unique(Runtime::STATICS), Runtime::STATICS);
    }

    /**
     * The code is written from the strings of the two classes generating it:
     * what these strings use of the compiler is the list, all of it.
     */
    public function testTheGeneratorsWriteCodeUsingTheListAndNothingElse()
    {
        $written = '';

        foreach (['FunctionCompiler', 'TreeDumper'] as $class) {
            $source = (string) file_get_contents(__DIR__ . '/../src/CodeCache/' . $class . '.php');

            foreach (token_get_all($source) as $token) {
                if (\is_array($token) && \in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    // `\$this` in a string between double quotes
                    $written .= str_replace('\\$', '$', $token[1]) . "\n";
                }
            }
        }

        $this->assertSame([], Runtime::unknownReferences($written));

        $expected = [];

        foreach (Runtime::METHODS as $name) {
            $expected[] = $name . '()';
        }

        foreach (Runtime::PROPERTIES as $name) {
            $expected[] = $name;
        }

        foreach (Runtime::STATICS as $name) {
            $expected[] = '::$' . $name;
        }

        sort($expected);

        $this->assertSame($expected, Runtime::references($written));
    }

    public function testCodeUsingAnotherMemberIsNoticed()
    {
        $code = 'function () { $this->sourceLine = 1; $this->parserFactory(null); return self::$namespaces + [static::$null]; }';

        $this->assertSame(['::$namespaces', 'parserFactory()'], Runtime::unknownReferences($code));
    }

    public function testTheSignatureIsAShortHash()
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', Runtime::signature());
        $this->assertSame(Runtime::signature(), Runtime::signature());
    }
}
