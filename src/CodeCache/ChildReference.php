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

namespace Shyim\ScssPhp\CodeCache;

use Shyim\ScssPhp\Block;

/**
 * A statement of a block, as a value of the generated code: the statement of
 * the tree itself rather than a copy of it.
 *
 * @internal
 */
final class ChildReference
{
    /**
     * @var Block
     */
    public $block;

    /**
     * @var int|string
     */
    public $index;

    /**
     * @param Block      $block
     * @param int|string $index
     */
    public function __construct(Block $block, $index)
    {
        $this->block = $block;
        $this->index = $index;
    }

    /**
     * @return mixed
     */
    public function resolve()
    {
        return $this->block->children[$this->index];
    }
}
