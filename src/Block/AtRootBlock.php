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
use Shyim\ScssPhp\Type;

/**
 * @internal
 *
 * @phpstan-import-type SelectorList from \Shyim\ScssPhp\Type
 */
final class AtRootBlock extends Block
{
    /**
     * @var array|null
     *
     * @phpstan-var SelectorList|null
     */
    public $selector;

    /**
     * @var array<mixed>|null
     */
    public $with;

    public function __construct()
    {
        $this->type = Type::T_AT_ROOT;
    }
}
