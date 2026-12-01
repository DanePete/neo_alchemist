<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist;

use Drupal\Core\Theme\ComponentPluginManager;
use Symfony\Component\Yaml\Yaml;

/**
 * Gives a component prop a `default:` equal to its examples, in its yml.
 *
 * The migration half of ExampleDefaultsReport: from neo_alchemist 3.0 a
 * placement starts from `default` and never from `examples`, so a prop whose
 * examples were meant as a default needs one written. The line is inserted
 * beside the prop's `examples:` and nothing else in the file is touched:
 * comments, ordering and quoting stay as the author wrote them, which a
 * parse-and-dump round trip would not keep.
 *
 * @see \Drupal\neo_alchemist\ExampleDefaultsReport
 */
final class ComponentYmlDefaultWriter {

  /**
   * The prop gained a default.
   */
  public const ADDED = 'added';

  /**
   * The prop already has a default; nothing was written.
   */
  public const EXISTS = 'exists';

  /**
   * The prop has no examples to copy; nothing was written.
   */
  public const NO_EXAMPLES = 'no examples';

  /**
   * The prop or its examples could not be found in the file as written.
   */
  public const NOT_FOUND = 'not found';

  public function __construct(
    private readonly ComponentPluginManager $sdcManager,
  ) {}

  /**
   * Adds a default to a prop of an SDC, found through the SDC plugin manager.
   *
   * @param string $sdcId
   *   The SDC id, e.g. `front:hero_s1`.
   * @param string $prop
   *   The top-level prop name.
   *
   * @return string
   *   One of the class constants.
   */
  public function addDefault(string $sdcId, string $prop): string {
    $definition = $this->sdcManager->getDefinition($sdcId);
    $file = $definition['_discovered_file_path'] ?? ($definition['path'] . '/' . $definition['machineName'] . '.component.yml');
    return $this->addDefaultToFile($file, $prop);
  }

  /**
   * Adds a default to a prop in a component yml file.
   *
   * The value is the prop's examples as a placement used to take them: the
   * first example, or for an `array` prop the rows themselves.
   *
   * @param string $file
   *   The `.component.yml` path.
   * @param string $prop
   *   The top-level prop name.
   *
   * @return string
   *   One of the class constants.
   */
  public function addDefaultToFile(string $file, string $prop): string {
    $source = file_get_contents($file);
    $schema = Yaml::parse($source)['props']['properties'][$prop] ?? NULL;
    if (!is_array($schema)) {
      return self::NOT_FOUND;
    }
    if (array_key_exists('default', $schema)) {
      return self::EXISTS;
    }
    // An explicit `examples: []` says "nothing", which is also what 3.0 starts
    // a placement from: there is no default to write.
    if (!array_key_exists('examples', $schema) || $schema['examples'] === [] || $schema['examples'] === NULL) {
      return self::NO_EXAMPLES;
    }
    $examples = $schema['examples'];
    $types = (array) ($schema['type'] ?? []);
    $value = (is_array($examples) && !in_array('array', $types, TRUE) && array_is_list($examples))
      ? ($examples[0] ?? NULL)
      : $examples;

    $lines = explode("\n", $source);
    $at = $this->examplesLine($lines, $prop);
    if ($at === NULL) {
      return self::NOT_FOUND;
    }
    $indent = strlen($lines[$at]) - strlen(ltrim($lines[$at]));
    $inline = Yaml::dump($value, 0, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    if (str_contains($inline, "\n")) {
      $inline = Yaml::dump($value, 0);
    }
    array_splice($lines, $at, 0, [str_repeat(' ', $indent) . 'default: ' . $inline]);
    $written = implode("\n", $lines);

    // Never leave a file that no longer says what was meant.
    $check = Yaml::parse($written)['props']['properties'][$prop] ?? [];
    if (($check['default'] ?? NULL) !== $value || ($check['examples'] ?? NULL) !== $examples) {
      return self::NOT_FOUND;
    }
    file_put_contents($file, $written);
    return self::ADDED;
  }

  /**
   * Finds the line of a top-level prop's own `examples:` key.
   *
   * Walks `props:` > `properties:` > `<prop>:` by indentation, so an
   * `examples:` of a nested property or of another prop is never taken.
   *
   * @param string[] $lines
   *   The file's lines.
   * @param string $prop
   *   The prop name.
   *
   * @return int|null
   *   The line index, or NULL when the structure is not found.
   */
  private function examplesLine(array $lines, string $prop): ?int {
    $path = ['props', 'properties', $prop, 'examples'];
    $parentIndent = -1;
    $depth = 0;
    foreach ($lines as $index => $line) {
      $trimmed = ltrim($line);
      if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        continue;
      }
      $indent = strlen($line) - strlen($trimmed);
      if ($depth > 0 && $indent <= $parentIndent) {
        // Left the block that was being searched without finding the key.
        return NULL;
      }
      $key = preg_match('/^([\'"]?)([^\'":]+)\1\s*:(\s|$)/', $trimmed, $match) ? $match[2] : NULL;
      if ($key !== $path[$depth]) {
        continue;
      }
      // A key at the wrong depth (a nested property sharing the name) is
      // skipped: only the block's direct children count.
      if ($depth > 0 && isset($childIndent) && $indent !== $childIndent) {
        continue;
      }
      if ($depth === count($path) - 1) {
        return $index;
      }
      $parentIndent = $indent;
      $depth++;
      $childIndent = $this->childIndent($lines, $index);
      if ($childIndent === NULL) {
        return NULL;
      }
    }
    return NULL;
  }

  /**
   * The indentation of the first child line under a key.
   *
   * @return int|null
   *   The indentation, or NULL when the key has no indented children.
   */
  private function childIndent(array $lines, int $index): ?int {
    $own = strlen($lines[$index]) - strlen(ltrim($lines[$index]));
    for ($i = $index + 1; $i < count($lines); $i++) {
      $trimmed = ltrim($lines[$i]);
      if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        continue;
      }
      $indent = strlen($lines[$i]) - strlen($trimmed);
      return $indent > $own ? $indent : NULL;
    }
    return NULL;
  }

}
