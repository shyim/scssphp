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
final class IfBlock extends Block
{
    /**
     * @var array<mixed>|Number
     */
    public $cond;

    /**
     * @var array<ElseifBlock|ElseBlock>
     */
    public $cases = [];

    public function __construct()
    {
        $this->type = Type::T_IF;
    }
}
