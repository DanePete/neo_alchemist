<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure;
use Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\neo_alchemist\Shape\ComponentShapeMediaPluginInterface;
use Drupal\neo_alchemist\Shape\ComponentShapePluginManager;
use Drupal\neo_alchemist\Shape\ComponentShapeStylePluginInterface;

/**
 * The sample content a component added in the editor starts with.
 *
 * While a component is being added, its content props start from the component
 * author's `examples` (ComponentShapePluginBase::resolveSeed()). What the
 * preview shows is what the page gets, so ::keep() stores it in the placement
 * as its own content. From then on nothing is read from the examples: a prop
 * added to the component later, or a list row added without an image, shows
 * nothing. ::leftovers() finds the samples nobody replaced, for the warning
 * before a layout goes live.
 */
final class SampleContent {

  /**
   * Prop types whose examples are text a visitor reads.
   */
  private const TEXT = ['string', 'markup'];

  /**
   * Prop types whose examples are the address of a media file.
   */
  private const FILES = ['image-uri', 'file-uri', 'video-uri'];

  public function __construct(
    private readonly ComponentShapePluginManager $shapeManager,
    private readonly RendererInterface $renderer,
  ) {}

  /**
   * Stores the samples a new placement shows but has not stored.
   *
   * Text the form prefilled is stored by the form itself. A prop left on its
   * default, as every image starts, stores nothing, so what it shows is only
   * there while the component is being added.
   *
   * @param \Drupal\neo_alchemist\ComponentInstanceInterface $instance
   *   The instance being added, holding its submitted values.
   *
   * @return array
   *   The instance's values, with those samples stored.
   */
  public function keep(ComponentInstanceInterface $instance): array {
    $values = $instance->getValues();
    if (!$instance->isAdding()) {
      return $values;
    }
    // What the same values show once the component is an ordinary placement.
    // Only what differs is a sample: a bound value, a configured default and a
    // required prop's fallback stay where they are, on the default.
    $placed = (clone $instance)->setAdding(FALSE)->getPropShapesAll(NULL, TRUE);
    $media = '';
    foreach ($instance->getPropShapesAll(NULL, TRUE) as $id => $shape) {
      if ($media !== '' && str_starts_with((string) $id, $media)) {
        // Part of a media sample, which is stored whole.
        continue;
      }
      if (!$shape->getOptionDefault()->isEnabled() || $shape->getOptionEmpty()->isEnabled()) {
        continue;
      }
      $sample = $shape->getDefaultValue();
      if ($shape->isProvidedValueEmpty($sample) || (isset($placed[$id]) && $sample == $placed[$id]->getDefaultValue())) {
        continue;
      }
      $path = explode('~', (string) $id);
      $prop = array_shift($path);
      if (!isset($values['props'][$prop])) {
        // Not in the form, so not the author's to keep.
        continue;
      }
      NestedArray::setValue($values['props'][$prop], ['value', ...$this->valuePath($path)], $shape->getFieldItemValue(), TRUE);
      if ($shape instanceof ComponentShapeMediaPluginInterface) {
        $media = $id . '~';
      }
      $options = $values['props'][$prop]['options'][$id] ?? [];
      $values['props'][$prop]['options'][$id] = ['default' => 0] + $options;
    }
    return $values;
  }

  /**
   * Finds placements still showing their component's samples.
   *
   * @param \Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem $item
   *   The layout.
   * @param string|null $uuid
   *   Only this placement, or NULL for all of them.
   *
   * @return string[]
   *   Component labels, keyed by placement uuid.
   */
  public function leftovers(ComponentTreeItem $item, ?string $uuid = NULL): array {
    $found = [];
    $tree = $item->get('tree');
    assert($tree instanceof ComponentTreeStructure);
    foreach ($uuid === NULL ? $tree->getComponentInstanceUuids() : [$uuid] as $candidate) {
      $instance = $item->getComponent($candidate);
      if (!$instance || !($stored = $this->storedSamples($instance))) {
        continue;
      }
      // Stored is not shown: a prop can be hidden, or not printed at all.
      // Resolving the values renders too, so it needs the context as well.
      $html = (string) $this->renderer->executeInRenderContext(new RenderContext(), function () use ($item, $candidate) {
        $build = $item->renderComponent($candidate);
        return $this->renderer->render($build);
      });
      $text = $this->text($html);
      foreach ($stored as $sample => $isFile) {
        $sample = (string) $sample;
        if ($isFile ? str_contains($html, basename($sample)) : str_contains($text, $sample)) {
          $found[$candidate] = (string) $instance->label();
          break;
        }
      }
    }
    return $found;
  }

  /**
   * The samples a placement's stored values still hold.
   *
   * @param \Drupal\neo_alchemist\ComponentInstanceInterface $instance
   *   The placement.
   *
   * @return bool[]
   *   Whether the sample is a file, keyed by the sample.
   */
  private function storedSamples(ComponentInstanceInterface $instance): array {
    $found = [];
    $properties = $instance->getComponentSchema()['properties'] ?? [];
    $props = $instance->getValues()['props'] ?? [];
    foreach ($props['_aggregate']['value'] ?? $props as $name => $stored) {
      $schema = $properties[$name] ?? [];
      $samples = $this->samples($schema, $schema['examples'] ?? NULL);
      if (!$samples || !is_array($stored)) {
        continue;
      }
      $value = [$stored['value'] ?? $stored];
      array_walk_recursive($value, function ($leaf) use ($samples, &$found) {
        $leaf = is_string($leaf) ? $this->text($leaf) : '';
        if (isset($samples[$leaf])) {
          $found[$leaf] = $samples[$leaf];
        }
      });
    }
    return $found;
  }

  /**
   * Collects the text and files in an author's examples.
   *
   * @param array $schema
   *   The schema the examples belong to.
   * @param mixed $examples
   *   The examples.
   *
   * @return bool[]
   *   Whether the sample is a file, keyed by the sample.
   */
  private function samples(array $schema, mixed $examples): array {
    $type = $schema['ref'] ?? (is_array($schema['type'] ?? NULL) ? reset($schema['type']) : $schema['type'] ?? '');
    $definition = $this->shapeManager->getDefinition($type, FALSE);
    if (!empty($schema['examples_from_def']) || isset($schema['enum'])
      || ($definition && is_subclass_of($definition['class'], ComponentShapeStylePluginInterface::class))) {
      return [];
    }
    $samples = [];
    if (is_array($examples)) {
      foreach ($examples as $key => $example) {
        // A row's schema is `items`; a list around a single value is a
        // JSON Schema examples list, and its one entry is the value.
        $child = is_int($key) ? ($schema['items'] ?? array_diff_key($schema, ['examples' => 1])) : ($schema['properties'][$key] ?? []);
        $samples += $this->samples(array_diff_key($child, ['examples_from_def' => 1]), $example);
      }
      return $samples;
    }
    $isFile = in_array($type, self::FILES, TRUE);
    if (is_string($examples) && ($isFile || in_array($type, self::TEXT, TRUE))) {
      $sample = $this->text($examples);
      if ($sample !== '' && $examples !== ($schema['default'] ?? NULL)) {
        $samples[$sample] = $isFile;
      }
    }
    return $samples;
  }

  /**
   * Reduces markup to its text, so an editor's `<p>` does not hide a match.
   */
  private function text(string $markup): string {
    return trim((string) preg_replace('/\s+/u', ' ', Html::decodeEntities(strip_tags($markup))));
  }

  /**
   * Turns a shape id's segments into the path of its value.
   *
   * An id names a row's child before its row (`image~0`); the value nests them
   * the other way round.
   *
   * @param string[] $segments
   *   The id's segments, below the root prop.
   *
   * @return array
   *   The path within the prop's value.
   */
  private function valuePath(array $segments): array {
    $path = [];
    foreach ($segments as $segment) {
      if (ctype_digit($segment) && $path) {
        array_splice($path, -1, 0, [(int) $segment]);
      }
      else {
        $path[] = $segment;
      }
    }
    return $path;
  }

}
