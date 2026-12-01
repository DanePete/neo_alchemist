<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure;
use Drupal\neo_alchemist\Plugin\ComponentShape\SlugShape;
use Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\neo_alchemist\Shape\ComponentShapeStylePluginInterface;
use Drupal\neo_alchemist\Shape\ExampleSeedRule;

/**
 * Lists the props whose placements relied on their author's examples.
 *
 * From neo_alchemist 3.0 a placement starts from a prop's `default` and never
 * from its `examples`, which fill previews only. Under 2.x an author's
 * examples were a placement's default wherever it stored nothing for the
 * prop, and sites used that both on purpose (a style's starting value, an
 * alt text, a fixed link) and by accident (placehold.co images, "Example
 * title"). This resolves every placement on the site under both rules and
 * reports each component prop whose value changes, so the site can give the
 * intended ones a `default:` (ComponentYmlDefaultWriter) before it deploys.
 *
 * Every content entity with a component tree field is read, which covers
 * entity layouts and locked and hybrid field default layouts (resolved on
 * their entities). A bundle with such a field but no saved entity is read as
 * a new, unsaved entity of that bundle: that is how an Alchemist block
 * renders its layout, and it covers a layout no content uses yet. Nothing is
 * saved.
 *
 * @see \Drupal\neo_alchemist\Shape\ExampleSeedRule
 * @see \Drupal\neo_alchemist\ComponentYmlDefaultWriter
 */
final class ExampleDefaultsReport {

  /**
   * Patterns that mark an example value as scaffolding.
   */
  private const SCAFFOLDING = '/placehold\.co|example\.com|Example (?:title|supertitle|subtitle|image|alt|link)|Duis in neque|lorem ipsum/i';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly RendererInterface $renderer,
  ) {}

  /**
   * Collects the props whose placements change.
   *
   * @param string|null $sdcId
   *   Only this SDC (e.g. `front:hero_s1`), or NULL for all.
   * @param callable|null $progress
   *   Called once per entity read, for a progress bar.
   *
   * @return array<string, array>
   *   Rows keyed `<sdc id>.<prop>`: `sdc`, `prop`, `kind` (style|content),
   *   `placements` (int), `entries` (library entry ids), `sample` (label and
   *   path of the first page), `scaffolding` (bool), `example` (the value the
   *   first placement took under 2.x) and `now` (its value under 3.0), both
   *   abbreviated.
   */
  public function collect(?string $sdcId = NULL, ?callable $progress = NULL): array {
    // One whole pass per rule, with caches cleared in between. Shapes and the
    // field default layouts they inherit from are memoised on statically
    // cached entities, so a value resolved under one rule must never be
    // reused under the other: interleaving the two per entity gave answers
    // that depended on which rule happened to build a cache first.
    $legacy = ExampleSeedRule::legacy(fn () => $this->pass($progress));
    $this->resetCaches();
    $current = $this->pass($progress);
    $this->resetCaches();

    $rows = [];
    foreach ($current as $key => $placement) {
      if ($sdcId !== NULL && $placement['sdc'] !== $sdcId) {
        continue;
      }
      $before = $legacy[$key]['values'] ?? [];
      foreach ($placement['props'] as $prop => $kind) {
        $old = $before[$prop] ?? NULL;
        if ($old === ($placement['values'][$prop] ?? NULL)) {
          continue;
        }
        $rowKey = $placement['sdc'] . '.' . $prop;
        $row = &$rows[$rowKey];
        $row ??= [
          'sdc' => $placement['sdc'],
          'prop' => $prop,
          'kind' => $kind,
          'placements' => 0,
          'entries' => [],
          'sample' => $placement['label'],
          'scaffolding' => FALSE,
          'example' => $this->abbreviate($old),
          'now' => $this->abbreviate($placement['values'][$prop] ?? NULL),
        ];
        $row['placements']++;
        $row['entries'][$placement['entry']] = $placement['entry'];
        $row['scaffolding'] = $row['scaffolding'] || (bool) preg_match(self::SCAFFOLDING, (string) json_encode($old));
        unset($row);
      }
    }
    ksort($rows);
    return $rows;
  }

  /**
   * Resolves every placement on the site under the rule in force.
   *
   * @return array<string, array>
   *   Placements keyed by source and placement key; see ::resolve().
   */
  private function pass(?callable $progress): array {
    $placements = [];
    foreach ($this->sources() as $index => [$fieldNames, $load]) {
      // Anchors are unique per page, and each entity is a page of its own.
      SlugShape::resetSlugs();
      foreach ($this->resolve($load(), $fieldNames) as $key => $placement) {
        $placements["$index:$key"] = $placement;
      }
      if ($progress) {
        $progress();
      }
    }
    return $placements;
  }

  /**
   * Clears the static caches a resolved value can hide in.
   */
  private function resetCaches(): void {
    foreach (['field_config', 'base_field_override', 'neo_component'] as $entityType) {
      if ($this->entityTypeManager->hasDefinition($entityType)) {
        $this->entityTypeManager->getStorage($entityType)->resetCache();
      }
    }
    foreach (array_keys($this->entityFieldManager->getFieldMapByFieldType('neo_component_tree')) as $entityType) {
      $this->entityTypeManager->getStorage($entityType)->resetCache();
    }
    $this->entityFieldManager->clearCachedFieldDefinitions();
    drupal_static_reset();
  }

  /**
   * How many entities collect() will read, for a progress bar.
   *
   * Each is read once per rule.
   */
  public function count(): int {
    return 2 * iterator_count($this->sources());
  }

  /**
   * Every entity to read: each saved one, and one new one per empty bundle.
   *
   * Keys are stable across calls, so a placement read in one pass is found
   * again in the next.
   *
   * @return \Generator<string, array{0: string[], 1: callable}>
   *   Keyed by entity type and id (or bundle, for a new entity): the entity
   *   type's tree field names, and a callable returning a fresh copy of the
   *   entity each time it is called.
   */
  private function sources(): \Generator {
    foreach ($this->entityFieldManager->getFieldMapByFieldType('neo_component_tree') as $entityType => $fields) {
      $fieldNames = array_keys($fields);
      $storage = $this->entityTypeManager->getStorage($entityType);
      foreach ($storage->getQuery()->accessCheck(FALSE)->execute() as $id) {
        $load = function () use ($storage, $id) {
          $storage->resetCache([$id]);
          return $storage->load($id);
        };
        yield "$entityType:$id" => [$fieldNames, $load];
      }
      $bundleKey = $this->entityTypeManager->getDefinition($entityType)->getKey('bundle');
      if (!$bundleKey) {
        continue;
      }
      $bundles = array_unique(array_merge(...array_values(array_map(fn (array $field) => $field['bundles'], $fields))));
      foreach ($bundles as $bundle) {
        $used = (int) $storage->getQuery()->accessCheck(FALSE)->condition($bundleKey, $bundle)->count()->execute();
        if (!$used) {
          yield "$entityType:new:$bundle" => [$fieldNames, fn () => $storage->create([$bundleKey => $bundle])];
        }
      }
    }
  }

  /**
   * Resolves every placement on one entity.
   *
   * @param mixed $entity
   *   The entity, freshly loaded or created.
   * @param string[] $fieldNames
   *   Its component tree fields.
   *
   * @return array<string, array>
   *   Keyed by field, delta and instance uuid: `sdc`, `entry`, `label`,
   *   `props` (prop name => style|content) and `values` (comparable).
   */
  private function resolve(mixed $entity, array $fieldNames): array {
    if (!$entity instanceof ContentEntityInterface) {
      return [];
    }
    if ($entity->isNew()) {
      $label = sprintf('%s.%s layout', $entity->getEntityTypeId(), $entity->bundle());
    }
    else {
      $label = (string) $entity->label();
      if ($entity->hasLinkTemplate('canonical')) {
        $label .= ' (' . $entity->toUrl()->toString() . ')';
      }
    }
    $placements = [];
    foreach ($fieldNames as $fieldName) {
      if (!$entity->hasField($fieldName)) {
        continue;
      }
      foreach ($entity->get($fieldName) as $delta => $item) {
        if (!$item instanceof ComponentTreeItem) {
          continue;
        }
        foreach ($this->instanceUuids($item) as $uuid) {
          $component = $item->getComponent($uuid);
          if (!$component) {
            continue;
          }
          // As rendering does: hydration builds every nested shape before the
          // values are read, and building a child can feed its starting value
          // into the parent's (an image's `alt` example filling a stored logo
          // that has none). Reading the values alone missed that.
          // @see \Drupal\neo_alchemist\Plugin\DataType\ComponentTreeHydrated
          $values = $this->renderer->executeInRenderContext(new RenderContext(), function () use ($component) {
            $component->getPropShapesAll(NULL, TRUE);
            return $component->getPropValues();
          });
          $props = [];
          foreach ($component->getPropShapes() as $name => $shape) {
            $props[$name] = $shape instanceof ComponentShapeStylePluginInterface ? 'style' : 'content';
          }
          $placements["$fieldName:$delta:$uuid"] = [
            'sdc' => (string) $component->getComponentId(),
            'entry' => (string) $component->id(),
            'label' => $label,
            'props' => $props,
            'values' => $this->comparable($values),
          ];
        }
      }
    }
    return $placements;
  }

  /**
   * The instance uuids a tree item stores.
   *
   * @return string[]
   *   The uuids.
   */
  private function instanceUuids(ComponentTreeItem $item): array {
    // From the tree structure, as rendering reads it: reading the item's raw
    // value first left a locked default layout resolving differently.
    $tree = $item->get('tree');
    return $tree instanceof ComponentTreeStructure ? array_map('strval', $tree->getComponentInstanceUuids()) : [];
  }

  /**
   * Reduces resolved values to something that compares by content.
   *
   * Markup, attributes and other objects become their string form, and a map's
   * keys are sorted: the two rules can build the same value in a different
   * key order, which is not a change anyone sees.
   */
  private function comparable(mixed $value): mixed {
    if (is_array($value)) {
      $value = array_map([$this, 'comparable'], $value);
      if (!array_is_list($value)) {
        ksort($value);
      }
      return $value;
    }
    if (is_object($value)) {
      return $value instanceof \Stringable ? (string) $value : get_class($value);
    }
    return $value;
  }

  /**
   * A short, single-line rendering of a value for the report.
   */
  private function abbreviate(mixed $value): string {
    $json = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return mb_strlen($json) > 80 ? mb_substr($json, 0, 77) . '...' : $json;
  }

}
