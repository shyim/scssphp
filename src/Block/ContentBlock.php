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
use Shyim\ScssPhp\Type;

/**
 * @internal
 */
final class ContentBlock extends Block
{
    /**
     * @var array<mixed>|null
     */
    public $child;

    /**
     * @var Environment|null
     */
    public $scope;

    /**
     * The modules the stylesheet including the mixin has access to
     *
     * @var \Shyim\ScssPhp\Compiler\ModuleScope|null
     */
    public $moduleScope;

    public function __construct()
    {
        $this->type = Type::T_INCLUDE;
    }
}
