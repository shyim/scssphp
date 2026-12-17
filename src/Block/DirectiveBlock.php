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
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * @internal
 */
final class DirectiveBlock extends Block
{
    /**
     * @var string|array<mixed>
     */
    public $name;

    /**
     * @var array<mixed>|Number|null
     */
    public $value;

    public function __construct()
    {
        $this->type = Type::T_DIRECTIVE;
    }
}
