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

namespace Shyim\ScssPhp\Logger;

/**
 * What the compiler logs through: it leaves out the silenced deprecations
 * and, unless told to be verbose, the repetitions of a deprecation after the
 * fifth one, as Dart Sass does.
 *
 * @internal
 */
final class DeprecationProcessingLogger implements LoggerInterface
{
    private const MAX_REPETITIONS = 5;

    /**
     * @var LoggerInterface
     */
    public $inner;

    /**
     * The identifiers of the silenced deprecations, as keys
     *
     * @var array<string, true>
     */
    public $silenced = [];

    /**
     * @var bool
     */
    public $verbose = false;

    /**
     * How many times each deprecation was met in this compilation
     *
     * @var array<string, int>
     */
    private $counts = [];

    public function __construct(LoggerInterface $inner)
    {
        $this->inner = $inner;
    }

    /**
     * Whether a deprecation warning has already reached the repetition limit and
     * will be dropped without invoking the inner logger.
     *
     * @param string $deprecation
     *
     * @return bool
     */
    public function recordIfSkipped($deprecation)
    {
        if (isset($this->silenced[$deprecation])) {
            return true;
        }

        if (! $this->verbose && ($this->counts[$deprecation] ?? 0) >= self::MAX_REPETITIONS) {
            $this->counts[$deprecation]++;

            return true;
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function warn($message, $deprecation = false)
    {
        if (\is_string($deprecation)) {
            if (isset($this->silenced[$deprecation])) {
                return;
            }

            if (! $this->verbose) {
                $count = $this->counts[$deprecation] = ($this->counts[$deprecation] ?? 0) + 1;

                if ($count > self::MAX_REPETITIONS) {
                    return;
                }
            }
        }

        $this->inner->warn($message, $deprecation);
    }

    /**
     * @inheritDoc
     */
    public function debug($message)
    {
        $this->inner->debug($message);
    }

    /**
     * Starts counting again: a compilation begins
     *
     * @return void
     */
    public function reset()
    {
        $this->counts = [];
    }

    /**
     * Says how many warnings were left out, when some were
     *
     * @return void
     */
    public function summarize()
    {
        $total = 0;

        foreach ($this->counts as $count) {
            if ($count > self::MAX_REPETITIONS) {
                $total += $count - self::MAX_REPETITIONS;
            }
        }

        $this->counts = [];

        if ($total > 0) {
            $this->inner->warn($total . ' repetitive deprecation warnings omitted.');
        }
    }
}
