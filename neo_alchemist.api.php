<?php

/**
 * @file
 * Hooks provided by the Neo | Alchemist module.
 */

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\neo_alchemist\Shape\ComponentShapePluginInterface;
use Drupal\neo_alchemist\Entity\Component;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alter the render build and cacheability of every Neo Alchemist component.
 *
 * Invoked once per component instance as its render array is built in
 * \Drupal\neo_alchemist\Entity\Component::toRenderable(), before any Alchemist
 * preview wrapper is applied, so $build['#props'] holds the raw component
 * props. It only runs on a cache miss (the component build is not itself
 * render-cached).
 *
 * Both module implementations and the active theme chain's implementations are
 * invoked (modules first, then the active theme). Because components are
 * authored in themes, a theme's own .theme file is the natural home for a
 * component-specific alter; use a module for cross-cutting concerns that apply
 * regardless of the active theme.
 *
 * Because this fires for EVERY component on the page, prefer the
 * component-specific variant hook_neo_component_build_BASE_ID_alter() whenever
 * you only care about one component — it runs no code for the others.
 *
 * To change cacheability, mutate $cacheability; do NOT write to
 * $build['#cache'] directly, as it is overwritten when the component's
 * cacheable metadata is applied to the build.
 *
 * @param array $build
 *   The component render array: a '#type' => 'component' element with '#props'
 *   and (optionally) '#slots'. A slot's value is keyed by each item's resolved
 *   Twig key, not by its config UUID — and is a single 'inline_template'
 *   element instead when the component ships a slots/<slot>.twig.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   The component's cacheable metadata. Add cache tags/contexts or tighten
 *   max-age here; it is applied to $build and bubbles up to the page.
 * @param \Drupal\neo_alchemist\Entity\Component $component
 *   The component config entity being rendered. Use $component->isPreview() to
 *   detect the Alchemist editor preview and $component->getComponentId() for
 *   the SDC id (e.g. "front:bottom").
 *
 * @see \Drupal\neo_alchemist\Entity\Component::toRenderable()
 * @see hook_neo_component_build_BASE_ID_alter()
 */
function hook_neo_component_build_alter(array &$build, CacheableMetadata $cacheability, Component $component): void {
  // Example: tag every component with the config entity it was built from so
  // editing the component invalidates rendered pages.
  $cacheability->addCacheTags(['neo_component:' . $component->id()]);
}

/**
 * Alter the build and cacheability of one specific Neo Alchemist component.
 *
 * This is the same as hook_neo_component_build_alter() but scoped to a single
 * component, and is the performance-friendly way to target one: it runs only
 * for that component, not for every component on the page.
 *
 * BASE_ID is the component's SDC id with every run of non-alphanumeric
 * characters replaced by a single underscore. For "front:bottom" the hook is
 * hook_neo_component_build_front_bottom_alter().
 *
 * @param array $build
 *   The component render array.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   The component's cacheable metadata.
 * @param \Drupal\neo_alchemist\Entity\Component $component
 *   The component config entity being rendered.
 *
 * @see hook_neo_component_build_alter()
 */
function hook_neo_component_build_BASE_ID_alter(array &$build, CacheableMetadata $cacheability, Component $component): void {
  // Example: the component prints the current year, so keep pages that include
  // it cacheable only until the calendar year turns over. Pages still cache all
  // year, then rebuild once at the boundary.
  $now = new DrupalDateTime('now');
  $next_year = new DrupalDateTime(($now->format('Y') + 1) . '-01-01 00:00:00');
  $seconds = $next_year->getTimestamp() - $now->getTimestamp();
  $cacheability->setCacheMaxAge(Cache::mergeMaxAges($cacheability->getCacheMaxAge(), $seconds));
}

/**
 * Alter each item produced by the "menu" component value provider.
 *
 * Invoked once per menu item (recursively, children included) as
 * \Drupal\neo_alchemist\Plugin\ComponentValue\MenuValue::buildItems() maps the
 * built menu tree onto the `menu` prop shape. $entry already carries the
 * documented item keys (title, description, icon, url, below) plus the
 * runtime menu-state flags (in_active_trail, is_expanded, is_collapsed).
 *
 * Any extra keys added here survive into the component prop and are available
 * in the component's twig — the menu item JSON schema does not forbid
 * additional properties. Set $entry to NULL to drop the item from the value
 * entirely.
 *
 * Add cacheability for anything the outcome depends on via
 * $shape->addCacheableDependency(); it bubbles into the component build.
 *
 * @param array|null $entry
 *   The mapped menu item value. Keys: title, description, icon,
 *   in_active_trail, is_expanded, is_collapsed, url (title/uri/options) and,
 *   when the item has children, below (nested items of the same shape,
 *   already altered). Set to NULL to drop the item.
 * @param array $item
 *   The source item from MenuLinkTree::build()'s #items, including
 *   original_link (\Drupal\Core\Menu\MenuLinkInterface) and the
 *   \Drupal\Core\Url object under 'url'. Treat as read-only context.
 * @param \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface $shape
 *   The shape the value is being provided for; use it to add cacheable
 *   dependencies.
 *
 * @see \Drupal\neo_alchemist\Plugin\ComponentValue\MenuValue
 */
function hook_neo_alchemist_menu_value_item_alter(?array &$entry, array $item, ComponentShapePluginInterface $shape): void {
  // Example: expose a per-link option (stored in the link's options array,
  // e.g. by a form alter on the menu link edit form) to the component twig.
  if (!empty($entry['url']['options']['badge'])) {
    $entry['badge'] = $entry['url']['options']['badge'];
  }
}

/**
 * Alter the Alchemist component fields applicable to a specific entity.
 *
 * Invoked from neo_alchemist_entity_component_field_definitions() everywhere
 * Alchemist enumerates an entity's component tree fields: the entity "Layout"
 * route (redirect target and picker table), its title, and the field lookup
 * used for token/image resolution. It lets modules narrow which of an
 * entity's component tree fields apply to that particular entity — e.g.
 * neo_alchemist_taxonomy reduces a taxonomy term's level fields to the single
 * field matching the term's hierarchy level.
 *
 * Implementations must only REMOVE entries; adding definitions here is not
 * supported (rendering and access still operate on the entity's real fields).
 *
 * Note this hook does not affect rendering or route access by itself — hide
 * fields from display via field view access (hook_entity_field_access()) and
 * direct URLs to any field's editor keep working as an escape hatch.
 *
 * @param \Drupal\neo_alchemist\ComponentFieldConfigInterface[] $fieldDefinitions
 *   The component field definitions applicable to the entity, keyed by field
 *   name. Depending on the caller, the set may already be limited to fields
 *   that allow per-entity customization — that set includes hybrid fields
 *   (fields whose default layout contains entity-customizable regions; see
 *   \Drupal\neo_alchemist\ComponentFieldConfigInterface::isHybrid()).
 * @param \Drupal\Core\Entity\ContentEntityInterface $entity
 *   The entity the fields belong to.
 *
 * @see neo_alchemist_entity_component_field_definitions()
 */
function hook_neo_alchemist_entity_component_fields_alter(array &$fieldDefinitions, ContentEntityInterface $entity): void {
  // Example: on taxonomy terms, keep only the field named for the term's
  // vocabulary.
  if ($entity->getEntityTypeId() === 'taxonomy_term') {
    $fieldDefinitions = array_intersect_key($fieldDefinitions, ['field_' . $entity->bundle() => TRUE]);
  }
}

/**
 * Supplies a representative entity for a field-config component preview.
 *
 * A field-config component (e.g. a per-bundle or per-level component tree) is
 * previewed against a new, empty placeholder entity of the target bundle — it
 * has no id, field values, or references, so entity-driven value providers
 * resolve to nothing. This hook lets a module swap in a representative saved
 * entity so the preview reflects real content, matching the front end.
 *
 * Only fires in preview (Component::isPreview()), when the host entity is a new
 * placeholder and no preview entity was explicitly chosen. Implementations
 * should leave $entity untouched when it is already set (another module won) or
 * when they have no representative entity to offer.
 *
 * @param \Drupal\Core\Entity\ContentEntityInterface|null $entity
 *   The preview entity to use, by reference. NULL until an implementation sets
 *   it; must be a saved (non-new) entity of the placeholder's type and bundle.
 * @param array $context
 *   Associative array with:
 *   - 'component': the ComponentInstanceInterface being previewed.
 *   - 'field_definition': the ComponentFieldConfigInterface.
 *   - 'placeholder': the new placeholder host ContentEntityInterface.
 *
 * @see \Drupal\neo_alchemist\Entity\ComponentInstanceBase::getTargetEntity()
 */
function hook_neo_alchemist_preview_entity_alter(?ContentEntityInterface &$entity, array $context): void {
  // Example: preview a per-level taxonomy tree against a sample term.
  if ($entity) {
    return;
  }
  $placeholder = $context['placeholder'];
  if ($placeholder->getEntityTypeId() === 'taxonomy_term') {
    $ids = \Drupal::entityQuery('taxonomy_term')
      ->accessCheck(TRUE)
      ->condition('vid', $placeholder->bundle())
      ->range(0, 1)
      ->execute();
    if ($ids) {
      $entity = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load(reset($ids));
    }
  }
}

/**
 * Alters which entity a field binding follows through a reference field.
 *
 * When a value provider binds a prop through a reference path, for example
 * `variations.field_media` on a product, the walk follows the first
 * referenced entity (delta 0). This hook lets a module substitute the entity
 * the walk continues from: Commerce's selected variation instead of the first
 * one, the current translation, the newest revision. Set $target to NULL to
 * end the walk with no value.
 *
 * Add whatever the choice depends on to $cacheability (a cache context for a
 * query argument, the substitute's tags): it is the cacheability of the prop
 * being resolved, and so of the component that renders it. Invoked for
 * modules only, once per reference step, every time a binding resolves, so
 * return early for fields you do not own. Both matchers ask it: field keys
 * resolved by MatcherField (entity, headings, render fields) and reference
 * paths walked by MatcherReference (entity_reference lists such as a
 * gallery bound to `variations.field_media:entity`).
 *
 * @param \Drupal\Core\Entity\EntityInterface|null $target
 *   The entity the walk continues from, by reference. Starts as the field's
 *   first referenced entity, or NULL when it has none.
 * @param \Drupal\Core\Field\EntityReferenceFieldItemListInterface $field
 *   The reference field being walked through; getEntity() is its host.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   The cacheability of the value being resolved.
 *
 * @see \Drupal\neo_alchemist\Match\MatcherBase::referencedEntity()
 */
function hook_neo_alchemist_reference_alter(?EntityInterface &$target, EntityReferenceFieldItemListInterface $field, CacheableMetadata $cacheability): void {
  // Example: follow the newest referenced entity instead of the first.
  if ($field->getName() !== 'field_related' || $field->isEmpty()) {
    return;
  }
  $entities = $field->referencedEntities();
  $target = end($entities) ?: NULL;
}

/**
 * Alters the background utilities that participate in seam collapsing.
 *
 * Two vertically-adjacent sections drop the doubled spacing between them when
 * they render the same background colour. At build time every
 * (scheme × surface) context is resolved to the neo_color token value it
 * would paint with and contexts are grouped by colour; each group gets one
 * collapse rule. This hook declares which background utilities count as a
 * section surface and which colour token each one renders with.
 *
 * A section painting a background that is not in this map never collapses,
 * which fails safe: a doubled gap rather than two mismatched colours
 * overlapping. Add a utility here when a theme paints its sections with
 * something outside the default vocabulary.
 *
 * @param array<string, string> $surfaces
 *   Neo_color token names keyed by background utility class (no leading dot),
 *   by reference.
 *
 * @see \Drupal\neo_alchemist\EventSubscriber\NeoBuildInlineEventSubscriber
 */
function hook_neo_alchemist_component_bg_surfaces_alter(array &$surfaces): void {
  // Example: this theme paints some sections with a fixed brand shade.
  $surfaces['bg-secondary-600'] = '--color-secondary-600';
}

/**
 * Alters the page background colour used for transparent sections.
 *
 * A section root that paints no background of its own (`neo-section` without
 * `component-bg`) shows the page background through it, so seam collapsing
 * treats it as a member of the page background's colour group. The value
 * defaults to the neutral surface token (`--color-neutral-0`, an "R G B"
 * triplet string as emitted by neo_color). A theme painting its page canvas
 * with a different colour should alter this to match — or set it to an empty
 * string to exclude transparent sections from collapsing entirely.
 *
 * @param string $pageBg
 *   The page background colour value, by reference. Compared verbatim against
 *   neo_color token values, so it must use the same "R G B" format.
 *
 * @see \Drupal\neo_alchemist\EventSubscriber\NeoBuildInlineEventSubscriber
 */
function hook_neo_alchemist_page_background_alter(string &$pageBg): void {
  // Example: this theme paints the page canvas with neutral-100.
  $pageBg = '245 245 245';
}

/**
 * Alter the discovered component shape definitions.
 *
 * The standard plugin-definition alter for `neo_component_shape`, listed here
 * because one of its uses is not obvious: the `text_keys` and `text_markup`
 * properties of the ComponentShape attribute say which parts of a shape's
 * value are human-readable text, and this is how a site corrects that for a
 * shape it does not own.
 *
 * A shape ordinarily declares this itself, on the attribute, because which of
 * its value keys carry words is a fact about that shape's schema. Reach for
 * the alter when a shape from another module gets it wrong for how this site
 * uses it.
 *
 * @param array $definitions
 *   The shape definitions, keyed by shape id.
 *
 * @see \Drupal\neo_alchemist\Attribute\ComponentShape::$text_keys
 */
function hook_neo_component_shape_info_alter(array &$definitions): void {
  // Example: this site's icon shape stores a label worth searching for,
  // where the shipped shape treats the whole value as a machine name.
  if (isset($definitions['icon'])) {
    $definitions['icon']['text_keys'] = ['label'];
  }
}

/**
 * Alter the discovered component value definitions.
 *
 * The standard plugin-definition alter for `neo_component_value`.
 *
 * Note that which entity fields a value plugin reads is *not* set here — that
 * is declared by the plugin class implementing
 * ComponentValueFieldSourceInterface, because only the plugin knows what its
 * own settings keys mean.
 *
 * @param array $definitions
 *   The value plugin definitions, keyed by plugin id.
 *
 * @see \Drupal\neo_alchemist\Value\ComponentValueFieldSourceInterface
 */
function hook_neo_component_value_info_alter(array &$definitions): void {
  // Example: hide a provider this site has no use for.
  unset($definitions['read_time']);
}

/**
 * Alter what the editor refuses to load.
 *
 * Every screen of the alchemist editor drops the attachments listed here
 * before the page is built: analytics, tag managers, session recorders and
 * support widgets, which have nothing to measure on an authoring screen and
 * are not free there. A tag manager is the one worth naming — it is a loader,
 * so dropping its library drops every vendor a site has configured behind it.
 *
 * The shipped list names what neo_alchemist knows about. Add to it for
 * anything else a site loads: there is no reliable way to recognise a tracker
 * from its library definition, because a tag manager's own file is local and
 * injects its vendors at runtime.
 *
 * Only the editor calls this. The rendered site is untouched, so a tag keeps
 * firing everywhere visitors actually are.
 *
 * @param array $suppressed
 *   An array with two keys:
 *   - library: library ids ("provider/name") to drop from the page.
 *   - drupalSettings: top-level drupalSettings keys to drop with them.
 *
 * @see neo_alchemist_suppressed_attachments()
 * @see neo_alchemist_route_is_alchemist_editor()
 */
function hook_neo_alchemist_suppressed_attachments_alter(array &$suppressed): void {
  // Example: this site loads a heatmap recorder directly rather than through
  // its tag manager, so the editor has to be told about that one by name.
  $suppressed['library'][] = 'my_analytics/hotjar';
  $suppressed['drupalSettings'][] = 'hotjar';

  // Example: keep the support widget, which this site's editors use to report
  // problems with the page they are building.
  $suppressed['library'] = array_diff($suppressed['library'], ['markerio/markerio']);
}

/**
 * @} End of "addtogroup hooks".
 */
