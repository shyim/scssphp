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
final class MediaBlock extends Block
{
    /**
     * @var string|array<mixed>|Number|null
     */
    public $value;

    /**
     * @var array<mixed>|null
     */
    public $queryList;

    /**
     * The text of the media queries, with the expressions and the
     * interpolations it contains.
     *
     * @var array<mixed>|null
     */
    public $queryText;

    public function __construct()
    {
        $this->type = Type::T_MEDIA;
    }
}
