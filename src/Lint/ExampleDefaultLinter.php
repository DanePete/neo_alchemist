<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist\Lint;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks a component's `examples` and `default` against what they now do.
 *
 * From neo_alchemist 3.0 a prop's `examples` fill the library and SDC
 * previews, and the content of a component being added in the editor. A
 * placement, and every style, starts from its `default` (see
 * ComponentShapePluginBase::resolveSeed()). Two things follow for authors:
 *
 * - A prop with no examples at all previews empty. A prop that takes its
 *   prop-def's examples (a content prop's placehold.co image, "Example
 *   title") previews those, and an explicit `examples: []` is a deliberate
 *   "nothing", so neither is reported.
 * - A style prop whose author example is not what new placements start from
 *   is almost always a default written the 2.x way: under 2.x the example
 *   was the starting value, and now the preview shows one style while every
 *   new placement gets another (or none). Reported with the fix.
 *
 * Content props are not checked for a missing default: their examples are
 * meant to be sample copy, and whether one is also a real default is the
 * author's call (`drush neo:alchemist:defaults` lists the ones placements
 * relied on).
 *
 * The author's own keys are read from the yml itself: the definition the SDC
 * plugin manager holds has the prop-def's `examples` and `default` merged in,
 * and an author's `examples: []` looks there exactly like a prop with none.
 *
 * @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::resolveSeed()
 * @see \Drupal\neo_alchemist\ComponentYmlDefaultWriter
 */
final class ExampleDefaultLinter implements ComponentLinterInterface {

  /**
   * Prop-defs whose props are styles without a `styles` map of their own.
   */
  private const STYLE_REFS = ['scheme', 'style_toggle'];

  /**
   * {@inheritdoc}
   */
  public function lint(string $component, array $definition): array {
    $findings = [];
    $authored = $this->authoredProps($definition);
    foreach ($definition['props']['properties'] ?? [] as $name => $prop) {
      if ($name === 'attributes' || !is_array($prop) || ($prop['ref'] ?? NULL) === 'region') {
        continue;
      }
      $own = (array) ($authored[$name] ?? []);
      $wroteExamples = array_key_exists('examples', $own);

      $examples = $prop['examples'] ?? NULL;
      if (!$wroteExamples && ($examples === NULL || $examples === [])) {
        $findings[] = [
          'severity' => 'warning',
          'message' => sprintf('Prop `%s` has no `examples`: the library and SDC previews show it empty. Add sample content, or `examples: []` if empty is meant.', $name),
        ];
      }

      if ($this->isStyle($prop) && $wroteExamples && !array_key_exists('default', $own)
        && $own['examples'] !== [] && $own['examples'] !== NULL) {
        $example = $this->firstExample($own['examples'], $prop);
        $start = array_key_exists('default', $prop) ? $prop['default'] : NULL;
        if ($example !== $start) {
          $findings[] = [
            'severity' => 'warning',
            'message' => sprintf(
              'Style prop `%s`: its example %s only fills previews; new placements start %s. Add `default: %s` if they should start there (drush neo:alchemist:defaults --fix=%s.%s writes it).',
              $name,
              $this->show($example),
              $start === NULL ? 'with none' : 'from ' . $this->show($start),
              Yaml::dump($example, 0),
              $component,
              $name,
            ),
          ];
        }
      }
    }
    return $findings;
  }

  /**
   * The props as the author wrote them in the component's yml.
   *
   * @return array
   *   `props.properties` from the yml, or an empty array when it cannot be
   *   read.
   */
  private function authoredProps(array $definition): array {
    $file = $definition['_discovered_file_path'] ?? NULL;
    if (!$file && isset($definition['path'], $definition['machineName'])) {
      $file = $definition['path'] . '/' . $definition['machineName'] . '.component.yml';
    }
    if (!$file || !is_file($file)) {
      return [];
    }
    try {
      $yml = Yaml::parseFile($file);
    }
    catch (ParseException) {
      return [];
    }
    return (array) ($yml['props']['properties'] ?? []);
  }

  /**
   * Whether a prop is a style: a map of named styles, a scheme or a toggle.
   */
  private function isStyle(array $prop): bool {
    return isset($prop['styles']) || in_array($prop['ref'] ?? NULL, self::STYLE_REFS, TRUE);
  }

  /**
   * The value an author's examples gave a placement under 2.x.
   *
   * SDC examples are a list of examples; a non-array prop took the first.
   */
  private function firstExample(mixed $examples, array $prop): mixed {
    $types = (array) ($prop['type'] ?? []);
    if (is_array($examples) && array_is_list($examples) && !in_array('array', $types, TRUE)) {
      return $examples[0] ?? NULL;
    }
    return $examples;
  }

  /**
   * A value as it reads in a message.
   */
  private function show(mixed $value): string {
    return '`' . (is_string($value) ? $value : (string) json_encode($value)) . '`';
  }

}
