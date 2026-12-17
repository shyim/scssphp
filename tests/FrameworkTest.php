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

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Logger\QuietLogger;

#[Group('frameworks')]
class FrameworkTest extends TestCase
{
    public function testBootstrap()
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE);

        $entrypoint = dirname(__DIR__) . '/vendor/twbs/bootstrap/scss/bootstrap.scss';

        $result = $compiler->compileFile($entrypoint);

        $this->assertNotEmpty($result->getCss());
    }

    public function testBootstrap4()
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE);

        $entrypoint = dirname(__DIR__) . '/vendor/twbs/bootstrap4/scss/bootstrap.scss';

        $result = $compiler->compileFile($entrypoint);

        $this->assertNotEmpty($result->getCss());
    }

    public function testBootstrap4CustomSettings()
    {
        $compiler = new Compiler();
        $compiler->addImportPath(dirname(__DIR__) . '/vendor/twbs/bootstrap4/scss');
        $compiler->setLogger(new QuietLogger());
        $compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE);

        $scss = <<<'SCSS'
$enable-shadows: true;
$enable-gradients: true;

@import "bootstrap";
SCSS;

        $result = $compiler->compileString($scss);

        $this->assertNotEmpty($result->getCss());
    }

    public function testFoundation()
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $compiler->setSourceMap(Compiler::SOURCE_MAP_INLINE);

        $entrypoint = dirname(__DIR__) . '/vendor/zurb/foundation/assets/foundation.scss';

        $result = $compiler->compileFile($entrypoint);

        $this->assertNotEmpty($result->getCss());
    }
}
