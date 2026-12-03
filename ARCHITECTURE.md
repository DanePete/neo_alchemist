# neo_alchemist — Architecture

Developer reference for the **neo_alchemist module internals** (its PHP). If you are
authoring page-building components in a theme (`*.component.yml` / `*.twig`), that is a
different job — see the `neo-component` skill and [STYLING.md](STYLING.md). This document
is about extending and maintaining the module itself.

Paths below are relative to this module directory
(`web/modules/contrib/neo_alchemist/`).

---

## Mental model

Alchemist is a thin, editor-facing layer over **Drupal SDC** (Single Directory
Components). An SDC is a folder with a `.component.yml` + `.twig` (id = `provider:machine_name`,
e.g. `front:cards_test`). Alchemist manages any SDC that declares `neo: true`.

A **`neo_component` config entity** wraps one SDC and stores the editor configuration
layered on top of it: which props are active/editable, their field types & widgets,
slots, value transforms, filters, and access rules. At render time the entity turns the
SDC + its configured/preview values into a render array.

```
SDC (.component.yml + .twig, neo:true)
        │  wrapped by
        ▼
neo_component config entity  ──►  toRenderable()  ──►  #type: component  ──►  Twig
   (props · slots · filters · access · values)
```

Two "worlds" use the same entity:
- **Saved components** — a real `neo_component` config entity, rendered on pages.
- **Transient previews** — an unsaved entity built on the fly from the SDC's `examples`,
  used by the editor preview iframe and the `neo:alchemist:render` Drush command
  (see [ComponentPreviewBuilder](src/ComponentPreviewBuilder.php)).

---

## The `neo_component` entity

Config entity type id: **`neo_component`**. Class: [src/Entity/Component.php](src/Entity/Component.php)
(implements `ComponentInterface`). Key methods:

| Method | Purpose |
|---|---|
| `toRenderable($isFirst, $isLast, ?$routeMatch)` | Build the render array (see [Render pipeline](#render-pipeline)). The trailing route match primes the preview flag at the render boundary, replacing an ambient `\Drupal::routeMatch()` read. |
| `getPropValues()` | Iterate the active shapes, call `getPropValue()` on each, assemble the `#props` array (adds `attributes`). |
| `getPropShapes()` | The `ComponentShapePluginInterface[]` for every prop, parsed from the SDC schema. |
| `getComponentDefinition()` | The SDC plugin definition (from `plugin.manager.sdc`) for this component. |
| `getComponentSchema()` | The `schema` (props) block from the SDC metadata. |
| `getComponentSlots()` / `getSlots()` | The SDC slots / the resolved `ComponentSlot` instances. |
| `setPreview(bool)` / `isPreview()` | Toggle/read preview mode — drives `neoIsPreview` and preview-only admin UI. |
| `isComponentPreview(?$routeMatch)` | Whether this render is the editor's component preview. Takes the route as an argument (primed by `toRenderable()`) rather than reading the ambient request; with no route it reads the cached flag. |
| `invalidateDerivedSettings()` | Drop the memoised shapes/filters. Public since the SDC preview store calls it as the postcondition of a value write. |

The cache-backed preview overrides that used to sit on this interface —
`getPreviewValues()`/`setPreviewValues()`, the preview style setters and
`getPreviewContext()`/`setPreviewContext()` — have moved off the entity into the per-user
`SdcPreviewStore`; the entity keeps only the in-memory preview flags. See the SDC preview
workspace store under [Draft model](#draft-model-two-stores-two-key-spaces).

**Transient preview entity** — do not `create()` by hand; use the service:

```php
/** @var \Drupal\neo_alchemist\ComponentInterface|null $entity */
$entity = \Drupal::service('neo_alchemist.preview_builder')->build('front:cards_test', $preview = TRUE);
// id = 'sdc_preview_<crc32b>', status = TRUE, preview flag = $preview,
// props seeded from the SDC's `examples`. Returns NULL if the SDC is missing or not neo:true.
```

`build()` takes a `$preview` flag: `TRUE` (default) exposes `neoIsPreview` and preview
behavior; `FALSE` renders the runtime path. Both the preview controller and
`neo:alchemist:render --live` route through this one method.

### Aggregate mode

A component can set `aggregate: TRUE` (the "Enable Aggregation" action on the manage
form, [ComponentAggregateForm](src/Form/ComponentAggregateForm.php), route
`/admin/config/neo/alchemist/{neo_component}/aggregate`). It exists for the case where
every prop should be filled from **one** source — a listing component whose heading,
image, link and body all come from the same iterated node — instead of attaching the same
`entity_query`/`views` provider to eight props and keeping eight copies of its
configuration in sync.

The whole props schema is wrapped in one synthetic object prop named `_aggregate`
(`getAggregateSchema()`), so:

| | Normal | Aggregate |
|---|---|---|
| `getPropShapes()` | one shape per schema prop | exactly one: `_aggregate` (an `ObjectShape`) |
| `settings.props` keys | `heading`, `image`, … | `_aggregate` only |
| Prop config route | `/prop/heading` | `/prop/_aggregate` |
| What the SDC receives | unchanged | unchanged — `getPropValues()` unwraps `$values['_aggregate']` |

The real props become **children** of that object, which is why they are configured
through the children-match "Shape Fields" UI (`_expand`, `_reference~…`, `_raw:*`, …)
rather than each having its own prop form. It is also the only way an `array` prop is
reached as a *child* rather than as a root — the case the iterability contract above is
about.

Three places special-case the name:

- `Component::getPropValues()` unwraps `_aggregate` so SDC still gets the flat prop set.
- `Component::setPropShapeSettings()` refuses to persist any shape other than `_aggregate`
  while aggregating, so a stray save cannot reintroduce per-prop settings.
- [ComponentPropAccessCheck](src/Access/ComponentPropAccessCheck.php) resolves `_aggregate`
  directly, because it is not a member of `getComponentSchema()['properties']` and the
  normal lookup would 404 the prop form.

> ⚠ **Toggling aggregation discards prop value settings, in both directions.** Flipping the
> flag changes the prop set, so the generated expression changes, so `preSave()` takes its
> `setSetting('props', [])` rebuild branch. Enabling drops every per-prop provider
> configuration; disabling drops the whole `_aggregate` configuration and rebuilds the
> per-prop keys from schema defaults. There is no merge and no undo — the confirm form
> warns, and `AggregateModeTest` pins the behavior so a future change to it is deliberate.

---

## Prop-def + ComponentShape system

This is the core extension surface: how a prop `type` in a `.component.yml` (e.g.
`type: heading`, `type: image`, `type: scheme`) becomes an editor field + render value.

Two layers:

1. **Prop-defs** — declarative shape definitions in `*.neo_component_prop_defs.yml`
   (this module's is [neo_alchemist.neo_component_prop_defs.yml](neo_alchemist.neo_component_prop_defs.yml)).
   Each entry carries `title`, `type` (JSON-schema type), `properties`, `required`,
   `examples`, and a `twig` render pattern (`prefix`/`content`/`suffix` using `%name%`).
   Discovered by [ComponentPropDefPluginManager](src/ComponentPropDefPluginManager.php)
   (`plugin.manager.neo_component_prop_def`).

2. **ComponentShape plugins** — the PHP behind a prop type: value coercion, field
   type/widget defaults, and render transforms. Base class
   [ComponentShapePluginBase](src/ComponentShapePluginBase.php); plugins live in
   [src/Plugin/ComponentShape/](src/Plugin/ComponentShape/) (30+: `StringShape`,
   `HeadingShape`, `ImageShape`, `LinkShape`, `RegionShape`, `SchemeShape`,
   `StyleShape`, …; note `menu` has no shape class — it is a prop-def filled by the
   `MenuValue` value plugin, and `ImageSize.php` is the `image_size` shape despite
   lacking the `*Shape` suffix). Discovered by [ComponentShapePluginManager](src/ComponentShapePluginManager.php)
   (`plugin.manager.neo_component_shape`); `getInstancesFromSchema()` builds the shape
   tree for a component.

### The shape's roles

`ComponentShapePluginInterface` is a union and declares nothing of its own: an `extends`
list and an empty body. Behind it are fourteen **role** interfaces, each named for what
a caller wants from a shape, plus the five Drupal interfaces the shape has always
extended. Every method lands on exactly one role, so nothing is reachable twice and
nothing is lost — `ShapeRoleInterfaceTest` pins that, along with a twelve-method ceiling
no role may grow through.

| Role | Methods | The caller need it answers |
|---|---|---|
| [Identity](src/ComponentShapeIdentityInterface.php) | 4 | Name this shape. |
| [Schema](src/ComponentShapeSchemaInterface.php) | 9 | Read the prop schema. Carries the six JSON-schema constants `getType()` returns. |
| [Value](src/ComponentShapeValueInterface.php) | 8 | Resolve a value. |
| [Render](src/ComponentShapeRenderInterface.php) | 2 | Turn a resolved value into a render value. |
| [Form](src/ComponentShapeFormInterface.php) | 7 | Build and process the prop form. |
| [FieldMatch](src/ComponentShapeFieldMatchInterface.php) | 5 | Match an entity field to the prop. |
| [FieldItem](src/ComponentShapeFieldItemInterface.php) | 8 | Treat the prop as a field item. |
| [Tree](src/ComponentShapeTreeInterface.php) | 7 | Walk the shape tree — parents, the root shape, child shapes. |
| [Expansion](src/ComponentShapeExpansionInterface.php) | 6 | Ask what is expanded. |
| [Providers](src/ComponentShapeProvidersInterface.php) | 6 | Read the value providers. |
| [Context](src/ComponentShapeContextInterface.php) | 8 | Ask what the shape is attached to. |
| [State](src/ComponentShapeStateInterface.php) | 11 | Ask active / required / editable / locked. |
| [Options](src/ComponentShapeOptionsInterface.php) | 6 | Read the empty/default/access options, and reach the nested option store. |
| [Lifecycle](src/ComponentShapeLifecycleInterface.php) | 6 | Say whether it initialised, and receive the component's events. |

Every role extends `Identity`, so a caller that resolves a value can still name the prop
it was resolving without widening back to the union.

**Accept the smallest role that covers what you use.** The union is 93 shape methods; a
ComponentValue plugin that resolves a value wants `ComponentShapeValueInterface` — eight
signatures, twelve with the identity it extends. The boundaries were drawn from the
measured call sites rather than by grouping the implementation: of the module's 218 shape
consumers, the median reaches into one role and 82% reach into two or fewer. The two that
need nearly all of them — the `neo_component` entity and the `DefaultValue` plugin — are
the orchestrators the union is for.

Narrowing is also what makes a **test double** honest. Mock a role and a misspelled method
name fails the test; on a double the width of the union it returns NULL and the test
passes. `ShapeDoubleTrait` is how tests build these — see [TESTING.md](TESTING.md).

**The handle a ComponentValue plugin inherits is one such narrowing.** The value base's
`$shape` property and `ComponentValuePluginInterface::getShape()` are typed as
[`ComponentValueShapeInterface`](src/Value/ComponentValueShapeInterface.php) — `Context` +
`Value` + cacheability, the roles every producer is owed (which prop, what it is attached
to, the value it threads, the dependencies it records). The union extends this handle, so a
full shape satisfies it while the plugin only holds the narrow view; reaching a role outside
it through `$this->shape` is a static error. A producer that needs more — schema, tree,
options, form — **declares it** by overriding `getShape(): ComponentShapePluginInterface`
(the union is a subtype of the handle, so this narrows the return type covariantly) and
reaching through `$this->getShape()`. Off-role capability reaches (`Interable`, the Media
setters, `RegionShape`) narrow with an `instanceof` at the call site instead.
`ComponentValueShapeHandleTest` pins the handle and that no override widens it.

Narrowing bounds what you may call on the shape you were handed; it does not bound the
tree. `Tree` hands back whole shapes, because arriving at a parent or the root shape is
normally the prelude to asking it something a tree role could not answer. Walking the tree
therefore widens again, deliberately.

**Roles are not capabilities.** A role is a view any shape can be taken as; a capability is
something only some shapes have, and a caller tests for it with `instanceof`:

| Capability | Meaning |
|---|---|
| [ChildrenMatch](src/ComponentShapeChildrenMatchPluginInterface.php) | Has child shapes a producer can map onto. `StructuredObjectShapeBase` declares it directly; `ChildrenShapeBase` gets it through `Children` below. |
| [Children](src/ComponentShapeChildrenPluginInterface.php) | Extends `ChildrenMatch`, adding child shape refs and auto-match properties. |
| [Interable](src/ComponentShapeInterablePluginInterface.php) | Iterability — min/max items. Note the class name is misspelled; grep for `Interable`. |
| [Expanded](src/ComponentShapeExpandedPluginInterface.php) | May be expanded. |
| [Media](src/ComponentShapeMediaPluginInterface.php) | Can be filled from a media entity. |
| [Region](src/ComponentShapeRegionPluginInterface.php) | Marker — the prop is a region. |
| [Style](src/ComponentShapeStylePluginInterface.php) | Offers style options. |

One role is deliberately **outside** the union — `ComponentShapeSetupInterface`, described
under the lifecycle below.

### Options, and the two sealed stores

Every shape in that tree carries three options — `empty` (render nothing), `default`
(sit on its own default value) and `access` (an editor may change it) — as
[ComponentShapeOption](src/ComponentShapeOption.php) objects. Where they *come from* is
[NestedOptionMap](src/NestedOptionMap.php), reached through
`ComponentShapePluginInterface::getNestedOptionMap()`: one store on the root shape,
keyed by shape id, holding a saved layer (what a site builder configured, and what
round-trips through `settings.props.*.options`) over a fallback layer (what a value
provider would like when nothing else has an opinion). It is separate from the shapes
because a parent sets options for children that do not exist yet — a provider runs
during the parent's `init()`. Note the two layers union by top-level key rather than
merging, so one saved option discards a shape's whole fallback entry; that is
deliberate and pinned by `NestedOptionMapTest`.

A placement's stored options enter the saved layer in
`ComponentShapePluginManager::getInstancesFromSchema()`. The editor always writes an
`options` key for every prop it stores, so editor data never reaches the fallback by
omission. Code writing a tree by hand usually leaves the key out, and its value would then
take the fallback: hidden, or on the default, and never rendered. So a stored prop with
**no `options` key** gets options derived from its value by
[StoredValueOptions](src/Shape/StoredValueOptions.php): `{empty: 0, default: 0}` for every
non-empty value in its subtree, keyed exactly as `id()` keys them (`items~image~0`), and
`{empty: 1, default: 0}` for every child a stored object, heading or array row leaves out
(style children and slugs excepted), so an omitted part renders nothing rather than the
example. They merge like any instance options, so locks still win, empty values keep their
fallback, and a present `options` key, even `[]`, is untouched. Raw values written through
`ComponentTreeItem::addComponent()` / `updateComponent()` are first converted to
`{ref, value}` by [ComponentPropValueNormalizer](src/ComponentPropValueNormalizer.php).
A top-level `NULL` is the normalizer's way to hide a prop. Both are pinned by
`StoredValueWithoutOptionsTest`.

Stored values and saved prop settings each record the `ref` they were written for, and both
are discarded when it no longer matches the prop's shape
(`ComponentShapeSchemaInterface::isStoredRefCompatible()`), so a prop whose type changed starts
over. A shape that can read another type's data widens that check: `StyleToggleShape` reads
`boolean`, which is what lets a `boolean` prop become a `style_toggle` (a checkbox on the
Style tab) without resetting any page. Pinned by `StyleToggleShapeTest`.

A shape's `init()` **seals** its scope of the map, because its children read their
options as they are built. Writing a child option afterwards asserts rather than
silently doing nothing. A shape's *own* options stay writable — a submitted form is
where most of them come from, and that is long after init.

`init()` seals a second store the same way: [ChildShapeState](src/ChildShapeState.php),
which holds what a producer decided about individual children (hide / default / lock, plus
per-child value plugins) and which entity each mapped row came from. A shape's
`getContextEntity()` walks up its chain to the nearest recorded row entity, falling back to
the host (`getEntity()`); token replacement uses it, so a per-row token template reads the
row's entity rather than the page's. Both stores share `ShapeScopedStoreTrait` — one instance on the
root shape, cheap per-shape views onto it via `forShape()`, and a per-shape deadline.
Per shape, not per store: children initialize strictly after their root and go on
being configured afterwards.

**Who reads those flags is [ChildOptionPolicy](src/ChildOptionPolicy.php), and only it.**
It takes a parent shape, a child, a delta and a child count, and applies both the per-child
producer flags and the inherited parent-constrains-child rules. Both children-bearing bases
reach it the same way — `$this->childOptionPolicy()->apply(…)`, from
[ChildShapeStateTrait](src/Plugin/ComponentShape/ChildShapeStateTrait.php), which is the
shared seam and where the instance is memoised — at the equivalent point in child
construction. Neither base keeps a copy of the branches, so a third one cannot forget the
rules: it picks them up with the trait. This used to live on `ChildrenShapeBase` alone —
`StructuredObjectShapeBase` built its children by a different routine and read none of the
flags, so the same producer configuration behaved differently depending on which base a
shape happened to extend. `ChildOptionPolicyCrossBaseTest` is the regression.

Its branch **order is load-bearing**, and the code says so at the call site:
`ComponentShapeOption::setAccess()` is last-write-wins while `::setLockedValue()` is
first-write-wins, so the "parent cannot expand, withdraw every toggle" branch must outrank
the access grant the config scope makes. Reorder them and every media prop opens per-child
access in its configuration form — a media shape being exactly an object shape that refuses
expansion.

The seals exist because these two deadlines cannot live in the type, which is where
the rest of the shape lifecycle went. [ComponentShapeSetupInterface](src/ComponentShapeSetupInterface.php)
holds the seven things that must happen before a shape is initialised — `addParentShape()`,
`setDelta()`, `setParentValue()`, `setOverrideValue()`, `allowInitPlugins()`, `addPlugin()`
and `init()` itself — and `ComponentShapePluginInterface` does **not** extend it, so calling
one on an initialised shape is a compile error rather than an `assert()` that compiles out
in production.

The direction is the point: **setup extends the union, not the reverse.** A shape under
construction is a shape with *more* available, so the setters return the setup interface and
a chain does not widen halfway through, while `init()` returns the union — that return type
is the handoff to an initialised shape. `ComponentShapePluginManager::getInstance()` returns
`?ComponentShapeSetupInterface`, being the only source of an uninitialised shape.

That only works for *shape* methods; these two stores are reached through an accessor that is
still **read** after init, so no interface can withdraw them and the seal carries the deadline
instead.

### Render mode is threaded, not stashed

Nothing else about a shape is implicit state. Whether a shape is *rendering* — the
last piece that was — is now the `?Attribute $renderAttributes` argument threaded
down `getValue()` → `buildValue()` → each child's `getValue()`, non-NULL exactly when
the pre-render stage should run. It used to be a flag `getPropValue()` set on `$this`
while the predicate reading it read the **root** shape's. Both halves of that mattered:
during a full render every nested shape read the root's flag and rendered, which is why
threading has to reach every container; but `getPropValue()` called on anything *other*
than a root set a flag nobody read, so it silently skipped the render pass and returned
the un-rendered value. Two consequences worth knowing: the same `Attribute` object
reaches every nested shape, which is how a nested style prop merges classes onto the
component wrapper; and `getPropValue()` now works on any shape, so a caller can render
one prop of a subtree without going through `Component`.

The `#[ComponentShape]` attribute ([src/Attribute/ComponentShape.php](src/Attribute/ComponentShape.php))
— id is `prop`:

| Field | Meaning |
|---|---|
| `prop` | The shape id / the `type:` value authors write (e.g. `string`). |
| `label` | Human name (`TranslatableMarkup`). |
| `default_field_type` / `_with_options` | Drupal field type when Alchemist stores this prop (the `_with_options` variant is used when the prop is an enum, e.g. `list_string`). |
| `default_field_widget` / `_with_options` | Edit widget (e.g. `string_textfield` / `options_select`). |
| `supports_field_types`, `supports_field_props` | Which Drupal field types/props this shape can map from. |
| `formats` | Alternate configs keyed by name (e.g. `textarea` → `string_long`/`string_textarea`). |

Canonical example — [src/Plugin/ComponentShape/StringShape.php](src/Plugin/ComponentShape/StringShape.php):

```php
#[ComponentShape(
  prop: 'string',
  label: new TranslatableMarkup('String'),
  default_field_type: 'string',
  default_field_type_with_options: 'list_string',
  default_field_widget: 'string_textfield',
  default_field_widget_with_options: 'options_select',
  formats: ['textarea' => ['default_field_type' => 'string_long', 'default_field_widget' => 'string_textarea']],
)]
class StringShape extends ComponentShapePluginBase {
  protected function preRenderValue(mixed $value, Attribute $attributes): mixed { … } // stored → render value
  public static function getGenerationExamples(array $prop) { … }                     // Drush scaffolding defaults
  public static function onGenerateTwig(NeoComponentTwig $twig) { … }                 // suggested twig on generate
}
```

To **inspect** shapes at runtime without reading the plugins, use
`drush neo:alchemist:shapes [name]` (see [Drush surface](#drush-surface)).

---

## Plugin families

| Family | Dir | Manager service | Purpose |
|---|---|---|---|
| ComponentShape | `src/Plugin/ComponentShape/` | `plugin.manager.neo_component_shape` | Map a prop `type` → field + render value (the shape system above). |
| ComponentSlot | `src/Plugin/ComponentSlot/` | `plugin.manager.neo_component_slot` | Fill a named SDC slot from a source (`EntitySlot`, `ViewsSlot`, `BlockSlot`, `FormSlot`, `EntityFieldSlot`, …). |
| ComponentValue | `src/Plugin/ComponentValue/` | `plugin.manager.neo_component_value` | Provide or transform a prop value — producers (`entity_reference`, `entity_query`, `media`, `default`, …) and modifiers (`prefix`/`suffix`/`format`/`size`). Run in a claim-based pipeline; see "ComponentValue processing model". |
| ComponentFilter | `src/Plugin/ComponentFilter/` | `plugin.manager.neo_component_filter` | Conditionally include/adjust components (`StringFilter`, `OptionFilter`, `EntityFilter`, `NumberFilter`). |
| ComponentAccess | `src/Plugin/ComponentAccess/` | `plugin.manager.neo_component_access` | Access/visibility rules for a component or prop. |

Supporting managers: `plugin.manager.neo_component_group`, `…_value_group`, `…_size`,
`…_filter_options`. Each family also has a `#[Component*]` attribute in
[src/Attribute/](src/Attribute/) and (for slot/filter/access) a small factory service
(`neo_component.slot.factory`, `.filter.factory`, `.access.factory`).

### Configured plugins: slot, filter and access are one kind of thing

Those three families are the same shape — a plugin picked from a list, configured, and stored
on a `neo_component` under a uuid — and used to own that shape three times over.

- [ConfiguredPluginInterface](src/ConfiguredPlugin/ConfiguredPluginInterface.php) is what such a
  plugin answers to: `label()`, `settingsSummary()`, and the static
  `isApplicable(ComponentInterface)` that decides whether it is offered at all.
- [ConfiguredPluginManagerBase](src/ConfiguredPlugin/ConfiguredPluginManagerBase.php) owns instantiation (each
  family supplies only its constructor call) and `getFilteredDefinitionsFromComponent()`, the
  narrowing every add picker is built from. That method existed on the slot manager, was
  copied to the access manager, and was **missing from the filter manager** — so the filter
  form listed every definition and a site builder could configure a filter that does nothing.
  Owning it here is what stops a fourth family shipping without it.
- [ConfiguredPluginWrapperInterface](src/ConfiguredPlugin/ConfiguredPluginWrapperInterface.php) is the stored
  pair — uuid, plugin id, settings — that `ComponentAccess` and `ComponentFilter` both are,
  with [ConfiguredPluginWrapperTrait](src/ConfiguredPlugin/ConfiguredPluginWrapperTrait.php) supplying the
  memoisation rule.
- [ConfiguredPluginKindInterface](src/ConfiguredPlugin/ConfiguredPluginKindInterface.php)
  declares what differs between access and filter — the manager, the entity accessors, the
  form mode, the label, and any fields the family carries of its own. One controller
  (`ComponentConfiguredPluginController`) and one form (`ComponentConfiguredPluginForm`)
  serve both, replacing four controllers and two forms. Filter's extra fields (title,
  description, default value, editable, required) come from `FilterKind::buildForm()`.

**Adding a third kind** is an implementation of `ConfiguredPluginKindInterface`, a service, and
two route entries carrying `neo_kind` — not four near-identical classes. Slot is a candidate:
its manager already shares the base, but its form is a staged list rather than a single-item
add/edit screen, and its Twig-key column is genuinely its own.

### ComponentValue processing model

A prop's value is built by running its enabled ComponentValue plugins across phases:
**provide** (`provideDefaultValue`) → **alter** (`alterValue`, default + override passes)
→ **modify** at render (`modifyValue`), driven by
`ComponentShapePluginBase::getDefaultValue()` / `buildRenderValue()`.

**Tokens in free text need no plugin.** `buildRenderValue()` passes every free-text value
through [ShapeTokenReplacer](src/Shape/ShapeTokenReplacer.php) after `preRenderValue()` and
before the modifiers (`formatted_text` renders markup, after which there is no text left to
replace in). A shape opts in by returning a context from `getTokenContext()`:
`StringShape` (plain, but not an `enum`: that is an option key), `MarkupShape` (markup),
`UriShape` (uri). `UrlShapeTrait::preRenderValue()` also replaces a `url` / `link`'s uri and
title itself: a `url` holds both in one value, and a link resolved from its Default Value is
built without its `uri` / `title` child shapes. Linkit rebuilds a link's URL from the field
item, query string included, so a uri whose tokens were replaced goes to it on a copy of the
item carrying the resolved uri: Linkit still substitutes (a file's URL for a file link) and
copies back the resolved query rather than the raw tokens.
It runs on every site's saved content, so it is guarded:

- Only tokens of a **registered type** are touched. Core's scanner reads any
  `[word:anything]` as a token and its `clear` option removes them all, which would eat an
  editor's "[Note: call ahead]". A registered token that resolves to nothing is removed.
- Escaping follows the destination: plain text via `replacePlain()` (Twig escapes it),
  markup via `replace()` (a token value is HTML-escaped inside trusted HTML), and in a uri a
  token in the query or fragment is URL-encoded while one in the path stays raw.
- Tokens resolve against `getContextEntity()` plus the global types. An unsaved placeholder
  host is not data, so its tokens clear instead of reading a throwaway entity.
- Values without a `[` return before the service is even fetched.

The entity and the token metadata are added to the shape's cacheability, which for a child
shape is the root's (next paragraph). The `token` / `link_title` / `link_uri` modifiers still
apply their own templates afterwards; a value they produce has no tokens left to find.

**A child shape records cacheability into its root.** `getCacheableMetadata()` on a non-root
shape returns the root's object, because `Component::getPropValues()` merges only root
shapes: what an array row's link or an object's child recorded (a `LinkAccess` decision, an
entity a token read) used to stay on the child and never reach the render array. Pinned by
`ChildShapeCacheabilityTest`.

**Groups declare a plugin's role**, and are the source of truth other code queries — they are
not just prop-form tabs. Defined in
[neo_alchemist.neo_component_value_groups.yml](neo_alchemist.neo_component_value_groups.yml):

| Group | Role | Members |
| --- | --- | --- |
| `providers` | **source** a value | `entity*`, `media`, `menu`, `views`, `heading`, `breadcrumb`, `page_title`, `event`, the vetoes, `site_settings_*`, `taxonomy_*` |
| `fallback` | **fill** it when nothing sourced one | `default` |
| `modifiers` | **transform** it | `prefix`, `suffix`, `token`, `number`, `link_*`, `media_image_size`, `formatted_text` |
| `settings` | **don't touch it** — configure the prop | `widget`, `region_size`, `region_custom` |

Ask a shape a behavioral question with `getValueCollection()->getActiveInstances($groupId)`
rather than by naming plugin ids — `getActiveInstances('providers')` answers "does this shape
source its own value?", which is exactly how `ChildrenShapeBase::childHasOwnValueProvider()`
decides whether a parent may push its value down into a child. **A new plugin picks its group by
role**; putting a non-sourcing plugin in `providers` silently makes nested props of that type
discard authored content in favour of the schema's `examples`.

**Group is the primary sort key of the pipeline.** `ComponentShapePluginBase::getValueCollection()`
orders plugins by the group's own `weight` (`providers` -5 → `fallback` -3 → `modifiers` 0 →
`settings` 5) and only then within each group: the site builder's saved drag-and-drop order first
(that is the only order the prop form can express — each group lists its active plugins as one
draggable list), followed by the remaining available plugins in definition order (plugin
`weight`, then label).

**The prop form** (`ComponentPropForm`) is one of the two adapters of the **staged plugin list
mold** ([StagedPluginListInterface](src/Form/StagedPluginListInterface.php) +
[StagedPluginListTrait](src/Form/StagedPluginListTrait.php)); `ComponentSlotForm` is the other.
The mold is: op state in the form state (`OP_LIST`/`OP_ADD`/`OP_EDIT`/`OP_UPDATE`/`OP_REMOVE`/
`OP_CANCEL` — named once, on the interface), a draggable summary table, an add-plugin select,
an edit pane with Update and Cancel, mutation performed inside `validateForm()`, staging on the
form object's own cached unsaved entity, and an AJAX rebuild. The trait owns the elements, so a
fix to any of them reaches both forms. What each adapter keeps is how it addresses an item: the
slot form by uuid (a slot may hold two of the same plugin), the prop form by plugin id within a
shape × group section (a shape holds each provider at most once, and one form carries many
sections).

For the prop form that means: one vertical tab per plugin-bearing shape (the prop, then each
expanded child), the four value groups stacked inside as badged sections, and — for multi-plugin
groups — only the ACTIVE plugins listed as summary rows (`settingsSummary()` + the
processing-mode badge) with an *Add provider* select for the rest; one plugin's settings form is
open at a time. Single-plugin groups (`fallback`'s `default`, `settings`' `widget`) stay inline.
Nothing persists until Save, and a status message says so once the staged settings diverge.

The sharp edge is the limited-validation detection, and it is owned by
[LimitedSubmissionTrait](src/Form/LimitedSubmissionTrait.php) — one method, inherited by every
form that asks. `Button::getInfo()` defaults `#limit_validation_errors` to FALSE, so "is this a
limited submission" must test for an *array*: a presence check classifies every button (Update
and Save included) as limited and silently skips the commit path
(`ComponentPropFormUxTest::testUpdateTriggerCommitsTheOpenPane` and `LimitedSubmissionTest` pin
this). Nine files in the module set that key; the three that *branch* on it — the prop form, the
slot form and `ComponentConfiguredPluginForm` — all read it through that one method. So
re-grouping a plugin *does* move it in the pipeline, and `default` — group `fallback`, weight
1000 — is guaranteed to run after every provider no matter which one the site builder enabled
first. Ordering the saved plugins flat instead is what let a `fallback` run ahead of a
`providers` plugin, whereupon the provider overwrote the default it had just supplied with its
own empty result and the configured default silently vanished. Group is still **never
persisted**: stored settings are keyed by plugin id (`plugins.<shapeId>.<pluginId>`) and the
order is recomputed on load, so changing a plugin's group needs no update hook.

The site builder picks each producer's behavior via a standard **"Processing"** select:

- **Stop when found** (`MODE_STOP_WHEN_FOUND`, default) — a non-empty value is
  authoritative (later producers skip); an empty result falls through to the next.
- **Provide, allow changes** (`MODE_CONTINUE`) — never claims; the value survives and
  later producers may replace it.
- **Block if empty** (`MODE_BLOCK`) — claim always, so an empty result renders nothing
  and no later producer runs.

**A producer that comes up empty without claiming does not destroy the value threaded
into it.** The pipeline seeds each prop from its schema `examples` and threads that seed
through the producer search, so "falls through to the next" means the seed (or an earlier
producer's answer) is still in hand when the search ends: attaching a provider to a prop
cannot leave it worse off than never having attached one. That is why `default`
(`fallback`) tests for *the untouched example* rather than only for emptiness — it is
routinely handed the seed. The counterweight is the claim: **block** and the vetoes exist
to say "nothing IS the answer". Choose block for any prop whose examples are editor
scaffolding — placeholder cards, placehold.co images, invented menu links — rather than a
usable default; it is already the shipped default for the producers that fill those props
(`entity_query`, `entity_filter`, `views`, `menu`, `taxonomy_menu`, `taxonomy_children`,
`taxonomy_siblings`, `entity_reference`, `breadcrumb`), and
`neo_alchemist_update_11003()` migrated existing components onto it.

Modifiers always run afterward regardless.

**The provide phase is one collaborator.**
[`ValueProviderSearch`](src/ValueProviderSearch.php) is handed the ordered producers, the
seed and the shape, and returns the value the phase settled on — the seed threading, the
empty-versus-claimed test and the break all live in its one `search()` method, and it
holds no state. `ComponentShapePluginBase::computeDefaultValue()` resolves the seed, calls
it, and keeps none of the branches. Testing the pipeline's central rule no longer needs a
container: the search takes a list, a seed and a shape, so every ordering, claim, veto,
fall-through and block case is expressible against a handful of producers built as
three-line fakes ([`ValueProviderSearchTest`](tests/src/Unit/ValueProviderSearchTest.php)).

**A producer returns an outcome; it holds no claim state.** A producer answers
`provide($value)` with a [`ComponentValueProvision`](src/Value/ComponentValueProvision.php)
— `offer($value)` ("here is my value; let the mode decide its fate") or `claim($value)`
("this value is authoritative; halt the search and keep it, even if empty"). A producer
that came up empty *abstains* by offering the value it was handed, so the search carries
the threaded value past instead of destroying it. The provision is immutable and the
instance carries nothing between passes, so the same producer run across two props cannot
leak a claim from the first into the second. This replaced a mutable `claimed` boolean on
the long-lived plugin and the five interface methods that managed it — `claimValue()`,
`stopFurtherProcessing()`, `hasClaimedValue()` among them — which is why the old
"re-fetch the instance list to reset the flag" side effect is gone: there is nothing left
to reset. Mechanics:

- **The mode decides for an unclaimed offer.** For each producer the search reads the
  provision's value; if the provision did not already claim and the producer `implements
  ComponentValueProcessingModeInterface` (+ `use ComponentValueProcessingModeTrait`) it
  asks `claimsValue($value)`, which answers per the chosen mode +
  `ComponentShapeValueInterface::isProvidedValueEmpty()` (shared "found vs empty" test:
  an array is empty once the `size` sentinel seeded by `media_image_size` is discounted;
  a scalar is empty only when `NULL` or `''`, so a legitimate `0`/`'0'`/`FALSE` still
  counts as found). An empty, unclaimed result leaves the threaded value standing; a
  claim stops the search.
- **`default`** (weight 1000, group `fallback`) only fills when the value is still
  empty *or is still the untouched schema example*, so a non-claiming producer's value
  survives to render while a site builder's configured default still supersedes the
  component author's placeholder. Note that blocking claims before it runs: a prop with a
  configured Default Value must not put its producer on block, or the default never gets
  a turn.
- Three kinds of producer claim for themselves, and they are the whole list. **Veto**
  producers (`user_has_role`, `entity_has_value`) opt out of the mode; their `provide()`
  returns `ComponentValueProvision::claim(FALSE)` when the gate fails and `offer($value)`
  when it passes. **`default`** claims once it has filled, so clearing a configured
  default cannot fall back to the component author's example. **`event`** does use the
  mode, and additionally raises the claim when a subscriber called
  `$event->stopFurtherProcessing()` — a veto from code that has already seen the value
  outranks the mode a site builder picked in the form.

**Entity-field matching** — the `entity` producer sources a prop straight from an entity
field via `ComponentValueMatchTrait`. Its `field` select takes a matcher key (a dotted
reference path, plus the `_render` pseudo-field for markup props), and an optional
`field_fallback` names a second field consulted **only when the first resolves to
nothing**. Emptiness is `ComponentShapePluginBase::isProvidedValueEmpty()`, not
`empty()`, so a legitimate `0`/`'0'`/`FALSE` does not fall through. The fallback derives
its own child-property mapping from its own field definition — a manual
`field_properties` map describes the primary field's properties and would misread a
different one — and `_render` is deliberately not offered for it, since it is a
rendering mode carrying its own formatter config rather than a field. When both fields
are empty the primary's value is returned, so the pipeline sees exactly the emptiness it
would have without a fallback configured.

**Children-match pseudo-fields** — producers that map entity fields onto child shapes
(`entity_reference`, `entity_query`, `entity_load`, `entity_filter`, `views`, …) share the
`neo_alchemist.children_match_mapper` service
([src/ChildrenMatch/ChildrenMatchMapper.php](src/ChildrenMatch/ChildrenMatchMapper.php)) and implement
[ChildrenMatchSourceInterface](src/ChildrenMatch/ChildrenMatchSourceInterface.php) — two methods:
`getChildrenMatchEntities()` resolves the entities to iterate, and
`buildChildrenMatchSourceForm()` builds the controls that configure how they are found and
returns the [ChildrenMatchScope](src/ChildrenMatch/ChildrenMatchScope.php) the mapping table binds
against. A source that also contributes field choices of its own (only `views` does, for
the columns a view renders that are not fields on the row's entity) implements
[ChildrenMatchFieldSourceInterface](src/ChildrenMatch/ChildrenMatchFieldSourceInterface.php) and
**registers its own handler** through `getChildrenMatchHandlers()`. A handler's name is
the prefix it claims, so anything no handler claims falls through to the field matcher,
which is what keeps `_entity:*` working on a views mapping.
`getChildrenMatchEntities()` returns a
[ChildrenMatchResult](src/ChildrenMatch/ChildrenMatchResult.php), and choosing among its three
constructors is the whole of a source's render-time contract: `unavailable()` (nothing
configured — the threaded value stands), `of()` (these entities; an empty list still maps,
which for a non-iterable shape yields the per-child empty map that hides an unbound child)
and `emptyValue()` (ran, found nothing, and empty must resolve to `[]` — because that
per-child map reads as NON-empty to `isProvidedValueEmpty()` and a `stop_when_found`
producer would claim it and starve the fallback below).

This was a trait until the componentvalue-pipeline work: three collaborators assigned by
convention in seven hand-written constructors, and forgetting one produced no error until a
particular mapping path ran. As a service the container supplies them. `entity_reference`
serves array **and**
object/aggregate shapes (an object takes the first published referenced entity); with
that, the canonical **primary-source-with-fallback recipe** works on an aggregated
component exactly as it long has on list props: `entity_reference` (mode
`stop_when_found`) ordered above `entity_query` (mode `block`) — a filled reference
claims, an empty one falls through to the query, and an empty query claims emptiness so
schema examples never leak. The mapper renders the mapping as a table — one Property →
Source row per child, explicit `#parents` keeping the stored `shape_fields` tree exactly
as before the layout — with the rarely-used controls (`shape_published`, the "Copy field
mapping from" convenience that clones a sibling provider's mapping) behind a collapsed
**Advanced** section, their `#parents` likewise unmoved. Its per-child source select offers, besides real
fields, `_`-prefixed pseudo-fields:
`_default` (use the child's default), `_event` (ComponentValueEvent), `_expand`
(configure grandchild shapes), `_reference~<key>` (follow a reference and recurse),
`_render` (render a field with a formatter), `_raw:*` (literal boolean/string), and
`_self` (use the **iterated entity itself** as a media-shape child's value — offered
when iterating media entities, e.g. a media reference field as the iteration source;
bundle support is checked strictly at fetch time and the value comes from the shape's
`getValueFromMedia()`). Each pseudo-field is **one handler class** implementing
[ChildrenMatchHandlerInterface](src/ChildrenMatch/ChildrenMatchHandlerInterface.php) — it owns its
option, its form branch and its fetch together, so the three cannot drift — and the mapper
finds them through a name-keyed map, never string concatenation or `method_exists()`. A
name that is in no handler's map is not a pseudo-field. The mapper is the **single** place the "Only use published
entities" setting is applied, by skipping unpublished iterated entities. A source may
still narrow its own query with the same flag — `entity_query` does, so unpublished rows
do not consume slots in the range/pager window — but the mapper's filter is the decision
that stands, which is what stops one prop including an entity through one producer and
excluding it through another. Handlers resolve child shapes via
`getValueResolverShape()` — never `getChildShapes()`, which routes through
`getDefaultValue()` and recurses when called mid-pipeline.

Each level of that recursion builds either a **delta-keyed list** (an `array` shape) or a
**flat property map** (anything else), and picks between them from the shape it is
filling — not from the `$shape` argument, which stays the ROOT children-match shape all
the way down because the child-state calls are keyed by a chained shape id the root owns.
`ChildrenMatchMapper::fetchValues()` therefore takes an explicit `$iterable`, and
`_expand` / `_reference` pass the *child's* iterability (`isChildIterable()`). Getting this
from the root collapses an array child to the property map of its first item — which
`ArrayShape` cannot read at all, since it keeps integer deltas only.

**Field integration** — components can be embedded in content entities via a field:
[src/Plugin/Field/FieldType/ComponentTreeItem.php](src/Plugin/Field/FieldType/) (the field
type/storage) with its list class
[src/Plugin/Field/NeoComponentTreeList.php](src/Plugin/Field/) (mode resolution + hybrid
merge/strip) + `ComponentTreeWidget` (edit) + `ComponentTreeFormatter` (render), backed by
the `ComponentTreeStructure` data type. This is how a node/paragraph holds a tree of
components.

### Field modes: locked, custom, hybrid

A `neo_component_tree` field resolves its rendered tree in
[src/Plugin/Field/NeoComponentTreeList.php](src/Plugin/Field/NeoComponentTreeList.php)
from two sources: the **field default layout** (the `defaults` field setting, edited via
the Field-UI Alchemist routes in config scope) and the **per-entity stored value**.

- **Locked** (`allow_custom` off): the stored entity value is ignored; the field default
  always renders. Nothing is persisted on insert either — otherwise the constructor's
  default seed would be written into every row, where anything reading the column
  directly (the component usage report) reads it as authored content. On *update* a
  locked field still writes nothing at all, which is what keeps content authored while
  the field was hybrid alive across a trip through locked mode.

  Rows written **before** the field was locked stay put — turning `allow_custom` off is
  silent, and nothing migrates the data. Those layouts stop rendering but remain
  recoverable: turning customization back on renders them again.
  [src/InertComponentData.php](src/InertComponentData.php) reports them (a "Stored but
  not rendered" section on the component usage page, never counted as usage) and purges
  them per field, from the field's Layout page. It only removes rows whose tree **root
  is populated**; an empty root is a hybrid storage subset, which re-flagging a region
  legitimately restores.
- **Custom** (`allow_custom` on): a saved entity value *replaces* the default wholesale
  (all-or-nothing; the default is only a starting point).
- **Hybrid** (`allow_custom` off + the default layout contains at least one
  **entity-customizable region**): the default stays authoritative for the structure,
  but entities own the *content* of flagged regions. This is the mode for
  header/body/footer pages where creators build only the body.

Moving a field from custom to hybrid strands the rows saved while it was custom: each holds
a whole tree under its own uuids, and the merge below reads region content under the
default layout's. `drush neo:alchemist:hybrid-convert` (`HybridConversion`, over the pure
`ComponentTreeStructure::convertToHybridStorage()`) re-keys them, matching locked structure
by component and position and refusing a row that differs.

Hybrid mechanics:

- **The flag** is the `region_custom` ComponentValue plugin
  ([src/Plugin/ComponentValue/RegionCustomValue.php](src/Plugin/ComponentValue/RegionCustomValue.php)),
  enabled on a region prop of a `neo_component` (it has no settings — enabling it *is*
  the flag). `ComponentFieldConfig::getCustomRegions()` derives the **anchors**
  (`ownerUuid` → flagged slot ids) from the default tree; `isHybrid()` is the predicate
  used by every gate.
- **Merge on load** (`ComponentTreeStructure::composeHybrid()`, called from
  `NeoComponentTreeList::setValue()`): the entity stores only the anchor sections +
  their descendant closure + props. Loading composes the merged tree: field default
  structure, with each anchor slot *present in storage* replacing the default seed
  children (present-but-empty = explicitly emptied; absent = the anchor postdates the
  last save, seeds render). **Both answers survive into the merged tree**: an emptied
  flagged slot stays present-and-empty rather than being dropped, because "absent" is
  already spoken for and a merged value that dropped the key re-seeded the region the
  next time it was composed. Inherited instances always render field default props. The
  merge is idempotent — stored subsets, in-session merged values and stashed drafts all
  normalize to the same result — and `HybridRoundTripTest` enforces that rather than
  leaving it as a claim.
- **Strip on save** (`ComponentTreeStructure::extractHybridStorage()`, called from
  `preSave()`/`postSave()`): before storage write the item value is replaced by the
  storage subset (every flagged slot is always written once the entity is customized),
  and restored in place after. Extraction is the inverse of the merge and satisfies
  tree↔props parity as a postcondition. A pristine (`isDefault()`) entity persists
  nothing. **Orphan sections** — content whose anchor was removed from the default — are
  detected by the merge, stashed on the list and re-emitted on save (render-inert,
  restored if a config revert brings the anchor back).
- **Which module owns what.** The tree algebra is the seam's (see below); the field list
  keeps only the Field API lifecycle — *when* to merge, *when* to strip, what to persist
  on insert versus update, the constructor's default seed, the runtime-value stash
  across save, and the empty-tree contract that lets a pristine entity persist nothing.
  Anchor resolution stays on `ComponentFieldConfig` because it has to load component
  config entities to ask which region props are flagged.
- **Locking** is ops-driven and server-side only:
  `ComponentInstanceBase::checkHybridAccess()` forbids `update`/`delete`/`clone`/`sort`
  on inherited instances (they get an "Inherited layout" badge) and `create` outside a
  custom target (`ComponentTreeItem::isCustomTarget()`); the library/add/move routes
  enforce the same target checks (a Layers drop, `move/…/to`, checks both its source and
  its target). No JS changes — the editor chrome reads the
  per-op access booleans.
- Since the rendered tree depends on the field config, `ComponentTreeHydrated`
  adds the field config as a cacheable dependency of every entity render.

### The component tree seam

Every subsystem that touches a layout operates on the same decoded pair —
`['tree' => …, 'props' => …]`. [ComponentTreeStructure](src/Plugin/DataType/ComponentTreeStructure.php)
is the one module that knows the shape of it. It is a TypedData class but it is pure
PHP: no container, no entities, constructible in one line, which is why the whole
algebra is unit-tested at full speed.

**It owns the pair, not just the tree.** `bindProps()` attaches the props companion, and
every operation that adds or removes an instance then maintains tree↔props parity as a
postcondition — no props entry outlives its instance, no instance outlives its entry.
`ComponentTreeItem` binds on every access. Unbound (config scope, read-only callers,
unit fixtures) it behaves exactly as it always did. The save-time `LogicException` in
`ComponentTreeItem::preSave()` is retained as belt-and-braces: reaching it now means a
caller assembled a value by hand instead of going through the seam.

**Reorder is a permutation, never a deletion.** `reorderComponents()` refills only the
positions the listed UUIDs occupy and leaves everything else at its own index. Its
destructive predecessor `sortComponents()` rebuilt the section from the supplied list,
and its callers built that list from `ComponentTreeItem::toOptions()` — a *labelling*
helper, which can only offer a row for an instance whose `neo_component` config still
loads. One "move down" next to a broken component deleted it. `getPlacedUuids()` is the
sibling reorder callers use; `toOptions()` stays a labelling concern.

**One closure walker.** `expandClosure()` replaced four independent descendant walks.
The collectors — `collectUuids()`, `collectInstanceUuids()`, `collectInstances()`,
`collectComponentIds()`, `collectChildTuples()`, `collectAnchorClosure()` — are all
built on a single private section walk, replacing three verbatim copies of the
root-versus-slot idiom across two classes.

**The empty-section policy is an argument, never a default.**
[EmptySectionPolicy](src/EmptySectionPolicy.php) is passed to `removeComponent()` and
`detachComponents()`:

- `Collapse` — drop an emptied slot and a section left with no slot. What config scope
  needs: `ComponentTreeStructureConstraintValidator` rejects both, and the config
  dependency system *deletes* any dependent it cannot fix.
- `Preserve` — keep an emptied slot as `[]`. What hybrid entity storage needs: that
  empty slot is the marker saying a creator deliberately emptied the region.

Both readings are individually correct, and the divergence is invisible until the two
subsystems meet — `drush neo:alchemist:integrity --detach` rewrites entity rows, and a
hybrid row is a storage subset. Collapsing one leaves `{root: []}`, which the next load
reads as "never customized" and answers with the site builder's seed components. The
command therefore picks per row via `isStorageSubset()`, the same discriminant the load
path branches on.

**Who calls what:**

| Caller | Uses |
|---|---|
| `ComponentTreeItem` | the bound instance API — add/reorder/remove/clone |
| `NeoComponentTreeList` | `composeHybrid()` / `extractHybridStorage()` / `decodeValue()` / `isStorageSubset()` |
| `ComponentUsage`, `InertComponentData`, `AlchemistBlock` | `collectComponentIds()` |
| `NeoFieldConfig`, `AlchemistBlock` | `detachComponents(…, Collapse)` |
| `NeoAlchemistIntegrityCommands` | `detachComponents(…, Preserve|Collapse)` per row |
| `ComponentFieldConfig::getCustomRegions()` | `collectInstances()` |
| `ComponentTreeItem::cloneComponentChildren()` | `collectChildTuples()` |
| `neo_alchemist_update_11006()` | `collectInstanceUuids()` / `isStorageSubset()` |

### Draft model: two stores, two key spaces

Editor state lives behind the store seam in
[src/EditorState/](src/EditorState/) — an `EditorStateStoreInterface` (read/write/delete a
keyed value) with four adapters: `PrivateTempStoreEditorStateStore` (per-user),
`StateEditorStateStore` (durable), `CacheEditorStateStore` (disposable, short TTL), and
`MemoryEditorStateStore` (tests). The sharing semantics are a property of the **store**
built on an adapter, not of the arguments a caller passes — so which colleague sees your
edit no longer depends on whether a uuid happened to reach a shared key function.

- **The shared draft** (`SharedDraftStore`, `neo_alchemist.shared_draft_store`) is the
  collaborative layout draft: keyed by entity and field with **no user segment**, backed
  by durable state, published as a whole. Two editors building one page work on one
  artifact, and either can publish it — per-user drafts would fork the layout and let the
  last publisher silently discard the other's work. The key folds in the entity type and
  langcode (fixing the old key's cross-type and cross-translation collisions) and leaves
  out the revision (a draft is pre-publish). In-flight drafts written under the old
  `neo_alchemist.<entity id>.<field>` key are re-keyed into this prefix — and have their
  missing entity type and langcode recovered — by `neo_alchemist_update_11008()`, so
  splitting the key space preserves rather than orphans them.
- **The live form buffer** (`EditorScratchStore`, `neo_alchemist.editor_scratch_store`) is
  one editor's unsaved, in-progress form values driving their own preview iframe: per-user
  by construction (private tempstore, plus the current user folded into its key), its own
  key prefix, disposable. Not a draft in the collaborative sense.
- **The undo history** (`EditorHistory`, `neo_alchemist.editor_history`) is kept in the
  same per-user store under its own `neo_alchemist_history` key: undo and redo stacks of
  whole-layout snapshots (cap 50 each) and the draft version this user's last write left.
  `ComponentTreeItem::saveComponents()` records every layout draft write, named by
  `describeStep()` ("Delete Hero S5"; unnamed writes are "Edit layout"), with the layout
  before it: the draft, else `savedValue()`, read from storage because the entity a form
  round-trip hands back already carries the edit. Undo and redo write a snapshot back with
  the version guard. A version that moved on means a colleague wrote in between, so the step
  is refused (`DraftConflictException`) and the history cleared. Restoring the saved layout
  deletes the draft unless a panel holds an edit. Save, Revert and Reset clear the history.
  Panel writes are not steps (`noteWrite()`).

A third store rides the same seam but sits **outside** the collaborative draft model: the
**SDC preview workspace** (`SdcPreviewStore`, `neo_alchemist.sdc_preview_store`) holds a
component developer's temporary prop overrides that drive the preview iframe on a transient
unsaved entity. It is cache-backed with a short expiry, per-user (its own
`neo_alchemist_preview` key prefix with the current user folded in, so one developer's
overrides and their Reset are their own), and disposable by design — its form never saves,
so nothing here is durable, migrated or published. Its value writes drop the component's
memoised derived settings (`invalidateDerivedSettings()`) so the same request re-derives
shapes and filters.

Both stores keep their **key and cache-tag derivation private**, and fold cache-tag
invalidation into every `set()`/`delete()`. That is a structural guarantee: no caller can
construct a key to perform its own draft I/O behind the store's back, and none can ship a
stale preview by forgetting to invalidate — the failure the field item documented at
length, because Dynamic Page Cache serves the pre-edit preview without re-running the
controller. The whole-tree callers (`saveComponents()`, the revert form, the preview
controller, and `enforceAsDraft()`'s hydration read) all go through the store.

The **draft-mode flag stays on the field item** (`enforceAsDraft()` / `isDraft()`), as the
deliberate meeting point with the `component-tree-seam` work, alongside the thin
`hasDraft()` read-through predicate the flow and the access checks consult — a delegate to
`SharedDraftStore::has()` that performs no I/O of its own. Six methods left the item: the
five draft storage/derivation methods — `getDraftKey`, `getDraftCacheTag`, `getDraftValue`,
`setDraftValue` and `deleteDraft` — moved into the store (private key/tag, public value
I/O), and `getState()` went with them (its only callers were those five). `hasDraft` stays.

### Draft model: the shared record and its collaborators

The draft is shared, so the store makes the sharing **visible** without new infrastructure.
`SharedDraftStore` wraps the draft content in a record that also carries a **version
counter**, the **last editor**, a **last-modified** time, and the accumulating set of
**contributors** who have written to it. All three collaboration features read that one
record rather than inferring state or standing up a presence table:

- **Optimistic conflict detection.** A write carries the version the session loaded (a
  hidden `draft_version` field the editor and publish forms round-trip); the store refuses a
  write whose version is strictly behind the stored one (`DraftConflictException`) so a stale
  save cannot silently overwrite a colleague's work. A lock was rejected — it turns a rare
  collision into routine obstruction. `DraftConflictMessageTrait` renders the refusal as a
  form-level "@editor changed this … Reload" message.
- **Presence.** The layout editor toolbar shows "who else has been in the draft and how
  recently" — `ComponentManageHelper::buildDraftPresence()` reads the draft's last editor and
  last-modified and renders "@editor edited this @time ago". It appears only when a
  **colleague, not the current editor**, last wrote the draft (presence is about who *else*
  is here), and it is `max-age 0` because the relative time drifts. No heartbeat, no table.
- **Publish attribution.** The publish confirmation names the other contributors before
  releasing their work — `ComponentManageHelper::draftContributorNames()` excludes the
  publisher. The draft still publishes as a whole; there is no per-contributor granularity,
  which would reintroduce the fork-and-lose problem the single shared draft avoids.

The store returns **raw uids and timestamps** — loading users and formatting time is the
surfaces' concern, not the store's — reached through the field item's read-throughs
(`draftVersion()`, `draftLastEditor()`, `draftLastModified()`, `draftContributors()`). The
contributor set (and the rest of the metadata) is cleared with the record on publish, discard
and revert — one blob, one `delete()` — so a fresh draft starts with just its author and
publish never names a contributor from an already-released cycle.

### Draft model: detached copies

Editor routes carry `neo_draft => TRUE`, and
[src/Routing/FieldParamConverter.php](src/Routing/FieldParamConverter.php) loads the
state-stashed draft into the `{neo_field}` item via `enforceAsDraft()`. That draft state
lives on a **detached clone** of the entity's field item list — never on the statically
cached entity itself. Param conversion re-runs re-entrantly within a single request
(access checks via `checkNamedRoute`, path validation, sub-requests), so mutating the
shared item would clobber a publish flow's `enforceAsDraft(FALSE)` mid-save (the layout
would silently stay in draft) and could bleed draft values into canonical renders. Each
conversion instead gets its own copy (core `ItemList::__clone()` deep-clones items; the
same isolation config scope uses in `ComponentFieldConfig::getFieldItem()`).

The counterpart lives in `ComponentTreeItem::saveComponents()`: when committing (not in
draft mode) on a detached item, the copy's value is synced onto the entity before
`$entity->save()` — as NULL when a hybrid list is still flagged default (reset), so the
entity returns to the field default instead of copy-on-writing the seeds.

### Editor side panels

Any module can add a side panel to the layout editor: shown in the left dock in place of
Layers, never as a tab beside it (page-level, so independent of the selection, and never folded
to the rail; one thing showing at a time, titled for it and widened to the panel's `width`),
opened by its own pill, named for it (`.neo-alchemist--sidepanel-toggle`), in the band's centre
after + Add and Layers — never joined to the panel's badge, which leads the band's trailing
group on its own. The pill's tooltip is the panel's optional `description` (what it is for,
never its name); while the band is short of room the name drops to the icon and leads the
tooltip in bold (`headerFit()`, `tipFill()`). The badge itself is no way into the panel: its buttons open its dropdown. And
**one key in the shared draft**, so what the panel drafts is saved, reverted, reset and published with the
layout rather than beside it. The existing Content / Style / Sources tabs are not panels and
stay hardcoded. Entity scope only — a field default layout and a block host have no
per-entity draft. Worked example: the fixture `TestLabelPanel` in
`tests/modules/neo_alchemist_test` (drafts the entity label, sets it on Publish).

**Server half** — a plugin in `src/Plugin/AlchemistPanel/` of any module:

```php
#[AlchemistPanel(id: 'my_panel', label: new TranslatableMarkup('SEO'), icon: 'search', weight: 0, width: '24rem', description: new TranslatableMarkup('Edit how this page appears in search results'))]
final class MyPanel extends AlchemistPanelBase {
  // access(ComponentTreeItem $item, AccountInterface $account): AccessResultInterface
  //   Base: update access to the host entity. Narrow it here.
  public function build(ComponentTreeItem $item): array { /* mount element + #attached */ }
  public function publish(ComponentTreeItem $item, ContentEntityInterface $entity, mixed $data): void {
    // Apply $data to $entity. Do not save — the caller does, right after.
  }
  // Optional, AlchemistPanelBase returns []: a badge in the editor's top bar.
  public function badge(ComponentTreeItem $item): array { /* render array, [] = none */ }
}
```

[AlchemistPanelInterface](src/Panel/AlchemistPanelInterface.php),
[AlchemistPanelBase](src/Panel/AlchemistPanelBase.php) and
[AlchemistPanelManager](src/Panel/AlchemistPanelManager.php)
(`plugin.manager.neo_alchemist_panel`, alter hook `hook_neo_alchemist_panel_info_alter()`)
live in `src/Panel/`; the attribute in `src/Attribute/`. The id is the draft key and the
route's `{panel}` segment, so it is `[a-z0-9_]+`. The manager owns the gates every caller
shares: no panels in config scope, an unknown id is forbidden, and a panel whose `access()`
fails is not listed, read, written or published.

**Draft storage** — the `SharedDraftStore` record gains `panels: {panelId: data}`.
`panels()` / `getPanel()` read it; `setPanel($item, $id, $data, $expectedVersion)` writes
one key under the same optimistic version guard as a tree write (NULL data removes the
key). The record also keeps a `layout_version` (and `layout_editor`) that only `set()` moves: the
component form round-trips `draftLayoutVersion()` and `set()` / `layoutConflict()` guard on
it, so a panel's write — the SEO analysis saves its scores after every layout write — never
makes an open component form stale. Publish (`delete()`) and `setPanel()` keep `version`. A
record without a layout version reads its `version`. Both writes go through one private `writeEdit()` (version bump, last editor,
contributors) and `writeRecord()`, so `set()` carries `panels` through untouched rather
than writing a fresh record. A panel write with no layout draft creates a record whose
`value` is NULL — deliberately **not** a snapshot of the current layout: the layout has not
changed, so publishing keeps the entity's own value, and a hybrid list stays uncustomized
(a snapshot would freeze it off the field default for an SEO edit). `has()` is therefore
"layout value **or** panel data", which is what makes Save/Revert appear after the first
panel write. `delete()` removes the whole record, so Revert discards panel data. Legacy
records (no `panels` key) read as having none.

**Edits vs computed data** — `isEdited($item, $data)` says whether a panel's drafted data
is something the editor changed. `AlchemistPanelBase` answers TRUE for any data. A panel
that drafts values it works out for itself (neo_seo's scores) overrides it, so undo back
to the saved layout can delete a draft holding only those.

**Publish handoff** — `ComponentTreeItem::saveComponents()`'s commit path reads
`panels()` **before** `delete($expectedVersion)` consumes the draft, then, after the
detached-copy value sync and before `$entity->save()`, calls
`AlchemistPanelManager::publish()`, which hands each accessible panel its data. The delete is
the version guard, so a refused (stale) publish throws before any panel touches the entity
and nothing is saved. Data for a panel that no longer exists or the publisher may not access
is dropped. **Reset** shares that commit path, so `InstanceComponentResetForm` deletes the
draft first — Reset discards panel data instead of publishing it.

**Route** — entity-scope op `panel`: `…/alchemist/{neo_field}/panel/{panel}`
(`InstanceComponentPanelController`, GET|POST, `_neo_component_field: neo_field.update` +
`_custom_access` = the manager's panel access + `_csrf_request_header_token`). GET →
`{data, version, hasDraft}`. POST `{data, version}` → `{version, hasDraft, operations, status}`
(`operations` is the re-rendered band save group HTML, `.neo-alchemist-manage--top-save`;
`status` the status line under the title, `.neo-alchemist-manage--top-status`),
or `409 {message, version}` on a stale version, or 400 on a malformed body. Field-UI and block scopes opt out in
`SCOPE_DIVERGENCES`. `ComponentTreeItem::toUrl('panel')` gives the URL minus the panel id
(`->setRouteParameter('panel', $id)`).

**Editor** — `InstanceComponentManage::preRenderManage()` calls
`ComponentManageHelper::buildSidePanels()`: toggles prepended to `#bottom_end`, the boxes as
`#side_panels` (template variable `side_panels`), `drupalSettings.neoAlchemist.panels`
(`{id: {label, url}}`) and the `neo_alchemist/panels` library. With no accessible panel
none of that is added — the editor's markup is unchanged (the build gains only the
`neo_alchemist_panel_plugins` cache tag).

**Client half** — a library depending on `neo_alchemist/panels`:

```js
Drupal.neoAlchemist.panels.register('my_panel', {
  mount(element, api) {
    // api.get(): Promise<{data, version, hasDraft}>
    // api.set(data): Promise<{version, hasDraft}> — rejects on 409; the message is shown in the panel
    // api.onDraftChange(cb): unsubscribe — cb({reason: 'panel'|'layout', panelId?, version, hasDraft})
  },
  unmount() {},  // optional, on pagehide
});
```

**Top bar badges** — a panel may also return a `badge()` render array. `buildSidePanels()`
collects them (`badges`, keyed `badge_{id}`, each wrapped in
`div.neo-alchemist--badge[data-alchemist-badge={id}]`) in weight order, only for panels whose
`access()` passes; `preRenderManage()` puts them first in `#top_end` — the band's trailing
group, before Undo · Redo — as children of the same flex container, so
everything there is evenly spaced. `#top_end` is never re-rendered, so the badge's client half
keeps it current. A badge marks what it can do without (neo_seo: its score bars) with
`.neo-alchemist--compact-hide`, which the band's last compact step hides. The client registers `badge(element, api,
dropdown)` beside `mount()`; it runs at **registration (editor load)**, not on panel open, with the
same draft api. `dropdown` is neo_alchemist's: an element anchored under the badge, placed below
the band (the bar and its breadcrumb row) by `--neo-alchemist-floating-gap` (set on the editor
root, 16px)
(`dropdown.element`, which the badge fills), toggled by any `<button>` in the badge, closed by Esc,
a click elsewhere or focus moving into a preview frame; focus moves in on `open(focus?)` — to
`focus`, else the first visible field, else the dropdown itself (never a row's button or a help
badge) — and back to the opening button on `close()`; `isOpen()`, `onToggle(cb(open, trigger))`.
It is centred under the badge and `setSize('md' | 'lg' | 'xl')` (384 / 520 / 760px, `md` by
default) widens it, here or while open; either way it stays within the window less the floating
gap, and clear of the left dock beside the badge — sliding sideways first and
narrowing only when the room is narrower than the size (re-placed on resize while open). Clicking another button of the same badge
while open keeps it open and calls `onToggle(true, thatButton)`, so a badge with several parts can
show the clicked part; clicking the current trigger closes it. `onDraftChange` listeners hear
every change whether or not their panel was mounted: `layoutChanged()` reads the version through
any registered panel when nothing is mounted but someone listens. Fixture: `TestLabelPanel` adds a
badge while the `neo_alchemist_test.panel_badge` state flag is on.

A top bar badge that is not a panel's gets the same dropdown from
`Drupal.neoAlchemist.panels.dropdown(badge, id, label)` (depend on `neo_alchemist/panels`), so
every dropdown under the manage chrome's top bar sits and behaves alike — the SDC preview page's
audit badge (`sdc-audit.ts`) is one. Don't hand-roll a dropdown there.

**The inspector** — the layout editor edits in a right-hand dock, not a modal. Selecting a
component opens its form there (`components-parent.ts`, `inspector*()`): the form is
`InstanceComponentEditController` with `?dock=1`, which returns the form alone (form state
`neo_alchemist_dock`: Save reads Apply, Cancel is the inspector's). There is no second canvas.
The form previews into the layout canvas: its debounced refresh sends `InstanceComponentManageIframeCommand`
with `{inspect: uuid, live: 1}`, and `InstanceComponentPreviewController::all()` puts that
editor's scratch buffer on top of the draft (`live` only) and flags the instance
`setInspected(TRUE)`. Inspected is both a manage preview (layout markers, regions render their
children) and an editor preview (prop stamps, `data-neo-component`), and the page carries that
component's prop map, so click-to-field and `locate` work on the main canvas. Every other render
of the canvas while the inspector is open (opening it, Cancel, a layout write) carries
`inspect` without `live` (`Drupal.neoAlchemist.inspecting()`): the draft, still stamped.
Nothing reaches the shared draft until Apply (the form's own submit). Unapplied changes are
tracked from the form's `input`/`change` and `neoAlchemistFormEdited` (sent by
`component-ajax-form.ts` for edits that raise no DOM event). What happens to them as the author
moves on (a selection change, a structural op, Add) depends on whether the write can be undone,
and `inspectorGuard()` is the one place that decides:

- **An entity's layout** has a draft and an undo history, so the inspector presses Apply itself
  and runs what was asked for once it lands, in order. Save, Back and the ⋯ menu go the same way
  (`inspectorHeaderInit()`). The form's submit is there but hidden, with no Cancel
  (`InstanceComponentForm::appliesOnLeave()`), and a successful Apply says nothing. While there
  are unapplied changes the header already reads "Unsaved changes" and shows Save
  (`draftStatusSync()`; the button is `data-alchemist-save-pending` until the draft exists).
- **A field's default layout and a block's** go live as they are written, with no history. There
  Apply and Cancel stay, and the same actions ask first, with an inline Apply/Discard prompt.

Closing or reloading the page warns through `beforeunload` in both. Before it applies, the
inspector drops any preview refresh still on its way (`Drupal.neoAlchemist.refreshCancel()`):
every component's form has the same id, so a late one would land on the next component's form.
An action that leaves the selection where it is (`stays`) reloads the form first, since the one
on screen carries the layout version from before the write. An Apply the server refuses (a field
error, a layout conflict) comes back as the form with its message followed by
`InstanceComponentManageApplyRefusedCommand`: the inspector stays, drops whatever was waiting,
brings the message into view, toasts, and on an entity's layout offers to discard the changes
(`inspectorApplyRefused()`). The form adds `neo-alchemist-manage--form` itself when docked, so a
rebuild keeps the dock's layout. Undo with unapplied changes applies them and takes that step
back, so Redo can restore them; refused ones can only be discarded (`inspectorUndo()`).
`historySync()` shows this on the buttons, keeping what the server rendered to put back. A layout
write that changes nothing is not written (`ComponentTreeItem::saveComponents()`), so text typed
and taken out again leaves no draft. The focus command that reports an Apply is the response's
last, as what was waiting may need the re-rendered header.
The dock's header is the inspector's band, on the
canvas's neutral-100 (`.neo-alchemist--dock-band`; the dock casts a shadow over the canvas to keep
the two apart): a top row with "‹ Parent" (the parent the breadcrumb
shows — component, region or "‹ Page", which clears the selection; disabled for an inherited
parent in a hybrid layout), Expand, which gives the dock the whole width, and Close; then the
form's name with its "?" help — and, floated right of it, a ⋯ whose menu holds the selection's moves
and verbs (`_neo_alchemist_overlay_ops()`: `inspector_menu`, the rail's items labelled, each with
its shortcut; shown by `opsSet()` while any is permitted) — and its summary chips, which `dockBandFill()` (component-parent.ts)
moves up from the form's header each time a freshly rendered header is attached — the tab and
chip clicks are therefore delegated on the dock, behind an AbortController per form; then the
position (`dockBandSet()` in components-parent.ts: "2 of 3 in List S5", "1 of 2 in Sidebar", "2
of 4 on Careers" from `drupalSettings.neoAlchemist.pageLabel`). A region, or
a component the editor may not open, has no form: the band names it itself. The standalone edit
page's band has its task name in the top row and no parent link or position. The breadcrumb is not in the dock, which has no room for a nested trail: it is the band's
second row, the full width of the editor (`.neo-alchemist--crumbs`), always shown in the layout
editor ("⌂ Page" with nothing selected), one line that scrolls sideways and keeps the current
crumb — the primary pill — in view (`titleSet()`); it stays on Expand, when it is the only way up
and down the tree. The standalone edit page has no crumbs and names its task in the dock's
header. The canvas fits its frames to the column it is left (`Fit`, `component-parent.ts`),
re-fitting on resize. The standalone edit page renders the same dock (`form_position: dock`).
`component-parent.ts` wires whichever form an editor holds now (`bindForm()`, re-run on every
attach), because the inspector swaps it per selection.

**The band, two docks** — every editor screen has one dark bar, the band (`neo-alchemist-
manage.html.twig`, styled in `component-parent.css`). Leading: Back (`buildBackLink()`, an icon
named in its tooltip), the screen's title (`top_title`, the route's unless a bare-page controller
sets it) and, in the layout editor at entity scope, the status line under it
(`buildDraftStatus()`: "Unsaved changes" / "All changes saved", then the presence chip; re-rendered
after every write into `.neo-alchemist-manage--top-status`), then whatever else the screen puts in
`top_start` (the component Manage page's style form, the SDC preview's neighbour selects).
Centre (`top_center`): the light + Add pill (`buildOperations()`), Layers and one dark pill per
side panel. Trailing: the panels' badges, Undo · Redo (`top_end`, always rendered so a client
can mount a badge there — the SDC preview's audit) and the save
group (`buildDynamicOperations()`: Save, then ⋯ holding Discard unsaved changes — Revert —, Reset
and Purge). Both confirmations submit over AJAX through `StayOnCanvasTrait`: Revert stays on the
canvas and toasts (`reportOutcome()`), Save leaves it for the entity's latest-version or canonical
page (`leaveCanvas()`, a `RedirectCommand`) and stays only when there is no page the editor can
view. The leading and trailing groups share what the centre leaves, keeping it centred;
`headerFit()` measures the band at its natural width and, while it lacks room, first lets the
centre drift off-centre, then compacts step by step — the pills to their icons, + Add to "Add",
the badges' `.neo-alchemist--compact-hide` parts — rerunning on resize and whenever the status
line or save group re-renders. The breadcrumb bar is the band's second row, full width, so it
stays when the inspector is expanded over the canvas. Band and dock buttons carry a neo tooltip,
never a native `title`, and it says what the button does, never its visible label: the
description sits in `data-alchemist-tip` (`ComponentManageHelper::applyBandTip()`; Add's is
rewritten as the selection changes), and `tipFill()` in `component-parent.ts` sets the content
as the tooltip opens — leading with the name in bold (`data-alchemist-tip-name`) while the
label is hidden, or `data-alchemist-tip-active` for the shown device and Compare. How the canvas
shows the page is not in the
band: the preview dock (`buildIframeOperations()`, template variable `preview`) floats at the
bottom of the preview area (`.neo-alchemist-manage--preview`: the scrolling canvas plus the
dock, which is what the Manage page's Form / Split / Preview View size) on every screen with a
canvas — Desktop · Tablet · Mobile (`.neo-alchemist--focus`, the shown one named), then zoom (−
and + step 50 → 75 → 100 → Fit by pressing the preset next to the one in force; the value opens
the presets, `.neo-alchemist--scale`, in a menu above the dock), then Compare
(`.neo-alchemist--compare`, a pressed toggle). Storage keys and behaviour are those of the old
header controls (`component-parent.ts`). The frames leave room for the dock below themselves
(`pb-28`). Layers docks on the left (`#neo-alchemist-layers`,
260px); below 1400px it folds to an icon rail while the right dock is open
(`layersPosition()`). Its rows are the reorder tool: dragging a component row before or after
another, or onto a region row (its end), is one request to the move route's `to` step
(`InstanceComponentMoveController`, `target`/`before`/`after`, the source in `parent`), which
calls `ComponentTreeItem::relocateComponent()` → `ComponentTreeStructure::relocateComponent()`
(moves the placing tuple, subtree and props untouched; refuses a target inside the component
or owned by nothing). Alt+↑/↓ on a focused row runs the move-up/down op. There is no Reorder
page and no `sort` route or op; the `sort` *access* operation still gates moves. The left
dock shows Layers or one side panel (`leftPaneSet()`); the right dock is the inspector
alone, open exactly while something is selected (`dockVisibilitySync()`).

**What a canvas click selects** (`clickTarget()` in `components-parent.ts`): the first *click
stop* on the way down to the node under the pointer that is not the selection or one of its
ancestors. A click stop (`isClickStop()`) is a component whose `data-component` payload says
`editable` (`Component::hasInspectorFields()`: a prop the user may update, or an editable
filter). Regions and components with nothing to edit are passed through; with no stop on the
way, the node under the pointer is selected and the inspector explains it
(`inspectorRegion()`, `InstanceComponentForm::buildNothingToEdit()`). So every node outside
the selection's ancestor chain is a live hit target at every depth (`elementsToggle()`),
except an empty region, whose placeholder takes the click, and a hybrid-locked node
(`isHybridLocked()`). `layerBack()` (Escape, the shade) steps out along the same stops. The
hover outline is drawn on `clickTarget()`'s answer, never on the hit target itself.

**The canvas chrome** — outlines, hit targets (`.neo-alchemist--element`, `.neo-alchemist--event`),
shades and insertion seams are drawn on one layer, `.neo-alchemist--chrome`, which
`components-parent.ts` puts inside `.neo-alchemist-manage--scale`, the row `setScale()`
transforms. They are positioned in the frames' own unscaled pixels (`calculateIframeRect()`: the
frame's offset in the row plus the rect the frame reported), so a zoom or a refit moves nothing:
the transform carries the chrome with the frames, mid-transition included, and nothing is measured
again afterwards. Anything that must keep its screen size multiplies by `--inv`, the inverse of the
scale on screen, set on the layer by `invSync()` — every animation frame while a zoom eases
(`invTrack()`), and once more 600 ms later and on `alchemistManageScaleEnd`: stroke widths and
offsets in `calc(… * var(--inv))`, the name chip, the op clusters and the seam's button
`scale(var(--inv))`. The chip's on-screen clamp (`labelsClamp()`) is `--clamp-x/-y`, applied
after that counter-scale so it stays in screen pixels. Outlines fade but never animate geometry.
A screen rect enters the layer through `calculateRect()`, which divides by the scale actually
rendered (`layerScale()`), not the one announced.
The look is `components-parent.css`, keyed off the outline's `data-state` and `data-node-type`:
strokes are inset shadows and outlines, never a border (a border width snaps to a whole pixel
before the zoom scales it); hover a two-tone hairline, context (`active`, `ghost`) a dashed
outline, the selection (`focus`) a dark ring with a white inner edge and a primary glow. The name
is `.neo-alchemist--chip` — white beside a hover, a black tab joined to the selection. The rest
of the page sits under a white veil (the shade), no blur. The outline ops are
`.neo-alchemist--knob`s straddling their edge — the inserting ops only: primary, carrying their
label (`.neo-alchemist--knob-label`, opened on hover/focus) and so no tooltip. The insertion
seam's button is the same add knob ("Add here"). Everything else that changes the tree is on the
**rail** (`outline_rail`): a dark column outside the selection's left edge — the moves, a rule,
then the verbs but `edit` (Duplicate, then Delete, neutral until hovered) — icons whose tooltips
name the op and its shortcut. `railsPlace()` brings it just inside the visible part of the
component (`.is-rail-inside`, `--rail-x`) when the canvas leaves no room outside; Fit
(`fitScale()` in component-parent.ts) leaves a 48px gutter beside the frames so that is rare. In
Compare only the frame being interacted with (`data-alchemist-interact`, `interactSizeSet()`)
shows the rail and knobs. The rail leads with a grip (`outline_grip`, shown while a move op is
permitted): dragging it (`canvasDragStart()`…`canvasDragEnd()`) finds the drop under the pointer
from the rects the interacted frame reported, deepest node first, through the same rule Layers
uses (`dropFor()`; before/after by the half of the target under the pointer — left/right where
siblings sit side by side — or into a region), marks it (`.neo-alchemist--drop-line` "Move here",
or `.neo-alchemist--drop-region`), and drops through `layersDrop()`: one request to the move
route's `to` step. A `.neo-alchemist--drag-shield` over the preview keeps the pointer from the
frames during the drag; within 60px of the canvas's top or bottom it scrolls; Esc cancels. An op's `keys` (EditorOp, e.g. `Mod+d`, `Delete Backspace`,
`Alt+ArrowUp`) travel as `data-op-keys`; one document keydown handler runs the op whose keys
match, never while typing or a dialog is open, and `opKeysLabel()` writes them for the keyboard in
use. **Delete is immediate**: the client sends `immediate=1` and the session's request-header
token (`/session/token`) to the delete route, `InstanceComponentDeleteController` checks the
token against `CsrfRequestHeaderAccessCheck::TOKEN_KEY` and deletes, and the toast offers Undo
(`toast(text, type, action)`); any other request to the route still gets the confirm form.

**Taking the editor somewhere** — `Drupal.neoAlchemist.editor.focus({uuid, prop?, locate?})`
(`components-parent.ts`) is the editor's public call for code outside it (a panel, a badge):
it selects the component instance on the canvas (as the Layers panel does, aiming at the frame
on show), which opens it in the inspector, and returns `false`, doing nothing, for a uuid the
canvas does not show. With `prop` (a shape id) or `locate` (`{tag?, text?, src?, href?}` —
something in the component's preview) it also focuses that field. The request waits in the
editor and is claimed by the inspector's form when it is wired (`takeFieldFocus()`, 20 s TTL, so
a request that never landed cannot hijack the next), or at once (`neoAlchemistFieldFocus`) when
that component's form is already open. A `prop` goes straight to `focusProp()`; a `locate` is
sent to the frames (`propLocate`) — on claiming, on a fresh frame's first `size` message and
after an in-place render (`previewRefreshed`) — and the preview answers `propLocated` with the
prop id of the nearest prop target from the first matching element, the same claims
click-to-field uses, so there is no second mapping. Nothing found: the form stays open on the
component, unfocused. Only the inspected component carries a prop map, which is why a caller
holding a canvas element passes a `locate` rather than a prop. The preview script is built in
both scopes, so a change to it needs the front build too.

`src/js/panels.ts` holds the registry and the one record-level version every panel shares;
`components-parent.ts` owns the left dock (`leftPaneSet()`, `sidePanelToggle()`, and the panel
buttons, whose click stops before the badge's handler). `mount()` runs lazily on first open
(registration order does not matter); switching away keeps the panel mounted. `onDraftChange` fires after any panel's write and
after the previews refresh following a layout write (every `ready()` after the first) — the
client re-reads the version first, so a panel never 409s against its own session's layout
save. A 409 keeps the stale version: the message asks for a reload, and silently adopting the
newer version would let the next write overwrite the colleague. Save / Revert / Reset /
Publish are full page navigations, so a panel sees them as a fresh mount.

---

## Render pipeline

**Rendering one instance.** `ComponentTreeItem::renderComponent($uuid)` (backed by
`ComponentTreeHydrated::renderComponent()`) renders a single instance of a tree the way the
full render does: the same `renderInstance()` step `renderify()` uses (regions handed their
children, then `Component::toRenderable($isFirst, $isLast)`), with first/last taken among the
siblings that pass access, the page's image priority kept for the root's first instance, and
the tree's cacheability applied. It returns `[]` for an unknown uuid, an unpublished
instance or ancestor outside a draft, or an instance or ancestor that denies `view`. Use it to
re-render part of a page over ajax (neo_commerce re-renders variation-bound components this
way) instead of rebuilding the whole tree.

`Component::toRenderable()` ([src/Entity/Component.php:1277](src/Entity/Component.php)) returns:

```php
[
  '#type' => 'component',                 // core SDC render element
  '#component' => 'front:cards_test',     // getComponentId()
  '#props' => [ …getPropValues()…,        // per-shape values + 'attributes'
                'neoId' => …, 'neoUuid' => …, 'neoIsPreview' => $this->isPreview() ],
  '#slots' => [ name => $slot->toRenderable(), … ],
]
```

- **`neoIsPreview` is set here, as a prop** — that's the flag Twig reads
  (`{% if neoIsPreview %}`). It is TRUE in the editor preview and under
  `neo:alchemist:render` (default), FALSE under `--live`.
- Core's SDC renderer resolves `#type: component` to the component's Twig template by
  provider, injecting `#props`/`#slots` into the Twig context.
- **A slot's renderable has two shapes.** `ComponentSlot::toRenderable()` keys its
  children by their resolved Twig key (`getKeys()`: the configured `key`, else the
  plugin id, `_2`/`_3` on collision) rather than by UUID. If the component ships a
  `slots/<slot>.twig` — found by `neo_alchemist.slot_template_locator`, cached in
  `cache.discovery` — the whole thing is wrapped in an `inline_template` that includes
  it, with each child, `items`, `slot` and `neoIsPreview` in its context. Otherwise the
  flat keyed array is returned as-is.
- **An empty slot must return `[]`**, which is why `toRenderable()` bails before
  wrapping. `Component::toRenderable()` filters empty slots out of `#slots` so core
  generates no `{% block %}` override for them — that is exactly what lets a component
  keep its own fallback content inside `{% block name %}…{% endblock %}`. An
  `inline_template` array is always truthy and would suppress every fallback.
- Each child also gets `<base hook>__<component>__<slot>__<key>` theme suggestions
  prepended to its `#theme` (`prepareChild()`), so a component can override one item's
  internals with an ordinary suggestion template while `#theme_wrappers` still wraps it.
- In preview mode `toRenderable()` also wraps the build with admin chrome
  (`prepareRenderableForPreview()` — disabled/limited-access badges, drag handles).
- **Full-page rendering** goes through [src/Render/ComponentPageRenderer.php](src/Render/ComponentPageRenderer.php)
  (`neo_component_page_renderer`), a `BareHtmlPageRenderer` whose `renderBarePage($content, $title, $scope)`
  wraps content in a `scope-front`/`scope-back` shell and runs neo_build attachments
  (CSS variables). This is used by the preview iframe controller.
- **The page's one H1.** A `heading` value carries `tag` (`HeadingShape::preRenderValue()`
  → `PageHeading::tag()`): `h1` for the one heading that is the page's H1, else the prop's
  fallback (`h2`, or its declared `tag:`). [src/PageHeading.php](src/PageHeading.php)
  decides before render, from the trees the full view mode renders (marked by
  `ComponentTreeFormatter`, or by the instance preview for a field the host's full display
  renders): the first heading in reading order with text, not opted out (`h1: false`), in
  a template that prints `<key>.tag`. It walks only the props that hold a heading, through
  the render path, in a `RenderContext` of its own, once per tree item. When a heading is
  the H1, `neo_alchemist_block_view_page_title_block_alter()` denies the page title block,
  which is otherwise the page's sr-only H1. Pure source checks live in
  [src/HeadingTag.php](src/HeadingTag.php); the twig linter reports a literal `<h1>`.
- **The page's priority image.** [src/PagePriority.php](src/PagePriority.php)
  (`neo_alchemist.page_priority`) hands neo_image's priority grant (`neo_image.priority`,
  an optional service — without neo_image nothing happens) to the first root component
  that renders in the first page-content tree (the same trees `PageHeading` reads, in
  display order). `ComponentTreeHydrated::renderify()` asks `grants()` with the root's
  first renderable uuid and wraps that component's build in `PagePriority::wrap()`: a
  `#pre_render` that grants and a `#post_render` that withdraws, so the first neo_image
  rendered inside it (children included) that is not `priority: false` claims it. The
  choice is made from the tree, not by counting renders, so it is stored in the same
  entity render-cache entry as the preload links it produces. A component whose
  `.component.yml` declares `priority: false` declines when it comes first: the page gets
  no priority image.
- **CLI caution:** `neo:alchemist:render` renders the component subtree directly (via
  `renderer` in a `RenderContext`), *not* through `renderBarePage`, because the page path
  invokes `hook_page_attachments`/`neo_build_page_top` which assume an HTTP request/route
  that doesn't exist under Drush.

---

## Services

From [neo_alchemist.services.yml](neo_alchemist.services.yml):

- **`neo_alchemist.settings`** — module config repository (extends `neo_settings.repository`).
- **`neo_component_page_renderer`** → `ComponentPageRenderer` — scoped bare-page renderer
  (also aliased to `BareHtmlPageRendererInterface`).
- **`neo_alchemist.preview_builder`** → `ComponentPreviewBuilder` — transient entity builder.
- **`neo_alchemist.component_audit`** → [ComponentAudit](src/Audit/ComponentAudit.php) — renders a
  component through the preview builder, from its examples and again with its optional
  `heading` props unset, and runs every service tagged `neo_alchemist.component_audit_check`
  ([ComponentAuditCheckInterface](src/Audit/ComponentAuditCheckInterface.php)) over each
  render's DOM, with a `ComponentAuditContext` (the component, the render, and a place for
  reports). Behind `drush neo:alchemist:audit` and the SDC preview page's issues badge
  (route `neo_alchemist.sdc_preview_audit`, JSON `{issues, reports}`).
- **`neo_alchemist.component_linters`** → [ComponentLinters](src/Lint/ComponentLinters.php) — runs
  every service tagged `neo_alchemist.component_linter`
  ([ComponentLinterInterface](src/Lint/ComponentLinterInterface.php)) for
  `neo:alchemist:validate`: other modules' rules for keys of their own in a definition.
- **`neo_alchemist.value_panel_builder`** → `ComponentValuePanelBuilder` — the prop panel both
  value editors present (styles accordion, values container, per-prop shape forms, the hidden
  refresh button), and the two DOM ids the editor client matches on.
- **`neo_alchemist.prop_value_harvester`** → `ComponentPropValueHarvester` — reads a submission
  back out of that panel and returns the props structure. The instance editor feeds the result
  to the placed instance's stored values, the SDC preview workspace to its preview overrides;
  everything before that point is shared.
- **`neo_alchemist.children_match_mapper`** → [ChildrenMatchMapper](src/ChildrenMatch/ChildrenMatchMapper.php) —
  the whole children-match mapping (the Property/Source table, the pseudo fields, the
  published policy, delta-list versus property-map). Producers supply only the entities to
  iterate, through [ChildrenMatchSourceInterface](src/ChildrenMatch/ChildrenMatchSourceInterface.php). See
  "Children-match pseudo-fields" above.
- **Matchers** — `neo_alchemist.matcher_field` → `MatcherField` (resolves a stored field key
  against an entity; at each reference step of the key it follows the first referenced
  entity unless `hook_neo_alchemist_reference_alter()` substitutes another — the seam
  neo_commerce uses to follow a product's selected variation) and `neo_alchemist.matcher_reference` → `MatcherReference` (lists and
  follows entity reference fields). Both are `final`; unit tests build a real one over mocked
  services rather than doubling them.
- **Plugin managers** — `plugin.manager.neo_component_{prop_def,shape,value,value_group,group,size,slot,filter,filter_options,access}`, and
  `plugin.manager.neo_alchemist_panel` → `AlchemistPanelManager` — editor side panels (see
  "Editor side panels").
- **Factories** — `neo_component.{slot,filter,access}.factory`.
- **Configured-plugin kinds** — `neo_alchemist.configured_plugin_kind.{access,filter}` and the
  `neo_alchemist.configured_plugin_kinds` repository the shared form and controller resolve
  one through. See "Configured plugins" below.
- **Access checkers** (tagged `access_check`) — `neo_alchemist.{entity_access,field_access,neo_field_access,neo_component_access,prop_access,slot_access}_checker`.
  All six extend [ComponentRouteAccessCheckBase](src/Access/ComponentRouteAccessCheckBase.php),
  which owns the requirement parse, the parameter resolution, the neutral fallback and — by
  default — the cacheability. A checker declares its requirement key and segment format and
  implements one decision method. The requirement formats are tabulated in that class's
  docblock, so a route author reads the contract rather than the implementation.
- **Event subscribers** — `neo_alchemist.route_subscriber` (dynamic entity/field routes),
  `neo_alchemist.kernel_subscriber`, and two `NeoBuild*EventSubscriber`s (Tailwind scanning).

---

## Config & routing

- Component config entities are `neo_alchemist.neo_component.<id>`; schema in
  [config/schema/neo_alchemist.schema.yml](config/schema/neo_alchemist.schema.yml)
  (props, slots, filters, access, settings).
- Preview routes/controllers: [src/Controller/SdcPreviewController.php](src/Controller/SdcPreviewController.php)
  (renders a transient SDC preview via `neo_alchemist.preview_builder`) and
  `ComponentPreviewController` (renders a saved component). Component management UI is
  under `/admin/config/neo/alchemist` (see [neo_alchemist.routing.yml](neo_alchemist.routing.yml)
  and `src/Form/` / `src/Controller/`).
- **The editor's op/route family is one table** —
  [src/Routing/EditorRouteFamily.php](src/Routing/EditorRouteFamily.php). It owns the
  op → (path suffix, controller, access requirement, options) mapping once; a host scope
  is one `build()` call (entity type id, path prefix, base parameters/options, shared
  defaults, op subset). Three scopes register from it:
  [src/EventSubscriber/RouteSubscriber.php](src/EventSubscriber/RouteSubscriber.php)
  calls it twice — the **entity scope** (`entity.{id}.alchemist.*`, off the host's
  `alchemist` link template, gated on that template) and the **field-UI scope**
  (`entity.{id}.field_ui.alchemist.*`, off the field-UI base route) — and the
  neo_alchemist_block submodule calls it once more for the **block scope** from a subscriber
  of its own (`modules/neo_alchemist_block/src/EventSubscriber/RouteSubscriber.php`), because
  its null-storage host carries neither an `alchemist` link template nor a field-UI base
  route and the main subscriber therefore skips it. The block scope shares the field-UI name
  pattern (its `AlchemistBlockFieldConfig::toUrl()` builds `field_ui.alchemist.*` names), so
  `EditorRouteFamily::SCOPE_BLOCK` maps to that prefix. The per-field members register only
  when the host carries a `neo_component_tree` field; the management landing always does
  (the block scope has no landing — it reaches its editor through `manage`). Scopes differ
  deliberately and the table (`SCOPE_OPS`) says how: `publish`/`revert`/`reset` are
  entity-only (a per-entity draft); `purge` is a field-UI member the entity and block scopes
  both opt out of — it clears field-wide per-entity data, which an entity never owns alone,
  and the block's null-storage host owns none at all, so purge is a structural no-op there
  (`AlchemistBlockFieldConfig::toUrl()` refuses the `purge` rel to match). **Adding a host
  scope is one `build()` call from a route subscriber** (the block submodule is the worked
  example) plus a `linkTemplates()` call where the host carries an `alchemist` link template —
  no route family is copied and no naming convention is trusted by hand.
- **The route-name pattern is an invariant, not a convention.** A route name is looked up in
  two places besides the builder, and each hand-follows the pattern: the **entity scope**
  through its link templates (`ComponentEntity::toUrl('alchemist.{op}')`, whose
  `entity.{id}.alchemist.*` names `linkTemplates()` derives from the same table), and the
  **field-UI and block scopes** through the URL generators `ComponentField::toUrl()` /
  `ComponentFieldConfig::toUrl()`, which interpolate the host entity type into
  `entity.{id}.field_ui.alchemist.*` by hand. A route registered under any other name would be
  unreachable by that lookup, so the builder reproduces exactly these names — byte-identical to
  the previous hand-written registrations, including the deleted `neo_alchemist_block.routing.yml`.
  `EditorRouteFamily::routeName()` is the single producer of the **registered** names; the
  generators are still a second, independent producer of the same strings on the lookup side
  (routing them through `routeName()` is later work in this effort), which is exactly why the
  pattern has to be an invariant rather than a convention. The deleted block YAML carried this
  rule only as a top-of-file prose comment; it now lives in code, and the kernel tests
  (`CrossScopeOpParityTest` pins the pattern; `EditorOpInventoryUrlTest` and
  `MoveAndLibraryPositionUrlTest` generate a real URL for every op in every scope) turn any
  drift between a registered name and a looked-up one into a red test rather than a user's
  failed click.
- **The entity-scope link templates derive from the same table.**
  `neo_alchemist_entity_type_alter()` puts one `alchemist.{op}` link template on a host
  entity type per entity-scope op — so an entity can address any op through
  `$entity->toUrl('alchemist.{op}')` (`ComponentEntity::toUrl()`) — by calling
  `EditorRouteFamily::linkTemplates()` rather than hand-writing the list. Path and route
  therefore live in one place: a template can no longer name a path no route serves (this
  removed the phantom `alchemist.region`, which had a template and a `ComponentEntity`
  generator arm but no registered route) nor go missing for a route that exists (this added
  `alchemist.move`). `EditorRouteFamilyTest` asserts both directions. The form classes the
  same alter sets (`InstanceComponent*Form`) are unrelated and unchanged.
- **The `move` and library-position paths are generated server-side, in every scope.**
  Two of the editor's paths — `move` (append a component in a direction) and `library` with
  a position (add before/after a sibling, optionally within a parent) — had no server-side
  URL generator; the client built them by concatenating suffixes onto a base URL, which
  bypasses path processing (base path, language prefix, alias). Now `move` is a
  component-instance rel (`ComponentEntity::toUrl('move', ['direction' => …])` /
  `ComponentField::toUrl(…)`, the block scope reusing the latter) that carries the direction
  as a path parameter and an optional parent through the query; and the `library` rel passes
  its options through, so `before`/`after`/`parent` ride as query parameters on the
  generated URL. Both go through `Url::fromRoute()` / `Entity::toUrl()`, so path processing
  applies. `MoveAndLibraryPositionUrlTest` pins the URL each produces in the entity, field-UI
  and block scopes, including under a non-standard base path. This is what lets the op carry
  its own URL — the client reads it off the op rather than concatenating (see below).
- **The editor's op vocabulary is one table** —
  [src/Routing/EditorOpInventory.php](src/Routing/EditorOpInventory.php) (records as
  [src/Routing/EditorOp.php](src/Routing/EditorOp.php)). The eight ops the editor offers on a
  component instance (edit, sort, clone, delete, add before, add after, move up, move down)
  are **not** the six routes behind them: add before/after are both the `library` route with
  a position, move up/down are both the `move` route with a direction. That decomposition
  lived nowhere but a runtime split of the op identifier on a hyphen in the client. The
  inventory declares it once — per op the verb, position or direction, the route rel it
  targets, the label and the icon — so a consumer reads a field instead of re-parsing a
  string and renaming an op is a one-place change. Each op's `rel` is a member op the route
  family registers, cross-checked at the kernel level (`EditorOpInventoryUrlTest`), so an op
  cannot name a route no scope serves. Icons live here, not on the per-component emission,
  because the chrome is rendered once and reused across selections. Both consumers now read
  this table — the per-component emission (below) copies each op's label/verb/position from
  it, and the editor chrome iterates it (below).
- **The component emits each op as a record** — `Component::getEditorOps()`
  ([src/Entity/Component.php](src/Entity/Component.php)), stamped into the `data-component`
  attribute by `prepareRenderableForPreview()`. Where the component used to emit a flat map of
  eight access booleans and let the client infer the rest, each op now crosses the seam as a
  record: its identifier, whether it is **permitted**, the **URL** it targets, and — copied
  from `EditorOpInventory` so the payload is self-describing — its label, verb and position.
  The component contributes only the permission decision (unchanged: the same access() calls
  in the same order, move up/down keeping their strict position comparison) and the URL, which
  each instance resolves through its own `editorOpUrl()`
  ([src/Entity/ComponentInstanceBase.php](src/Entity/ComponentInstanceBase.php)) — add ops off
  the `library` rel with the sibling as a before/after query, move ops off `move` with the
  direction, verb ops off their own rel — so the grammar is one call in every host scope.
  `ComponentEmitsOpRecordsTest` pins the emitted records (present, permitted, URL) per scope.
  This is a **breaking change for custom editor JavaScript** reading the attribute (a record
  is always truthy — read `.permitted`, not the value); the attribute keeps its name and
  location.
- **The client reads the URL off the op** — `src/js/components-parent.ts` no longer builds
  editor request URLs by string-concatenation off `drupalSettings.neoAlchemist.baseUrl`. Each
  per-component op (edit, clone, delete, add-before/after, move-up/down) takes its URL
  straight from the op record (a Layers drop swaps the move step for `to`); the header's Add
  takes its own from the action link's
  own server-generated `href`; a seam insertion point takes its sibling component's
  add-before/add-after record URL. Where a parameter is genuinely client-side and the server
  could not know it in advance — the container an add/move lands in, the region and focused
  component a sort is scoped to — it is appended as a **query** parameter (via the URL API),
  never as a path segment. The one surviving use of `baseUrl` is the layers-panel storage key,
  which builds no URL. This removes the runtime hyphen-split that inferred a verb/position from
  the op id, so a non-standard base path, a language prefix or an alias is now correct by
  construction rather than by base-URL string compatibility.
- **The editor chrome iterates the inventory.**
  `template_preprocess_neo_alchemist_overlay()` no longer names the eight ops; it projects
  `EditorOpInventory::ops()` through `_neo_alchemist_overlay_ops()` into the surfaces the
  templates loop over — the outline's edge knobs (the ops with a position), the rail and the
  inspector's ⋯ menu (the moves, then every verb op but `edit`, which is the inspector itself) —
  deciding the surface and the edge from each record's own `position`/`direction`, never
  from its id. Adding an op is a single inventory row, with no
  preprocess or template edit; `EditorChromeIteratesInventoryTest` proves a synthetic row
  produces a button in the right place. The buttons carry an inert `<current>` placeholder URL
  (a `#type => link` needs a `#url` to render as an `<a>`, but the static chrome is reused across
  selections and the client reads the real per-selection URL off the op record); the add/move
  colour-ramp classes stay in the Twig so the neo build still scans them.

---

## Submodules

- **`modules/neo_alchemist_library/`** — component **registry**: browse/install starter
  components from an external (shadcn-style) registry into a theme. Ships the
  `neo:alchemist:list` / `neo:alchemist:add` Drush commands.
- **`modules/neo_alchemist_examples/`** — example components (`neo: true`) used as
  reference/starters.
- **`modules/neo_alchemist_block/`** — expose components through Drupal's block system.
- **`modules/neo_alchemist_menu/`** — mega menus via **component region** menu items: a
  `menu_link_content` item flagged with `options[neo_region]` carries its own component
  tree (a `field_components` config field shipped by the module) that the `menu` value
  provider exposes to components as runtime `region`/`content` item keys via
  `hook_neo_alchemist_menu_value_item_alter()`. Full guide: the `neo-alchemist-menu`
  skill (`modules/neo_alchemist_menu/install/skills/`).
- **`modules/neo_alchemist_taxonomy/`** — per-**level** term layouts: a taxonomy
  vocabulary gets one component tree field per hierarchy level (a `level` third-party
  setting on the field config, exposed on the field edit form), and the term's canonical
  page renders only the field matching the term's level (terms deeper than the deepest
  configured level fall back to it). Implemented as field `view` access denial for
  non-matching fields plus a `hook_taxonomy_term_view()` cleanup so single-field
  full-page theming still fires; term level walks the first-parent chain
  (`src/TermLevelResolver.php`) and all level-dependent output carries the
  `taxonomy_term_list:{vid}` cache tag. Editor surfaces (Layout tab redirect, local
  tasks, token image field lookup) follow via
  `hook_neo_alchemist_entity_component_fields_alter()`.

---

## Drush surface

- **Generators** — `src/Drush/Generators/`: `neo-component` (`neoac`) scaffolds a new
  component, `neo-component-prop` (`neoacp`) adds a prop to one.
- **Introspection/verification** — [src/Drush/Commands/NeoAlchemistCommands.php](src/Drush/Commands/NeoAlchemistCommands.php):
  `neo:alchemist:components`, `:info`, `:shapes`, `:validate`, `:render` (`--scheme`,
  `--html`, `--live`), `:audit` (rendered-markup checks, `--all`). These are the **runtime complement to this doc** — prefer them over
  reading plugin files when you just need the current shapes/props/definitions. (Icon and
  scheme lookups live in their owning modules: `drush neo:icon:list`, `drush neo:color:schemes`.)

---

## Extension points — "where do I add X"

- **A new ComponentShape** — add `src/Plugin/ComponentShape/MyShape.php` with
  `#[ComponentShape(prop: 'my_type', …)]` extending `ComponentShapePluginBase`; implement
  `preRenderValue()` (and optionally `getGenerationExamples()`/`onGenerateTwig()`); add a
  matching entry to `neo_alchemist.neo_component_prop_defs.yml` (schema + `examples` +
  `twig`); `drush cr`.
- **A binding that follows a different referenced entity** — implement
  `hook_neo_alchemist_reference_alter()` (see `neo_alchemist.api.php`). `MatcherField` and
  `MatcherReference` invoke it (through `MatcherBase::referencedEntity()`), for modules only, at every reference step of a stored field key, with the
  reference field and the prop's `CacheableMetadata`; set `$target` to the entity the walk
  should continue from (or NULL to stop) and add the cacheability that choice depends on.
  The `hook_neo_alchemist_ENTITY_TYPE_load` hooks only see an entity; they cannot swap it.
- **A component audit check** — a class implementing `ComponentAuditCheckInterface`,
  registered as a service tagged `neo_alchemist.component_audit_check`. It is handed each
  render's `\DOMDocument` and a `ComponentAuditContext`, and returns `{message, element?}`
  pairs; the audit locates the element for the preview and lists an issue found in both
  renders once. It may add a report to the context, shown under the preview's issues.
- **A component lint rule** — a class implementing `Lint\ComponentLinterInterface`, a service
  tagged `neo_alchemist.component_linter`: `neo:alchemist:validate` adds its findings.
- **A pure prop-def** (no custom PHP) — add an entry to a `*.neo_component_prop_defs.yml`
  in any module; reference it as `type: my_type` in a `.component.yml`.
- **A ComponentValue / Slot / Filter / Access plugin** — add a class in the matching
  `src/Plugin/Component*/` dir with the matching `#[Component*]` attribute; it's
  auto-discovered by its manager. Slots/filters/access surface in the component edit UI.
- **A ComponentValue *producer*** (yields a prop value from an entity/query/etc.) — as
  above, plus `implements ComponentValueProducerInterface, ComponentValueProcessingModeInterface;
  use ComponentValueProcessingModeTrait;`.
  [`ComponentValueProducerInterface`](src/Value/ComponentValueProducerInterface.php) is the
  marker that makes the plugin a producer: `childHasOwnValueProvider()` and the provider
  search select on the *type* rather than the `group` string, so a plugin filed under
  another group for the form's sake no longer silently drops out of the role (the silent
  failure the architecture review warned of). `isValueProducer()` keeps a compatibility
  shim — the marker interface **or** the old `'providers'` group — so an external producer
  that predates the marker still counts (the shim only ever answers for those). Declaring
  `ComponentValueProcessingModeInterface` is
  the whole wiring for the mode: `ComponentValuePluginBase` merges the mode's default
  configuration and appends its form select itself, so a producer no longer appends
  `processingModeDefaultConfiguration()` to `defaultConfiguration()` or calls
  `buildProcessingModeForm()` by hand. Then just produce the value (return the incoming
  `$value` when you can't act). A producer does **not** manage a claim: the base's
  `provide()` offers the produced value into the search and the site builder's mode decides
  whether it claims. A producer that must claim itself — a veto — overrides `provide()` to
  return `ComponentValueProvision::claim(…)`; the three that do are inventoried under
  "ComponentValue processing model", and adding a fourth means saying why there. Override
  `processingModeDefault()` to change the default mode. A producer that reads more of its
  shape than the narrow `ComponentValueShapeInterface` handle (schema, tree, form) overrides
  `getShape(): ComponentShapePluginInterface` — see "The shape's roles" (mind the word
  order: `ComponentValueShapeInterface` is the producer's *handle*; `ComponentShapeValueInterface`
  is the *value role* it folds in). A *modifier*
  instead implements `modifyValue()`/`alterValue()`, carries no producer marker and no mode,
  and never claims.
- **A children-match producer** (maps an entity's fields onto a prop's child shapes — list
  or aggregate props, as `entity_query`, `entity_reference`, `views` do) — the producer
  above, plus implement
  [ChildrenMatchSourceInterface](src/ChildrenMatch/ChildrenMatchSourceInterface.php): two
  methods, `getChildrenMatchEntities()` (return a
  [ChildrenMatchResult](src/ChildrenMatch/ChildrenMatchResult.php) — the entities to
  iterate, or `unavailable()` / `emptyValue()`) and `buildChildrenMatchSourceForm()` (the
  controls that find them, returning a
  [ChildrenMatchScope](src/ChildrenMatch/ChildrenMatchScope.php) the Property → Source
  table binds against). Inject and call the `neo_alchemist.children_match_mapper` service
  for the mapping itself — iterability, list-versus-property-map, the pseudo-field handlers
  and the single "Only use published entities" filter. It is a container-constructed
  **service**, not a trait mixed in: the three collaborators it needs are wired once, so a
  source cannot omit one and fatal on a particular mapping path — the shape of the reported
  `views` defect this work made structurally impossible. Test a source against a fake
  returning a fixed entity list; no views execution or entity query needed.
- **A children-match pseudo-field** (a `_`-prefixed option in the Property → Source table —
  `_reference`, `_render`, `_expand`, …) — add one class implementing
  [ChildrenMatchHandlerInterface](src/ChildrenMatch/ChildrenMatchHandlerInterface.php) and
  register it from the source's `getChildrenMatchHandlers()` (the source then also
  implements
  [ChildrenMatchFieldSourceInterface](src/ChildrenMatch/ChildrenMatchFieldSourceInterface.php)).
  One class owns the option it offers for a shape, its form branch and its fetch together,
  so the three can no longer drift into a form advertising a mapping the render path cannot
  service — the drift that produced the reported white screen. The option strings stored in
  `shape_fields` are unchanged, so a new handler needs no update hook.
- **Per-item data on the `menu` value provider** — implement
  `hook_neo_alchemist_menu_value_item_alter(&$entry, $item, $shape)` (documented in
  [neo_alchemist.api.php](neo_alchemist.api.php)). Extra `$entry` keys flow through the
  `menu` prop schema to twig (precedent: `in_active_trail`); set `$entry = NULL` to drop
  an item; add cacheability via `$shape->addCacheableDependency()` — provider-added
  dependencies are merged into the component build after `getPropValue()` runs.
  Canonical consumer: `modules/neo_alchemist_menu/`.
- **Per-entity narrowing of which component tree fields apply** — implement
  `hook_neo_alchemist_entity_component_fields_alter(&$fieldDefinitions, $entity)`
  (documented in [neo_alchemist.api.php](neo_alchemist.api.php)). Invoked from
  `neo_alchemist_entity_component_field_definitions()` wherever Alchemist enumerates an
  entity's tree fields (the Layout route redirect/picker and the token image field
  lookup). Remove entries only; pair with `hook_entity_field_access()` to hide the same
  fields from rendering. Canonical consumer: `modules/neo_alchemist_taxonomy/`.
- **An editor side panel** (shown in the left dock in place of Layers, opened by its own header
  button, with its own key in the shared
  draft, applied to the entity on Publish) — an `#[AlchemistPanel]` plugin in
  `src/Plugin/AlchemistPanel/` extending `AlchemistPanelBase`, plus a library depending on
  `neo_alchemist/panels` that calls `Drupal.neoAlchemist.panels.register()`. See "Editor side
  panels"; no neo_alchemist edit needed.
- **A Drush command** — add a method to `NeoAlchemistCommands` with `#[CLI\Command]`;
  inject services via `#[Autowire(service: '…')]` (the class uses `AutowireTrait`).
- After any plugin/attribute/service change: **`drush cr`** (discovery is cached), and run
  `drush neo:build <scope>` if you touched Tailwind-scanned output.
