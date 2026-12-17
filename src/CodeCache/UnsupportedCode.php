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

/**
 * Thrown when a function holds something the generated code does not cover.
 *
 * @internal
 */
final class UnsupportedCode extends \Exception
{
}
