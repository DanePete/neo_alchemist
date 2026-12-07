---
name: neo-alchemist-dev
description: Understand and modify the neo_alchemist MODULE internals (PHP) — the neo_component config entity, the ComponentShape/prop-def plugin system, slots/filters/access plugins, the render pipeline, services, and Drush commands. Use when editing files under web/modules/contrib/neo_alchemist/src, adding a ComponentShape/prop-def/slot/filter/Drush command, or debugging how Alchemist renders/previews a component. NOT for authoring page-building components in a theme (*.component.yml / *.twig) — use the neo-component skill for that.
allowed-tools: Read, Write, Edit, Glob, Grep, Bash
---

# Developing the neo_alchemist module

This skill is for working on **neo_alchemist's own code**. If you're building a
component in a theme (`web/themes/*/components/*`), stop — that's the **neo-component**
skill.

> **Authoritative deep reference:** [web/modules/contrib/neo_alchemist/ARCHITECTURE.md](web/modules/contrib/neo_alchemist/ARCHITECTURE.md)
> covers the entity, plugin systems, render pipeline, services, routing, and every
> extension point in full. Read it before non-trivial work. This skill is the fast map.

## Mental model

Alchemist is a thin layer over **Drupal SDC**. A **`neo_component` config entity**
([src/Entity/Component.php](web/modules/contrib/neo_alchemist/src/Entity/Component.php))
wraps an SDC that declares `neo: true` and stores the editor config (props, slots,
filters, access, values) layered on top. `Component::toRenderable()` turns it into a
`#type: component` render array (`#component` / `#props` / `#slots`), adding the
`neoId` / `neoUuid` / `neoIsPreview` props. Two worlds share the entity: **saved**
components and **transient previews** built from the SDC's `examples` via
`neo_alchemist.preview_builder` (`ComponentPreviewBuilder::build($id, $preview)`).

## Where things live (`src/`)

| Area | Location / service |
|---|---|
| Config entity | `src/Entity/Component.php` (type `neo_component`) |
| Prop shapes | `src/Plugin/ComponentShape/` + base `src/ComponentShapePluginBase.php` + `#[ComponentShape]` (`src/Attribute/`) → `plugin.manager.neo_component_shape` |
| Prop-defs (declarative) | `neo_alchemist.neo_component_prop_defs.yml` → `plugin.manager.neo_component_prop_def` |
| Slots / Filters / Access / Value | `src/Plugin/Component{Slot,Filter,Access,Value}/` → matching `plugin.manager.neo_component_*` |
| Field embedding | `src/Plugin/Field/FieldType/ComponentTreeItem` (field type) + `src/Plugin/Field/NeoComponentTreeList` (list class: mode resolution, hybrid merge/strip) + `src/Plugin/Field/{FieldWidget/ComponentTreeWidget,FieldFormatter/ComponentTreeFormatter}` |
| Render | `src/Render/ComponentPageRenderer.php` (`neo_component_page_renderer`) |
| The page's one H1 | `src/PageHeading.php` (`neo_alchemist.page_heading`) + `src/HeadingTag.php` (pure source checks) — see "The page's one H1" |
| Preview | `src/ComponentPreviewBuilder.php`, `src/Controller/SdcPreviewController.php` |
| Ejectable components | `src/ThemeComponentInstaller.php` (`neo_alchemist.theme_component_installer`) — sweeps every module component declaring `neo_install: true` into the site's theme (`installAll()`), then `claimComponent($default, $configName, $key, $theme = NULL)` repoints that module's settings key at the theme copy, but only while the key still holds the shipped default; returns `claimed` / `kept` / `unavailable`. A module shipping an ejectable component calls that one method from `hook_modules_installed()` and `hook_themes_installed()` — see `neo_commerce`, `neo_search`. It writes the **consumer's** config object, which is ADR-0002 (`docs/adr/0002-component-claim-writes-consumer-config.md`). |
| SDC thumbnails | `src/SdcThumbnailWriter.php` (`neo_alchemist.sdc_thumbnail_writer`) + `src/Controller/SdcThumbnailCaptureController.php` — writes `thumbnail.png` into the component dir; gated on (`NeoBuild::isDevMode()` **or** the `config_split.config_split.dev` status override) + `is_writable()`. Both signals are soft: `@?neo_build` is an **optional** service reference (neo_alchemist does not declare neo_build, so a hard `@neo_build` breaks container compilation in every Kernel test), and the split is read through the config factory so an absent config_split simply reads as FALSE. |
| Editor side panels | `src/Panel/` (`AlchemistPanelInterface`/`Base`/`Manager` → `plugin.manager.neo_alchemist_panel`) + `#[AlchemistPanel]` + `src/js/panels.ts` (`Drupal.neoAlchemist.panels`) + `InstanceComponentPanelController` (op `panel`). See "Where to add X". |
| Drush | `src/Drush/Commands/NeoAlchemistCommands.php`, `src/Drush/Generators/` |
| Services | `neo_alchemist.services.yml` |
| Submodules | `modules/` — `neo_alchemist_block` (config-entity trees as blocks), `neo_alchemist_menu` (mega menu component-region items — see the **neo-alchemist-menu** skill), `neo_alchemist_taxonomy` (per-hierarchy-level term layouts via a `level` third-party setting on tree fields), `neo_alchemist_examples`, `neo_alchemist_library` |

## Source layout — where a class goes (`src/` root vs subsystem dirs)

`src/` root holds 31 files; nine **subsystem directories** hold the cohesive clusters that
used to sit at root. Names are never shortened to match the directory —
`Access/ComponentAccessCheck`, not `Access/Check`. Full reasoning and the core-convention
evidence: **ADR-0001** (`docs/adr/0001-neo-alchemist-src-subsystem-directories.md`).

| Subsystem dir | Holds |
|---|---|
| `Shape/` (33) | the `ComponentShape*` classes + `ChildShapeState`, `ChildOptionPolicy`, `NestedOptionMap`, `ShapeScopedStoreTrait` — their `Child*` / `*Shape*` names are Shape internals, **not** children-matching |
| `ChildrenMatch/` (16) | every `ChildrenMatch*` class, interface and handler |
| `Access/` (14) | the 7 `ComponentAccess*` **plugin** classes + the 7 route-access checks (`*AccessCheck`) that gate them |
| `Value/` (8) | every `ComponentValue*` — base, interfaces, managers, panel builder, processing-mode interface |
| `Filter/` (8) | every `ComponentFilter*` |
| `ConfiguredPlugin/` (8) | the `ConfiguredPlugin*` interface / manager base / wrapper interface / trait + the 4 Kind classes (`AccessKind`, `FilterKind`, `ConfiguredPluginKindInterface`, `ConfiguredPluginKindRepository`) |
| `Slot/` (7) | every `ComponentSlot*` |
| `Match/` (5) | `MatcherBase`, `MatcherField`, `MatcherReference`, `FieldMatchLocator`, `FieldFormatterTrait` |
| `Panel/` (3) | `AlchemistPanelInterface`, `AlchemistPanelBase`, `AlchemistPanelManager` — the editor side panel API |

A subsystem's **own plugin manager lives in its directory** (`Shape/ComponentShapePluginManager`,
`Value/ComponentValuePluginManager`, `Access/ComponentAccessPluginManager`, …). Only the
cross-cutting managers stay at root: `ComponentPluginManager`, `ComponentPropDefPluginManager`,
`ComponentGroupPluginManager`, `ComponentSizePluginManager`.

**Root (31) is the entity family Drupal core keeps at root, plus genuine one-offs — not a
leftover pile:**

- **Entity interfaces** (`ComponentInterface`, `ComponentEntityInterface`,
  `ComponentFieldInterface`, `ComponentFieldConfigInterface`, `ComponentInstanceInterface`)
  — their **implementations** live in `Entity/`.
- **Entity handlers / infra**: `ComponentStorage`, `ComponentListBuilder`,
  `ComponentAccessControlHandler`, `NeoAlchemistServiceProvider`.
- the four cross-cutting managers, the three unrelated `ComponentProp*` classes, and
  one-offs (`ComponentUsage`, `ComponentPreviewBuilder`, `PreviewPropMapBuilder`,
  `ThemeComponentInstaller`, `SdcThumbnailWriter`, the two `Views*Twig` helpers, …).

### Placing a new class — apply in priority order

1. **Core convention wins.** If Drupal core files this family at root (entity handler,
   storage, list builder, entity interface, service provider — check `node`/`media`), it
   stays at root **even when a same-named subsystem dir exists**. This is why
   `ComponentAccessControlHandler` is at root next to `Access/`, and why the entity
   interfaces are at root while `Entity/` holds their classes. **Do not "tidy" these in** —
   ADR-0001 exists to answer the reader who thinks they were forgotten.
2. **Else the subsystem dir holds the whole subsystem** — interface, base, manager,
   factory and implementation together. A new `ComponentSlot*` goes in `Slot/`; a new
   `ChildrenMatch*` handler goes in `ChildrenMatch/` (the rule the ten pipeline handlers
   missed by defaulting to root).
3. **Never rename to match the directory.** The name keeps its full prefix.
4. **A shared prefix is not coupling.** No call graph → stays at root (why the three
   `ComponentProp*` classes are not a `Prop/` dir).

> ⚠ The `src/Plugin/Component{Shape,Value,Filter,Slot,Access}/` **plugin** namespaces are
> discovery-relevant and do **not** move — only the bases and interfaces those plugins
> extend live in the subsystem dirs above.

## The shape system (the main extension surface)

A prop `type:` in a `.component.yml` (`heading`, `image`, `scheme`, …) is backed by a
**prop-def** (declarative: schema + `examples` + `twig` in `*.neo_component_prop_defs.yml`)
and usually a **ComponentShape plugin** (PHP: value coercion, field type/widget defaults,
render transform). Resolution (`ComponentPluginManager::alterProp()` →
`ComponentShapePluginManager::getInstance()`): the prop-def sets `ref: <type>` and merges
its schema over the author's prop, **transitively** (`containment` → `style` → `string`);
then the shape plugin whose id equals `ref` is instantiated, else the plugin for the
resolved JSON type. Consequences: a pure prop-def with no PHP works (`menu`,
`views_summary`, every style prop-def); a shape plugin with no prop-def is a raw JSON type
(`string`, `integer`, `number`, `boolean`, `array`, `object`); an unknown `type:` is
logged and downgraded to `string`, never a fatal.

`#[ComponentShape]` fields: `prop` (the id — what authors write as `type:`), `label`,
`default_field_type` / `default_field_widget` (+ `*_with_options` variants used when the
prop declares an `enum`), `default_plugins` (ComponentValue ids auto-attached — e.g.
`formatted_text` on markup, `media` on the media shapes, `breadcrumb`, `widget` on
scheme), `supports_field_types` / `supports_field_props` (entity-field matching — compared
by **plugin id**, so `timestamp` must be listed even though it subclasses integer),
`formats` (alternate field/widget configs selected with `format:` on the prop),
`provider`, `deriver`. Canonical example: `StringShape`. The load-bearing bases:
`ChildrenShapeBase` (object/array child machinery + `childHasOwnValueProvider()`),
`StructuredObjectShapeBase` (link), `MediaShapeBase` (media/image/file/videos —
`theme://` / `component://` src resolution; previews borrow the newest published media),
`StyleShapeBase`/`StyleShape` (option map → `ComponentShapeStyleAttribute`, whose
`getValue()` is the option **key**; the editor's Style tab is exactly the shapes implementing
`ComponentShapeStylePluginInterface`, so `StyleToggleShape` (`style_toggle`) is a
`StyleShapeBase` with a boolean field and no options: a checkbox on the Style tab that renders
a bool and, via `isStoredRefCompatible()`, reads data saved for `boolean`), `UrlShapeBase` + `UrlShapeTrait` (url/link). Naming
traps: `ImageSize.php` **is** a shape plugin (`prop: 'image_size'`, a style shape whose
option values are dynamic-style arrays) despite lacking the `*Shape` suffix; there is
**no** `MenuShape` — `menu` is a prop-def filled by the `MenuValue` value plugin. Full
field reference: ARCHITECTURE.md §"Prop-def + ComponentShape system".

## The other four families — inventories and contracts

All are attribute-discovered classes in `src/Plugin/Component{Value,Slot,Filter,Access}/`.
⚠ A plugin **id must equal its group or be prefixed `group:sub`** (attribute docblock — a
discovery quirk, not a convention). Value plugins of every role use `#[ComponentValue]`
with the right `group:`.

### ComponentValue (39 production plugins)

| group | ids |
|---|---|
| `providers` | `entity` · `entity_reference` · `entity_query` · `entity_load` · `entity_filter` · `views` · `views_exposed_filter` · `views_active_filters` · `views_summary` · `menu` · `breadcrumb` · `page_title` · `heading` · `media` · `share` · `read_time` · `event` · `entity_has_value` · `user_has_role` — plus neo_alchemist_taxonomy's `taxonomy_children`/`taxonomy_siblings`/`taxonomy_menu` and neo_site_settings' `site_settings`/`site_settings_reference`/`site_settings_field`/`site_settings_links`/`site_settings_fallback_media` |
| `fallback` | `default` (weight 1000 — terminal by construction, never claims) |
| `modifiers` | `prefix` · `suffix` · `token` · `date` · `number` · `link_title` · `link_uri` · `formatted_text` · `media_image_size` |
| `settings` | `widget` · `region_size` · `region_custom` |

`ValueGroupTaxonomyTest` pins the full `id => group` map with `assertSame` — adding,
removing or re-grouping any plugin means updating it in the same change.

Attribute targeting: **`prop_types` filters on the JSON type** (`$shape->getType()`),
**`ref_types` on the prop-def name** (`$shape->getRef()` — `heading`, `media`, `link`…),
`entity_types` on the target entity (`*`, `node.*`, `node.article`); all three take a `!`
prefix for exclusion, and confusing the first two ships a plugin that never appears.
`inline: TRUE` surfaces the plugin on *child* props inside a provider's "Shape Fields" UI;
`allow_on_default` offers it on non-entity-bound shapes; `status_default`/`status_lock`
pre-enable/freeze it. The vetoes (`entity_has_value`, `user_has_role`) are the only
plugins allowed to call `claimValue()` by hand.

Mechanics the "Where to add X" bullet doesn't cover:

- **Modes** (`processing_mode`): `stop_when_found` claims on non-empty; `continue` never
  claims (a later provider can overwrite); `block` claims unconditionally — including on
  empty, which also starves `default` (never pair `block` with a configured Default
  Value). `applyProcessingMode()` has exactly **one** call site — the provider search in
  `getDefaultValue()`; it governs neither `modifyValue()` nor either `alterValue()` pass.
- **Emptiness is `isProvidedValueEmpty()`, not `empty()`**: scalars are empty only when
  `NULL`/`''` (`0`, `'0'`, `FALSE` are values); arrays discount whatever
  `getPresentationalValueKeys()` names — **nothing on the base**; `ImageShape` adds `size`
  (the key `media_image_size` seeds), `HeadingShape` adds `size` + `anchor`. Override that
  method on a shape whose schema always resolves some child regardless of authored input,
  or that child alone keeps the whole value looking non-empty and starves the `fallback`
  plugin. Name the keys on the shape that has them, never on the base — a shared default
  made every prop discount `size`, so an author's object prop whose only child was called
  `size` resolved empty and vanished. Ask the shape that **owns** the value: a parent
  testing a child's value calls `$child->isProvidedValueEmpty()`, not `$this->`.
  `HeadingShape` also
  **collapses its render value to `[]`** when the contract says it is empty, so a template
  can guard the block with a plain `{% if heading %}` — `size` resolves to `md` unasked, so
  without it every heading was truthy and a textless one rendered an empty sized wrapper
  whose spacing still applied (`HeadingEmptyValueTest`).
- After the provider search: a field default can override the result, `alterValue($value,
  'default')` runs on a **fresh** instance list (a claim can't truncate it), and a
  required-but-empty result reverts to the schema-example seed so SDC never sees a
  missing required prop.
- `default` fills only when the value is *the untouched schema example* or empty — a
  builder's default supersedes the author's placeholder but never a provider's value.
- **Examples vs `default`: where a value starts (3.0).** `getDefaultSchemaValue()` →
  `resolveSeed()`. Outside a placement (bare `Component`: library/SDC previews, CLI render):
  `examples`, else `default`. In a placement (any `ComponentInstanceInterface`: entity, field
  default layout, block, live or editor canvas, new or saved): `default`, else nothing; a
  required prop keeps its `examples`, and so does a child whose examples its parent supplied
  (`examples_supplied`, set by `ChildrenShapeBase::setChildExamples()`: the only channel by
  which a parent's resolved value, providers included, reaches a child that resolves itself,
  such as a provider-bound heading title on its default option). `alterProp()` marks
  provenance (`examples_from_def`, `default_from_def`) for the 2.x rule, which only
  `ExampleSeedRule::legacy()` evaluates, for `drush neo:alchemist:defaults`
  (`ExampleDefaultsReport` + `ComponentYmlDefaultWriter`). ⚠ To see what renders, build nested
  shapes first (`getPropShapesAll(NULL, TRUE)`, as `ComponentTreeHydrated` does): building a
  child can feed its seed into the parent's value, so `getPropValues()` alone can differ from
  the page. Pinned by `PlaceholderExamplesTest`, `ComponentYmlDefaultWriterTest`.
- **Being added is the one exception.** `InstanceComponentAddController` and the add form's preview
  call `setAdding()`, and `resolveSeed()` then starts editable content props from the **author's**
  examples with `default` merged over. On save `SampleContent::keep()` stores what only that showed
  (a prop on its default option, as every image starts, stores nothing otherwise) by comparing the
  instance with a copy that is not being added. A media sample is stored whole, in SDC format
  (`{src, alt, …}`, no `target_id`), and `MediaValue` carries it through later edits in a `sample`
  value element. `SampleContent::leftovers()` feeds the warning before a layout goes live: stored
  **and** rendered samples only. Pinned by `SampleContentTest`.
- `provideOverrideValue()` carries authored content; **no shipped plugin implements it**,
  and `ComponentValueProcessingModeScopeTest` fails if one appears.
- A plugin that stores configuration must declare
  `neo_alchemist.neo_component_value.<id>` in `config/schema/neo_alchemist.schema.yml`
  (the `.*` fallback is a keyless mapping — every stored key is unschema'd without an
  entry). The nested/inline path never runs your validate/submit handlers — coerce in an
  `#element_validate` on the element, re-listing the element's default validator
  (`#element_validate` replaces, not appends).
- Lifecycle: `onShapeInit()` (field type / widget / sizes setup) at shape init;
  `onAdd()/onUpdate()/onRemove()` fire from `Component::preSave()/preDelete()` —
  `MediaValue::onRemove()` deletes the `neo_config_file` behind a config-hosted image.
  A config-hosted image's alt lives on that `neo_config_file` (`getAlt()`), asked for by the
  element's `#alt_field`; `mediaFromConfigFile()` copies it onto the wrapped media's source item.

### ComponentSlot (11 plugins)

`block` · `block_plugin` · `entity` · `entity_display` · `entity_field` ·
`entity_query_pager` · `form` · `views` · `views_header` · `views_pager` ·
`views_exposed_filters`. Stored as
`settings.slots.<slot>.plugins.<uuid> = {plugin, key?, settings}`. Availability is
PHP-side only (the info.yml declares neither views nor block): static
`isApplicable(ComponentInterface)` gates `entity_display`/`entity_field` (needs a target
entity type), `entity_query_pager` (`hasPropShapeWithPlugin('entity_query')`, or any prop
already registering a pager), the
`ViewsSlotBase` three (`hasPropShapeWithPlugin('views')` — they consume the executed-view
context the `views` **value** provider registers, via `getPropShapeContexts('views')`).
Core holds **no Commerce code**: `product_variation_field`, the `commerce_product` view
alter and the variation tree-field wrapper live in neo_commerce. `isApplicable()` narrows
the *add* picker only — nothing re-checks it against saved config, so a slot outlives the prop it was placed for and must guard itself
at render time. `entity_query_pager` does: it renders only the pager named by the
`entity_query_pager` prop-shape context (an `int` element id, published by
`EntityQueryValue` when `paging` is on, or by an `event` subscriber calling
`ComponentValueEvent::setPagerElement()`), and returns `[]` otherwise. Never emit a bare
`['#type' => 'pager']` from a slot: that renders pager element **0** whoever created it,
so a stranded slot shows some other list's pager, and the non-empty return counts as a
filled slot that suppresses the component's own `{% block %}` fallback. The element is not
reliably 0 either — `QueryBase::pager()` assigns `getMaxPagerElementId() + 1`, so pass it
explicitly and publish it. A paging provider also owes
`url.query_args.pagers:<element>` on its own cacheability: the rows vary by page whether
or not a pager slot is placed. Cacheability trap: `getCacheableMetadata()` returns the component's
**shared** metadata object — always `mergeCacheMaxAge()`, never set (a permissive view
would raise a max-age someone else lowered to 0), and call
`addViewAsCacheableDependency()` once per render, not per item (it walks Search API
results on every call).

### ComponentFilter (typed per-placement parameters, not visibility)

`string` · `number` · `entity` · `options:<set>` (one derivative per set declared in a
`MODULE.neo_component_filter_options.yml` — schema `<set id>: {title, options: {key:
label}}`; no sets ship enabled on purpose, so the family is empty until a module declares
one). A filter is
`settings.filters.<uuid>` = title/description/plugin/default value/`editable`/`required`;
per-instance overrides land via `Component::getFilters()` → `setOverrideValue()`, and
consumers read `getProcessedValue()` (= `$plugin->getValue($override ?? $default)`).
Values persist as **strings** — `entity` multi-values join with `,`/`+` (the Views
argument convention) and `EntityFilter` keeps its preview entity in **state**
(`neo_alchemist.<id>.filter.<uuid>.preview_entity`), not config. Consumers: `ViewsSlot`
contextual args, `FormSlot` args, `EntitySlot` dynamic pick, `EntityFilterValue`, and
`EntityQueryValue`'s `length_filter`.

### ComponentAccess (deny-only)

`role` · `permission` · `protected` · `prop_value` · `entity_field_value`. Stored as
`settings.access.<uuid> = {plugin_id, plugin_settings}`. `Component::checkAccess($op)`
iterates instances and short-circuits on the **first forbidden**, else neutral — plugins
can deny, never grant. Ops: `view` (frontend render — captured in `ComponentTreeHydrated`
and `RegionShape`), `update` / `create` (backend management). Admin bypass is
`administer neo_alchemist` + `$plugin->bypassAdminAccess($op)`; `prop_value` returns
FALSE for `view` **on purpose** (an empty component hides for admins too), resolves the
whole value pipeline to test the props, and attaches `$component->getCacheableMetadata()`
so provider list tags invalidate the decision. Cacheability of consulted plugins is
folded manually because core's neutral∧neutral `orIf()` drops the second operand's
cacheability. Access plugins support static `isApplicable(ComponentInterface)` like
slots (`getFilteredDefinitionsFromComponent()` filters the Add Access picker) —
`entity_field_value` uses it to appear only on entity-bound components; a saved rule
whose plugin later turns non-applicable still executes, so plugins must degrade to
neutral in that case. `entity_field_value` is the whole-component counterpart of the
`entity_has_value` value veto: forbids `view` unless every selected target-entity field
is non-empty (neutral on new/placeholder entities so builder previews stay visible;
admins do NOT bypass, mirroring `prop_value`). ⚠ Field emptiness anywhere in the module
is `FieldItemList::isEmpty()`, never truthiness of `getValue()` — an empty
text-with-format field returns a phantom `[{value: NULL, format: NULL}]` item that
reads as "has a value" (`entity_has_value` had exactly this bug).

## Aggregate mode (`aggregate: TRUE`)

A `neo_component` can wrap its **whole** props schema in one synthetic object prop named
**`_aggregate`** (`Component::getAggregateSchema()`; toggled by `ComponentAggregateForm`
at `/admin/config/neo/alchemist/{id}/aggregate`). It exists so a listing component whose
every prop comes from the same iterated entity can be bound by **one** children-match
provider instead of the same provider configured on eight props.

Consequences you will trip over while debugging:

- `getPropShapes()` returns exactly one shape (`_aggregate`, an `ObjectShape`); the real
  props are its **children**, configured through the children-match mapping (a
  Property → Source table; the stored key is still `shape_fields`).
- `settings.props` has a single `_aggregate` key. Per-prop keys are not written —
  `setPropShapeSettings()` refuses any other shape while aggregating.
- The prop route is `/prop/_aggregate`. `_aggregate` is **not** in
  `getComponentSchema()['properties']`, which is why `ComponentPropAccessCheck`
  special-cases the name.
- SDC is unaffected: `getPropValues()` unwraps `$values['_aggregate']`, so the component
  still receives the flat prop set it declared.
- It is the **only** way an `array` prop is reached as a *child* rather than a root — so
  aggregate components are where children-match list-vs-map bugs surface first.

> ⚠ Toggling the flag **discards prop value settings in both directions** (the prop set
> changes → the expression changes → `preSave()` takes its `setSetting('props', [])`
> rebuild branch). No merge, no undo. Pinned by `AggregateModeTest`.

## Tree fields: locked / custom / hybrid

A `neo_component_tree` field resolves what renders in
[src/Plugin/Field/NeoComponentTreeList.php](web/modules/contrib/neo_alchemist/src/Plugin/Field/NeoComponentTreeList.php)
from the **field default layout** (the `defaults` field setting, edited via Field-UI
Alchemist in config scope) and the per-entity stored value:

- `allow_custom` off — **locked**: the default always renders; entity values are ignored.
- `allow_custom` on — **custom**: a saved entity tree replaces the default wholesale
  (all-or-nothing; site builders lose control after the first entity save).
- `allow_custom` off + a region prop with the **`region_custom`** value plugin enabled
  (`src/Plugin/ComponentValue/RegionCustomValue.php`, no settings — enabled = flagged) —
  **hybrid**: creators manage only the flagged regions' content per entity; the default
  stays authoritative for structure, so header/footer changes propagate to existing
  entities. Entities store just the region subtrees: merge-on-load / strip-on-save in
  `NeoComponentTreeList::setValue()/preSave()/postSave()`, anchors from
  `ComponentFieldConfig::getCustomRegions()/isHybrid()`, inherited instances locked
  server-side in `ComponentInstanceBase::checkHybridAccess()` ("Inherited layout"
  badge). Semantics (seed copy-on-write, explicitly-empty slots, orphan preservation) →
  ARCHITECTURE.md §"Field modes: locked, custom, hybrid".

## The page's one H1

A page has one H1, and on an Alchemist page neo_alchemist decides which heading it is.
The `heading` prop hands Twig `heading.tag`: `h1` for the page's H1, otherwise the
prop's fallback — `h2`, or the h2–h6 its `.component.yml` declares as `tag:`. Templates
print `<{{ heading.tag }}>…</{{ heading.tag }}>`; the default heading twig does.

- **Who gets it** — `PageHeading` walks the page's trees in reading order (tree order, a
  component's own headings before its children's, array items in order) and picks the
  first heading that has text, whose prop does not opt out (`h1: false`), and whose
  component template prints `<key>.tag` (`HeadingTag::printsTag()`, matched on the
  heading's own key, so `slide.heading.tag` in a loop counts). A template that types
  its own `<h2>` is never chosen, which is what keeps unmigrated sites as they were.
- **Which trees** — only page content: the formatter marks a tree page content when it
  renders in the **full** view mode (`setPageContent()`), and the instance preview
  controller marks a tree whose host's full display renders its field
  (`isPageField()`), so the editor shows the same H1. Header blocks and mega menu panels
  render their trees directly and never take part; an entity embedded in a slot in
  another view mode does not either. With several tree fields in the display, they are
  read in display weight order and only the first with a qualifying heading has one;
  a tree the visitor may not view (field access — `neo_alchemist_taxonomy` hides all
  but a term's own level this way) is skipped.
- **When it is decided** — before render, once per tree (`walk()`, memoized per item in a
  `WeakMap`): it resolves only the props that hold a heading, through the real render
  path (`getPropValue()`), so emptiness agrees with what renders. During the walk
  `HeadingShape::preRenderValue()` → `tag()` reports instead of asking. The walk runs in
  its own `RenderContext` — a value provider may render while it resolves, and the title
  block asks outside any render context. Because it is a function of the tree's data,
  it travels with the entity's render cache; no request-scoped counter is involved.
- **The page title** — `neo_alchemist_block_view_page_title_block_alter()` denies the
  title block (`#access`, with the walk's cacheability) on an Alchemist route whose
  page has a heading H1 (`routeHasH1()`); otherwise the title stays the page's sr-only
  H1 (`neo_alchemist_preprocess_block()`).
- **Linting** — `ComponentTwigLinter` reports a literal `<h1>` as `literal_h1`.
- **Reporting** — `drush neo:alchemist:h1-report` is `PageHeadingReport`: `plan()` picks
  the pages (every page of a custom or hybrid layout; the `--sample` most recently changed
  of a locked one, `--all` for every page) and `row()` renders one entity's full view mode
  under a pushed request for its page (route matched, session attached, so page-bound
  values such as the route title resolve) — the layout without the page around it — and
  reads the H1s off that HTML (source = the nearest `data-component-id` ancestor). The
  page title counts as the H1 when `entityH1()` — memoised from that same render's walk —
  finds no claim. The command reloads each entity and resets static caches per page: in
  one process, state left by one page's values must not reach the next. A block's or the
  theme's own `<h1>` is outside what it renders. Tests: `PageHeadingReportTest`
  (fixture `na_heading_h1` types a literal `<h1>`).
- Tests: `PageHeadingTest` (kernel; fixtures `na_heading_tag`, `na_heading_optout`,
  `na_heading_literal`), `HeadingTagTest`, `ComponentTwigLinterTest`.

## The page's priority image

`PagePriority` (`neo_alchemist.page_priority`) gives neo_image's priority grant
(`@?neo_image.priority` — optional; absent, nothing happens) to the first root component
that renders in the first page-content tree (`PageHeading::isPageContent()` /
`pageItems()`, so header blocks and mega menu panels never take part).
`ComponentTreeHydrated::renderify()` asks `grants()` and wraps that one build in
`PagePriority::wrap()` (`#pre_render` grants, `#post_render` withdraws); the first neo_image
inside that is not `priority: false` claims it in preprocess. Decided from the tree, never
by counting renders, so it lives in the entity's render-cache entry with the preloads it
produces. `priority: false` at the top of a `.component.yml` declines it for the page when
that component comes first. ⚠ An image inside a separately render-cached element (a views
row, an embedded entity) claims only on that element's cache miss and keeps the preload in
its own cache entry. Tests: `PagePriorityTest` (fixtures `na_priority_image`,
`na_priority_optout`).

## Writing trees in code: the stored format

A tree item stores `tree` (structure, JSON) and `props` (JSON), and `props` holds one
entry per instance: `{status, props: {<prop>: {ref, value, options}}}`. `value` is the
prop shape's **field item** value (`{value: 'x'}` for a string, `{target_id: 33}` for
media, `{uri, title, options}` for a link, a list of rows of child field-item values for
an array, a map of child field-item values for an object/heading). `options` is a
`NestedOptionMap` subtree keyed by shape id (`prop`, `prop~child`, and for array rows
`prop~child~<delta>`) holding `empty` / `default` (0/1).

Write it through `ComponentTreeItem::addComponent()` / `updateComponent()`, which pass
every write through `ComponentPropValueNormalizer`:

- An entry with `ref` or `value` is stored form and passes through untouched.
- Anything else is **raw** and is converted through the prop's real shape:
  `'title' => 'Text'`, `'image' => 33` (a media id), `'link' => ['uri' => …, 'title' => …]`,
  `'heading' => ['title' => 'x']`, `'items' => [['image' => 33, 'label' => 'x']]`. The SDC
  `examples` format (an image's `{src, alt}`) is **not** accepted.
- `NULL` hides: a top-level `NULL` stores the prop hidden (`empty: 1`, the one case that
  writes `options`); a `NULL` child is left out, which hides it on load. Use it for props
  whose examples carry placeholder content (a fallback video, a sample heading).
- An undeclared prop or child, an unknown field-item property, a missing referenced entity,
  a value outside a list's allowed values, or `NULL` for a prop that cannot be hidden (a
  style) throws `InvalidArgumentException`.

**Omit `options`.** A stored prop with **no `options` key** takes its value as the author's
decision: at load, `StoredValueOptions` gives every non-empty value in its subtree
`{empty: 0, default: 0}` (`ComponentShapePluginManager::getInstancesFromSchema()`). Without
that, the shape would take the component's Default Value options (often `empty`, so new
placements start hidden) or its class's starting options (`ImageShape` starts on
`default`), and the value would be stored but never rendered. The stored value is also the
**whole** value: a child that a stored object, heading or array row leaves out is hidden,
not filled from the examples (`{title: 'Menu'}` renders no example subtitle). Style
children (a heading's `size`) and slugs (`anchor`) are exempt, and shapes that store their
own field item (image `{target_id}`, link `{uri, title}`) are never walked into. An `options` key that is
**present**, even `[]`, is honoured as-is: that is how the editor stores every prop, and
its Hide / Use default must stand. Empty values keep their fallback, and a locked
(`editable: false`) prop still ignores instance values. Pinned by
`StoredValueWithoutOptionsTest`.

Setting the field value directly (`$entity->set('field_x', ['tree' => …, 'props' => …])`)
skips the normalizer, so it needs stored form, but the no-`options` rule still applies.

## Where to add X

- **ComponentShape** → `src/Plugin/ComponentShape/MyShape.php` with `#[ComponentShape(prop:'my_type', …)]` extends `ComponentShapePluginBase`; implement `preRenderValue()` (+ optional `getGenerationExamples()`/`onGenerateTwig()`); add a `my_type:` entry to `neo_alchemist.neo_component_prop_defs.yml`; `drush cr`.
- **Pure prop-def** (no PHP) → add an entry to any `*.neo_component_prop_defs.yml`. Its
  `examples` only fill previews; give it a `default:` when placements should start from a
  value (every style def does).
- **Slot / Filter / Access plugin** → class in `src/Plugin/Component*/` with the matching `#[Component*]` attribute; auto-discovered.
- **Editor side panel** (another module's panel, shown in the left dock in place of Layers — never a tab of it — and opened by its own pill named for it, in the band's centre after + Add and Layers, apart from its badge; page-level, independent of the selection, never folded to the rail; with its own key in the shared layout draft) → no neo_alchemist edit. Server: `#[AlchemistPanel(id, label, icon, weight, width, description)]` class (`description`, optional: the pill's tooltip — what the panel is for, never its name) in `src/Plugin/AlchemistPanel/` extending `AlchemistPanelBase`; `access(ComponentTreeItem, AccountInterface)` (base = entity update access), `build(ComponentTreeItem): array` (mount element + `#attached`), `publish(ComponentTreeItem, ContentEntityInterface $entity, mixed $data)` (apply to the entity; **don't save**; validate — it came from the browser); optional `badge(ComponentTreeItem): array` (base = `[]`) — a band badge placed first in `#top_end` (the trailing group, before Undo · Redo), only while `access()` passes, in weight order; its buttons open its dropdown, never the panel (the panel's pill does that); mark what it can drop when the band is short of room `.neo-alchemist--compact-hide`. Client: a library depending on `neo_alchemist/panels` calling `Drupal.neoAlchemist.panels.register(id, { mount(el, api), unmount?() })`; `api.get()` → `{data, version, hasDraft}`, `api.set(data)` → `{version, hasDraft}` (rejects on 409 and shows the message in the panel; `null` removes the key), `api.onDraftChange(cb)` fires after any panel write and after the previews refresh following a layout write — for every listener, mounted panel or not. Mounted lazily on first open. Optional `badge(element, api, dropdown)` runs at **editor load** when the plugin rendered a badge; `dropdown` (`element`, `open(focus?)`, `close()`, `isOpen()`, `onToggle(cb(open, trigger))`, `setSize('md'|'lg'|'xl')` = 384/520/760px) is neo_alchemist's: centred under the badge, kept within the window and clear of Layers/side panels (slides, then narrows), first visible field (else itself) focused on open, placed below the band (bar + breadcrumb row) by `--neo-alchemist-floating-gap` (editor root, 16px — the side panels' inset), toggled by any `<button>` in it (another button of the badge while open keeps it open and re-reports the trigger), Esc / outside click / focus into a preview frame close it, focus returns to the opener. Badges share `#top_end`'s one flex container with Undo · Redo. A top bar badge that is not a panel's (the SDC preview's audit badge) takes the same dropdown from `Drupal.neoAlchemist.panels.dropdown(badge, id, label)` — never a hand-rolled one. Store: `SharedDraftStore::panels()/getPanel()/setPanel($item, $id, $data, $expectedVersion)` under the record's one version guard; `set()` keeps `panels`; a panel-only draft has `value: NULL` (no layout snapshot) and `has()` = value **or** panels, so Save/Revert appear. Publish (`saveComponents()` commit path) reads panels before the guarded delete and calls each accessible panel's `publish()` after the value sync, before `$entity->save()`; Revert deletes; **Reset deletes the draft before its commit** so panel data is discarded, not published. Route op `panel` (`…/alchemist/{neo_field}/panel/{panel}`, GET/POST JSON, CSRF header on POST, entity scope only). Entity scope only. Fixture + tests: `TestLabelPanel` (state flag `neo_alchemist_test.panel_enabled`), `AlchemistPanelTest`. Full contract → ARCHITECTURE.md "Editor side panels".
- **Take the editor to a component or field from outside it** → `Drupal.neoAlchemist.editor.focus({uuid, prop?, locate?})`: selects the canvas component, which opens it in the inspector (false for an unknown uuid); with a shape id `prop`, or a `locate` (`{tag?, text?, src?, href?}`) the canvas resolves through the inspected component's prop claims (`propLocate` → `propLocated`), it focuses that field. Only the inspected component carries `data-neo-prop` and a prop map, so canvas callers pass `locate`. The inspector's form claims the request via `takeFieldFocus()` (20 s TTL). `component-child.ts` runs in the front scope too — rebuild both scopes. See ARCHITECTURE.md "Taking the editor somewhere".
- **Editing a component (the inspector)** → there is no edit modal: selecting a component opens its form in the layout editor's right dock (`InstanceComponentEditController` with `?dock=1` returns the form alone; form state `neo_alchemist_dock` makes Save read Apply). Live preview lands in the main canvas: `InstanceComponentPreviewController::all()` takes `inspect` (flag that instance `setInspected()` — a layout render that is also an editor preview — and ship its prop map) and `live` (put the user's scratch buffer on top of the draft). Nothing reaches the draft until Apply. On an entity's layout (undo history) the inspector presses the hidden Apply itself as the author moves on, so there is no prompt; a default or block layout (live writes, no undo) keeps Apply/Cancel and asks with an inline prompt. `inspectorGuard()` decides: put any new action that leaves or rebuilds the form behind it. `component-parent.ts` re-wires the form per selection (`bindForm()`). Layers docks left and is the reorder tool: a drop is the move route's `to` step → `ComponentTreeItem::relocateComponent()`; there is no Reorder page or `sort` route/op (the `sort` access op still gates moves). See ARCHITECTURE.md "The inspector" and "One bar, two docks".
- **Exposed filter as data** → `views_filter` prop def + `ViewsExposedFilterValue`, and `views_active_filters` + `ViewsActiveFiltersValue` (removable chips), both extending `ViewsExposedFilterValueBase` (`src/Plugin/ComponentValue/` — shared context read, config-time filter listing, request URL builder, option normalization). At render each prop value is a helper object (`src/ViewsFilterTwig.php` / `src/ViewsActiveFiltersTwig.php`): ArrayAccess for data + `get*()` attribute methods (the Twig sandbox only allows get/has/is-prefixed method calls on objects — same constraint as SwiperTwig). The objects are `JsonSerializable` so SDC prop validation sees the wrapped data — core's class-typed-prop support is unusable with mixed `[object, FQCN]` types (it nullifies the value but keeps `object` required). Wrapping happens in BOTH the shape (`ViewsFilterShape`/`ViewsActiveFiltersShape` `preRenderValue()` — covers example/preview data) and the provider's `modifyValue()` (covers resolved data; preRender runs before modify). **Resolves in `modifyValue()`, never `provideDefaultValue()`** — defaults run at shape init inside `loadPropShapes()`, where the views provider hasn't executed its view yet AND where forcing a shape build recurses fatally; the modify stage runs during each prop's render-value build, in schema order, so a views_filter prop declared after the views-bound prop sees the registered context. It reads that context with `getPropShapeContexts('views', FALSE)` (the non-forcing `$build` param exists precisely for in-pipeline callers) and returns `[]` live / keeps examples in preview when unresolvable. Options come from `$view->exposed_widgets[<identifier>]['#options']` — **unwrapping the `(object) ['option' => [id => label]]` entries hierarchical taxonomy selects use** — with handler `getValueOptions()` as fallback; hierarchy/clean labels from `loadTree($vid)`; URLs hand-built from the raw request (route-free so headless renders degrade to NULL urls instead of throwing). Interaction style (links vs form, auto-submit or Apply) is deliberately NOT config — it is the template's hardcoded design decision. AJAX swapping is the `neo_alchemist/swap` library (`src/js/neo-swap.ts`, front scope): one document-level delegated click/submit listener (bound via `once` on html, so it survives swaps); same-origin same-path URLs inside a `[data-neo-swap][data-neo-uuid]` boundary (or anywhere on the page when the URL fragment is the id of a boundary ROOT: `fragmentBoundary()`; same-query fragment links stay native jumps; an outside trigger scrolls to the boundary and focuses it, `tabindex="-1"`) are fetched and the matching subtree swapped (`detachBehaviors` → `replaceWith` → `attachBehaviors`; Alpine self-heals via its observer); a `[data-neo-swap-append]` control instead APPENDS (`append()`): the next page's `[data-neo-swap-items]` children join the live container (`own()` skips nested boundaries), the control is replaced by the response's or removed, behaviors attach per new row, focus moves to the first new row if it was on the control, and the URL is deliberately untouched (a listing renders one page, so a recorded page would show alone on refresh); no items container on either side degrades to a plain swap; its href usually comes from `views_summary.next_url` (`ViewsSummaryValue::nextUrl()`: pager `hasMoreRecords()` + `pager.manager` `getUpdatedParameters()`, key absent when there is no next page; the pager manager is an optional constructor arg so the counts stay unit-testable); pushState/popstate for history; ANY pipeline failure falls back to `location.assign` — but post-swap decoration (focus restore, aria-live announce, scroll) is isolated in its own try/catch so a cosmetic error can never trigger the navigation fallback (focus restore also excludes `[type="hidden"]`: sibling mini-forms carry same-named hidden inputs). Related hardening: `ArrayShape::buildValue()` skips scalar deltas (an `items: {type: string}` array used to fatal on `unset($values[$delta][$name])`), and `neo:alchemist:validate` lints views_filter prop ordering.
- **Slot render keys / slot templates** → all in `ComponentSlot`. `getKeys()` resolves each plugin's Twig key (configured `key`, else plugin id, `_2`/`_3` on collision, seeded against `RESERVED_KEYS`); `toRenderable()` keys children by it, then wraps them in an `inline_template` when `neo_alchemist.slot_template_locator` finds `slots/<slot>.twig` in the component directory. `prepareChild()` prepends the `<base hook>__<component>__<slot>__<key>` theme suggestions that let a component override one item's internals, and adds the dev-mode HTML annotation. **`toRenderable()` must keep returning `[]` for an empty slot** — `Component::toRenderable()` filters empty slots out so core emits no `{% block %}`, which is what preserves a component's own fallback content. `getItemInfo()` is the single source of truth behind `drush neo:alchemist:slot`.
- **ComponentValue plugin** → `src/Plugin/ComponentValue/*` + `#[ComponentValue]`. **Pick `group:` by role — it is a behavioral contract other code queries, not a form tab**: `providers` = sources a value, `fallback` = fills an empty one (`default`), `modifiers` = transforms an existing one (`prefix`, `token`, `formatted_text`), `settings` = never touches the value, just configures the prop (`widget`, `region_size`, `region_custom`). Mislabelling a non-sourcing plugin as `providers` makes `ChildrenShapeBase::childHasOwnValueProvider()` block the parent's pushdown, so nested props of that type silently render the schema's `examples` instead of authored content. Group **is** the pipeline's primary sort key (`getValueCollection()`: group weight, then the saved drag-and-drop order within the group, then remaining plugins by weight/label) — this is what guarantees `default` runs after every provider — but it is never persisted, so re-grouping needs no update hook. A **producer** also `implements ComponentValueProcessingModeInterface; use ComponentValueProcessingModeTrait;`, appends `processingModeDefaultConfiguration()` to defaults, and calls `buildProcessingModeForm()` in its form — then just produces the value (return the incoming `$value` when it can't act). The pipeline claims per the site-builder **"Processing"** mode (stop-when-found / allow-changes / block-if-empty) + `isProvidedValueEmpty()`; **never call `stopFurtherProcessing()`/`claimValue()` yourself** (vetoes like `user_has_role` are the exception). **An empty return from a non-claiming producer does not overwrite the threaded value** — the pipeline seeds from the schema `examples`, so a producer whose source is empty leaves the component author's example standing rather than blanking the prop. If your producer fills a prop whose examples are scaffolding (lists, menus, trails, placeholder images) — or names a bound source that must not fall back to placeholders — override `processingModeDefault()` to `MODE_BLOCK` so empty means empty, as `entity`/`entity_query`/`menu`/`entity_reference`/`breadcrumb` do (`ComponentValueProcessingModeIntegrationTest` pins the set). A **modifier** implements `modifyValue()`/`alterValue()` and never claims; resolve entity data through `$this->shape->getContextEntity()`, not `getEntity()` (the host), so it reads the row's entity inside a children-match row (`ChildShapeState::getRowEntity()`, recorded by `ChildrenMatchMapper::fetchValues()`, pinned by `RowContextTokenTest`). `formatted_text` has weight 100 so it renders after every other modifier. Full model → ARCHITECTURE.md "ComponentValue processing model".
- **Per-item data on the `menu` value provider** (badges, mega menu regions, …) → implement `hook_neo_alchemist_menu_value_item_alter()` (documented in `neo_alchemist.api.php`); extra `$entry` keys flow through to twig, `$entry = NULL` drops an item, and cacheability goes through `$shape->addCacheableDependency()`.
- **Make a binding follow a different referenced entity** (Commerce's selected variation instead of delta 0, a translation, a newest revision) → implement `hook_neo_alchemist_reference_alter(?EntityInterface &$target, EntityReferenceFieldItemListInterface $field, CacheableMetadata $cacheability)` (documented in `neo_alchemist.api.php`). `MatcherBase::referencedEntity()` asks it at every reference step, from both `MatcherField::recurseEntity()` (field keys such as `variations.field_media`: the `entity` provider, `entity_has_value`, headings, `render_field`, the `entity_field_value` access plugin) and `MatcherReference::recurseReferenceField()` (`entity_reference` lists such as `variations.field_media:entity`). Module-only (no theme alter), called on every resolution: bail early on fields you do not own, and add what your choice depends on to `$cacheability` (it is the prop's, so it reaches the component). neo_commerce implements it for `commerce_product.variations`.
- **Render one component instance (ajax partial refresh)** → `$entity->get($field)->first()->renderComponent($uuid)` on the `ComponentTreeItem` (→ `ComponentTreeHydrated::renderComponent()`). Same markup as the full tree (`renderInstance()` is shared with `renderify()`; first/last among access-allowed siblings; root-first image priority), tree cacheability applied, `[]` for an unknown/unpublished/forbidden instance or ancestor. Pinned by `ComponentTreeHydratedTest`.
- **Component audit check** (a rule for rendered component markup) → class implementing `Drupal\neo_alchemist\Audit\ComponentAuditCheckInterface` (`id()`, `check(\DOMDocument, ComponentAuditContext): array` of `{message, element?}`), registered as a service tagged `neo_alchemist.component_audit_check` — another module (neo_seo, say) adds its own the same way. The context carries `component`, `variant` and `entity` (the component as built from its examples / the preview's values): a check that reads the component rather than its markup runs on `variant === 'examples'` only. `$context->report(label, text)` adds a report (one per label; `run()` returns `{issues, reports}`, `audit()` just the issues), which the preview badge folds under the issues — neo_seo's *Schema (JSON-LD)* is one. A check that throws becomes an issue of its own, not a failed audit.
- **Component lint rule** (for a key of your module's own in `.component.yml`) → class implementing `Drupal\neo_alchemist\Lint\ComponentLinterInterface` (`lint(string $component, array $definition): array` of `{severity: error|warning, message}`), a service tagged `neo_alchemist.component_linter`; `neo_alchemist.component_linters` runs them all and `neo:alchemist:validate` appends their errors and warnings. A module that does not depend on neo_alchemist registers both kinds from its ServiceProvider only while neo_alchemist is enabled (neo_seo does). `ComponentAudit` renders the component through `ComponentPreviewBuilder` twice (examples; then `without_headings`: optional `heading` props unset from `#props`), runs every check on both, lists an issue found in both once, and turns each element into a locator (`tag`, index among that tag, first 80 characters of text) the preview uses to find it again. Surfaces: `drush neo:alchemist:audit <id>|--all [--theme]` (non-zero exit on issues), and the SDC preview page's top bar badge (`sdc.audit` library, `sdc-audit.ts`, its list in `panels.dropdown()`) fed by `neo_alchemist.sdc_preview_audit` (JSON, the preview's own overrides, re-fetched after each preview reload; **Show** finds the element under `[data-neo-sdc-preview="component"]`). Tests: `ComponentAuditChecksTest` (unit), `ComponentAuditTest` (kernel; fixture `na_audit_probe`).
- **Drush command** → method on `NeoAlchemistCommands` with `#[CLI\Command]`; inject via `#[Autowire(service:'…')]` (`AutowireTrait`).

## The editor preview's two-way contract with components

The form and the preview iframe address a field by one **shape id**
(`ComponentShapePluginBase::id()` — `parentId~ownName[~delta]`), stamped as `data-neo-prop` on
both sides. `src/js/component-parent.ts` owns the form half, `src/js/component-child.ts` the
preview half; `PreviewPropMapBuilder` supplies the hints that map unstamped DOM (strings,
images, links) back to a prop. Rich text (markup) also gets a `block` hint, its whole text with
tags and every space removed, matched against an element's whole text (innermost wins): no one
text node holds a few paragraphs, so the per-node `text` hint never matched it.

One rule governs the highlight: **it is only drawn when it is true.** No climbing to an
ancestor's other children, no outline on a target that is hidden, nothing when there is no
honest answer.

The same rule shapes how hints are matched, and it is worth knowing before touching
`indexPropHints()`. Hints are values, not addresses, so placing them is an assignment problem and
**not** three per-type sweeps: score every element a prop could have come from across all its hint
types at once, commit only to forced choices (iterating, because each claim narrows the rest), and
pair by position only where the candidates and the props claiming them are the same size. That last
guard is the one that is easy to drop — a component rendering its own breadcrumb has anchors
belonging to no prop at all, and one surplus element silently shifts every later claim by one row.

That last case is where components come in. A carousel's inactive slide has a perfectly good
box, so the preview cannot tell from geometry that it is not on screen — it reads `opacity: 0`,
`visibility`, `[aria-hidden]` and `[inert]` up the ancestor chain, withholds the outline, and
fires a bubbling **`neo-alchemist:reveal`** from the target. A component that hides parts of
itself listens on its root and shows the one holding it; anything that does not listen simply
gets no outline. Components must also not run timers inside the canvas.

A component that answers also sets **`data-neo-reveal`** on the element it listens on, from the
same function that binds the listener. That is the whole of what a component declares about
itself, and it is a capability — "I answer reveal" — not a widget type, so the same line serves a
carousel, an accordion or a tablist.

Everything else is measured. `component-child.ts` reports each stamped prop as
`{propId, visible, steerable}` over a `propItems` message whenever the preview settles;
`component-parent.ts` groups that against its own rows and offers a `‹ 2 / 5 ›` stepper on an
array that has at least one row on screen, at least one off it, and the marker. Pressing `›`
focuses the next row, which fires the reveal the component already answers — so there is no
second definition of "advance" anywhere.

### How the matcher grades itself

`indexPropHints()` also records **how** each prop got its element, in a module-scope
`propOutcome` map rebuilt alongside `claimedProps`. The tag is written inside `claimTarget()`,
which takes a required `via` argument — never at the call sites, because only `claimTarget` knows
a claim was actually *taken*. Two positional groups can list overlapping elements, so the refused
claims are real, and a tag written from the branch you are standing in would label a prop that
matched nothing.

Outcomes: `forced` · `positional` · `ambiguous` · `contested` · `shadowed` · `unmatched` ·
`hintless` · `style`. The whole set goes up over a `propMatch` message; `component-parent.ts`
decides which of them is worth drawing, behind `data-alchemist-dev` on the editor container.
**Keep that judgement in the parent** — it has changed once already and the parent is the side you
can edit without rebuilding the bundle that runs inside the iframe.

Only `ambiguous` is surfaced, and the measurement is why. Across `hero_s1`, `hero_s3`, `hero_s6`
and `list_s2` it fires **zero** times; injecting one surplus element carrying a value three props
shared made it fire on exactly those three. The louder-looking outcomes were retired by the same
measurement: `positional` is simply how repeating content matches (23 occurrences across three
components that are all correct), and `contested` turned out to track example content that reuses
one `href` everywhere rather than anything a developer could act on. **A warning that fires on
healthy components teaches people to ignore it** — if you widen this, measure first.

`shadowed` exists only to keep `contested` honest: a prop that lost its element to a *sibling* (a
link's title and its url are one anchor) is structural, while losing it to a prop from another
part of the component is the `hero_s3` shape. `propFamily()` tells them apart from the shape id.

Three things that shape the implementation:

- **A row with no reported ids is `unknown`, not hidden.** An array whose rows are all empty
  renders nothing, and reading that as "everything is off screen" makes it look like a fully
  collapsed slider.
- **A prop is visible if *any* of its elements is.** `hero_s1` puts each slide's picture in a
  wholly `aria-hidden` stage and its copy in a separate live stack; requiring all of them would
  report every slide off screen.
- **Reports are stored per frame size and never merged.** Each preview is its own rendering,
  sitting wherever its own slider was left. The canvas shows one size at a time unless the editor
  turns on Compare (in the preview dock), and even then the frames scrolled out of view are not
  painting. The form renders the entry for the size on screen.

Both rules are documented for component authors in the **neo-component** skill
("Component JS inside the editor canvas") — that is the copy to update if the contract changes,
since it is the one an agent building a component will read.

## Introspect at runtime instead of reading plugins

Prefer these over grepping the shape/definition code:
`drush neo:alchemist:shapes [name]` · `neo:alchemist:info <id>` ·
`neo:alchemist:components` · `neo:alchemist:validate <id>` ·
`neo:alchemist:render <id> [--live] [--scheme=<id>] [--html]` ·
`neo:alchemist:defaults [--component] [--styles] [--fix=<sdc>.<prop>,...] [--all]` (the 3.0
migration: props whose placements took author examples, and writing their `default:`; entities
sharing a default layout are resolved once per set of filled fields unless `--all`) ·
`neo:alchemist:audit <id>|--all` (rendered-markup checks: heading levels, alt text, empty
links/buttons/headings, from examples and without headings) ·
`neo:alchemist:h1-report [--problems] [--all] [--sample=N]` (each Alchemist page's H1s and
their components: every custom/hybrid page, a recent sample of each locked layout; the
entity's full view mode rendered under a request for its page) ·
`neo:alchemist:slot <neo_component id> [<slot>]` (per slot item: Twig key, theme hook,
the template filename that overrides it, and that template's variables) ·
`neo:alchemist:views-page <view>:<display> [--component=<id>]` (hand a views page to an
Alchemist-owned node: creates the node + alias, seeds the tree, removes the page display,
warns about mini pagers / uncacheable cache plugins / dangling quick-search links —
`Drush/Commands/NeoAlchemistViewsPageCommands.php`).
(Icons/schemes live in their owning modules: `drush neo:icon:list`, `drush neo:color:schemes`.)

## Tests

> **Full guide:** [web/modules/contrib/neo_alchemist/TESTING.md](web/modules/contrib/neo_alchemist/TESTING.md)
> — host-site setup, the fixture module, and how to write a Kernel test. Read it
> before adding tests. This is the fast map.

**Scope the run — do not point phpunit at the whole `tests` directory while you
iterate.** `tests/src/Unit` needs no database and the entire suite finishes in a
fraction of a second. Kernel tests are the cost: each **test method** boots a
container in its own PHP process, on the order of a second apiece, which puts a
full-directory sweep in the minutes. The database is not the lever — the same
Kernel class runs only about a quarter faster on `sqlite://localhost/:memory:`
than on MySQL — so the only thing that buys time back is **running fewer Kernel
classes**.

```bash
ddev phpunit web/modules/contrib/neo_alchemist/tests/src/Unit  # no DB, sub-second
ddev phpunit --filter=ChildrenShapeDelta                       # one class, seconds
ddev phpunit --filter='Hybrid.*Test'                           # a related set
ddev phpunit --order-by=defects --stop-on-defect               # last run's failures first
ddev phpunit web/modules/contrib/neo_alchemist/tests           # full sweep — minutes
```

The loop is: Unit suite (free) + `--filter` on the Kernel classes your change
actually touches. Sweep the whole directory **once**, when the change is
finished — not after each edit. `--order-by=defects` needs the site's
`phpunit.xml` to set `cacheResult="true"`; this one does.

- **Kernel `$modules` is short.** `enableModules()` does *not* resolve declared
  dependencies, so despite `neo_alchemist.info.yml`, this is the working baseline:
  `['system','user','neo_settings','neo_alchemist']`. **`neo_settings` is
  mandatory** — `neo_alchemist.settings` has `parent: neo_settings.repository`, and
  `neo` ships no services file. The hard floor is just `neo_settings` +
  `neo_alchemist`; `system`/`user` are conventional baseline.
- **`field` is NOT needed**, despite every prop building a field item —
  `plugin.manager.field.*` are declared in `core.services.yml`, not by the `field`
  module. Add it only for real `FieldStorageConfig`/`FieldConfig` entities. Never add
  `neo_build`/`neo_color` speculatively.
- **Fixtures live in `tests/modules/neo_alchemist_test/`**, discovered because core's
  SDC manager scans every enabled module's `components/` dir. It ships a
  **dependency-free provider twin** (`TestProvidedShape` + `TestProviderValue`,
  `group: 'providers'`) that reproduces the `childHasOwnValueProvider()` condition
  without pulling in `media`/`file`/`image`.
- **The fixture's only dependency is `neo_alchemist`, and it omits
  `core_version_requirement` on purpose** — `package: Testing` is exempt, so it tracks
  the running core rather than going silently core-incompatible (and undiscovered)
  when the parent gains a new major. It depends on no core test modules either.
- **Create `neo_component` entities in `setUp()`, not `config/install`** —
  `Component::save()` regenerates `expression`/`schema` from the live SDC, so
  checked-in config drifts. `description` is a non-nullable string and will not
  default from the SDC definition.
- **A new entity's id: the one you set, else generated.** `Component::save()` keeps an
  `'id' => …` passed to `create()` (the add and clone forms set it from their machine name
  field); only a new component with no id gets `getUniqueId()`: the SDC name, else the first
  free `<sdc>_N`. Setting an id another component owns throws on save ("already exists").
  Without an id, read `$component->id()` back before addressing its config. Writing
  `getEditable('neo_alchemist.neo_component.<assumed id>')` instead mints a config
  object with no `id` key, and the next `$storage->load()` dies with
  `EntityMalformedException: The entity does not have an ID.`, which reads as storage
  corruption, not as a wrong name.
- **Authored values without a host entity:** a config-scope `Component` with
  `setPreview(TRUE)` + `setPreviewValues(['props' => [<prop> => ['ref','value','options']]])`.
  Child option keys are `<prop>~<child>~<delta>`; set `default => 0` so a missing
  value resolves to nothing rather than silently falling back to the schema example.
- **Shape state is memoised per object** — a test comparing two resolutions must
  `resetCache()` and re-`load()`, not reuse one instance.
- **Prove a regression test can fail.** Break the fix by hand, confirm red *with a
  failure message about lost content*, restore, confirm green. For the delta suite,
  `testWarmingDoesNotChangeResolvedValues` must also go red — if it stays green the
  fixture never reached the cache-hit branch and the test is worthless.
- Use PHPUnit **attributes** (`#[Group]`, `#[DataProvider]`), not `@group`.
- **Never run `phpcbf` over files with anonymous classes** — it inserts malformed
  docblocks. Extract to named helper classes instead.

## Dev workflow gotchas

- Edit the **running site contrib copy** (`web/modules/contrib/neo_alchemist/…`); the
  source in `/Projects` is synced separately.
- **Inject services into forms as `protected` non-promoted properties**, never
  `private readonly`. Form objects are serialized into the form cache, and
  `DependencySerializationTrait::__sleep()` swaps services for their IDs using
  `get_object_vars($this)` from `FormBase`'s scope — which cannot see a private
  property declared in your subclass. The service is then serialized whole,
  dragging its object graph (a plugin manager pulls in its cache backend and
  discovery) into every cached form. Controllers are not serialized, so
  `private readonly` is fine there.
- **Composer re-extracts the module.** Any `composer require`/`install`/`update`
  deletes uncommitted work under `web/modules/contrib/neo_alchemist/` — sync to
  `/Projects` first, and run composer *before* starting new work there.
- Run **`drush cr`** after any plugin/attribute/service/prop-def change — discovery is cached.
- Run **`drush neo:build <scope>`** (front and/or back) if you changed Tailwind-scanned output.
- `neoIsPreview` is a prop set in `toRenderable()`; it's TRUE in the editor preview and in
  `neo:alchemist:render` by default, FALSE under `--live`. The CLI render deliberately
  avoids `renderBarePage` (page attachment hooks need an HTTP request/route).
- **`neo:alchemist:render` always renders from the SDC `examples`** — even with `--live`,
  which only flips `neoIsPreview`. The preview builder creates a **fresh unsaved**
  `neo_component`, so nothing a site builder configured on the saved entity runs; verify
  provider-driven output (menu, entity, views, …) by loading actual pages. What *does*
  run there is shape-level `default_plugins` — props whose shape declares one
  (breadcrumb, image, media, markup, scheme, file, local and remote video) still resolve
  through that provider, so say that rather than "nothing resolves on the CLI".
- Value-provider cacheability: dependencies added during `getPropValue()` (via
  `$shape->addCacheableDependency()`) are merged into the component build **after** the
  value is computed (`Component::getPropValues()`) — never merge shape metadata before
  the providers have run, or their tags are silently lost.
