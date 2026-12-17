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
final class ForBlock extends Block
{
    /**
     * @var string
     */
    public $var;

    /**
     * @var array<mixed>|Number
     */
    public $start;

    /**
     * @var array<mixed>|Number
     */
    public $end;

    /**
     * @var bool
     */
    public $until;

    public function __construct()
    {
        $this->type = Type::T_FOR;
    }
}
