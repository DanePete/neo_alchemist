<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure;
use Drupal\neo_alchemist\Plugin\Field\NeoComponentTreeList;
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
 * Every content entity of a bundle with a component tree field is read, which
 * covers entity layouts and locked and hybrid field default layouts (resolved
 * on their entities). A bundle with such a field but no saved entity is read
 * as a new, unsaved entity of that bundle: that is how an Alchemist block
 * renders its layout, and it covers a layout no content uses yet. Nothing is
 * saved.
 *
 * Resolving is the slow part, and a site can hold tens of thousands of
 * entities that all render one field default layout. Those are resolved once
 * per group that can tell them apart (see ::signature()), and the one
 * resolved stands for the rest in the placement counts. Entities that store
 * a layout of their own are always resolved one by one.
 *
 * @see \Drupal\neo_alchemist\Shape\ExampleSeedRule
 * @see \Drupal\neo_alchemist\ComponentYmlDefaultWriter
 */
final class ExampleDefaultsReport {

  /**
   * Patterns that mark an example value as scaffolding.
   */
  private const SCAFFOLDING = '/placehold\.co|example\.com|Example (?:title|supertitle|subtitle|image|alt|link)|Duis in neque|lorem ipsum/i';

  /**
   * The progress stage in which entities are loaded and grouped.
   */
  public const STAGE_SCAN = 'scan';

  /**
   * The progress stage in which entities are resolved, once per rule.
   */
  public const STAGE_RESOLVE = 'resolve';

  /**
   * How many entities are loaded at a time while grouping.
   */
  private const SCAN_CHUNK = 50;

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
   *   Called once per step with the stage (self::STAGE_SCAN while entities
   *   are grouped, self::STAGE_RESOLVE while they are resolved) and how many
   *   steps that stage has, for a progress bar.
   * @param bool $every
   *   TRUE to resolve every entity, instead of one for each group of entities
   *   that share a field default layout.
   *
   * @return array<string, array>
   *   Rows keyed `<sdc id>.<prop>`: `sdc`, `prop`, `kind` (style|content),
   *   `placements` (int, counting every entity a resolved one stands for),
   *   `entries` (library entry ids), `sample` (label and path of the first
   *   page), `scaffolding` (bool), `example` (the value the first placement
   *   took under 2.x) and `now` (its value under 3.0), both abbreviated.
   */
  public function collect(?string $sdcId = NULL, ?callable $progress = NULL, bool $every = FALSE): array {
    $sources = $this->sources($every, $progress);
    $total = 2 * count($sources);
    $step = $progress ? fn () => $progress(self::STAGE_RESOLVE, $total) : NULL;

    // One whole pass per rule, with caches cleared in between. Shapes and the
    // field default layouts they inherit from are memoised on statically
    // cached entities, so a value resolved under one rule must never be
    // reused under the other: interleaving the two per entity gave answers
    // that depended on which rule happened to build a cache first.
    $legacy = ExampleSeedRule::legacy(fn () => $this->pass($sources, $step));
    $this->resetCaches();
    $current = $this->pass($sources, $step);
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
        $row['placements'] += $placement['weight'];
        $row['entries'][$placement['entry']] = $placement['entry'];
        $row['scaffolding'] = $row['scaffolding'] || (bool) preg_match(self::SCAFFOLDING, (string) json_encode($old));
        unset($row);
      }
    }
    ksort($rows);
    return $rows;
  }

  /**
   * Resolves every source's placements under the rule in force.
   *
   * @param array<string, array> $sources
   *   The entities to resolve; see ::sources().
   * @param callable|null $step
   *   Called once per entity resolved.
   *
   * @return array<string, array>
   *   Placements keyed by source and placement key; see ::resolve(). Each
   *   also carries `weight`, the number of entities its source stands for.
   */
  private function pass(array $sources, ?callable $step): array {
    $placements = [];
    foreach ($sources as $index => $source) {
      $storage = $this->entityTypeManager->getStorage($source['type']);
      if (isset($source['id'])) {
        $storage->resetCache([$source['id']]);
        $entity = $storage->load($source['id']);
      }
      else {
        $entity = $storage->create($source['values']);
      }
      // Anchors are unique per page, and each entity is a page of its own.
      SlugShape::resetSlugs();
      foreach ($this->resolve($entity, $source['fields']) as $key => $placement) {
        $placements["$index:$key"] = $placement + ['weight' => $source['weight']];
      }
      if ($step) {
        $step();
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
   * Every entity to resolve: saved ones, and one new one per empty bundle.
   *
   * Only bundles that carry a tree field are read: a tree field on one node
   * type says nothing about the others, and loading every node for it made
   * the report take hours on a large site.
   *
   * Unless $every is set, the saved entities are loaded once here to find
   * the ones that render nothing but a field default layout, and those are
   * grouped by ::signature(): the first of a group is resolved and counts
   * for all of it.
   *
   * @param bool $every
   *   TRUE to list every entity on its own, without loading any.
   * @param callable|null $progress
   *   The callable collect() was given.
   *
   * @return array<string, array>
   *   Keyed by entity type and id (or bundle, for a new entity), which is
   *   stable from one pass to the next: `type`, `fields` (the entity type's
   *   tree field names), `weight` (how many entities this one stands for)
   *   and either `id` or, for a new entity, the `values` to create it from.
   */
  private function sources(bool $every, ?callable $progress): array {
    $types = [];
    $total = 0;
    foreach ($this->entityFieldManager->getFieldMapByFieldType('neo_component_tree') as $entityType => $fields) {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $bundleKey = $this->entityTypeManager->getDefinition($entityType)->getKey('bundle');
      $bundles = array_values(array_unique(array_merge(...array_values(array_map(fn (array $field) => $field['bundles'], $fields)))));
      $query = $storage->getQuery()->accessCheck(FALSE);
      if ($bundleKey && $bundles) {
        $query->condition($bundleKey, $bundles, 'IN');
      }
      $ids = array_values($query->execute());
      $total += count($ids);
      $types[$entityType] = [array_keys($fields), $bundleKey, $bundles, $ids];
    }

    $sources = [];
    foreach ($types as $entityType => [$fieldNames, $bundleKey, $bundles, $ids]) {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $source = ['type' => $entityType, 'fields' => $fieldNames, 'weight' => 1];
      if ($every) {
        foreach ($ids as $id) {
          $sources["$entityType:$id"] = $source + ['id' => $id];
        }
      }
      else {
        $groups = [];
        foreach (array_chunk($ids, self::SCAN_CHUNK) as $chunk) {
          foreach ($storage->loadMultiple($chunk) as $id => $entity) {
            $signature = $entity instanceof ContentEntityInterface ? $this->signature($entity, $fieldNames) : NULL;
            if ($signature !== NULL && isset($groups[$signature])) {
              $sources[$groups[$signature]]['weight']++;
            }
            else {
              $sources["$entityType:$id"] = $source + ['id' => $id];
              if ($signature !== NULL) {
                $groups[$signature] = "$entityType:$id";
              }
            }
            if ($progress) {
              $progress(self::STAGE_SCAN, $total);
            }
          }
          // Tens of thousands of entities pass through here: keep none.
          $storage->resetCache($chunk);
        }
      }
      if (!$bundleKey) {
        continue;
      }
      foreach ($bundles as $bundle) {
        $used = (int) $storage->getQuery()->accessCheck(FALSE)->condition($bundleKey, $bundle)->count()->execute();
        if (!$used) {
          $sources["$entityType:new:$bundle"] = $source + ['values' => [$bundleKey => $bundle]];
        }
      }
    }
    return $sources;
  }

  /**
   * What tells one entity rendering a field default layout from another.
   *
   * Entities that store nothing for any of their tree fields all render the
   * layout their bundle's field config holds, so its placements are the same
   * components with the same stored values. What still differs is the data
   * its bound props read from the entity, and a starting value only shows
   * where that data is missing: so two such entities of one bundle with the
   * same fields filled in resolve to the same report rows.
   *
   * That is exact for a prop bound to one of the entity's own fields. It can
   * miss a difference further away (an image prop bound to a media field
   * that is filled on both, where only one of the media has an alt text),
   * which is what resolving every entity is for.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string[] $fieldNames
   *   Its entity type's tree fields.
   *
   * @return string|null
   *   The signature, or NULL when the entity stores a layout of its own
   *   (custom, or hybrid with content in a custom region) and has to be
   *   resolved itself.
   */
  private function signature(ContentEntityInterface $entity, array $fieldNames): ?string {
    $filled = [];
    // Computed fields are skipped: asking one whether it is empty computes
    // it, and nothing stored tells two entities apart by it.
    foreach ($entity->getFields(FALSE) as $name => $items) {
      if (in_array($name, $fieldNames, TRUE)) {
        if ($items instanceof NeoComponentTreeList && !$items->isDefault()) {
          return NULL;
        }
        continue;
      }
      if (!$items->isEmpty()) {
        $filled[] = $name;
      }
    }
    return $entity->bundle() . ':' . implode(',', $filled);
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
