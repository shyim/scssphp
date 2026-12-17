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

namespace Shyim\ScssPhp\Block;

use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Compiler\Environment;
use Shyim\ScssPhp\Node\Number;

/**
 * @internal
 */
final class CallableBlock extends Block
{
    /**
     * @var string
     */
    public $name;

    /**
     * @var list<array{string, array<mixed>|Number|null, bool}>|null
     */
    public $args;

    /**
     * @var Environment|null
     */
    public $parentEnv;

    /**
     * The modules the stylesheet defining the callable has access to
     *
     * @var \Shyim\ScssPhp\Compiler\ModuleScope|null
     */
    public $moduleScope;

    /**
     * Whether the mixin has a `@content` rule (null when it is not known yet).
     *
     * @var bool|null
     */
    public $hasContent;

    /**
     * @param string $type
     */
    public function __construct($type)
    {
        $this->type = $type;
    }
}
