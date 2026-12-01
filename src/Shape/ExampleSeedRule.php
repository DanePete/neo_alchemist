<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist\Shape;

/**
 * Lets the migration report evaluate the 2.x rule for where a value starts.
 *
 * From 3.0 a placement starts from a prop's `default` and never from its
 * `examples` (see ComponentShapePluginBase::resolveSeed()). Under 2.x an
 * author's examples were a placement's default. To show a site what the
 * change does, the defaults report resolves each placement under both rules
 * and compares them; this is the only way to ask for the old one.
 *
 * It is a process-wide switch held for the length of one callable, not a
 * setting: nothing renders a page under it.
 *
 * @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::resolveSeed()
 * @see \Drupal\neo_alchemist\ExampleDefaultsReport
 */
final class ExampleSeedRule {

  /**
   * Whether the 2.x rule is in force.
   */
  private static bool $legacy = FALSE;

  /**
   * Runs a callable with the 2.x rule in force.
   *
   * @param callable $callable
   *   What to run. Shapes it builds resolve their starting values the 2.x
   *   way, so build them inside it, from freshly loaded entities.
   *
   * @return mixed
   *   What the callable returns.
   */
  public static function legacy(callable $callable): mixed {
    $previous = self::$legacy;
    self::$legacy = TRUE;
    try {
      return $callable();
    }
    finally {
      self::$legacy = $previous;
    }
  }

  /**
   * Whether the 2.x rule is in force.
   */
  public static function isLegacy(): bool {
    return self::$legacy;
  }

}
