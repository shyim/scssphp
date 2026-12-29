<?php

namespace Shyim\ScssPhp\Exception;

/**
 * A path which is not valid in the filesystem, such as one outside its root.
 *
 * This class does not implement SassException on purpose. When a stylesheet
 * loads such a path, the compiler replaces it with a SassException reporting
 * the location of the rule.
 */
final class InvalidStylesheetPathException extends \InvalidArgumentException
{
}
