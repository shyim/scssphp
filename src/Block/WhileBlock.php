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
final class WhileBlock extends Block
{
    /**
     * @var array<mixed>|Number
     */
    public $cond;

    /**
     * What the compiler found out about the loop, once it looked for a loop
     * it can run without evaluating each statement of each iteration
     *
     * @var array{string, string, string, Number, list<array{mixed, bool}>}|false|null
     */
    public $subtractionLoop;

    public function __construct()
    {
        $this->type = Type::T_WHILE;
    }
}
