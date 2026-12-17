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

namespace Shyim\ScssPhp\Selector;

/**
 * A simple selector: a type, universal, class, id, attribute, placeholder,
 * pseudo or parent selector.
 *
 * Compound selectors are lists of simple selectors. See {@see SelectorParser}
 * for the complex selectors and the selector lists.
 *
 * @internal
 */
final class SimpleSelector
{
    const TYPE = 'type';
    const UNIVERSAL = 'universal';
    const CLASS_NAME = 'class';
    const ID = 'id';
    const ATTRIBUTE = 'attribute';
    const PLACEHOLDER = 'placeholder';
    const PSEUDO = 'pseudo';
    const PARENT = 'parent';

    /**
     * @var string
     */
    public $kind;

    /**
     * The name of the selector (the whole text between the brackets for an
     * attribute selector, the suffix for a parent selector).
     *
     * @var string
     */
    public $name;

    /**
     * The namespace of a type or universal selector (null when there is none).
     *
     * @var string|null
     */
    public $namespace;

    /**
     * Whether a pseudo selector is a pseudo-class (as opposed to a pseudo-element).
     *
     * @var bool
     */
    public $isClass = true;

    /**
     * Whether a pseudo selector is written with a single colon.
     *
     * @var bool
     */
    public $isSyntacticClass = true;

    /**
     * The argument of a pseudo selector which is not a selector (`2n+1` for `:nth-child(2n+1)`).
     *
     * @var string|null
     */
    public $argument;

    /**
     * The selector argument of a pseudo selector (`:not(a)`), as a list of complex selectors.
     *
     * @var array<mixed>|null
     */
    public $selector;

    /**
     * @var string|null
     */
    private $key;

    /**
     * The selector as it is written, once it has been asked for: the engine
     * of `@extend` writes the same selectors over and over to compare them.
     *
     * @var string|null
     */
    private $text;

    /**
     * @param string      $kind
     * @param string      $name
     * @param string|null $namespace
     */
    public function __construct($kind, $name, $namespace = null)
    {
        $this->kind = $kind;
        $this->name = $name;
        $this->namespace = $namespace;
    }

    /**
     * @param string                                             $name
     * @param bool                                               $element  whether it is written with two colons
     * @param string|null                                        $argument
     * @param array<mixed>|null $selector
     *
     * @return SimpleSelector
     */
    public static function pseudo($name, $element = false, $argument = null, $selector = null)
    {
        $pseudo = new SimpleSelector(self::PSEUDO, $name);
        $pseudo->isSyntacticClass = ! $element;
        $pseudo->isClass = ! $element && ! self::isFakePseudoElement($name);
        $pseudo->argument = $argument;
        $pseudo->selector = $selector;

        return $pseudo;
    }

    /**
     * Whether a pseudo-class is actually a pseudo-element written with the
     * syntax of CSS 2.
     *
     * @param string $name
     *
     * @return bool
     */
    private static function isFakePseudoElement($name)
    {
        switch (strtolower($name)) {
            case 'after':
            case 'before':
            case 'first-line':
            case 'first-letter':
                return true;

            default:
                return false;
        }
    }

    /**
     * Returns a copy of a pseudo selector with another selector argument.
     *
     * @param array<mixed> $selector
     *
     * @return SimpleSelector
     */
    public function withSelector(array $selector)
    {
        $pseudo = clone $this;
        $pseudo->selector = $selector;
        $pseudo->key = null;
        $pseudo->text = null;

        return $pseudo;
    }

    /**
     * Returns a copy of the selector with another name.
     *
     * @param string $name
     *
     * @return SimpleSelector
     */
    public function withName($name)
    {
        $selector = clone $this;
        $selector->name = $name;
        $selector->key = null;
        $selector->text = null;

        return $selector;
    }

    /**
     * The name of a pseudo selector, without vendor prefix.
     *
     * @return string
     */
    public function normalizedName()
    {
        $name = strtolower($this->name);

        if (isset($name[1]) && $name[0] === '-' && $name[1] !== '-') {
            $end = strpos($name, '-', 1);

            if ($end !== false) {
                return substr($name, $end + 1);
            }
        }

        return $name;
    }

    /**
     * @return bool
     */
    public function isElement()
    {
        return $this->kind === self::PSEUDO && ! $this->isClass;
    }

    /**
     * A string identifying the selector: two selectors are equal when their keys are.
     *
     * @return string
     */
    public function key()
    {
        if ($this->key === null) {
            // `:before` and `::before` are the same selector
            $text = $this->kind === self::PSEUDO && ! $this->isClass && $this->isSyntacticClass
                ? ':' . $this->__toString()
                : $this->__toString();

            $this->key = $this->kind . "\0" . $text;
        }

        return $this->key;
    }

    /**
     * @param SimpleSelector $other
     *
     * @return bool
     */
    public function equals(SimpleSelector $other)
    {
        return $this === $other || $this->key() === $other->key();
    }

    /**
     * @return string
     */
    public function __toString()
    {
        if ($this->text === null) {
            $this->text = $this->toText();
        }

        return $this->text;
    }

    /**
     * @return string
     */
    private function toText()
    {
        switch ($this->kind) {
            case self::TYPE:
                return ($this->namespace !== null ? $this->namespace . '|' : '') . $this->name;

            case self::UNIVERSAL:
                return ($this->namespace !== null ? $this->namespace . '|' : '') . '*';

            case self::CLASS_NAME:
                return '.' . $this->name;

            case self::ID:
                return '#' . $this->name;

            case self::PLACEHOLDER:
                return '%' . $this->name;

            case self::ATTRIBUTE:
                return '[' . $this->name . ']';

            case self::PARENT:
                return '&' . $this->name;

            default:
                $text = ($this->isSyntacticClass ? ':' : '::') . $this->name;

                if ($this->argument === null && $this->selector === null) {
                    return $text;
                }

                $text .= '(';

                if ($this->argument !== null) {
                    $text .= $this->argument;

                    if ($this->selector !== null) {
                        $text .= ' ';
                    }
                }

                if ($this->selector !== null) {
                    $text .= SelectorParser::serialize($this->selector);
                }

                return $text . ')';
        }
    }
}
