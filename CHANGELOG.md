# Changelog

## "Format as Date" shows a date field's time in the site's timezone

**Times from a datetime or daterange field were off by the site's UTC offset.** Those fields store
a time as `2027-03-14T00:00:00` in UTC with no offset, and the date modifier read it with
`strtotime()`, which takes the request's timezone. On a Chicago site a class at 6 PM (stored as
`00:00` UTC the next day) printed as 12 AM. A value in that storage format is now read as UTC, so
the formatted time matches what the editor entered. Date-only values (`2027-03-14`) are read as
before, so their day does not move; timestamps and strings with an explicit offset are unchanged.

## `drush neo:alchemist:defaults` no longer dies on a blank child in a default layout

**The report stopped with an AssertionError** ("Child shape … was refused the value its parent
offered …") on a site whose field default layout stores a text child left blank, such as a
heading's subtitle saved as `{value: ''}`, when that child also has a value provider of its own
that resolves to nothing for the entity. The parent offered `['value' => '']`, which
`isProvidedValueEmpty()` does not count as empty, so the guard in `getChildShapes()` fired with
nothing being dropped. A blank offer (`NULL` or `''`, bare or field-wrapped) no longer trips it;
`0`, `'0'` and `FALSE` still count as values, and a real value refused this way still fails
loudly. Only development is affected: assertions are compiled out in production.

## `drush neo:alchemist:defaults` no longer takes hours on a large site

The report loaded every entity of an entity type as soon as one of its bundles had an Alchemist
field, and resolved each one twice. A site with tens of thousands of entities ran for hours.

- **Only the bundles that carry the field are read.**
- **A shared default layout is resolved once per group.** Entities that store no layout of their
  own (a locked layout, a hybrid or custom one nobody edited) are grouped by bundle and by which
  of their fields are filled in. One of each group is resolved and counts for the rest, so the
  Placements column still counts every page.
- **`--all` resolves every entity**, as before. It only finds more where a bound prop reads through
  a reference that some entities lack (an image bound to a media field, where only some media have
  an alt text). Run it once before deploying 3.0 if the site binds props that way.
- Entities with a layout of their own are resolved one by one, as before.

## The inspector's loading skeleton stays until the form is there

Selecting a component cleared the skeleton as soon as the server answered, then left the inspector
blank while the form's stylesheets and scripts downloaded: seconds, on a slow connection. A form
whose component was left meanwhile no longer lands in the inspector, and one whose files fail to
load says so.

## The Add component modal shows its title once

The modal's header and the editor's own band under it both read "Add Button to Demo: Full". In a
modal the band is gone; opened as a page, the screen keeps it.

## A component added in the editor starts with its sample content again

3.0 stopped `examples` reaching placements, which also left most components blank in the add form:
few props have a `default`. Adding a component now starts its content from the component author's
`examples`, with `default` merged over them, and **what the preview shows is what is saved**.

- **Saving stores the samples as the placement's own content,** images, videos and files included.
  A sample image stays, on the live page too, until the editor picks media, hides the prop or sets
  it back to Default.
- **Nothing is read from `examples` afterwards.** The leaks 3.0 closed stay closed: a prop added to
  a component later, a list row added without an image, and existing placements show no samples.
- **Merging:** objects merge key by key, `default` winning. A list in `default` replaces the example
  rows, and an explicit empty `default` starts the prop empty.
- **Not prefilled:** style props (`default` only), props bound to data or locked, props with no
  examples of their own (a prop-def's placeholder does not count), and placements made in code.
- **Saving a layout warns** about components that still show samples. It does not stop the save. A
  default layout or block, which goes live at once, warns when the component is saved.

For code: `ComponentInstanceInterface::setAdding()` / `isAdding()`, and `SampleContent`
(`neo_alchemist.sample_content`). `InstanceComponentForm` and `InstanceComponentPublishForm` take
that service in their constructors.

## An image prop with sizes no longer breaks the page when it has no image

With the **Media Image Size** modifier on an image prop, a placement with no image picked failed
with "The property src is required": the modifier gave the empty value a size, which made it an
image without a `src`. Before 3.0 the component's example image hid this. It showed when adding
such a component and on pages saved without a pick. The modifier now leaves an empty image empty.

## Clicking away from a component keeps your changes

On a page's layout, moving on from a component you had edited asked "Apply changes to…?" and
stopped you until you answered. Now that Undo takes back any edit, the changes are simply kept:
clicking another component, closing the inspector, moving, duplicating, deleting or adding a
component applies them as one Undo step and carries on.

- The inspector's footer has only the Enabled switch; Apply and Cancel are gone.
- The header says "Unsaved changes" and shows Save as soon as you type. **Save includes what you
  are still typing**; it used to save the page without it. Back keeps it too.
- Undo while typing can be redone.
- You are stopped only when changes cannot be kept: a required field is empty, or a colleague
  changed the layout. The reason is shown, with a button to discard them.
- Text typed and taken out again leaves no unsaved changes behind.

A field's default layout and a block's go live at once and have no Undo, so they keep Apply,
Cancel and the prompt. The prompt now also covers Add component, which skipped it.

For code: `inspectorGuard()` in `components-parent.ts` takes the action and whether the selection
stays; `InstanceComponentForm::appliesOnLeave()` decides the footer; `getComponentReponse()` sends
its focus command last. `ComponentTreeItem::saveComponents()` skips a draft write that changes
nothing, and `EditorHistory::sameLayout()` is public and no longer takes "1.0" and "1" for the
same text.

## The buttons beside a selected component work when you press their icon

Pressing the trash on a selected component's rail deselected the component and deleted nothing.
The press lands on the icon, an SVG, which the editor took for a click on the empty canvas. The
same went for Duplicate, the moves and the ＋ buttons. Keyboard shortcuts and the inspector's ⋯
menu were not affected.

## Ejected theme copies no longer carry `neo_install: true`

Ejecting a module's component (`drush neo:alchemist:eject`, or a module install) copied its
`.component.yml` into the theme and flipped `neo: false` to `neo: true`, but left
`neo_install: true` in place. `drush neo:alchemist:validate` then warned about every copy, and
each site had to strip the line by hand (rhls, after neo_commerce 1.3's cart components).

- `ThemeComponentInstaller` removes the `neo_install` line from the copy as it enables it. The
  module's own source keeps it.
- Copies already in a theme are left as they are: delete the line from them once.

## "Add media" is no longer stored as a media value, and pages that stored it render again

A media prop's form holds a submit button, "Add media", inside the prop's value, and Drupal puts
every button's label into the submitted values. A row saved without a pick stored
`{"override": "Add media"}` as its media. Rendering it then offered the label to the row's media
child, which refused it while holding nothing, and the dropped-content assertion turned the page
into a 500 wherever assertions run (jost: ten placements, and `drush neo:alchemist:defaults`
stopped on them).

- `MediaValue::massageValuesAlter()` drops the button's value before storing; a media value with
  nothing else is no value.
- Media shapes count `override` and `open_button` as carrying nothing
  (`MediaShapeBase::getPresentationalValueKeys()`), so a value already stored that way reads as
  empty: the row renders with no image and its other fields intact. No data update is needed.

## Page descriptions no longer warn on a rich-text prop that resolves to nothing

`[neo:description]` falls back to a page's first rich text. When a rich-text prop stored text
but resolved to an array, such as a description bound to an empty entity field with the `block`
mode (`[]`), building the description raised "Warning: Array to string conversion in
neo_alchemist_description_find()". The warning showed on every page that walked such an entity
(seen on jost). A resolved array now yields its `#text`, `value` or `#markup`, and anything else
that is not text is passed over (`neo_alchemist_description_value_text()`).

## The `base` palette is `neutral` (with neo_color 2.0)

neo_color 2.0 renamed its `base` palette and scheme role to `neutral`, and generates no `base-*`
utilities. Everything neo_alchemist renders or documents moves with it: the editor chrome
(`bg-neutral-100`, `text-neutral-0-content`, `--color-neutral-*`), the page-background and
section-collapse surfaces (`bg-default` resolves to `--color-neutral-0`; the collapsing surfaces
are `bg-default` and `bg-neutral-50/100/200/300`), the examples module, STYLING.md and the
neo-component skills.

- **`validate`'s orphaned-ink check** (`orphanContentTokens()`) now matches `neutral` instead of
  `base`: `text-neutral-900-content` without a `bg-neutral-900` warns.
- **Requires neo_color `^2`.** Sites migrate their own templates with
  `drush neo:color:migrate-neutral`, and `drush neo:alchemist:validate` warns on any `base`
  color left in a component.

## Config-hosted images take their alt from the config file

An image stored as a `neo_config_file` (in an Alchemist block, a field default layout, or a
media prop's fallback image) had no alt input and stored none, so it rendered without alt text
unless the component's examples supplied one, which 3.0 no longer does for placements. The
upload now shows an "Alternative text" input, which neo_config_file saves on the config file,
and `MediaValue` passes it to the image like a media entity's alt. The stored value stays
`{config_file: <id>}`.

Needs the neo_config_file release that adds `alt`; with an older one these images simply have
no alt. If a component carries a partial `default: {alt: ...}` only to label a config-hosted
image, set the alt on the upload instead and remove the default.

## Name a library entry when you create it

A second library entry for the same SDC was saved as `<sdc>_2`, with no way to choose the id. The
id is config: it shows in exports, usage pages and code, so the suffix stuck until someone ran
`drush neo:alchemist:rename`.

- **The add and clone forms ask for a machine name,** prefilled with the free suggestion
  (`galleria_grid`, then `galleria_grid_2`), editable before save and locked after.
- **`Component::save()` keeps an id the caller set** on a new component. Only a new component
  without one gets a generated id, so code and Drush that create entries without an id behave
  as before. Code that set an id and relied on save() replacing it now keeps that id.
- The suggestion only counts the SDC name and its `_N` variants as taken: `hero_s1_dark` no
  longer weighs on `hero_s1`.

## validate checks `examples` and `default` against what they do in 3.0

`drush neo:alchemist:validate` warned on every prop without `examples` that "the editor preview
and defaults will be empty". In 3.0 neither half holds: defaults never come from examples, and a
content prop without examples of its own previews its prop-def's placeholder. It also warned on
an explicit `examples: []`, which is how an author says "nothing".

The check is now a linter (`ExampleDefaultLinter`, tagged `neo_alchemist.component_linter`):

- **No examples:** warned only when the preview really is empty (no author examples and none
  from the prop-def). `examples: []` is never reported.
- **New:** a style prop whose author example is not what new placements start from: "its
  example `fade_up` only fills previews; new placements start from `none`", with the
  `drush neo:alchemist:defaults --fix=<sdc>.<prop>` that writes `default:`. Content props are
  not checked for a missing default: their examples are meant as sample copy.

## A single-value media list written in code shows its images

**A list whose items are one shape (`items: {type: image}`) and that code wrote without an
`options` key rendered none of its stored values.** The rule that takes such a value as the
author's decision ("down through every child") walked the item def's own sub-properties (an
image's src, alt, width, height) looking for row columns, found none, and set no row options. Each
row's image then stayed on its default: the component's placeholder examples in 2.x, and an
empty image in 3.0, which fails SDC validation and takes the page down. It now reaches each row
the way ArrayShape builds it, as the synthesized `value` child (`gallery~value~0`). The editor
was never affected: it always writes options.

## 3.0: examples fill previews; `default` is what a placement starts with

**Breaking.** `examples` used to do two jobs: sample content for previews, and the value every
placement started from. A placement showed its component's examples wherever it stored nothing
for a prop: a prop added after the page was saved (every existing page got it), an image an
editor saved while it was still on its default, a library entry's prop that nothing binds. That
put placehold.co images, "Example title" headings and lorem ipsum on live pages, and it hid
real defaults in a key that reads as sample data.

From 3.0 the two jobs are separate:

- **`examples`** fill the library and SDC previews, `drush neo:alchemist:render` and the
  generator's scaffolding. They never reach a placement by themselves: adding a component in the
  editor copies them into it (see "starts with its sample content again" above).
- **`default`** (the JSON Schema keyword, on a component prop or a prop-def) is what a
  placement starts with: live, in the editor canvas, and when an editor first adds a
  component. Without one, the prop starts empty.

Two things keep their examples: a **required** prop (so SDC never gets it empty), and a child
whose value its parent supplies (a heading's `default` sizing its title, a list's `default`
rows). The style prop-defs (scheme, `style_toggle`, containment, spacing, gap, text align, text
size, heading size) and neo_animate's animate props carry a `default` equal to their old
example, so a style prop without examples of its own starts where it did.

### Upgrading from 2.x

3.0 ships together with neo_color 2.0 (the `base` palette renamed `neutral`): one upgrade
window, both migrations, one page comparison. Follow the combined order in neo_color's CHANGELOG
("Upgrading from 1.x"); the steps below are its step 5.

Any prop whose author `examples` were meant as a default needs a `default:`. Most sites have
plenty: style props (an `animate` effect, a hero `height`, a `spacing`), fixed alt texts,
anchors, fixed links. Before deploying 3.0:

1. Update locally and run **`drush neo:alchemist:defaults`**. It resolves every placement on the
   site (entity layouts, field default layouts, Alchemist blocks) under the 2.x rule and the
   3.0 one and lists each component prop whose value changes: how many placements, a sample
   page, and whether the value looks like scaffolding.
2. **`drush neoa-defaults --styles`** writes `default:` (the example's value) into the yml of
   every style prop listed. **`--fix=<sdc>.<prop>,...`** does the same for the content props you
   name, e.g. `--fix=front:search_list.label`. The line goes beside `examples:`; nothing else
   in the file changes. It copies the whole example, so when only part of an object was meant
   (a heading example's `size`, an image example's `alt` beside a placeholder `src`), write a
   partial default by hand: `default: { size: 3xl }`, `default: { alt: 'Our logo' }`.
3. Leave scaffolding (placehold.co, "Example title", lorem ipsum) alone: losing it is the point.
   Fix the placements that should have had real content instead.
4. The report only sees placements that exist. Run **`drush neo:alchemist:validate --all`** too:
   it warns for every style prop whose example is not what a *new* placement would start from
   (an `animate: fade_up` example on a prop-def whose default is `none`, a hero `height` with
   no default at all), with the `--fix` that writes it.
5. `drush cr`, run the report again until it lists only what you mean to lose, then commit the
   theme's ymls with the update.

## Load more for swap components

**A "Load more" control can append the next page instead of replacing the results.** Mark the
element holding a listing's rows `data-neo-swap-items` and the control (the link, or an element
wrapping it) `data-neo-swap-append`, with the next page as its href. A click fetches that page,
appends its rows to the ones on screen and swaps in the response's control, which is absent on
the last page. Rows already shown are not re-rendered, so they keep their state and do not
replay their reveal animation; only the control dims while it loads. Focus on the control moves
to the first new row, and the number of new rows is announced.

The control's href comes from a new `views_summary` field, **`next_url`**: the next page of the
same results with the current filters kept. It is built by core's pager manager exactly as a
pager link is (so a view on any pager element works), decided by the pager's own "more records"
answer (so a mini pager, which runs no count query, still gets one), and absent on the last
page or when the view does not page.

Changing a filter still replaces the whole component, so it starts again from the first page.
The URL is left alone, because a listing renders one page of rows and a recorded page would
show on its own after a refresh. Without JS, or on any failure, the href is ordinary paging.
Without an items container the control behaves like a pager link.

## A swap component can be driven from elsewhere on the page

**A link outside a swap component can now update it.** Swapping used to answer only links and
GET forms inside the component, so a filter control placed in another section (category tiles
at the top of a page, a grid further down) fell back to a full page load. A same-path link
whose `#fragment` is the id of a swap boundary's root now swaps that boundary from anywhere on
the page, e.g. `?category=media#gallery` updates the component rendered with `id="gallery"`.
The visitor is scrolled to the component at once and focus moves into it when the update
arrives; JS-off it is the same link, which loads the page and lands on the component.

Only a boundary root counts: a fragment naming something inside a component is an ordinary
jump, and a fragment link that does not change the query stays a native jump too, so existing
in-page anchors are untouched. A GET form whose action carries such a fragment works the same
way. Links and forms inside a component behave as before, with one refinement for every swap:
the history entry now keeps the link's fragment (fetch drops it), matching what the plain link
does without JS.

## Layers stays closed until you open it

**The Layers panel no longer opens by itself.** It used to start open on any layout that had
a region and closed on a flat one, so whether it was there depended on the layout. It now
starts closed everywhere and opens only where the user opened it: the choice is still
remembered per layout, in the browser.

## Protected components, and moving a field to hybrid

**An access rule that denies "Create or Remove" now denies deleting and cloning too.** Rules
were only consulted for view, update and create, and the editor asks about delete and clone by
their own names, so a Protected component could not be edited but could still be deleted or
duplicated by the same user. Moving a component is still not governed by a rule.

**`drush neo:alchemist:hybrid-convert <entity type> <field>`** carries layouts saved in custom
mode over to a field that has been made hybrid. Turning "allow custom" off and flagging a
region hides every layout the field's entities saved before: those rows hold a whole tree
under uuids of their own, and hybrid mode looks for region content under the uuids of the
field default layout. The command matches each row's locked structure to the default by
component and position and re-keys the region content. It is a dry run unless `--apply` is
given, converts every revision and translation row, and leaves alone (and reports, with a
non-zero exit) any row whose locked structure differs from the default: another component at
the root, an extra one, or content in a region that is not customizable. A row's own prop
values on a locked component are dropped, as hybrid mode always renders the default's.
`--bundle` limits it to one bundle.

Order: flag the regions, turn "allow custom" off, then run the command. Until it runs, the
old rows stay in the database and simply do not render.

## One click to the thing you can edit

**A click on the canvas now lands on the first component under the pointer that has something
to edit.** It used to step down one level at a time, regions included, so a component inside a
region of a data-bound layout took three clicks: the layout, the region, then the component.
A region has no form and neither has a component whose every prop is bound or locked, so a
click passes through both. From any selection, a click on a different component goes straight
to it; a click inside the selection goes one editable component deeper. Escape and a click
beside the selection step out to the nearest editable ancestor, or to nothing selected. The
hover outline shows what a click would select.

**A component with nothing to edit says so.** Reached from the breadcrumb, the Layers panel
or a click on a part of it that holds no component, its inspector explains that what it shows
comes from the entity or the layout, with a link to edit the entity when the user may.

**A selected region offers "Add a component"** in the inspector, in place of the instruction
to select something. An empty region on the canvas is no longer a selection target: its
placeholder takes the click and opens the library.

Hybrid layouts follow the same rule inside their customizable regions: a component there is
one click, not two. Inherited components stay inert.

For developers: each component's `data-component` payload carries `editable`
(`ComponentInterface::hasInspectorFields()`), and the click rule is `clickTarget()` in
`components-parent.ts`.

## Save takes you to the page

**Confirming Save in the editor now leaves it for the entity's page**, as it did before Save
started staying on the canvas. A save into a forward revision (a published node saved as
Draft) goes to the latest-version page, anything else to the canonical page, and the page
says what happened: "Saved {label}." or "Saved {label} as {state}." When the entity has no
page the editor can view, Save stays on the canvas with its toast, as before. Revert still
stays on the canvas, and a save refused because a colleague moved the draft still reports
inside the dialog.

**The editor's URL no longer ends in a bare `?destination`.** The routes that forward to the
editor passed an absent destination along as NULL, which Drupal writes as an empty
parameter. They now forward a destination only when there is one.

## Duplicating a component, and a field default emptied by deletions

**`Component::createDuplicate()` works.** It used to throw a TypeError, because core nulls the
id of a cloned entity and a component's id is a typed string. It now rebuilds a clean, unsaved
component from the source's values, the same way the Clone button always has: no id (save()
generates one from the SDC name), a new uuid, and no thumbnail, so the source's thumbnail file
stays with the source. The Clone button now uses it.

**A field whose default layout lost all its components no longer breaks new entities.**
Deleting the last component a field's default layout places leaves that default with empty
`props`. That was stored as a JSON list rather than an object, which the props property
rejects, so creating any entity of that bundle failed, including the placeholder the editor
builds when a component of that bundle is saved. An empty tree or props map is now stored as
`{}`.

## Render one component instance by its uuid

**`ComponentTreeItem::renderComponent($uuid)` renders a single instance of a tree** with the
markup it has in a full render: its regions' children, its first/last position among the
siblings that render, the page's image priority and the tree's cacheability. It renders
nothing for an unknown uuid, or when the instance or an ancestor is unpublished or denies
access. Modules can now refresh one component over ajax without rebuilding the page.

## A binding can follow something other than the first referenced entity

**`hook_neo_alchemist_reference_alter()` lets a module choose which entity a field binding
walks through.** A prop bound through a reference, such as `variations > field_media` on a
product, has always followed the first referenced entity. Every value provider that resolves
a stored field key (`entity`, `entity_has_value`, headings, render fields, the field value
access rule) now asks this hook at each reference step, so a module can substitute another
entity and add the cacheability its choice depends on. neo_commerce uses it to follow the
variation the shopper selected. Nothing changes for a site with no implementation.

## Commerce support moved to neo_commerce

**A site that lays out Commerce products with Alchemist now needs neo_commerce enabled.**
Core no longer carries any Commerce code: the `product_variation_field` slot, the
`commerce_product` view alter that drops Commerce's injected `variation_*` fields when a
product has a component tree, and the wrapper a tree field gets on a variation all moved to
neo_commerce. The slot keeps its plugin id, so saved components resolve again as soon as
neo_commerce is enabled; until then the slot is missing and the product renders Commerce's
injected variation fields alongside the tree.

## The first component's image loads first

**With neo_image installed, the page's first component now has its first image given
neo_image's `priority`**: `loading="eager"`, `fetchpriority="high"` and preload links in the
page head matching what each viewport paints. That image is usually the page's largest
contentful paint, which until now the browser found late. Nobody has to do anything: the
first component that renders in the layout of an entity's full page takes it, children
included, and the first image rendered through `neo_image()` / `neo_image_style()` inside it
claims it. Header blocks, mega menu panels and other view modes never do.

It is decided from the tree, so a render-cached page carries the same image's preloads, and
moving another component to the top moves priority after Save. A component whose
`.component.yml` declares `priority: false` declines it: when it comes first, no image on
the page has priority. An image that should never take it says `priority: false` in its own
neo_image options, and the next image in the component claims it instead.

**Check after updating:** the claim goes to the first image the component's template
*renders*, not the first one shown. A template that renders an image it hides first — a
desktop-only variant before the mobile one, a logo or icon before the hero — should give
that image `priority: false`. A CSS `background-image` cannot take priority; render the image
with `neo_image()` and `object-cover` instead.

## Admin icons survive an icon library rendering inline SVG

**Three icons in the editor and its admin pages no longer depend on the icon
library rendering as a font.** The component list's "missing component" note
and its limited-access cell, and the component library's limited-access badge,
built their markup as a string around the icon, which Drupal XSS-filters: an
inline SVG icon came out empty. They now hand the icon to the renderer whole.
The breadcrumb's whole-page crumb wrote a font icon's class in script; its icon
is rendered on the server now and passed in `drupalSettings.neoAlchemist.homeIcon`.
In a font-mode library all four look as they did.

## 2.0: a new layout editor

**2.0 replaces the layout editor's interface. What is stored does not change:** there are no
update hooks and no configuration or schema changes, and components, layouts and drafts read the
same in 1.x and 2.0. The entries from here down to "The canvas meets contrast, text-size and
keyboard requirements" make up the release. Editors will notice:

- One dark header band: Back, the page's title and where its draft stands; + Add, Layers and the
  side panels in the centre; Undo · Redo and Save trailing. Save and Revert keep you in the editor.
- A component is edited in an inspector docked on the right, not a modal, and Apply closes it.
- Layers docks on the left and reorders by drag. The Reorder page and the footer bar are gone.
- A rail beside the selected component moves, duplicates and deletes it, and its grip drags it.
- Undo and Redo take back layout edits, each editor's own.
- Device, zoom and Compare float in a dock at the bottom of the canvas.

### Moving a site to 2.0

```
composer require 'jacerider/neo_alchemist:^2.0' -W
drush cr
```

Then rebuild the site's assets. A site with neo_seo moves it in the same command
(`'jacerider/neo_seo:^2.0'`): 2.0 conflicts with neo_seo 1.x, whose Search & social button and
score pills were built for the old header. neo_commerce and neo_search need their releases that
allow neo_alchemist 2.

Going back is the same command with `^1.0`. Nothing in the database needs undoing, and a draft
started in either version opens in the other.

### For code

- Removed: the `neo_alchemist/component.sort` library, `InstanceComponentSortController`,
  `InstanceComponentSortForm`, the `sort` route in every scope and the `alchemist_sort` form
  handler. The `sort` access operation remains.
- `neo_alchemist_manage` no longer has `bottom_start` / `bottom_end`, and adds `top_center`,
  `top_title`, `top_status`, `top_save`, `preview`, `dock`, `dock_close` and `dock_menu`. The
  overlay template drops `ops`, `position_ops` and the top and bottom panels they filled, and
  adds `outline_rail` and `inspector_menu`. A theme overriding either template needs to start
  again from the new one.
- `AlchemistPanelInterface` adds `isEdited()`. `AlchemistPanelBase` implements it, so only a
  panel that implements the interface directly must add it.

## Undo takes back changes you have not applied

With changes typed into the inspector but not applied, Undo asked "Apply changes to…?" — and
Apply then undid the very change it had just applied, while the step you meant to undo stayed.
Undo now simply discards the unapplied changes, as the latest thing you did, and says so; it is
available while there are any, even when there is no other history. Redo waits until you apply
or discard them (applying would clear what it was going to redo), and its tooltip says why.

For code: `historyRun()` no longer goes through `inspectorGuard()`; `inspectorUndo()` discards
and reloads the form, and `historySync()` (run on every dirty change and on every re-render of
`.neo-alchemist-manage--top-history`) adjusts the buttons' `aria-disabled`, reason and tooltip.

## A refused Apply says so

When an Apply could not be saved — a field error, or the layout changed since the form opened —
the inspector's "Apply changes to…?" prompt stayed up and nothing seemed to happen: the message
was out of sight at the top of the form, which had lost the dock's layout. The prompt now
closes, the message is shown at the top of the form and a toast says the changes were not
applied; you stay on the component with your changes still unapplied. Moving on afterwards no
longer happens by itself on the next unrelated save, Discard puts the form back clean, and a
conflict with your own change in another tab says so instead of naming you as a colleague.

For code: `InstanceComponentForm::ajaxSubmit()` adds `InstanceComponentManageApplyRefusedCommand`
(`neoAlchemistApplyRefused` → `alchemistManageApplyRefused`) when the form has errors;
`inspectorApplyRefused()` handles it. The form, not `InstanceComponentEditController`, adds
`neo-alchemist-manage--form` when docked. `draftConflictMessage()` reads `currentUser()`.

## Apply no longer fails after the SEO scores update

Choosing Apply in the inspector could do nothing: the change was refused as a colleague's
conflict naming yourself, with the message out of sight at the top of the form. The SEO
analysis saves its scores beside the draft after every layout change, and that write made any
component form opened just before it look out of date. A component's form now checks only
whether the layout itself changed since it opened, so a panel's write (yours or a colleague's)
never refuses it; a colleague's layout change still does, and Publish still checks the whole
draft.

For code: `SharedDraftStore` records `layout_version` / `layout_editor`, moved by `set()` only;
`set()` and the new `layoutConflict()` guard on them, while `delete()` (publish) and
`setPanel()` keep `version`. A record without a layout version reads its `version`.
`ComponentTreeItem::draftLayoutVersion()` / `draftLayoutConflict()` are what
`InstanceComponentForm` round-trips and checks. `DraftConflictMessageTrait::draftVersionField()`
now takes the version itself.

## Save looks like the editor's other primary buttons

The header's Save is the same flat primary pill as an active Layers or Search & social button
and the preview dock's shown size, instead of the theme's raised button with its own border and
glow. It still darkens on hover.

## One colour all the way round a hovered component

A hovered component's outline is the same 2px primary line as the ＋ seams above and below it,
on all four sides, instead of red top and bottom and a dark hairline at the sides.

## The rail's tooltips stay open

Hovering a button on the selection's rail opened its tooltip and closed it at once: the
tooltip's own entrance animation ended inside the zooming preview row, and the editor took that
for the end of a zoom and redrew the selection, closing every op tooltip. Only the row's own
zoom counts now. The rail's tooltips also open on the page itself, on one line, rather than
squeezed inside the rail.

## The canvas keeps its place when the preview re-fits

Closing the inspector — deselecting a component — widens the canvas and the preview grows to fit
it. The canvas used to jump back to the top of the page when that finished, so deselecting near
the bottom of a long page lost your place. It now keeps whatever was in the middle of the canvas
there, through every zoom change, in Single and in Compare.

For code: `anchorHold()` / `anchorSettle()` in component-parent.ts follow the scroll every
animation frame while the transform eases (and once more at transitionend or 600 ms later);
`centerIframe()` takes `top: null` to centre sideways only, and Compare's per-zoom reset no longer
scrolls to the top.

## Drag a component on the canvas

The rail beside a selected component leads with a grip. Drag it and a "Move here" line shows
where the component will land, before or after another component (beside it, for cards side by
side), or a whole region lights up to drop into. Release to move it; Esc cancels. Near the top or
bottom of the canvas it scrolls. It drops wherever Layers would allow, and it is one step to
undo.

For code: `outline_grip` (template_preprocess_neo_alchemist_overlay()); Layers' drop rule is now
`dropFor()`, shared by `layersDropAt()` and the canvas drag (`canvasDrag*` in
components-parent.ts), which drops through `layersDrop()`.

## The selection's rail: move, duplicate and delete beside the component

- **A dark rail beside the selected component** holds Move up, Move down, Duplicate and Delete.
  Its tooltips name each action and its shortcut. When there is no room beside the component, it
  moves just inside its edge, and Fit now leaves room for it beside the preview.
- **Shortcuts:** ⌘D / Ctrl+D duplicates, Delete or Backspace deletes, ⌥↑ / Alt+↑ and ⌥↓ / Alt+↓
  move. Never while typing in a field.
- **Delete is immediate**, with "Deleted Hero S4 · Undo" to take it back. No more confirmation
  dialog in the editor.
- **The inspector's band** loses its row of buttons: a ⋯ beside the component's name holds the
  same actions, for when the preview is hidden or out of reach.
- In Compare, only the frame you are working in shows the rail and the ＋ buttons.

For code: `EditorOp` gains `keys` (inventory: `Mod+d`, `Delete Backspace`, `Alt+ArrowUp`,
`Alt+ArrowDown`). `_neo_alchemist_overlay_ops()` returns `outline_ops` (the add knobs only),
`outline_rail` and `inspector_menu` in place of `inspector_ops` / `inspector_verbs`; the manage
template's `dock_ops` / `dock_verbs` are now `dock_menu`. The delete route deletes at once when
asked with `immediate=1` and a valid request-header token (`token`), else shows the confirm form.
`Drupal.neoAlchemist.toast()` takes an optional `{label, run}` action.

## A calmer look for hovering and selecting on the canvas

- **Hover:** a solid hairline (dark, with a white edge) and the name in a white chip.
- **Selected:** a dark ring with a white inner edge and a soft glow in the theme's primary
  colour; the name is a black tab joined to the ring.
- **The rest of the page** sits under a light white veil instead of being blurred, so it stays
  readable.
- **Adding:** round ＋ buttons on the selection's top and bottom edges, which open to "Add
  component before" / "Add component after" when hovered. The ＋ between components when
  hovering is the same button, opening to "Add here". Move down is a dark round button beside it.

For code: outline strokes are box-shadows/outlines (no border; the overlay is `absolute` only);
the chip is `.neo-alchemist--chip`; outline ops render as `.neo-alchemist--knob` with
`-add`/`-move`; an add op's title keeps its label (`.neo-alchemist--knob-label`) and drops its
tooltip; the shade loses `backdrop-blur-sm`.

## The selection's outline stays on the component while the canvas zooms

Selecting a component opens the inspector, the canvas narrows and the preview shrinks to fit. The
outline used to stay where it was until the shrinking had finished, then slide after it. It now
shrinks with the component, and so does everything else drawn over the preview: hover outlines,
the shading, the ＋ lines and the click targets. The same goes for every zoom change and for a
component that changes size after an edit. Name chips, ops and line widths keep their size on
screen at any zoom.

For code: the canvas chrome lives on `.neo-alchemist--chrome` inside
`.neo-alchemist-manage--scale` (now `relative`), in the frames' unscaled pixels;
`calculateIframeRect()` / `calculateRect()` return layer coordinates. Chrome that keeps its screen
size reads `--inv` (components-parent.css); the label clamp is `--clamp-x` / `--clamp-y`. The op
clusters carry `neo-alchemist--overlay-actions-top/-bottom` and fade with `transition-opacity`.

## The editor's buttons say what they do when you hover them

Hovering a button in the band or the preview dock shows the same styled tooltip everywhere, and it
explains the button rather than repeating its name.

- **Add component:** "Add a component to the end of Body", following the selection.
- **Layers:** "See every component on the page and drag to reorder them".
- **A side panel's button:** the panel's description, if it has one.
- **Desktop, Tablet, Mobile:** "Preview at tablet width"; the one shown says "Previewing at
  tablet width". Compare works the same way.
- **The zoom value:** "Choose a zoom level".
- When the band is short of room and a button drops its label, the tooltip names it in bold
  first.
- The browser's own hover text (Layers' "Toggle the component tree", ⋯, Zoom, Compare) is gone.

For code: `#[AlchemistPanel]` takes an optional `description` (TranslatableMarkup). Band
buttons carry `data-alchemist-tip` and `data-alchemist-tip-name`
(`ComponentManageHelper::applyBandTip()`), and dock toggles `data-alchemist-tip-active`;
`tipFill()` in `component-parent.ts` sets the tooltip content as it opens.

## The inspector opens with a band that says who the component is and where it sits

The inspector's header is a band on the canvas's own background (`base-100`), and the inspector
casts a shadow over the canvas so the two stay apart. Its top row leads with a link to the
component's parent ("‹ Body", or "‹ Page", which clears the selection), then Expand and Close. Below: the component's name, larger, with its "?" help; where it sits ("2 of 3 in List
S5", "1 of 2 in Sidebar", "2 of 4 on Careers"); its summary chips; then Move up and down,
Duplicate and Delete. The form below starts at its tabs.

- Clone is called Duplicate, and so is its Undo step ("Undo Duplicate Hero S5"). The op, route
  and permissions are unchanged.
- A region, or a component the editor may not open, is named in the band too.
- The parent link is disabled for an inherited parent in a hybrid layout, as its crumb is.
- The standalone edit page's band shows the task and the name, with no parent link or position.

For code: the form header's name and chips get `neo-alchemist--form-identity(-name/-page)` and
are moved into the dock's `.neo-alchemist--dock-identity` / `.neo-alchemist--dock-chips` on
every attach of a freshly rendered header (`dockBandFill()`); the tabs' and chips' click handler
is delegated on the dock. The layout editor passes `drupalSettings.neoAlchemist.pageLabel`.

## A badge's dropdown keeps its light form inside the dark band

The band's dark field, label and outline-button styles reached into a badge's dropdown, which
opens inside the band: the SEO analysis showed a black keyphrase field, a white label on white,
and an unreadable "Edit search & social". They now stop at a dropdown and at the ⋯ menu.

## Device, zoom and Compare float in a dock on the canvas

How the canvas shows the page is no longer in the header. A dark dock at the bottom of the
canvas holds Desktop, Tablet and Mobile (the shown size named, the others icons with tooltips),
then zoom, then Compare. Zoom steps with − and + through 50%, 75%, 100% and Fit; its value opens
a menu of all four. Compare is a toggle, replacing View options, whose only setting it was. The
choices are remembered as before. The dock goes with the canvas on Expand and in the Manage
page's Form View, and the frames leave room for it below them.

- Every editor button that is not a `.btn` now says `cursor: pointer` itself, since Tailwind
  no longer gives buttons one: the band's icons and pills, the dock, the zoom presets, the
  field browser's rows and trigger, and the SDC preview's audit badge.

For code: `ComponentManageHelper::buildIframeOperations()` returns the dock, which every screen
passes as the template's new `preview` variable rather than `top_end`. The canvas and the dock
share `.neo-alchemist-manage--preview`, which Form / Split / Preview View now size. The band's
`.neo-alchemist-manage--top-end` box is always rendered, so a client can mount a badge there.

## The editor's header is one dark band

Every editor screen opens with one dark bar, the band, in three parts. Leading: Back, the
screen's title and, in the layout editor, where the draft stands ("Unsaved changes" or "All
changes saved", with the presence chip after it). Centre: + Add component, the one light pill,
then Layers and a pill for each side panel. Trailing: the panels' badges, the view controls,
Undo and Redo, Save and ⋯. The breadcrumb bar becomes the band's second row, the full width of
the editor, so it stays when the inspector is expanded.

- Revert moves into ⋯ as "Discard unsaved changes", above Reset; the confirmation is unchanged.
- A side panel's button is a pill of its own in the centre, no longer joined to its badge.
- When the band runs short of room it first lets the centre drift off-centre, then shows the
  pills as icons, then shortens + Add to "Add", then hides what badges mark
  `.neo-alchemist--compact-hide`. It re-checks when the save group changes, not only on resize.
- Choosing an item in ⋯ closes the menu behind its dialog.
- Toasts and badge dropdowns open below the breadcrumb row.

For code: the manage template takes `top_title` (the route's title unless a controller sets it),
`top_status` and `top_center`. `ComponentManageHelper::buildDraftStatus()` builds the status
line, re-rendered after every write into `.neo-alchemist-manage--top-status`; the panel
endpoint returns it as `status`. `buildDynamicOperations()` no longer holds the status, Revert or
presence. `buildBackLink()` is every screen's Back. Undo and Redo moved from `#top_start` to the
end of `#top_end`; `buildSidePanels()` puts every panel's button in `toggles` and the badge
container holds only its `content`.

## Clicking rich text in the canvas opens its field

Clicking a hero's summary, or any rich-text prop, on the canvas did nothing: the editor could not
tell which field it came from, and the field's editor never took focus. Now the click focuses
that field's text editor in the inspector, as clicking a title focuses its input.

- The prop map gives rich text a `block` hint, its text with tags and every space removed, and
  the preview matches it against an element's whole text. The `text` hint compared one text node
  at a time, and skipped values past 300 characters.
- Focusing a field skips controls that are not rendered, such as the textarea a rich-text editor
  hides behind itself.

## Clone and Delete are buttons in the inspector header

With the breadcrumb out of the inspector there is room for them, so the ⋯ menu that held Clone
and Delete is gone: they sit after Move up/down as labelled buttons, Delete in the alert outline.

For code: `_neo_alchemist_overlay_ops()` returns `inspector_verbs` (labelled `btn` links) in place
of `inspector_menu`, and the manage element's `#dock_menu` is now `#dock_verbs`.

## What a write says shows as a toast under the header

"Updated component Hero S5 successfully on Careers: Full." and the other messages Apply, Clone,
Move and Delete leave were rendered by whatever came next, which was the inspector's form, at its
top. The editor's AJAX response now sends them as toasts, which slide down under the header and
fade after a few seconds (errors stay longer).

For code: `ComponentAjaxHelperTrait::getComponentReponse()` drains the messenger into
`InstanceComponentManageToastCommand`s, as plain text.

## Apply closes the inspector

Apply in the inspector now closes it and deselects the component, as the edit is done. It used
to reload the same component's form. Undo, Redo and a move still leave the component open, and
Apply in the "Apply changes to…?" prompt still moves on to the component that was clicked.

## Apply in the "Apply changes to…?" prompt applies

With unapplied changes in the inspector, selecting another component asks "Apply changes to
{component}?". Its Apply pressed the form's hidden Refresh button, the first submit in the form
footer, instead of Apply, so nothing was applied and the prompt stayed. It now presses Apply,
then moves on to the component that was clicked.

## Smaller breadcrumb text

The breadcrumb bar's crumbs are 12px, the size of the Layers tree beside them, so more of a
nested trail fits before it scrolls.

## The fixed zoom buttons drop their icons

100%, 75% and 50% are text only; a percentage already says what it does, and the header is short
of room. Fit keeps its icon. The group has one tooltip, "Zoom", rather than one per button, and
is a labelled group for screen readers.

## View options joins the size group

The view options toggle (Compare and the other canvas settings) sat apart from Desktop, Tablet and
Mobile, though it is about the same thing. It is now the last button of their group.

## Header button groups keep their rounded ends while a tooltip shows

Hovering Mobile, Redo or the Search & social button squared off the end of its group. Each
tooltip was added inside the group, so the group's last button was no longer its last child.
Those buttons' tooltips now go on the page body (`data-neo-tooltip-detach`).

## Side panels are their own panels, with their own buttons

Search & social was a tab beside Layers, reached through the Layers button or the SEO/Read
scores. When the inspector folded Layers to its rail on a narrow window, the tab went with it,
and clicking a score opened the panel rather than the score's analysis, which then took a
second click.

Each side panel now has its own header button, named for it: at the head of its badge, joined
to it, when it has one ("Search & social", then the SEO and Read scores), else in the header's
leading group. The panel opens in the left dock in place of Layers, under its own title, and
stays open while components are selected and edited; only Layers folds to the rail. The Layers
button switches back. While the header is short of room, a panel button shows only its icon,
with its name in a tooltip. A badge's buttons open its dropdown again, never the panel.

For code: the left dock has no tabs (`leftPaneSet()`), and
`Drupal.neoAlchemist.editor.openPanel()` is gone, along with `dropdownCreate()`'s `opensPanel`.
A panel button is `.neo-alchemist--sidepanel-toggle[data-alchemist-sidepanel]` for every panel,
badge or not.

## The breadcrumb is a bar over the canvas again

The inspector's header held the breadcrumb beside Move up/down, ⋯, Expand and Close. At the
inspector's width a nested trail (⌂ » Insight Body » Body » Text) ran into the buttons, and a
locked ancestor's badge was drawn over its neighbours.

The breadcrumb is now a dark bar across the top of the canvas column, between Layers and the
inspector. It is always there in the layout editor, reading "⌂ Page" with nothing selected, so
selecting never shifts the canvas; the Page crumb's menu lists the top-level components. A long
name stops at 12rem (the full name is its tooltip), and a trail too long for the bar scrolls
sideways, kept at its end so the selected component stays in view. Expand hides it with the
canvas. The inspector's header is actions only: Move up/down and ⋯, then Expand and Close.

Also fixed: the selected component's title row slid under the inspector's header, because a form
loaded into the inspector arrived without the top padding its header band pulls itself up by.

## Undo and redo in the layout editor

Every change in the layout editor wrote straight to the shared draft, and the only way back was
Revert, which threw the whole draft away.

The header now has Undo and Redo after + Add. Each layout write is one step: an add, a delete,
a clone, a move (the inspector's ↑/↓ or a Layers drag) and an inspector Apply. A step's name is
in the button's tooltip ("Undo Delete Hero S5"), and the toast after it says what happened
("Undid Delete Hero S5"). The canvas then selects the component the step acted on and scrolls to
it, so a deleted component comes back selected. ⌘Z / ⇧⌘Z (Ctrl+Z / Ctrl+Shift+Z / Ctrl+Y) work
outside text fields; inside one they stay the field's own undo. With unapplied changes in the
inspector, Undo asks Apply or Discard first.

History is per user, and up to 50 steps each way are kept on the server, so it survives a
reload. Save, Revert and Reset clear it. If someone else wrote the draft since your last step,
Undo and Redo are refused ("Jane edited this layout since your last change") and your history
is cleared, so their work is never undone for them. Undoing back to the saved layout deletes the
draft, so "Unsaved changes" goes away; Redo brings the draft back. Search & social edits are not
steps, and undo never changes them. A draft that holds a panel edit stays a draft.

For code: `EditorHistory` (`neo_alchemist.editor_history`) records each draft write from
`ComponentTreeItem::saveComponents()`. Name the next write with
`ComponentTreeItem::describeStep($label, $uuid)`; an unnamed write is "Edit layout". The new
`history` op (`/{neo_field}/history/{undo|redo}`) is entity scope only.
`ComponentTreeItem::savedValue()` reads the saved layout from storage.
`AlchemistPanelInterface` gains `isEdited($item, $data)`, which `AlchemistPanelBase` answers
TRUE for any data. A panel overrides it so values it only computed (a score) don't keep a draft
alive. A panel that implements the interface without extending the base must add it.
`InstanceComponentManageFocusCommand` takes `$reveal` to scroll the canvas to the component.

## Layers docks on the left and reorders by drag; the footer bar is gone

Layers used to float over the canvas from a footer bar that also held Add, the Reorder page
and the side panel toggles. Reordering had three routes: a Reorder page modal that listed
components by UUID, a Sort op, and Move up/down.

The editor now has one bar: Back · Layers · + Add lead it, the view controls and the save
group trail it. Layers is a 260px dock on the left of the canvas, and the canvas fits its
frames to what the docks leave. Below 1400px, opening the right dock folds Layers to an icon
rail, and it unfolds when the dock closes. Drag a Layers row before or after another, or onto a
region (it lands at the region's end) to move it, into or out of regions. Alt+↑ / Alt+↓ on a
focused row moves it among its siblings. Each move is one write to the draft. Move up/down stay
in the inspector header.

The Reorder page and the Sort op are removed, with their route, controller, form, library and
script (`InstanceComponentSortController`, `InstanceComponentSortForm`, `component-sort.ts`,
the `sort` route in every scope and the `alchemist_sort` form handler). The `sort` access
operation remains and still gates moving. Side panels (Search & social) are now tabs in the
left dock beside Layers: what belongs to the whole page is on the left, the selection on the
right, so a panel never needs a component selected and never closes the inspector. A panel's
tab widens the dock to the panel's width, and ✕ closes the dock. A click on a panel's top bar
badge (the SEO and Read scores) opens its tab; a panel's own code can still open the badge's
dropdown. A panel with no badge gets a toggle in the header instead. The Desktop / Tablet /
Mobile toggles are icons, with their names in tooltips.

For code: the move route takes a `to` step (`?parent=…&target=owner--shape&before|after=uuid`)
backed by the new `ComponentTreeItem::relocateComponent()` /
`ComponentTreeStructure::relocateComponent()`. `neo_alchemist_manage` no longer has
`bottom_start` / `bottom_end`. `Drupal.neoAlchemist.editor.openPanel(id)` opens a panel's tab.

## Components are edited in a docked inspector, not a modal

Editing a component used to open a full-screen modal with a second canvas of its own (zoom,
size and view options again), its form floating over a third of that preview and Save/Cancel
far from the fields. Over the canvas sat a breadcrumb bar and a bar of ops for the selection.

Selecting a component now opens it in the inspector, a dock on the right of the layout editor.
There is no Edit step, and no breadcrumb or ops bar. The inspector's header holds the
breadcrumb (with its child menu), Move up/down and a ⋯ menu (Sort, Clone, Delete); Expand gives
it the whole width. The form previews into the main canvas as you type, and clicking an element
of the selected component focuses its field there, as it did in the modal. Nothing is written
to the shared draft until **Apply**. **Cancel** throws the changes away, or closes the inspector
when there are none. With changes not yet applied, selecting something else, moving, cloning or
deleting the component asks first ("Apply changes to …?" Apply · Discard) inside the dock, and
leaving the page asks too. Escape, the close button or a click on empty canvas closes the
inspector. Enter on a Layers row moves focus into its first field. The standalone edit page uses
the same dock.

Zoom has a new **Fit** choice, the default for anyone who has not picked another: the frames
keep their true widths and scale to the space the docks leave, re-fitting as the inspector opens
and closes and the window resizes. 100 / 75 / 50 stay as fixed choices.

Adding a component still opens the library and then its form in a modal; once saved, the new
component opens in the inspector.

For code: `InstanceComponentEditController` returns the form alone for `?dock=1` (form state
`neo_alchemist_dock`). The layout preview takes `inspect` (render that instance with
`setInspected(TRUE)`, a new flag that keeps it a layout render but stamps it as an editor
preview, and ship its prop map) and `live` (overlay the user's scratch buffer).
`InstanceComponentManageIframeCommand` takes query arguments. `_neo_alchemist_overlay_ops()`
now returns `outline_ops`, `inspector_ops` and `inspector_menu`; the overlay template no longer
renders the two bars, and `neo_alchemist_manage` has `dock`, `dock_ops`, `dock_menu` and
`dock_close` variables. `Drupal.neoAlchemist.editor.focus()` opens the inspector rather than a
modal.

## In Single mode the preview starts right under the header

With one frame on screen the canvas still showed the frame's header card (icon, "Desktop",
dimensions) under a 64px empty band, repeating what the size toggle already said. Single mode
now hides the card and keeps a 16px gutter: enough for the first component's name chip and +
seam. The layout editor keeps 44px more, the height of the breadcrumb bar that covers the top
of the canvas while something is selected. Compare is unchanged, so its three frames stay
labelled.

## Save and Revert keep you in the editor, and the header says when there are unsaved changes

Save and Revert used to send the editor to the entity's page, and the header showed Back, Reset,
Revert and Save as four loud buttons on the leading side. Nothing said "unsaved changes" except
that the buttons had appeared.

The header now leads with Back and trails with the save group, after the view controls: an
"Unsaved changes" status, a quiet (outline) Revert, and Save as the one filled button. Reset and
Purge moved into a ⋯ menu at the trailing edge (Escape or a click elsewhere closes it). With no
draft only ⋯ shows.

Saving or reverting from the editor now closes the dialog, refreshes the previews and the
header, and shows a short toast ("Saved", "Saved as Draft" when the save goes to a moderation
state that does not publish, "Reverted to the last save"). A draft conflict is still reported
inside the dialog. Opened as a page rather than a dialog, both forms still redirect as before.

For code: the save group renders into a new `top_save` variable of `neo_alchemist_manage`,
`.neo-alchemist-manage--top-save`. That is now what an editor write and the panel endpoint's
`operations` re-render. `buildDynamicOperations()` returns only the save group, and Back comes
from the new `buildNavigationOperations()`. `Drupal.neoAlchemist.toast(text, type)` and the
`InstanceComponentManageToastCommand` AJAX command show a toast under the header.

## Each colour in the canvas means one thing, and labels are sentence case

The brand colour meant six things on the canvas: primary actions, destructive ones (Delete
looked exactly like Edit), deselecting, the active toggles, the selection outline and the
selected tile. Delete, and the Delete, Reset and Purge confirm buttons, now use the scheme's
alert colour. The breadcrumb bar's × (deselect) is a quiet icon in the bar's text colour.

Outlines no longer use the brand colour, which could vanish on a brand-coloured section. The
selection is a light ring inside a dark one, which reads on light, dark, brand-coloured and
photo sections. Hover is a dark dashed line with a light edge, visible on light sections where
the old pale dashed border was not. Ancestors and child regions of the selection keep a fainter
version of the hover line.

Editor labels are sentence case: the Layers and side panel headers, the "Edit component"
toolbar title, the style chips ("Color scheme"), the Default / Hide / Show chips, the op labels
("Add component before", "Move component up") and an array's add button ("Add card").
`EditorOpInventory` labels changed accordingly, so translations of the old strings need
re-translating.

## The canvas meets contrast, text-size and keyboard requirements

Several parts of the canvas and the component form failed WCAG contrast or sat below a
readable size: inactive form tabs (3.46:1), the pressed Show chip (3.88:1), the "on {page}"
subtitle (4.03:1), the "(Hidden)" state (9.6px), and the Default / Hide / Show and style
chips (10–11px). Every one is now at least 4.5:1 and 12px; field labels are 13px. The pressed
chip and the seams' "Add here" use the primary 600 shade with its contrast-picked text colour.

The zoom and size controls were links to the page itself: a middle-click opened the live page,
and a screen reader could not tell which one was on. They are now buttons with `aria-pressed`.
The bottom bar's Move up / Move down buttons had no accessible name and now keep their label for
screen readers.

Layers is now the keyboard route into the canvas, as a roving tree: Tab lands on one row (the
selected one, else the first), the arrow keys move between rows and the canvas selection follows,
and focus stays in the tree when an edit rebuilds it. Enter opens the selected component's edit
form, as before. Enter on a region row's + button now adds a component instead of opening the
edit form, and Space on a focused button presses it instead of starting a canvas pan.

After Move up / Move down, the canvas scrolls to keep the moved component on screen, and it stays
selected. An op's tooltip no longer stays on screen after the selection moves on or after the
dialog it opened closes.

## The editor's buttons look the same on the page and in the edit modal

The editor's coloured buttons (the active zoom and size, the canvas ops, Add to page) were the
raw brand colour when the editor was a page, and a different shade inside the component edit
modal. neo_modal puts every modal's content in the reset colour scheme, whose button fills
neo_color picks for contrast. The page editor sat in no scheme and fell back to the raw brand
colour. The editor now carries the reset scheme itself, so both use the contrast-picked colours.
Only primary-filled buttons change; every other colour in the editor stays the same. A matching
fix in neo_theme gives an outline button that switches to a filled style a border in its fill
colour, where it used to keep a dark outline inside a scheme.

## Previews tell components when an edit was applied in place

When an edit is applied to a preview in place, every attribute and text the server renders goes
back to what the server sent. A slider that marks its current slide with a class the template
also renders, or writes "3 / 5" into a counter, therefore jumped back to its first slide. The
preview now fires `neo-alchemist:refresh` on its root (`.neo-alchemist-preview`) after each
in-place update, so a component can re-apply the state it keeps. It fires in the same task as
the update, so nothing flickers. The neo-component skill documents this as rule 3 of
"Component JS inside the editor canvas". Components that do not listen behave as before. Sites
pick up the skill change with their next skill install (`drush neo:build:install`).

## The layout editor updates its previews in place

An edit in the layout editor used to reload every preview, one after another, 400ms apart, and
rebuild the outlines from the new documents. The previews are now rendered once and updated in
place, the way the component editor already did it. The editor then asks each preview for its
structure and positions again, and redraws the outlines from that, so adding, moving and
removing components keeps the outlines, insertion points, layer tree and selection right. In
our tests with all three sizes shown, each edit cost one server render instead of three, no
preview reloaded, and the outlines came back in about 0.2–0.4 s instead of about 1 s. Client-side
state that lives outside the server's markup survives an edit: a slider moved with an inline
transform stays where it was. A preview still reloads, as before, when an edit needs a script
or stylesheet it has not loaded.

## Tablet and mobile previews update in place instead of reloading

When the component editor showed more than one size, every edit reloaded the tablet and mobile
previews instead of updating them in place. The shared render was taken from the desktop
preview, which alone loads the screenshot tool, so the other previews read it as needing an
asset they did not have and reloaded. The render is now taken from a non-desktop preview when
one is refreshed. A preview reloads only when the render needs an asset it lacks; an asset it
has but no longer needs no longer forces a reload. All three sizes now keep their place,
slider position included, across an edit.

## Layout editor edits stop rendering a preview they throw away

After an edit, the layout editor rendered the preview once in the editor page and handed the
markup to each frame. Each frame patched it into its document, then reloaded anyway, because
the outlines are rebuilt from what a fresh document reports. Layout frames are now told to
reload without that render or patch, which saves one server render and one patch per frame on
every edit. The component edit form, including the one in the modal over the layout, still
renders once and updates its previews in place.

## Edits refresh only the preview sizes on screen

With one size shown, an edit used to re-render every loaded preview, the hidden ones
included. It now refreshes only the frames the canvas is using: the size on screen, plus
desktop, which feeds the layer tree and the thumbnail. Each other loaded frame is marked as
out of date. Showing it again refreshes it behind the loading indicator, and showing a size
that is up to date is instant. In Compare every frame is on screen, so every frame is refreshed
as before. The layout editor ignores position reports from an out-of-date frame and does not
wait on one, so it cannot move the live outlines. Applies to both editors.

## The canvas shows one size at a time; Compare brings back all three

The canvas used to load the desktop, tablet and mobile previews together and show them side by
side. It now opens on **Desktop** alone, and only the desktop preview loads. The Tablet and
Mobile buttons switch the canvas to that size. The first time each is shown, its preview loads
in place behind a loading indicator. Desktop stays loaded, since it feeds the layer tree,
the screenshot and the thumbnail. A new **View options** button beside the size buttons holds
a **Compare** checkbox ("Show all sizes side by side"), which restores the three-up view. In
Compare the size buttons scroll to their frame, as before. Each browser remembers Compare. The
size shown is not remembered: the editor always opens on Desktop. Zoom and pan work in both
modes, and in Single a zoom change re-centres the frame. Capturing a thumbnail from Tablet or
Mobile switches to Desktop first. This applies to the layout editor and the single-component
editor alike. Each canvas keeps its own view, so the component edit form opened over the
layout editor still opens on Desktop. Hidden frames stay laid out at their own width, so breakpoint scripts inside
them do not rebuild while they are out of sight.

## Canvas outlines no longer wait for every preview frame

The layout canvas drew its outlines, hit targets and seams only once all three previews
(desktop, tablet, mobile) had loaded, so one frame that never started left the editor with
nothing to click. It now waits only for the frames that have started, and a frame that
finishes later joins the canvas for its own size without redrawing the others. With all
three frames the canvas behaves as before, except that desktop's outlines can appear before
tablet's and mobile's do. Both editors share one record of each frame's state and of which
frames the canvas is using, exposed as `Drupal.neoAlchemist.frames`. For now the canvas
still uses all three frames. Nothing to configure.

## The neo-component skill documents listings in a component's `seo` declaration

The skill's `seo` reference now covers `{{ loop.position }}`, which neo_seo added to `@each` for a
row's place in a list, lists `loop` among the reserved names, and gives an `ItemList` example. It
also says when not to declare one: on a *Collection page*, neo_seo builds the ItemList from a
view the **Views** value provider lists. Sites pick it up with their next skill install
(`drush neo:build:install`).

## A media prop's image can be edited without leaving the component form

The media library widget's Edit button, added by `neo`'s `neo_media_library_edit` submodule
until core ships it (core issue #2985168), opens the selected media item's edit form in a
modal. Core wires that form's Save only for its own field widget opener, so on an Alchemist
media prop, which uses `neo_alchemist.media_library.opener`, Save would have navigated inside
the modal. Alchemist now wires it for its own opener: Save submits over AJAX, refreshes the
prop's preview and closes only the edit modal, leaving the component form open. Delete is
hidden there. Nothing to configure, and nothing changes when core ships the button.

## Managing a slot needs update access on its component

The slot settings form at `/admin/config/neo/alchemist/{component}/slot/{slot}` checked only
that the component declares the slot, so anyone who reached the URL, signed in or not, could
open it and save the component's slot configuration. The slot route now asks the component's
own `update` access, the rule its props already follow, which by default means
`administer neo_alchemist`. Sites should update: until they do, the form is open to every
visitor.

## The H1 report takes seconds, not minutes

`drush neo:alchemist:h1-report` rendered every page whole, header and mega menu
included, one after another, and printed nothing until the end: minutes on a site of a
few hundred pages, an hour on one of thousands. It now renders each page's entity in
its full view mode under a request for its page — the layout, without the page around
it — and checks every page whose layout the page owns (custom or hybrid) but only the
most recently changed few of each locked layout, which share the layout and differ only
in their data. `--all` checks every page (seven times faster than before), `--sample=N`
sizes the samples, and the summary says what was sampled. A progress bar and each
problem page print to stderr as the run goes, so `--format=csv` output is clean. An
`<h1>` printed by a block or the theme, outside the layout, is no longer seen.

## Other modules can lint and audit components

`drush neo:alchemist:validate` now also runs every service tagged
`neo_alchemist.component_linter` (`Lint\ComponentLinterInterface`), so a module that reads a
key of its own from `.component.yml` reports its problems where component authors already
look. Audit checks now receive a `ComponentAuditContext` beside the markup — the component,
which render it is, and a place to add a report — and the preview page folds the reports
under its issues. A check that throws is reported as an issue instead of ending the audit.
neo_seo uses both for a component's `seo` declaration.

## Audit a component's markup while it is being built

**A component's SEO and accessibility faults surfaced only once it was placed on a
page.** A list whose items were h3s under the page's H1 was caught by the page's SEO
analysis, long after the component was written. `drush neo:alchemist:audit <id>`
(or `--all`) now renders a component and checks the markup: headings that skip a
level or start below h2, an h1 of its own, images without alt text, and headings,
links and buttons with no accessible name. It renders twice — from the component's
examples, and again without its optional headings, since a list's h3s only skip a
level once the component's own heading is left empty — and exits non-zero when it
finds anything, so an agent building a component can run it as a gate. The
neo-component skill tells agents to.

The component preview page runs the same audit: an "N issues" badge in its top bar
lists them, each with the render it came from, and **Show** outlines the element.
It re-runs whenever the preview reloads.

Checks are services tagged `neo_alchemist.component_audit_check`; another module can
add its own.

The badge's list opens in the editor panels' own dropdown, below the top bar and
centred under the badge like every panel badge's. Any top bar badge that is not a
panel's can have the same: `Drupal.neoAlchemist.panels.dropdown(badge, id, label)`
(depend on `neo_alchemist/panels`) rather than a dropdown of its own.

## A badge's dropdown can widen, and sits centred under its badge

**An editor panel's badge dropdown was one width and hung from the badge's edge.**
`dropdown.setSize('md' | 'lg' | 'xl')` now sets it to 384, 520 or 760px (`md` by
default), at once when it is open. It is centred under its badge and kept within the
window and clear of Layers or a side panel floating there: it slides sideways first,
and narrows only when the room is narrower than its size; it is placed again when the
window resizes. Opening it focuses its first visible field, or else the dropdown
itself — no longer its first button, which could be a row's action or a help badge
whose tooltip would pop up. Existing badges need no change.

## `[neo:image]` finds a layout's first image wherever it is

**A page whose first image sat in an array or a nested component shared the
favicon.** The layout's image fallback walked only the root components, and an array
prop only as its template, which holds no value, so a hero whose image is in its
slides was found and then resolved to nothing. It now walks the whole tree in reading
order — a component's props before its children's, each item of an array, published
components only — and takes the first image that resolves to a file. An entity's own
image field still comes first.

## A page's one H1 is its layout's first heading

**An Alchemist page printed two H1s.** The page title is kept on Alchemist pages
for screen readers, as a visually hidden H1, and components such as heroes typed
their own `<h1>`, so a page led by one had two. The `heading` prop now hands Twig
`heading.tag`: `h1` for the page's H1 and `h2` for every other heading. The H1 is
the first heading of the page's layout, in reading order, that has text and whose
template prints `heading.tag`; when there is one, the page title block is not
printed, and when there is none, the hidden title stays the H1 as before.

To adopt it, print `<{{ heading.tag }}>…</{{ heading.tag }}>` instead of a literal
`<h1>` or `<h2>` — the default heading twig does, and `neo:alchemist:validate`
reports a literal `<h1>` (`literal_h1`). A component that keeps typing its own tag
is never the H1, so nothing changes on a site until its components print the tag.
On a heading prop, `h1: false` keeps a heading from ever being the page's H1 (a call
to action), and `tag: h3` (h2–h6) sets the tag it prints otherwise. Only the trees
the full view mode renders take part — never a header, a mega menu panel or an
entity embedded in another view mode.

`drush neo:alchemist:h1-report` lists every Alchemist page's H1s and the
component each sits in — run it before and after migrating, and `--problems` for
pages without exactly one. The neo-component-audit skill has the migration as a
step of its own.

The legacy `h1_default` heading setting now carries over to `size_default` when a
component is updated; it used to be dropped.

## Token templates no longer double-escape their values

**A token value with `&`, `<` or a quote rendered as a literal entity.** The
`link_title`, `link_uri` and `token` value plugins resolved their templates with
`Token::replace()`, which HTML-escapes each token's value — but the result is a
plain-text prop that Twig escapes again on output, so a term named "Electric &
Vehicles" behind `View [term:name] Projects` showed on the page as "View
Electric &amp;amp; Vehicles Projects". `ComponentValueTokenTrait` now resolves with
`Token::replacePlain()`, leaving escaping to the renderer. No config change.

## Previews make room for a component that rises over what precedes it

**A preview frame pads itself for content that reaches above it.** A component
that pulls itself up over the section before it on a page — a negative top
margin, a relative offset, a transform, at any depth — had nothing above it in
a preview: the raised part sat above the frame's top edge, clipped, and the
frame's height (the wrapper's `scrollHeight`) never counted it. The frame now
measures how far visible content reaches above the preview wrapper and adds that
much top padding before it reports its height. Every preview gets it — the
component library, the instance editor, the page canvas, thumbnails — with no
per-component setup; content that does not rise (or rises by under 2px, which is
text leaving its line box) is untouched, and on the page canvas a raised
component overlaps the one before it as on the site.

## Pages without a description are described by their first rich text

`[neo:description]` fell back to the site slogan on every page that had no
description of its own, so every such page shared one description — or had none,
on a site without a slogan. **It now falls back to the page's own first words**:
the text of the first rich-text prop in its component tree, cut at 160 characters
on a word boundary. Metatag defaults that use the token (description,
og:description, twitter:description, schema descriptions) pick it up with no
config change.

**This changes the description of existing pages that relied on the slogan.** A
description another module provides is still used first, and the slogan remains
the fallback for pages whose tree holds no rich text. The front page is not
affected: neo describes it by the slogan before any module is asked. To keep the
slogan everywhere, turn off *Describe pages by their first rich text* in the
Alchemist settings (`description_from_content`); update 11010 writes the setting
into config so the change shows in a config diff.

**Only what a page shows and stores counts.** The walk goes through published
components in reading order (a component's props, then its slots), and reads
only a top-level rich-text prop that the instance stores a value for. An unset
prop reports the component's example text, and an array entry lacking the field
reports it too, so both are passed over — a page is never described as
"Duis in neque a velit…". Block boundaries become spaces, so `<h2>Title</h2><p>Text</p>`
reads "Title Text".

## An entity query can match what the current page is tagged with

`entity_query`'s existing `filter_entity` says one thing only: *the queried entity
references the host entity*. Its right-hand side is always `$entity->id()`. The
thing a related-content listing actually wants — *the queried entity is tagged
with some of the same terms as this page* — was not expressible at all, and
neither was leaving the current entity out of its own results.

Two settings close that. **Filter by shared references** pairs a reference field
on the current entity with the field on the queried entity that must overlap it,
combining several such pairs with OR or AND; **Exclude the current entity** does
what it says. Both sides of a pair are named, because the queried entity type is
configured independently and is routinely not the host's own type.

**The filter resolves to an id set rather than joining the reference field, and
that is not a style choice.** A condition on a multi-value reference field joins
the field table, so an entity sharing *N* targets with the host produces *N*
rows — and `Query::finish()` applies `range()` before `Query::result()`'s
`fetchAllKeyed()` collapses them. There is no `distinct()`. Written as a join, a
three-item listing whose first hit shares three targets renders **one** card:
the strongest matches are exactly the ones that break it. `filter_entity` mostly
escapes this because its right-hand side is a single id matching one delta.

**An empty host field contributes nothing rather than matching nothing** — not
even under AND. An article that has not been tagged yet falls back to the plain
sorted listing instead of rendering an empty section. The distinction is carried
in the return type: NULL means no configured pair could contribute and no
condition is added at all, while an empty id set means everything was checked and
nothing matched, which really must return nothing.

Ranking rides along for free. Resolving one query per host target yields, per
candidate, how many pairs it matched and how many targets it shares — with no
entity loads — so **Best match first** orders by breadth, then depth, then the
configured sort, which survives as the tie-break because PHP's sort is stable.
Query count scales with the host's own tagging, not with the corpus; past twenty
targets it collapses to one query per pair and ranks on breadth alone. Only the
top-scoring ids reach the main query, so the `IN` list stays bounded — a
six-figure corpus should narrow the query through a
`ComponentValueEntityQueryEvent` subscriber instead.

Existing configurations are untouched: the new keys default to empty and FALSE,
and `setConfiguration()` merges defaults under stored config, so no update hook
is needed.

## A pager slot renders its own query's pager, or nothing

`EntityQueryPagerSlot` emitted a bare `['#type' => 'pager']`, which renders pager
element **0** — whoever created it. **The observed symptom is a *wrong* pager, not
a missing one**, so this is worth taking on any site that pages a listing.

Two things were only ever accidentally true.

**The element was assumed to be 0.** `QueryBase::pager($limit, $element = NULL)`
assigns `getMaxPagerElementId() + 1`, so a listing is on element 0 only when
nothing else on the page paginated first. Put a view above it and the query moves
to element 1 while the slot keeps rendering element 0 — a pager whose links do
nothing to the list beneath it.

**A slot was assumed to still have a query behind it.** `isApplicable()` narrows
the *add* picker; nothing re-checks it against saved config. So when a prop's
value provider is swapped for one that does not page, the slot survives the swap
and keeps rendering. Found in the wild on a listing whose `items` had moved from
`entity_query` to `event`: the page showed a two-page pager that paged nothing,
and only on a cold cache — once the foreign pager's own render was cached, the
slot fell to its other failure mode and emitted an empty `<nav>` wrapper. That
wrapper is not nothing: a non-empty return counts as a filled slot, so it also
suppressed the component's own `{% block %}` fallback.

A paging provider now publishes an `entity_query_pager` prop-shape context
carrying the `int` element it claimed, and the slot renders that element or
returns `[]`. `EntityQueryValue` publishes it when `paging` is on; an `event`
subscriber that ran its own paged query publishes it by calling
`ComponentValueEvent::setPagerElement($element)`. The `entity_query` context is
untouched — still a bare `QueryInterface`, still registered exactly when it was —
so anything already reading it is unaffected.

The slot gains an optional `context` select for components with more than one
paging prop. It is deliberately **not** required: existing config carries no
`context` at all and is read as "the component's single query", so slots that
work today keep working. A `context` that no longer resolves renders nothing
rather than falling back to another prop's pager.

Also fixed, and independent of whether a pager is rendered anywhere: a paging
`entity_query` now declares `url.query_args.pagers:<element>` on its own
cacheability. The rows vary by page, so without it a render-cached listing serves
page 1's rows on page 2.

**One visible change to check.** A listing that was rendering a *foreign* pager
starts rendering its own, and its links change accordingly (`?page=1` becomes
`?page=0,1` when it is not on element 0). A component whose slot has no paging
prop behind it stops rendering a pager entirely — if its `{% block %}` for that
slot has non-empty default markup, that markup reappears. Both are the corrected
behaviour, but they are visible.

## A link's computed children are no longer a producer's to hide

Amends [Link children now honour the hide, default and lock
flags](#link-children-now-honour-the-hide-default-and-lock-flags), which was
right about the flags and wrong about who they apply to. **This is a fix for a
white screen, so it is worth taking before the next page load.**

That change made `StructuredObjectShapeBase` read a producer's hide flag, which
`ChildrenShapeBase` had always read. Its own note anticipated the consequence —
a link whose `access` was left unmapped is flagged hidden, and templates guard
on `access`, so the link disappears — and audited the site it landed from,
where no `link`-ref prop carried a mapping. On a site where one does, the
outcome was worse than a missing link:

```
[front:product_variation_full_end/pw_link.icon]   Array value found, but a string is required.
[front:product_variation_full_end/pw_link.access] Array value found, but a boolean is required.
```

A hidden child resolves through `ComponentShapePluginBase::getValue()`, which
returns a bare `[]` before `::buildRenderValue()` runs — so neither
`StringShape` nor `BooleanShape` gets to coerce it — and `::buildValue()` wrote
that `[]` into a slot the prop-def types as `string` or `boolean`. SDC's
`ComponentValidator` rejects both and replaces the page with a stack trace.

Two things change.

**`access` and `options` are computed, and are no longer offered for mapping.**
Both are derived from the URL rather than authored — there is no field to point
`access` at, and the only mapping the form could offer is `_raw:boolean_true`,
which hardcodes an answer the access system is there to give. Leaving them
unmapped was the only honest thing a site builder could do, and it hid them for
saying so. `LinkShape::getComputedChildShapeNames()` withholds them from
`::getChildShapeNames()`, so no producer sees them and none can flag them; they
still resolve exactly as before. `uri`, `title`, `icon` and `target` are
authorable and keep honouring the flag, so the behaviour that entry describes is
intact — an unmapped `title` still renders nothing rather than the component
author's `EXAMPLE LINK TITLE`.

**And a hidden child can no longer white-screen a page.**
`StructuredObjectShapeBase::buildValue()` now drops an empty child's key instead
of writing the empty over a typed slot, which is what `ObjectShape::buildValue()`
has always done — the two bases disagreeing here is the same class of divergence
that entry set out to close. Emptiness is asked of the shape, never of
`empty()`, so `0`, `'0'` and `FALSE` still survive. `UrlShapeTrait::preRenderValue()`
carries a matching guard for `icon` and `access`, alongside the ones `title` and
`target` already had, so a value provider handing back the wrong type degrades
instead of taking the page down.

**What you may see change.** A link prop with a producer that mapped only `uri`
renders again. Its `access` reads TRUE unless something computed otherwise —
which for a link the matcher resolved means the real check, since
`UrlShapeTrait::getFieldItemValue()` re-derives access from the flattened uri.
An unmapped `icon` now resolves absent rather than `[]`; templates print
nothing either way.

`LinkComputedChildRenderTest` is the coverage that was missing.
`ChildOptionPolicyCrossBaseTest` asserts on `getPropValues()` and never renders,
and `[]` reads as empty — every assertion in it passed while the page was down.
The new class renders the component, so prop validation actually runs.

## A row's delta reaches every shape beneath it

Shape ids joined the flat name path and appended only the shape's *own* delta. A shape two
levels under an iterable holds none — an object builds its children without one — so the title
inside every row of a list was the same `items~heading~title`. Everything keyed by id collapsed
with it: `getAllShapes()` merges with `+=` and kept row 0 alone, `prepForm()` gave every row one
`previous_value` slot, and the editor stamped one `data-neo-prop` across every row's field, so
hovering the third card in the preview focused the first card's input.

Ids are now composed from the parent's, which leaves each ancestor's delta at its own depth —
`items~heading~1~title`. That is the key `NestedOptionMap::childKey()` has always written, so the
read side finally agrees with the write side; it is also what keeps a shape's id a prefix of its
descendants', which the preview's coarse-to-fine highlight depends on.

`getNestedTitle()` walks the ancestors the same way, so a sub-prop of a row is labelled
"Items 3 …: Title: Title" rather than being one of five identical "Items: Title: Title".

**The delta-free id — `id(TRUE)` — is byte-identical to before.** That is what addresses the
config side: the `expression` string, `settings.props.*.plugins` and `.expanded`, the prop form's
tabs, `FieldSelect`'s `#shape`. No component config moves. Three lookups that compared the
*full* id against those delta-free keys now compare the delta-free one, which they always meant:
`isExpanded()`, `allowConfigurablePlugins()`, and the stored plugin list in
`getValueCollection()` — the last of which, as a consequence, also lets a shape rendering one of
an iterable's rows find the value plugins configured for it, which it silently missed before.

### Options saved under the old key still apply

Per-shape empty/default/access options live in content (the component tree field's `props`
column) and in config (field defaults, the `default` value provider), keyed by shape id. Anything
saved for a sub-prop inside a row landed on the delta-free key. `initOptions()` reads that key as
a fallback whenever a delta is in play, so every row resolves to the value it had when they
shared one — no update hook, and nothing to migrate. The next save writes per-row keys and leaves
the old one behind as an orphan; that is expected rather than a bug.

Row reordering now carries a row's descendants with it. `ArrayShape::massageFinalValues()`
remapped option keys for direct children only, so a heading's per-sub-prop options would have
stayed pinned to the position a dragged row left behind.

## Preview hover targets follow content, not style

Hovering the preview highlights the form field behind what you are pointing at. Style props
used to take part in that, and on any component that merges its reveal onto a content
wrapper — the documented `apply: false` animation pattern — the result was that one wrapper
swallowed the whole component: every hover landed on an animation field rather than the
heading, image or link under the cursor. Worse, it landed on the *wrong* animation field.
`Attribute::merge()` deep-merges `toArray()` and the annotation is a scalar, so a chained
`animate.merge(animate_speed).merge(animate_delay).merge(animate_stagger)` kept only the last
id, leaving the other three unreachable from the preview in either direction.

**Style shapes are no longer annotated.** A style attribute decorates an element rather than
owning it, and Twig prints it wherever the classes are needed, so it is not a reliable
statement about what that element *is*. Preview DOM now maps to fields through
`PreviewPropMapBuilder`'s content hints — an element's text, an image's source, a link's href
— which point at the prop an editor actually means. Hovering a card selects its Image, Title
or Link; hovering section padding or a grid gutter selects nothing, and the animation fields
stay where they belong, in the form.

This applies to every `ComponentShapeStylePluginInterface` implementation — `StyleShape`
(the `animate*`, `spacing`, `gap`, `button_style` and heading `size` props among them),
`SchemeShape` and `ImageSize`. The annotation seam itself is unchanged for any other
`Attribute`-carrying shape.

### A prop claims one element

Those hints are positional — four cards whose links are all `/` are told apart only by pairing
the map's order against the document's — so a prop taking a second element is not highlighting
itself twice, it is consuming the element the next prop was going to match, and every claim
after it shifts by one. A button whose own title text had already claimed it went on to claim
the first card's anchor through its href: clicking the button outlined the card too, and each
card's link pointed at the row before it. Whether it happened at all depended on whether the
button's prop sorted before the cards' in the component's schema.

A prop now claims at most one element, across all three hint kinds. Where a prop is genuinely
rendered twice only the first is highlighted, which is the same as before — the second was
never reached.

### The SDC preview workspace gets a prop map

`/admin/config/neo/alchemist/preview/{component}` never attached one, so it had no content
hints and no hover labels at all — only the server-annotated elements were targets, which is
why a wrapper annotation dominated it so completely. `SdcPreviewController` now attaches the
same `drupalSettings.neoAlchemist.propMap` the field-editor preview has always had.

That workspace can also render neighbor components above and below the previewed one, and the
iframe's index was document-wide: it scoped hints to the *first* `[data-neo-component]` it
found, which is the neighbor above, and marked annotated elements without scoping at all. It
now scopes both to the uuid the prop map names, so neighbors are inert and cannot claim a
hint from the component the form is editing.

Editor state — the collaborative layout draft, the per-user live form buffer, and the SDC
preview workspace's prop overrides — used to be reachable directly through public methods on
the component tree field item and the `neo_component` config entity. A caller could construct
a draft key, read or write draft state, and — because invalidating the draft's cache tag was
a *separate* call the writer had to remember — ship a permanently stale preview by forgetting
one line: Dynamic Page Cache keeps serving the pre-edit render without re-running the
controller, with nothing in the logs.

That storage now lives behind stores in `src/EditorState/` — an `EditorStateStoreInterface`
with per-user, durable, disposable and in-memory adapters — and the public methods that
exposed it are gone. Each store owns its own key derivation and folds cache-tag invalidation
into the write, so the sharing semantics of a piece of editor state are now a property of the
store you reach for rather than of the arguments you pass, and no path can ship a stale
preview by omitting a line. The collaborative draft also became **visibly** shared: it carries
a version and a last editor, a stale write is refused rather than silently winning, and
publish names the other contributors. The [Draft model](ARCHITECTURE.md) section of
`ARCHITECTURE.md` describes the whole arrangement.

Most of this is internal, but three surfaces are published interfaces that external callers
could bind to, so they lead. **Anything outside this repository performing its own draft I/O,
or reading preview state off the component entity, breaks — which is the intent, since doing
so is how a caller shipped a permanently stale preview.**

### BREAKING (PHP): draft storage methods removed from the component tree field item

`ComponentTreeItem` no longer exposes its draft storage. These methods are **gone**; the
storage moved to `SharedDraftStore` (service `neo_alchemist.shared_draft_store`):

- `getDraftValue()` → `SharedDraftStore::get($item)`
- `setDraftValue()` → `SharedDraftStore::set($item, $value)` (invalidates the cache tag inside the write)
- `deleteDraft()` → `SharedDraftStore::delete($item)` (invalidates inside the write)
- `getDraftCacheTag()` → `SharedDraftStore::cacheTag($item)`
- `getDraftKey()` → **removed with no public replacement** — the key derivation is now private to the store (see below)
- `getState()` → **removed** (its only callers were the draft methods above)

`hasDraft()` **stays** on the item as a thin delegate to `SharedDraftStore::has($item)`, and
the draft-mode flag (`enforceAsDraft()` / `isDraft()`) is unchanged. A PHP caller that read or
wrote draft state through the item must call the store instead.

### BREAKING (PHP): the draft key derivation is private to the store

The draft key is no longer constructable by any external caller — `getDraftKey()` is gone and
`SharedDraftStore` derives the key privately. The key now folds in the **entity type** and
**langcode** (`<entityTypeId>.<entityId|targetEntityTypeId>.<fieldName>.<langcode>`), fixing a
latent collision where drafts collided across entity types and translations shared one draft;
the revision is deliberately excluded (a draft is pre-publish). `cacheTag()` remains public
(the preview controller must tag its response), but because the key is private there is no way
to write a draft without invalidating the tag that makes the preview notice — invalidation is
a postcondition of the store's `set()`/`delete()`, not a line a caller can forget.

### BREAKING (PHP): preview-state methods removed from the `neo_component` entity interface

Twelve cache-backed preview-storage methods left `ComponentInterface` and `Component`; they
moved to the per-user `SdcPreviewStore` (service `neo_alchemist.sdc_preview_store`), whose key
folds in the current user so one developer's overrides and their Reset are their own:

- values — `hasPreviewValues()`, `getPreviewValues()`, `setPreviewValues()`, `resetPreviewValues()`
- styles — `hasPreviewStyles()`, `getPreviewStyles()`, `getPreviewStyle()`, `setPreviewStyle()`, `resetPreviewStyle()`
- context — `getPreviewContext()`, `setPreviewContext()`, `resetPreviewContext()`

The entity keeps the in-memory flags that say "this render is a preview", but two signatures
changed so the entity no longer reads the ambient request:

- `isComponentPreview()` now takes an optional route match — `isComponentPreview(?RouteMatchInterface $routeMatch = NULL)` — instead of reading `\Drupal::routeMatch()`. With no route it reads the cached flag.
- `toRenderable($isFirst, $isLast)` gained a trailing optional route argument — `toRenderable($isFirst, $isLast, ?RouteMatchInterface $routeMatch = NULL)` — which primes that flag at the render boundary.

`invalidateDerivedSettings()` is now **public** and on the interface (additive), because the
preview store calls it as the postcondition of a value write.

### New: the shared draft's collaboration model

Additive, no interface removed. `SharedDraftStore::set()`/`delete()` accept an optional
`?int $expectedVersion`; a write whose carried version is strictly behind the stored one is
refused with a `DraftConflictException` (new, `src/EditorState/`) rather than silently
overwriting a colleague's work. Presence ("@editor edited this 2 minutes ago") and publish
attribution (the confirmation names the other contributors) are thin reads of the same draft
record. A lock was considered and rejected in favour of this optimistic detection.

### In-flight drafts are preserved

**Drafts written under the old key scheme are re-keyed, not dropped.** `neo_alchemist_update_11008()`
walks the `state` collection, moves each old whole-tree draft entry
(`neo_alchemist.<entity id>.<field>`) to its new key under the shared draft store's prefix —
recovering the entity type and langcode the old key lacked, which also resolves the
cross-entity-type / cross-translation collision — seeds the version counter and the rest of
the record metadata a pre-migration draft lacks, and reports the migrated count. A draft whose entity no longer
exists is left in place and reported rather than dropped. **Preview values need no migration:**
they are cache-backed disposable scratch by design, and losing them on update is correct
behaviour, not data loss.

### Before you update a site

Two things are invisible to PHP static analysis, so audit them by hand before updating:

- **Custom PHP performing its own draft I/O** through `ComponentTreeItem` — `getDraftValue`,
  `setDraftValue`, `deleteDraft`, `getDraftKey` or `getDraftCacheTag`. Move it to
  `SharedDraftStore`. `grep -rn 'getDraftValue\|setDraftValue\|deleteDraft\|getDraftKey\|getDraftCacheTag'`
  over a site's custom modules and themes surfaces it.
- **Anything reading preview state off the component entity** — the twelve preview methods
  listed above. Move it to `SdcPreviewStore`, or pass a route to `isComponentPreview()`.

On this site there are none.

## Editor ops and routes become one table — BREAKING for custom editor JavaScript

The eight operations the editor offers on a component — edit, delete, sort,
clone, add before/after, move up/down — and the routes, link templates and op
vocabulary behind them used to be written four times across PHP, Twig and
TypeScript, with nothing checking the four derivations still agreed. They are now
**one table**: a route-family builder each host scope calls, an op inventory the
chrome and the component both read, and a link-template set derived from the same
source. Adding an operation is one row; adding a host scope is one call.

Almost all of it is an internal refactor with no outward effect. The **one thing
a site can act on is the editor's `data-component` payload**, so it leads.

### BREAKING (editor JavaScript): the component emits editor ops as records, not booleans

**This concerns only sites with custom JavaScript that reads the editor's
`data-component` attribute, or that builds editor URLs from
`drupalSettings.neoAlchemist.baseUrl`. A PHP-only consumer is unaffected — no PHP
signature, route name, path or stored data changes.**

The component used to stamp the editor's eight ops into `data-component` as a
flat map of booleans (`{"edit": true, "move-up": false, …}`) and let the client
infer everything else. Each op now crosses that seam as a **record**:

```json
{"edit": {"id": "edit", "permitted": true, "url": "/…/edit/…",
          "label": "Edit", "verb": "edit", "position": null}, …}
```

The server resolves each op's URL through its own generator (so path processing,
language prefixes and aliases apply) and copies the op's label/verb/position from
the one op vocabulary (`EditorOpInventory`). Custom JS that tested `ops[op]` for
truthiness will now treat **every** op as permitted, because a record is always
truthy — read `ops[op].permitted` instead. The module's own client is updated in
step: its show/hide pass and its op-execute gate read `permitted`.

**The attribute keeps its name and location**; only the structure inside it
changes. **Access decisions are identical** — the same access calls in the same
order — and move up / move down keep their strict position comparison, so an
unknown position still withholds the op.

### Before you update a site

Two things are invisible to PHP static analysis and to every test, so audit them
by hand before updating:

- **Custom JavaScript reading the `data-component` attribute.** It now finds a map
  of records where it used to find a map of booleans. A truthiness test
  (`if (ops[op])`) now passes for every op — read `ops[op].permitted`, and read the
  op's URL off `ops[op].url` rather than building it.
- **Anything reading `drupalSettings.neoAlchemist.baseUrl` to build editor URLs.**
  Each op now carries its own server-generated URL; the base URL is no longer how
  you construct one.

`grep -r data-component` and `grep -r drupalSettings.neoAlchemist` over a site's
custom modules and themes surfaces both. On this site there are none.

### The editor client reads each op's URL instead of building it

The editor's TypeScript (`src/js/components-parent.ts`) no longer constructs its
nine request URLs by string-concatenation off
`drupalSettings.neoAlchemist.baseUrl`, and no longer infers a verb/position by
splitting an op id on a hyphen at runtime. Every per-component op now reads the
`url` the server emits on its record (above); the toolbar Add/Sort actions read
their action link's own server-generated `href`; a seam insertion point reads its
sibling component's add-before/add-after record URL. A genuinely client-side
parameter — the container an add/move lands in, the region and component a sort is
scoped to — is appended as a **query** parameter through the URL API, never as a
path segment.

Because the paths are now generated server-side, a site with a **non-standard
base path, a language prefix or a path alias** stops being a source of broken
editor requests — the case the old concatenation got wrong. `baseUrl` survives
only as the layers-panel storage key, which builds no URL.

### The `move` and library-position editor paths gain server-side URL generation

Two of the editor's paths had no server-side URL generator: **move** (append a
component in a direction) and **library with a position** (add before/after a
sibling, optionally within a parent). They existed only as client string
concatenation off a base URL. Both are now addressable through the URL generator
in every host scope, which is what lets each op carry its own URL for the client
to read:

- **`move`** is a component-instance rel — `$instance->toUrl('move', ['direction'
  => 'up'])` (`ComponentEntity` in the entity scope; `ComponentField` in the
  field-UI and block scopes) — carrying the direction as a path parameter and an
  optional `parent` through the query.
- **`library`** now passes its options through, so a `before`/`after` position and
  an optional `parent` ride as query parameters on the generated URL
  (`ComponentTreeItem`/`ComponentFieldConfig`, the block scope deferring to the
  latter).

Additive alongside these: the entity-scope `library` and field-UI/block-scope
`clone` rels gained the server-side URL arms the emission needs to address every
op in every host scope.

### The editor's `alchemist.region` link template and rel are removed

The entity-scope editor link templates now derive from the same table as the
routes (`EditorRouteFamily`), so a path lives in one place. Two mismatches that
table exposed are resolved:

- **`alchemist.region` is removed** — both the link template and the
  `ComponentEntity::toUrl('region')` generator arm are gone. No route was ever
  registered for it, so asking an entity for that URL
  (`$entity->toUrl('alchemist.region')`) raised a route-not-found error rather
  than returning one. Nothing in this repository called that rel; custom code that
  did was already erroring, and should drop the call.
- **`alchemist.move` is added** — the move route already existed but had no link
  template, so it was previously only reachable by a hand-built path. It is now a
  first-class rel like every other op.

### Internal: one table behind the routes, the ops and the chrome

No outward change, but the shape a maintainer edits is different:

- The **route family** (`EditorRouteFamily`) replaces 24 hand-written route
  registrations in the module's route subscriber and the neo_alchemist_block
  submodule's 160-line mirrored `neo_alchemist_block.routing.yml` (now deleted).
  Each host scope — entity, field-UI, block — is one `build()` call.
- The **block scope's purge opt-out is now a declared decision, not a silent
  omission.** The field-UI scope has a purge route and the block scope does not —
  the deleted YAML left that unexplained. The table records it with its reason
  (purge clears field-wide per-entity layout rows, which a null-storage block host
  never owns), and a cross-scope parity test (`CrossScopeOpParityTest`) fails if any
  scope's route set drifts from what the table declares. **No route was added to the
  block scope**; the decision was to keep the opt-out, now on the record.
- The **op vocabulary** (`EditorOpInventory`) declares each op's verb, position or
  direction, route rel, label and icon once. The editor chrome
  (`template_preprocess_neo_alchemist_overlay()`) and the per-component emission
  both read it instead of restating the eight ops; the client-side hyphen-split
  that used to infer a verb/position from an op id is gone.

**Route names, paths and link templates other than those named above are
byte-identical to before**, so routing, URL generation and any configuration
referencing a route are unaffected. **No stored data changes meaning; no update
hook.**

## "Only use published entities" now reaches every level of a mapping

**This is a content-visibility change. Check it before you update.**

A children-match provider — `entity_query`, `entity_reference`, `views` and the
rest that map an entity's fields onto a component's child shapes — carries an
"Only use published entities" setting, ticked by default. It filtered only the
**first** level of the mapping. A child mapped through one of the pseudo-fields
that walks on to further entities kept none of that filtering:

- **`_reference`** (follow a reference field and map the entities it points at) —
  the referenced entities were never filtered.
- **`_expand`** (map the same entity onto a child's own children) — filtering
  stopped at its level and below, so any `_reference` nested under it walked on
  unfiltered too.
- **`_render`** (run a field through a formatter) — read its field with
  filtering switched off, so a chained render key that passed over an
  intermediate entity followed unpublished intermediates.

Unpublished content reached through any of these rendered on the page with the
box ticked. After this change the setting is resolved once, from where it is
stored on the provider, and applied at every level the mapping reaches. Unticking
it still turns filtering off everywhere — the site builder's choice is threaded
down, not hard-coded on.

**What a site owner sees change:** an unpublished entity that was leaking onto a
page through a followed reference, an expanded child, or a chained render key
stops rendering.

**How to find affected components before updating:** look in
`neo_alchemist.neo_component.*` config for a provider whose stored `shape_fields`
mapping uses a `_reference~…` or `_expand` child, or a `render_field` (the
`_render` pseudo-field), on a provider where "Only use published entities" is on
(it is on by default — the key is `shape_published`, and its absence means the
default TRUE). Those mappings are the ones whose output can change. A component
that maps only plain fields, or that unticked the setting, is unaffected.

**No update hook, no stored-data change.** The setting already exists at the
provider root and already defaults to TRUE; only the reach of the value changes.

## Producers return an outcome, and the children-match trait becomes a service

**Breaking — for code outside this module that writes ComponentValue plugins.**
This is the largest change to the module's published interfaces in its history.
It touches no stored data except one provider (`read_time`, below). If nothing
outside `neo_alchemist` implements a ComponentValue plugin, there is nothing to
change; read "Before you update" for how to be sure.

A prop's value is resolved by running its providers in order and deciding which
one's value wins. That decision used to be a mutable `claimed` boolean each
provider flipped on itself — a flag living on a plugin instance that outlives
the call, exposed as five of the methods on the ComponentValue plugin interface.
A stale flag from one prop could in principle reach another, and a developer
writing a provider could get the claim wrong in ways nothing caught.

**A producer now returns an outcome and holds no state between phases.** Its
contract is `provide(mixed $value): ComponentValueProvision` — `offer($value)`
("here is my value; let the site builder's Processing mode decide its fate") or
`claim($value)` ("this is authoritative; stop here, keep it even if empty"). A
producer that came up empty abstains by offering the value it was handed, so
enabling an empty provider never leaves a prop worse off than not enabling one.
A new `ValueProviderSearch` collaborator threads the seed, applies each
Processing mode, keeps an empty non-claiming result from destroying the threaded
value, and stops at the first claim — the decision that used to be smeared
across the provider instances and the shape base now lives in one testable
place.

**Removed from `ComponentValuePluginInterface`:** `allowFurtherProcessing()`,
`stopFurtherProcessing()`, `shouldContinueProcessing()`, `claimValue()` and
`hasClaimedValue()`. A custom plugin that called or implemented any of them will
not load. Replace a hand-rolled claim with the return value — a veto returns
`ComponentValueProvision::claim(…)` from `provide()`; a plain source needs
nothing beyond the base's `provide()`, which offers whatever
`provideDefaultValue()` produced. On `ComponentValueProcessingModeInterface` the
mutating `applyProcessingMode(mixed): void` is replaced by the pure
`claimsValue(mixed): bool`, and the interface now also declares
`processingModeDefaultConfiguration()` and `buildProcessingModeForm()` (a
producer using `ComponentValueProcessingModeTrait` gets both for free).

**The children-match trait becomes a service and a source interface.** The
915-line trait that seven providers mixed in — a *documented extension point*
the architecture guide told developers to use — no longer exists. In its place:
`neo_alchemist.children_match_mapper`, a container-constructed service that owns
the mapping, the pseudo-field handlers and the published-entity filter; and
`ChildrenMatchSourceInterface`, the two-method seam a provider implements to say
only "here is how I find my entities". A provider outside this repository that
mixed in the trait must move to the source interface — there is no trait left to
mix in. Because the mapper's three collaborators are wired by the container, the
class of defect behind the reported `views` white screen — a provider that
forgot to assign one of the trait's undeclared collaborators, so the form
offered a `_reference~` mapping the render path then fataled on — is now
impossible to write. Each pseudo-field is one `ChildrenMatchHandlerInterface`
class owning its option, its form branch and its fetch together, so those three
can no longer drift apart.

**A producer's role is a type, not a group string.** A provider declares
`ComponentValueProducerInterface`; the provider search and the nested-value
pushdown check select on that interface rather than on the literal group
`'providers'`. A compatibility shim keeps the old rule alive — a plugin still
counts as a producer if it declares the interface *or* is in the `'providers'`
group — so an external provider that has not yet adopted the marker keeps
working; adopt the interface when convenient. Choosing a plugin's `group` for
where it reads best in the form can no longer silently change whether nested
props discard authored content — the failure the architecture guide warned was
silent. `group` keeps sort weight
and form placement only, and is still never persisted, so re-grouping needs no
update hook. A new `late` group sits between modifiers and settings so the two
`views_*` providers can declare that they source their value after the view has
executed; this is a declaration change and their runtime behaviour is unchanged.

**The shape accessor return type narrowed.**
`ComponentValuePluginInterface::getShape()` and the base's `$shape` property are
now typed `ComponentValueShapeInterface` — the Context + Value + cacheability
handle a producer is entitled to — rather than the full
`ComponentShapePluginInterface` union. A custom plugin that reached schema, tree
or form methods through `$this->shape` will not compile until it overrides
`getShape(): ComponentShapePluginInterface` and reaches through
`$this->getShape()`. A subclass declaring its own `getShape()` that returns the
union keeps working; one returning a type wider than the union will not load.

### read_time can now claim its value

**A stored-data change with an update hook — the one item on this list a site
actually sees.** The `read_time` provider produced a value but had no Processing
mode, so it could never claim it: any provider ordered after it silently
overwrote what the site builder had configured. It now carries the mode,
defaulting to "Use its value and stop", so it claims like every other source.

`neo_alchemist_update_11007()` writes that explicit mode onto existing
`read_time` provider instances in `neo_alchemist.neo_component.*`, following the
`neo_alchemist_update_11003()` pattern: walk the config, rewrite in place,
report what changed. A mode a site builder set by hand (block, continue) is left
alone, so the hook is idempotent. The new behaviour arrives with the code
whether or not the hook runs — an unset mode resolves to the plugin default —
and the hook exists to make the change visible in `git diff config/` rather than
silent.

**What a site sees:** a prop where a `read_time` provider was ordered above
another source, expecting `read_time` to win, now behaves as configured —
`read_time` claims and the later source no longer overwrites it.

### Before you update

Audit for **ComponentValue plugins defined outside this module**, and especially
for any that mixed in the old children-match trait or called the removed claim
methods — those are the code that will not load against the new interfaces. **On
this site there are no such custom plugins:** nothing here mixes in the
children-match trait or touches the removed methods, so no site-specific code
needs to change. Sibling `jacerider/*` packages that ship their own providers
(neo_site_settings) are released together against these interfaces — update them
in the same pass, not one at a time. The group re-declarations, the `late` group
and the producer interface are declaration changes that alter nothing a
currently shipped plugin resolves to; the one intentional behaviour change is
`read_time`, above.

## The shape interface is fourteen roles, and a child option means the same on both bases

`ComponentShapePluginInterface` declared 133 methods and one class implemented
them. A developer writing a ComponentValue plugin accepted a shape and had, in
principle, to learn all 133 signatures plus a lifecycle written down nowhere. It
is now 93 methods across **fourteen role interfaces**, each named for what a
caller wants from a shape, with the big interface redefined as their union — so
it keeps its name and every existing type hint keeps working.

A caller accepts the smallest role that covers what it uses. Resolving a value
is `ComponentShapeValueInterface`: eight signatures, twelve with the identity it
extends. The boundaries came from measuring the call sites, not from grouping
the implementation — of the module's 218 shape consumers, the median reaches
into one role and 82% reach into two or fewer.

### Link children now honour the hide, default and lock flags

**This is the one change on a rendered page, and it is worth checking before you
update.**

Two shape bases build child shapes. Only `ChildrenShapeBase` read the hide,
default and lock flags a children-match producer sets on a child;
`StructuredObjectShapeBase` built its children by a different routine and read
none of them. The same producer configuration therefore behaved differently
depending on which base a prop's shape happened to extend, and nothing warned.
`ChildOptionPolicy` is the single owner now, and both bases call it.

In practice this is visible when a producer is attached **directly to a link
prop** — of the children-match providers only `entity_load` can be, since the
query, reference and views providers all require an iterable or expandable shape
and a link prop is neither.

What you may see change:

- **An author's example text stops rendering.** A child left unmapped was
  flagged hidden, the flag was ignored, the schema examples backfilled the gap,
  and the component author's placeholder — `EXAMPLE LINK TITLE` and the like —
  rendered on the page where the site builder had asked for nothing. That gap
  now renders empty, or renders the child's default where one is configured.
  This is the correct behaviour and still a visible difference.
- **A link can stop rendering entirely, and this is the sharper case.** A link's
  `access`, `target` and `options` children are computed rather than authored,
  but the children-match form offers them as mappable alongside `uri`, `title`
  and `icon`. A site that mapped only `uri` now has `access` flagged hidden, and
  link templates guard on it — `{% if cta_link.uri and cta_link.access %}` is the
  shipped pattern — so the link disappears. Grep your components for
  `.access` to find them. That is the consistent reading of "unmapped means
  hidden", and the
  form does label those children "Not mapped", but it is sharper than a
  behaviour change usually gets. If you have a producer on a link prop, map the
  children you need or check the rendered output.

Audited on the site this landed from: all 39 children-match mappings in `config/`
are on `array`, `menu` and `object` refs — every one already on the base that
consumed the flags. No `link`-ref prop carries a mapping, so no rendered output
there changes.

### Fourteen roles, and a union that keeps its name

Every method lands on exactly one role, so nothing is reachable twice and nothing
is lost. Every role extends `ComponentShapeIdentityInterface`, so a caller that
resolves a value can still name the prop it was resolving without widening back
to the union. `ShapeRoleInterfaceTest` pins the arrangement, including a
twelve-method ceiling no role may grow through — a role that grows back toward
thirty has failed even if the implementation behind it shrank.

The tree role deliberately does not narrow: it hands back whole shapes, because
arriving at a parent or the root shape is normally the prelude to asking it
something a tree role could not answer.

Narrowing is also what makes a test double honest. Every test that mocked the
full interface got a hundred-method double of which one to five methods were
stubbed, so a stub naming the wrong role was accepted and quietly did nothing.
All 21 of those full-interface mock sites now go through `ShapeDoubleTrait`, where
a misspelled method fails the test instead of returning NULL and passing.

### The nested-option grid collapses to one map

Fifteen methods — get/set × saved/fallback × three option names — sat over two
protected arrays, serving 20 call sites of which 13 were in one file. Two had no
callers at all, and that is the only reason a latent bug stayed invisible: three
getters took a parameter named `$value`, forwarded it into a key-prefixing slot,
and disagreed about its default, so a write and a read of the same nested option
could land on different keys.

`NestedOptionMap` is the store now, and the only place a child key is built. One
accessor, `getNestedOptionMap()`, replaces the fifteen; the prefixing flag is
gone rather than renamed, because a view already scoped to the calling shape has
nothing to prefix twice. The seven "if I am the root, store; otherwise delegate
to the root" branches become one.

Two sharp edges are preserved deliberately and pinned rather than fixed: reads
see the saved layer alone, and the two layers union by top-level key, so one
saved option discards a shape's whole fallback entry.

### The lifecycle is a type, not an assertion

Roughly thirteen setters had to run before `init()`, and only a minority carried
the `assert(!$this->isInitialized(), …)` that said so — an assertion that compiles
out in production anyway.
`ComponentShapeSetupInterface` now holds the seven things that must happen first,
and the union does **not** extend it, so calling one on an initialised shape is a
compile error. Setup extends the union rather than the reverse: a shape under
construction is a shape with more available, and `init()` returns the union,
which is the handoff.

Two stores could not follow, because they are reached through an accessor that is
still *read* after init — so `NestedOptionMap` and `ChildShapeState` carry their
deadline as a **seal** set at `init()` instead. The seal is per shape, not per
store, since children initialize strictly after their root.

Render mode stops being a hidden flag. `getPropValue()` used to set the
attributes on `$this` while the predicate that read them read the **root**
shape's — so called on anything below a root it wrote a flag nobody read, the
pre-render stage was skipped, and the un-rendered value came back with nothing
said. The attributes are threaded as an argument now, which also means
`getPropValue()` works on any shape: a caller can render one prop of a subtree
without going through `Component`.

### Breaking changes

The shape type went from 133 methods to 100 (93 on the union, 7 on setup).
Because the union keeps its name, **every existing type hint still compiles**.
What breaks is code outside this repository that *implements* the interface
directly, or calls one of the removed methods.

| Removed | Replacement |
|---|---|
| `getNestedOption()`, `…Empty()`, `…Default()`, `…Access()`, `getNestedOptions()`, `setNestedOption()`, `…Empty()`, `…Default()`, `…Access()`, `setNestedOptions()`, `setDefaultNestedOption()`, `…Empty()`, `…Default()`, `setDefaultNestedOptions()`, `setDefaultOptions()` | `getNestedOptionMap()` |
| `hideChildShape()`, `isHiddenChildShape()`, `defaultChildShape()`, `isDefaultChildShape()`, `lockChildShape()`, `isLockedChildShape()`, `enableChildShapePlugin()`, `disableChildShapePlugin()` | `getChildShapeState()`, `getChildShapePlugins()` |
| `isRendering()`, `getRenderAttributes()` | the threaded `?Attribute $renderAttributes` argument |
| `ids()`, `belongsToExpanded()`, `setWidgetSetting()`, `getConfigShape()`, `isTraversable()`, `isScalar()` | none — no call site anywhere |
| `getDelta()`, `getStructure()`, `getNestedPath()`, `isExpanded()`, `isEnforcedRequired()`, `enforceLocked()`, `getFieldStorageSettings()`, `getFieldInstanceSettings()`, `getDefaultFieldItemValue()`, `getParentValue()`, `getWidgetTypeOptions()` | still on `ComponentShapePluginBase`, now `protected` |
| `addParentShape()`, `setDelta()`, `setParentValue()`, `setOverrideValue()`, `allowInitPlugins()`, `addPlugin()`, `init()` | moved to `ComponentShapeSetupInterface` |

- **A custom shape that overrides `getValue()`, `buildValue()` or
  `buildDefaultValue()` is a fatal until its signature is updated.** All three
  take a new optional `?Attribute $renderAttributes` parameter. Shapes that
  extend `ComponentShapePluginBase` without overriding them need no change.
- `ComponentShapePluginManager::getInstance()` returns
  `?ComponentShapeSetupInterface`, being the only source of an uninitialised
  shape.
- The six JSON-schema constants moved from `ComponentShapePluginInterface` to
  `ComponentShapeSchemaInterface`, where `getType()` returns one of them. They
  resolve through inheritance, so `ComponentShapePluginInterface::STRING` still
  reads the same.
- `isSingleProp()` and `getChildShapePlugins()` moved from
  `ComponentShapeChildrenPluginInterface` up onto
  `ComponentShapeChildrenMatchPluginInterface`, so `StructuredObjectShapeBase` —
  which declares only the latter — gets them too. Nothing loses them: the former
  extends the latter.
- **No stored configuration changes and no update hook.** Prop settings, nested
  option storage and plugin keys keep their current format.

### Before updating a site

- **Custom `ComponentShape` plugins that implement `ComponentShapePluginInterface`
  directly** rather than extending `ComponentShapePluginBase` — these must drop
  the removed methods. Shapes extending the base are unaffected.
- **Any use of the removed nested-option methods**, in a custom shape or a custom
  ComponentValue plugin. Move to `getNestedOptionMap()` — but **read the default
  before you do**. `setNestedOptionAccess()` defaulted its value to `FALSE`, so a
  bare `setNestedOptionAccess($name)` *withdrew* access; `NestedOptionMap::set()`
  defaults to `TRUE`. Translating the call without passing the value explicitly
  silently flips a denial into a grant. Pass the flag at every migrated call site.
- **Custom shapes overriding `getValue()`, `buildValue()` or
  `buildDefaultValue()`** — update the signature.
- **Any producer mapped directly onto a link prop's children** — see the
  rendering change above. On this site there are none.

### Coverage

The parent-constrains-child rules were only reachable through kernel round-trips
before; `ChildOptionPolicyTest` and `ChildShapeStateTest` assert them without a
container, and `ChildOptionPolicyCrossBaseTest` applies one producer
configuration to a child of each base and asserts one resolved value — the
comparison whose absence let the divergence ship. `NestedOptionMapTest` and
`HeadingValueOptionChoreographyTest` do the same for the option map; the heading
provider's option choreography needed a kernel boot to assert and no longer does.
`ShapeRoleInterfaceTest`, `ShapeSetupInterfaceTest` and `ShapeDoubleTest` pin the
roles, the setup handoff and the doubles. `ShapeRenderAttributeThreadTest` pins
the threading, including that a container passes the same `Attribute` object
rather than a copy.

Extraction is only behaviour-preserving if ordering is part of what you preserve:
`ChildOptionPolicy`'s branch order is load-bearing — `setAccess()` is
last-write-wins while `setLockedValue()` is first-write-wins — and grouping the
branches by kind silently opened per-child access on every media prop's
configuration form while the entire suite passed. The order is restored, the reason
is written at the call site, and a test now fails when the two are swapped.

## One mold for the component admin forms

A site builder opened the Filters tab on a component and was offered filter
plugins that component cannot use. Picking one produced a filter that does
nothing.

The plugin manager method that narrows the offered list to what a component
supports existed on the access manager and on the slot manager. It did not
exist on the filter manager, so the filter form fell back to listing every
definition. The access manager's own docblock said it "mirrors" the slot
manager's — a copy that documented that it was a copy.

**The narrowing moved to a manager base all three share.** A family can no
longer ship without it. Filter plugins gained `isApplicable()` (defaulting to
TRUE, so no shipped filter changes what it offers), and the slot plugin
interface now declares the method its manager was already calling.

### Three seams

Everything above that method was owned twice, and the copies were made by
find-and-replace: the access and filter add controllers were byte-identical
after a rename, so were the factories, and the edit controllers differed by two
lines.

**A configured-plugin kind.** `ConfiguredPluginKindInterface` declares what
actually differs between access rules and filters — the manager, the entity
accessors, the form mode, the label, and any fields the family carries of its
own. One controller and one form replace four controllers and two forms.
`ConfiguredPluginInterface` and `ConfiguredPluginWrapperInterface` name the
plugin and the stored pair the families share. Adding a third kind is one
implementation plus a service, not four classes.

**A staged plugin list mold.** The list↔edit state machine the prop form and
the slot form each re-derived is now `StagedPluginListInterface` (the op
vocabulary, named once) plus `StagedPluginListTrait` (the op buttons, the
weight column, the add select, the edit-pane actions). Both forms are its
adapters. How an item is addressed stays with each form, because the two
genuinely differ: a slot may hold two of the same plugin, a shape holds each
provider once.

**A route access checker base.** Six checkers each wrote out the same parse,
parameter resolution and neutral fallback, with the arity varying between two
and three segments and one of them padding its requirement string to fit. Each
is now a single decision method over a declared segment format, and the formats
are tabulated in one docblock.

### Fixes that fall out

- **The limited-submission rule is stated once.** Drupal's Button element
  defaults `#limit_validation_errors` to FALSE — meaning "do not limit" — so
  detecting a genuinely limited submission requires testing for an *array*. A
  presence check classifies Save as limited and skips the commit while
  reporting success. `LimitedSubmissionTrait` owns that rule and the three
  forms that branch on it inherit it. The slot form had no guard at all and
  survived only because the value set its commit path iterates happens to be
  empty whenever Cancel is on screen.
- The slot form's edit pane said "Edit" while adding and "Add" while editing.
- Its cancel submit handler had no callers, and one of its handlers was wired
  with different capitalisation from its four siblings. Both are gone.
- **The slot form says when your changes are staged**, as the prop form
  already did. Nothing on that screen persists until Save, so a site builder
  who added a plugin and navigated away lost it with no warning. The message
  renders inside the AJAX-replaced subtree, since that is the only part of the
  form an op ever redraws.
- **Route access checkers attach cacheability by default.** Four of the six
  attached none, so their results varied by nothing and were invalidated by
  nothing. They are now correctly varied and invalidated. The field checker
  names what its decision was made from — the entity per-entity, the field
  config in the shared-layout scope — rather than the field item, which is not
  cacheable and would have dropped the result to max-age 0.
- Two access checker services passed a constructor argument to classes that
  have no constructor.

### Compatibility

- **Breaking for custom access and filter plugins outside this repository.**
  `ComponentAccessPluginInterface` and `ComponentFilterPluginInterface` now
  extend `ConfiguredPluginInterface`; a plugin extending the shipped base
  classes is unaffected, one implementing the interfaces directly must supply
  `isApplicable()`. `ComponentSlotPluginBase::isApplicable()` gained a `: bool`
  return type, which every override must match.
- **Breaking for custom route access checkers** built on the old per-checker
  pattern: they still work as `AccessInterface` implementations, but nothing
  shares the parse with them.
- `ComponentAccessForm`, `ComponentFilterForm` and the four add/edit
  controllers are removed. They were referenced only by this module's routing.
- **A caching change on editor routes**, from the checkers that previously
  attached nothing. This is a fix, and it can surface as different caching on
  admin routes.
- **No stored configuration changes and no update hook.** Access, filter and
  slot settings keep their shape. An already-configured filter keeps its entry
  and keeps running even if its plugin later declines the component; only the
  add list narrows, and the plugin select on that filter's own edit screen
  still offers the plugin it is configured with, so the screen stays saveable.
- Audited on the site this landed from: 53 components, 5 configured filters,
  20 access rules, none of them unsupported — so there is nothing to report or
  remove. No shipped filter plugin declines a component today; the narrowing
  is an extension point that had been missing, not a change to what the
  shipped set offers.
- Before updating a site, audit for custom `ComponentAccess`/`ComponentFilter`
  plugins and custom route access checkers following the module's pattern.

### Coverage

The slot, access and filter forms had no test at all. They have one each now
(`ComponentSlotFormUxTest`, `ComponentConfiguredPluginFormTest`), driven the way
`ComponentPropFormUxTest` drives the prop form: through form state, asserting
what was staged and what was persisted. `ComponentRouteAccessCheckTest`
constructs all six checkers, where two were constructed before, and asserts
cacheability. `LimitedSubmissionTest` pins the rule itself, including the
premise that core really does default the key to FALSE.

## The component tree has one owner, and hybrid layout sits behind it

A site builder reordered components in a layout and one of them silently
disappeared.

`ComponentTreeStructure::sortComponents()` rebuilt a section from the list of
UUIDs it was handed and discarded everything else, and its callers built that
list from `ComponentTreeItem::toOptions()` — a labelling helper, which can only
offer a row for an instance whose `neo_component` config still loads. So a
section holding `[A, B, C]` where `A`'s component was missing became `[C, B]`
after one "move down" on `B`. If `A` had a slot, its subtree and every
descendant's props stayed in storage in exactly the dangling state the module's
own structure validator rejects. Nothing warned, nothing logged, the entity
saved cleanly.

**Reorder replaces sort.** `reorderComponents()` refills only the positions the
listed UUIDs occupy and leaves everything else at its own index, so no list a
caller can pass is capable of removing anything. `getPlacedUuids()` is the new
sibling reorder callers use; `toOptions()` stays a labelling concern. The unit
test that pinned the destructive behaviour was inverted — it documented the
defect, not a requirement.

### The seam

That defect was a symptom: the decoded `(tree, props)` pair is where component
usage scanning, dependency detachment, hybrid merge and strip, anchor
resolution, structure validation and the Drush integrity command all meet, and
nothing satisfied an interface there. Descendant-closure expansion existed four
times; the section-walk idiom three times across two classes; parity was
maintained by hand in six places.

`ComponentTreeStructure` is that seam now. It owns the pair (`bindProps()`, so
parity is a postcondition rather than a rule), the one closure walker, the
collectors, dependency detachment, and the hybrid compose/extract algebra —
which were already pure functions of a default layout, a stored subset and a set
of anchors, just entangled with a field item. The field list keeps the Field API
lifecycle and nothing else; anchor resolution stays on the field config, which
needs entity storage.

### Two data-loss paths closed

- **Detaching a deleted component no longer resurrects seed content.** "A
  section that has become empty" meant *collapse it* to config-scope dependency
  removal and *preserve it, it means explicitly emptied* to hybrid storage. Both
  are correct in isolation; together they were a data-loss path, because
  `drush neo:alchemist:integrity --detach` rewrites entity rows and a hybrid row
  is a storage subset. Collapsing one left `{root: []}`, which the next load
  reads as "never customized" and answers by repopulating the region with the
  site builder's seeds. `EmptySectionPolicy` is now a named argument at every
  call site, and the integrity command picks per row from the tree's own shape.
- **An emptied region stays empty through a second draft save.** The merge used
  to *drop* an emptied flagged slot. But "absent" already means "this anchor
  postdates the stored value, apply its seed children" — so composing a merged
  value a second time, which is what a second draft save does, brought the seeds
  back into a region a creator had cleared. The slot now stays
  present-and-empty. This also makes the merge genuinely idempotent, the
  property `ARCHITECTURE.md` claimed and nothing enforced.

### Tests

`HybridRoundTripTest` expresses the properties as properties: extract∘compose
returns the subset it started from, compose∘compose changes nothing, extraction
always satisfies parity. `ComponentTreeReorderTest` and `EmptySectionPolicyTest`
pin the two regressions. The three test-only classes that existed purely to
reach protected methods — including one needing a mock that had to contradict
itself to construct — are deleted; the tests call what production calls.

### Breaking changes

Published interfaces move. Anything outside this repository calling these breaks
on update; there are no such callers on this site.

| Removed | Replacement |
|---|---|
| `ComponentTreeStructure::sortComponents()` | `::reorderComponents()` (non-destructive) |
| `ComponentTreeItem::sortComponents()` | `::reorderComponents()` |
| `ComponentUsage::detachComponents()` | `ComponentTreeStructure::detachComponents()`, with a policy |
| `ComponentUsage::extractComponentIds()` | `ComponentTreeStructure::collectComponentIds()` |
| `NeoComponentTreeList::getSectionClosureUuids()` | `ComponentTreeStructure::collectAnchorClosure()` |
| `NeoComponentTreeList::{expandTupleClosure,getTreeUuids,getTreeTupleUuids,decodeHybridItemValue}()` | `ComponentTreeStructure::{expandClosure,collectUuids,collectInstanceUuids,decodeValue}()` |

`ComponentTreeStructure::removeComponent()` takes a required
`EmptySectionPolicy`. `ComponentTreeItem` gains `isHybridScope()` — the
predicate was hand-rolled as `!belongsToFieldConfig() && …->isHybrid()` in five
places, each of which would fatal on a field definition that is not a
`ComponentFieldConfig`.

**Stored data does not change shape**, so there is no config sweep and no
migration. But rows damaged by the old reorder already exist in the wild, so
`neo_alchemist_update_11006()` scans entity tree storage and **reports**
dangling subtrees and unattributable prop entries without rewriting them — the
damage is historical, the rows are content, and the choice between re-placing
and purging is a maintainer's.

Ownership of an instance is also memoised per value now: the editor chrome asks
several access questions per instance while rendering a layout, and each one
used to re-decode the tree JSON and re-walk the whole ownership closure.

### Lint sweep

The module's `Drupal,DrupalPractice` warnings are cleared, which moves a few
constructor signatures. All of these are services or forms built by the
container, so only code constructing them by hand is affected:

- `MatcherField` takes a fifth argument, `@router.route_provider`.
- `ComponentManageForm` takes a fifth argument, `@user.permissions`.
- `ComponentPreviewController` and `SdcPreviewController` take the `Request` as
  their first route argument.
- `NeoComponentGenerator` takes `@plugin.cache_clearer`.

Two categories of warning are suppressed rather than fixed, because fixing them
would make the code worse:

- **`\Drupal::getContainer()` in the five plugin managers' `createInstance()`.**
  Each family's plugins take a bespoke constructor that `DefaultFactory` cannot
  produce, so the managers build them by hand and must hand a container to any
  plugin implementing `ContainerFactoryPluginInterface`. Core's
  `ContainerFactory::createInstance()` makes the identical call for the
  identical reason. Injecting `@service_container` instead would be a service
  locator — and would break three public constructor signatures to satisfy a
  sniff that cannot tell a plugin factory from ordinary code.
- **`Remove "version" from the info file` (six files).** Neo reads that field to
  decide whether compiled assets are stale, so removing it would give every
  developer a false "assets need rebuilding" state.

## The media provider no longer starves providers placed after it

The auto-attached `media` plugin on image/media props is infrastructure —
the media-library widget, the media-to-image conversion, the optional
fallback image — but in the provider search its old `stop_when_found`
default claimed the THREADED schema example (non-empty, so the claim fired
even though the plugin contributed nothing). Any provider a site builder
added after it silently never ran: "I added an Entity Field provider and
nothing happened until I dragged it above Media." Site config showed every
mode hand-set somewhere in self-defense.

- **`media` now defaults to `continue`.** For a media-only provider list
  (the common case) the modes are outcome-identical — nothing follows that
  could overwrite — so this only un-breaks the chained case. Explicitly
  saved modes are untouched; existing `stop_when_found` media instances in
  this site's config were swept to `continue` (media_s1, hero_s5).
- **`media` is `status_lock`ed** — no Remove button. Removing it destroys
  the prop's authoring UI (onShapeInit() is what makes the prop a media
  reference field with the media-library widget).
- The plugin now says what it is: a settings summary ("Media picker & value
  converter", "Fallback image configured") and an honest description in the
  provider list.

Pinned by `MediaProviderChainTest`: an entity provider *below* media wins
without reordering; an empty chain keeps the schema example; an explicit
`stop_when_found` still claims (configured beats default).

## The prop form, rebuilt for site builders

The per-prop Customize form rendered every applicable value plugin as a table
row — status checkbox, weight select and full settings inline — times every
value group, times every expanded sub-prop. On callout_s1's `_aggregate` that
was ~68 provider rows, four stacked vertical-tab sets and 1.1 MB of HTML.
Rebuilt on the slot form's list↔edit pattern:

- **Only active providers list**, as summary rows (what it's wired to, plus a
  chain badge), with an *Add provider* select for the rest; Edit opens one
  provider's settings at a time; changes stage on the unsaved entity until
  Save, with a status message once anything diverges. Same page, ~80% fewer
  HTML bytes and ~90% fewer controls.
- **Prop-first tabs**: one vertical tab per shape (the prop, then each
  expanded sub-prop), the four value groups stacked inside as collapsed
  sections badged with their active count. The aggregate root is titled "All
  properties", not "Base".
- **`settingsSummary()` on value plugins** (the one plugin type that had
  none): entity_reference/entity_query/default/entity/entity_load and the
  prefix/suffix/token modifiers say what they're configured to do wherever
  they're listed — including the props table on the component manage screen.
- **Processing mode is now "When this provider runs"** — three radios with
  one-line descriptions at the top of each provider's settings (*Use its
  value and stop* / *Always use its value — final* / *Add its value and
  continue*), replacing a select buried at the bottom behind a 120-word
  description. Machine values are unchanged.
- **The children-match mapping is a table** — one Property → Source row per
  child, "Not mapped" states, the per-child Value Plugins details badged with
  its enabled count — with `shape_published` and copy-mapping behind a
  collapsed Advanced section. Explicit `#parents` keep the stored
  `shape_fields` tree byte-identical; opening and saving a component without
  edits round-trips its config unchanged.

One regression found and pinned on the way: `Button::getInfo()` defaults
`#limit_validation_errors` to FALSE, so limited-submission detection must test
for an array — a presence check classifies Update and Save as limited and
silently skips the commit path.

## Aggregate components: primary reference with a query fallback

`entity_reference` now serves object/aggregate shapes as well as arrays (an
object takes the first published referenced entity), so the chain every list
prop already used — `entity_reference` on *stop when found* above
`entity_query` on *block* — works on an aggregated component's `_aggregate`
prop. A filled reference claims; an empty or dangling one falls through to the
query; an empty query claims emptiness so schema examples never leak.

Around it, three edges found on the way:

- The Shape Fields form offers **"Copy field mapping from"** when a sibling
  children-match provider on the same shape already carries a mapping — every
  chained pair in real config had the same mapping duplicated verbatim, by
  hand.
- **`prop_value` access rules are aggregate-aware**: the rule form now offers
  the aggregate's child props (the keys `access()` actually finds in the
  unwrapped `getPropValues()`) instead of the synthetic `_aggregate` prop,
  which never appears there and could only produce a rule that always
  forbids. A stored `_aggregate` selection is read as "any prop has a value".
- `EntityReferenceValue` guards against feeding zero entities to the children
  matcher (which on a non-iterable shape produces a claimable map of
  empties). Unreachable today — `MatcherReference::getReferenceField()`
  returns NULL when the first target fails to load — but pinned so a matcher
  change cannot silently starve a fallback.

## Result counts from the view: the views_summary prop

A listing that renders `{{ items|length }}` next to its filters is showing the
size of one page, not the number of matches — and with filters live that is the
number a visitor uses to judge what they just did. The new `views_summary` prop
reads the counts off the same executed view the `views` provider binds: `total`,
`count` (this page), the `start`/`end` window, `page`, `pages`, `per_page`.

Deliberately plain numbers with no twig helper object. Unlike `views_filter`,
where the helper carries wiring a template can silently get wrong, there is no
hazard here — so the wording stays the template's decision, and
`{% trans %}…{% plural %}…{% endtrans %}` gives real per-language pluralization
that a prebuilt string could not. `{{ summary.total }} results` and
`Showing {{ summary.start }}–{{ summary.end }} of {{ summary.total }}` come off
the identical prop and the identical provider config. The field set mirrors
core's views `result` area handler tokens, as data rather than a format string.

The one field with no core equivalent is `exact`, and it is load-bearing.
Core's area handler forces a count query (`$view->get_total_rows = TRUE` in
`query()`); this provider runs long after the view executed, so it cannot — and
forcing it inside `ViewsValue` would add a count query to every views-bound prop
on the site, a second search execution on Search API. Instead the provider asks
whether a count query *ran*. That distinction is the whole risk of the feature:
core's `Sql::execute()` assigns `$view->total_rows` **unconditionally**, outside
the guard that decides whether to count, so on a SQL view the property is never
NULL — it is `0` under a `none`/`some` pager and a plausible-looking lower bound
under `mini`. Only Search API leaves it NULL. A `total_rows !== NULL` check would
therefore report "0 results" on an unlimited view displaying five rows. When no
count ran, `total` is the rows-seen-so-far lower bound and `exact` is FALSE so a
template can render "142+" or hide the number; with a full pager, or with paging
off (where the tally *is* the total), it is TRUE.

Alongside it, all three views providers now document themselves. Their config
forms carry an "Available in twig" reference listing every variable and helper
method against the prop's real name, with copy-pasteable snippets — because what
a template can reach is not visible from the prop schema, and for `views_filter`
in particular the difference between `getHidden()` present and absent is a
filter UI that composes with its siblings versus one that silently clears them.

Internally, the views-context plumbing (the context select, `getContextView()`,
the query cache context) moved from `ViewsExposedFilterValueBase` up to a new
service-free `ViewsContextValueBase`, so a views-backed provider needing no
services of its own carries no container wiring. The static ordering lint in
`drush neo:alchemist:validate` now covers `views_summary` too — a prop declared
before the views-bound prop is still the single most likely way to get nothing.

## AJAX result swapping for designed filter UIs

Filtering now updates results in place. Because every views_filter interaction
is a real URL (option links, chips, GET mini-forms — and the views_pager
slot's links), the `neo_alchemist/swap` library can intercept same-path
navigation inside a component boundary, fetch the destination page, and swap
the same component's subtree by its neoUuid — with pushState/popstate history,
focus restoration (a visitor typing in search keeps their caret), an aria-live
announcement fed by a data-neo-swap-announce marker, and behavior re-attach so
component JS re-initializes (Alpine picks the new tree up via its own
observer). Core views AJAX can't apply here — value-mapped items render
through the component's twig, not a views container — which is exactly why the
URLs-first design was chosen: this enhancement is zero PHP and zero contract
change.

Opt-in per component: `data-neo-swap` next to the `data-neo-uuid` root
attribute plus a `libraryOverrides` dependency on `neo_alchemist/swap`;
`data-no-swap` opts individual controls out. Card links point at other paths
and are never intercepted. Any pipeline failure — non-OK response, boundary
missing from the reply — falls back to the navigation that would have happened
anyway; post-swap decoration (focus, announce, scroll) is isolated so a
cosmetic error can never trigger that fallback. Paging is AJAX for free.

## Filter twig helpers, text filters, and the views_active_filters prop

Three additions on top of the views_filter prop, aimed at making a fully
designed filter UI the path of least resistance:

- **Helper objects** (the neo_swiper SwiperTwig pattern). A views_filter prop
  value is now a `ViewsFilterTwig`: ArrayAccess keeps every existing template
  working, and `get*()` methods hand over the wiring a hand-written GET form
  can silently get wrong — `getForm()` (method/action), `getHidden()` (the
  carry inputs; forgetting them clears sibling filters on submit),
  `getCheckbox()`/`getRadio()`/`getTextfield()`/`getLink()` (attribute
  clusters, chainable Attributes). Method names use the get prefix because
  Drupal's Twig sandbox only allows get/has/is-prefixed method calls on
  objects. The objects are JsonSerializable so SDC prop validation sees the
  wrapped data; core's class-typed-prop support turned out unusable for mixed
  `[object, FQCN]` types (it nullifies the value but keeps `object` required).
  Wrapping happens both in the new ViewsFilterShape (preRenderValue — covers
  example/preview data) and in the provider's modifyValue (resolved data).
- **Text filters.** A filter whose widget has no options (fulltext search)
  now resolves too — empty `options`, plus a `placeholder` key — so a search
  box becomes a designed mini-form like everything else. With every filter
  designed and each mini-form printing getHidden(), no native exposed form is
  needed on the page at all; the hide-the-native-widget rule now applies only
  to mixed-mode pages.
- **views_active_filters prop + Views | Active Filters provider.** The
  designed replacement for the active_filters module's views area: every
  applied exposed-filter value becomes a chip item with a resolved label
  (clean term names on hierarchical filters, the entered text on search) and
  a remove_url toggling just that value; clear_url drops everything. The
  value is a ViewsActiveFiltersTwig with getLink()/getClearLink() adding
  aria-labels and rel="nofollow". Both providers share
  ViewsExposedFilterValueBase; the validate() ordering lint covers both prop
  types.

## Exposed views filters as data: the views_filter prop

Styling an exposed filter meant styling Drupal's form markup — the opposite of
how every other designed surface here works (the menu prop: pure data, mocked
via examples, markup owned by the theme). The new `views_filter` prop def and
`views_exposed_filter` value provider extend that pattern to filters, resting
on one fact: an exposed filter is a GET parameter, so a designed link — or a
hand-written GET form of native checkboxes — is a fully valid submission
surface. No Form API, no JS required.

The provider reads the same `views` prop-shape context the Views slot plugins
use, plucks one exposed filter, and emits: `label`, `param`, `multiple`,
`active`/`active_count`/`active_labels`, `value` (always an
array), `reset_url`, `action` + `carry[]` (hidden-input pairs so a mini-form
preserves every other query arg), and `options[]` — a `{label, value, url,
active, below[]}` tree. Taxonomy-backed filters get real hierarchy from term
storage, and the `(object) ['option' => [id => label]]` wrappers hierarchical
selects put in `#options` are unwrapped; every option URL applies or toggles
its value and resets paging.

Resolution happens at the **modify stage** of the value pipeline, not at
default time: defaults resolve during shape init inside `loadPropShapes()`,
where the views provider has not executed its view yet — and where forcing a
shape build recurses fatally, which is why
`ComponentInterface::getPropShapeContexts()` grew a `$build = TRUE` parameter
that in-pipeline callers pass FALSE. When the filter cannot be resolved the
prop renders empty on a live page and keeps its example scaffolding in the
editor preview.

Interaction style is deliberately NOT config. A template picks ONE markup per
filter — links for single-select, a GET form for multi — and hardcodes
auto-submit if the design wants it. (A `behavior` plugin setting existed
briefly and was removed: a config switch that only works when the template
opted in reads as a toggle that silently does nothing.)

Constraints, by design: views_filter props must be declared after the
views-bound prop (props build in schema order; `neo:alchemist:validate` now
lints this), the filter must stay exposed on the view, and the exposed-form
override template should hide — not omit — the native widget so a search
submit keeps the designed filters' query args. Text filters stay in the real
exposed form. AJAX result swapping is a planned enhancement (fetch-and-swap on
the component boundary; components can mark it with `data-neo-uuid` now);
core's views AJAX cannot apply, since value-mapped items render through the
component's own twig, not a views container.

Hardening that fell out of it: `ArrayShape::buildValue()` no longer fatals on
a scalar-items array (`items: {type: string}` — `active_labels` was the first
real one; the child-shape loop now skips scalar deltas instead of unsetting a
string offset).

## Slot contents are now themeable from the component directory

A component's Twig had no say in what a site builder dropped into a slot. Slot
children were keyed by their config UUID, so `{{ header.filters }}` was
impossible; there was nowhere to put slot markup, because core's generated
`{% embed %}` overrides `{% block header %}`; and reaching an item's internals
meant a preprocess function or a hand-wired template override.

Three additions, each opt-in by dropping a file into the component directory —
components that ship neither file behave exactly as before:

- **Stable Twig keys.** `ComponentSlot::toRenderable()` keys children by the
  resolved key from `getKeys()` — an optional per-item `key` in config, else the
  plugin id, suffixed `_2`/`_3` on collision and seeded against the reserved
  context names. A **Twig key** column on the slot's Customize form sets it, and
  `toArray()` persists it only when it differs from the plugin id, so existing
  exported config is untouched until somebody sets one.
- **`slots/<slot>.twig`** — arranges the items. When present, the slot renders
  through an `inline_template` including that file, with each item available by
  its key plus `items`, `slot` and `neoIsPreview`.
- **`slots/<hook>--<component>--<slot>--<key>.html.twig`** — controls one item's
  internals. Ordinary theme suggestions, added automatically to each child's
  `#theme`, so the filename is the whole wiring. Because `#theme_wrappers` is
  applied *around* `#theme` output, a form keeps its `<form>` tag and `#action`
  while the template places the individual widgets.

Discoverability, since a mis-named template fails silently:
`drush neo:alchemist:slot <component> [<slot>]` prints each item's key, theme
hook, the exact filename to create and that file's variables;
`neo:alchemist:validate` warns about a `slots/*.twig` matching no declared slot;
development environments wrap each item in an HTML comment carrying the same
facts; and `{{ neo_inspect() }}` (neo_twig, gated on `twig.config.debug`) lists every
variable in scope, or walks one value's children when passed an argument.

**Upgrading:** slot render-array keys changed from UUIDs to names. Nothing can
have depended on the UUID form portably — they are minted per site — but a
`hook_neo_component_build_alter()` implementation indexing
`$build['#slots'][$slot][$uuid]` needs updating to the item's Twig key.

## A view's cache max-age no longer overwrites the component's

`ViewsSlotBase::addViewAsCacheableDependency()` and `ViewsValue::getView()` both
called `setCacheMaxAge()` on cacheable metadata they do not own — a slot's
`getCacheableMetadata()` hands back the *component's* single shared object, and
`setCacheMaxAge()` overwrites rather than merges. Three Views slots and the
value provider all write to it, so whichever ran last won: a permissive view
could raise a max-age an earlier contributor had lowered to 0 and quietly
overcache the whole component. Both now `mergeCacheMaxAge()`, which keeps the
stricter value.

This was invisible while every Views-backed component happened to use a
zero-max-age cache plugin, and became reachable the moment one didn't.

### Views slots do less work

- **Exposed filters** reuse `$view->exposed_widgets`. `ViewExecutable::build()`
  already builds the exposed form during `execute()` and memoizes it there, and
  core reads that memo back rather than re-calling. The slot was calling
  `renderExposedForm()` a second time — a full `FormBuilder` run, so every
  `hook_form_alter` and every exposed handler's build/validate/submit fired
  twice. The old call remains as a fallback, since the memo is legitimately
  empty when the display renders its exposed form as a block.
- **Header** adds the view's cacheability once instead of once per rendered
  header handler. On a Search API view that is not a cheap thing to repeat:
  `CachePluginBase::getCacheTags()`/`getCacheMaxAge()` are unmemoized, and
  `SearchApiQuery` overrides both to walk the result rows and merge tags per
  row — so the old shape was O(handlers × rows).
- **Pager** now matches core's own call: it honours the display-level
  `renderPager()` boolean, and passes `$view->getExposedInput()` instead of an
  empty array. For filters carried in the URL this changes nothing — Drupal's
  pager re-merges the current request query into every link — but the exposed
  input is the only carrier when it is not in the query string: filters
  remembered in the session, input set via `setExposedInput()`, a Views AJAX
  request, or two views on one page with different exposed state.
- `ViewsValue::getView()` memoizes a *failed* view lookup. The guard tested a
  property whose default is `NULL`, so a configured-but-unloadable view re-ran
  `Views::getView()` on every call for the rest of the request.

## The Views value provider works with Search API views

Pointing the **Views** provider at a Search API view used to dead-end on "the
view does not have a corresponding entity type" — no display select, no field
mapping, nothing. The provider resolved the entity type by comparing the view's
base table against each entity type's base and data table, which only ever
matches a core entity view. A Search API view's base table is
`search_api_index_<id>`, and Search API declares the entity type on its
per-datasource sub-tables rather than on the index base table, so
`ViewExecutable::getBaseEntityType()` did not rescue it either.

Resolution is now a fallback chain: base/data table, then the Views data's
`entity type`, then the index's datasources. Because an index can carry several
datasources, the form no longer guesses — it shows **Result entity type** and
**Result bundle** selects, pre-filled from what was detected and disabled when
there is nothing to choose. Bundle detection was generalised along the way: it
used to key on a filter literally named `type`, and now resolves an index field
(`node_type`) through the index to the entity's bundle key, honours the
datasource's own bundle restriction, and ignores negated filters, which say what
the bundle is *not*.

Getting the bundle right is the part that matters in practice: without it the
field matcher offers base fields only, so every `field_*` quietly disappears
from the mapping UI.

The provider keeps its `views` plugin ID, so the Views pager, exposed filters
and header slots keep working on a search view — which is the point, since an
exposed fulltext filter and a pager are most of why you'd use one.

### Fixes that came with it

- Rows whose entity could not be loaded are skipped instead of producing null
  entries. A Search API index returns a row per indexed item and only attaches
  an entity when the item's original object is loadable.
- Values bound to a **rendered Views field** (`_view:`) read the correct row.
  The delta handed to the fetch handler counts the entities that survived
  filtering, not the rows, so it drifted whenever anything was dropped — an
  unpublished entity with "published only" on was enough. The row is now
  resolved from the entity itself.
- **Sort results by argument values** no longer emits every entity twice. The
  reordered groups were appended to the untouched list instead of replacing it.

## Raw SDCs can capture their own thumbnail.png

The component listings show a thumbnail per component, but a raw SDC had no way
to produce one — only saved components could capture a preview, and they stored
it as a `neo_config_file`. So in practice almost nothing shipped a thumbnail and
the listings were a wall of the same placeholder, which is precisely where being
able to tell components apart matters most.

The SDC preview workspace now offers a **Capture thumbnail** button that writes
the rasterized preview to `thumbnail.png` **inside the component's own
directory**, beside the `.component.yml`. That is the file core already looks
for, so it needs no configuration, travels with the component in git, and works
on any site the component is copied to.

Writing into the codebase is only defensible on a working checkout, so the
button is gated on the environment looking like one: the Neo dev server running,
or the dev config split being enabled. It does not render at all otherwise, and
renders disabled — naming the directory — when the environment qualifies but the
folder is not writable. The endpoint enforces the same gate rather than trusting
the button.

Most of the machinery already existed. The preview iframe was already loading
the rasterizer, and the framing toolbar already worked here; what was missing
was a button and somewhere to put the result.

### For site builders

- The button appears on a local environment either way, but the config split is
  the steadier signal — `$config['config_split.config_split.dev']['status'] = TRUE;`
  in `settings.local.php` holds for the whole environment, where the dev-server
  signal comes and goes with `npm start`.
- A captured `thumbnail.png` also becomes the fallback for **every saved
  component wrapping that SDC** that has not had its own thumbnail uploaded, via
  the existing `getDefaultThumbnail()` tier.
- Thumbnails in all three listings are now cache-busted by the file's modified
  time. Re-capturing overwrites the same filename, so without this the browser
  kept serving the previous image and a capture looked like it had failed.

### For developers

- New `neo_alchemist.sdc_thumbnail_writer` service owns the gate, the path
  resolution and the write; the form and the endpoint both defer to it so they
  cannot disagree about what is possible.
- The three near-identical thumbnail cells in `SdcPreviewListController`,
  `ComponentLibraryController` and `ComponentListBuilder` are now one
  `ComponentManageHelper::buildThumbnailCell()`.

## A required prop keeps a resolved zero

After the value providers on a prop have been searched, a **required** prop
falls back to the component's schema example rather than resolving to nothing,
so SDC is never handed a missing required prop. That guard used PHP truthiness,
so a provider that legitimately resolved `0`, `'0'`, `FALSE` or `[]` had its
answer thrown away and the component's placeholder rendered in its place — the
same silent substitution fixed across the rest of the value pipeline, surviving
in the one spot the earlier sweep did not reach. It now uses the pipeline's own
emptiness contract.

### For site builders

- A required prop whose value resolves to zero now renders **zero** instead of
  the component's example text. Render-visible, and the reason this is its own
  entry.
- Unchanged: a required prop that resolves to genuinely nothing still falls back
  to the example.

### The "Processing" mode's scope is now stated, not left open

No behavior change — the trait's docblock previously flagged its own scope as an
open question, and the question is now answered in the negative. The mode
governs the **provider search** and nothing else, because that is the only pass
where "which plugin wins" is a decision at all. Two things are now documented
and pinned by tests rather than left to inference:

- Widening it to the modifier pass would be destructive, not an improvement.
  Every pass walks one instance list sorted providers → fallback → modifiers, and
  a provider takes part in the modifier loop too, so a provider in the **default**
  mode that found a value would break the loop before `prefix`, `suffix`, `token`
  or `formatted_text` ever ran.
- The override pass carries the value a person authored, so a provider's mode has
  no business claiming there. "Always stop" cannot suppress authored content.

The **Processing** description on the prop form was rewritten to match: it used
to promise that "Always stop" meant nothing renders, which was never true for a
required prop.

## Single-prop arrays can be matched by property type

A shape can redirect its support checks at a different field definition —
`ArrayShape` does exactly that, deferring to its single child so an array of
strings is matched as a *string* rather than as the `map` field the array
stores into.

That redirect only reached half the decision. The four support predicates
followed it, but the accepted-type lists behind them
(`getSupportedFieldPropertyTypes()` / `getSupportedFieldTypes()`) read the raw
field item instead — describing the `map` storage, which exposes no properties
at all. The accepted list came back empty, so every property-type check
returned FALSE.

Both now read the same definition the predicates use.

### For site builders

- A field whose FIELD type differs from the array child's, but whose single
  PROPERTY type matches, can now be bound to a single-prop array. `uuid` is
  the clearest case: field type `uuid`, property type `string` — previously
  unreachable for an array of strings, while an ordinary string prop could
  use it.
- **Nothing was removed**, and non-array shapes are entirely unaffected: for
  them the two definitions were already the same object.
- Unchanged: an array still claims a *multi-property* field whole (so the
  field's deltas feed the items) rather than offering per-property matches.
  That is a separate, deliberate strategy.

## Password fields are no longer offered as component prop sources

MatcherField matches entity fields to component props by **data type**, and
data types are deliberately coarse — a password field's `value` property is a
plain `string`, indistinguishable from a title. Nothing filtered sensitive
fields, so every string-accepting prop was offered the user's password hash as
a content source.

This was not limited to user-targeted components: entity types routinely carry
a base reference to a user (`entity_test.user_id`, `node.uid`), and the matcher
recurses one level into references — so `user_id.pass:value` appeared in the
match list for ordinary components. A plain text prop on this fixture was
offered 70 matches, four of which reached a password.

### For site builders

- Password fields no longer appear in the "match" picker for any prop.
- **Nothing else was removed.** Identifiers (`id`, `uuid`, `target_id`) and
  system fields (`langcode`, `timezone`, `roles`) are still offered — they are
  noisy rather than dangerous, and excluding them could remove matches real
  components rely on.
- **No migration, no breakage.** Only the offer list is filtered; resolution is
  untouched, so a component already configured against an excluded field keeps
  working exactly as before. It simply cannot be re-selected from the picker.

## Falsy values are values — and other silent-data-loss fixes

A test-coverage expansion over the value pipeline, the tree-field modes and the
entity/render surfaces (the suite grew from 79 to 169 tests) surfaced and fixed a
family of silent-data-loss bugs. Every fix carries a regression test proven red
against the pre-fix code.

### The falsy family: 0, '0' and FALSE are values

PHP's `empty()` was used in several places where the module's own value-emptiness
contract (`isProvidedValueEmpty()`) applies. Authored content equal to `0`, `'0'`
or `FALSE` was silently dropped or replaced by the component's schema examples:

- **`ArrayShape::buildValue()`** — the required-child guard dropped the ENTIRE
  array item (a menu item titled "0" vanished from the rendered menu); an unusable
  default clobbered the raw authored slice; single-prop items skipped the wrapper
  collapse and produced heterogeneous lists.
- **`ObjectShape::buildValue()`** — falsy children were unset from the object.
- **`StructuredObjectShapeBase`** (links) — falsy children were filtered out and
  refilled with the schema examples; the warm child-shape path skipped pushing
  falsy slices.
- **`StringShape::preRenderValue()`** — flattened an authored `'0'` to `''`.
- **`Component::isPropValueEmpty()`** — a top-level prop resolving to `0` was
  dropped from `#props`. *Render-visible*: templates now receive the 0 (twig's
  `|default()` still substitutes for falsy, so most templates are unaffected), and
  a `prop_value` access gate now counts 0 as "has a value".

### getDefaultValue() memoises NULL and stops clobbering authored values

A computed-NULL default (any provider chain ending in NULL) never memoised, so
every post-init re-entry re-ran the pipeline — including the field-item side
effect, which overwrote authored values with the recomputed NULL.

### Hybrid: un-flagging a region no longer destroys entity content

Un-ticking "Entity Customizable" on a region whose component stayed in the
default layout dropped every entity's authored region content on the next save —
neither merged nor preserved. Orphan stashing is now slot-granular: un-flagged
region content rides along in storage (render-inert) and re-flagging restores it.
**Caveat:** un-flagging the LAST flagged region flips the whole field to locked
mode, where the (characterized, unfixed) default-snapshot behavior applies — see
TESTING.md's residual list. Orphans are also now replaced (not accumulated) when
a fresh storage subset arrives, so stale entries can no longer resurrect deleted
content, while in-session editor commits keep them.

### Hybrid: tree/props parity guard fixed

The storage-subset parity backfill excluded exactly the container uuids it was
meant to protect; a props-less container inside a custom region threw a
`LogicException` on save instead of being backfilled.

### Cloning copies the whole subtree

`cloneComponent()` read the source's children using the slot the source itself
sat in — throwing whenever its own slot names differed, and never recursing, so
grandchildren were silently dropped from every clone. Clones are now deep, slot
assignments intact, with fresh uuids and copied props throughout.

### Access results keep their cacheability

`Component::checkAccess()` returned bare results that discarded the consulted
plugins' cache metadata (e.g. `prop_value`'s resolved-value dependencies), so a
component hidden/shown by a condition could stay cached that way after the
condition changed. Both the neutral and first-forbidden paths now fold every
consulted plugin's cacheability.

### Smaller fixes

- `ComponentTreeHydrated::getValue()` no longer emits an undefined-array-key
  warning when a stored tree references a slot the component no longer declares
  (in dev, the loud shape-must-exist assert still fires first).
- `EntityFilter::massageFormValue()` no longer TypeErrors when a widget left in
  multi/tags mode submits an array for a single-value filter.
- **The `token` modifier no longer renders the literal "Array".** Its `[value]`
  placeholder cast the incoming value to a string unconditionally. Because that
  value comes from whatever ran earlier in the pipeline, an array (a provider
  handing structured data to a string prop) produced an "Array to string
  conversion" warning and put `Array` on the page, and an object without
  `__toString()` threw outright. Non-scalars now contribute nothing to the
  template.

## Value groups state a plugin's role

A ComponentValue plugin's `group` used to be a loose label for the prop form's tabs, with
`providers` doubling as a catch-all. It now states what role the plugin plays in producing the
prop's value, and that declaration is what the render pipeline queries.

| Group | Role | Members |
| --- | --- | --- |
| `providers` | source a value | unchanged, minus the five below |
| `fallback` *(new)* | fill it when nothing sourced one | `default` |
| `modifiers` | transform it | unchanged, plus `formatted_text` |
| `settings` *(new)* | don't touch the value — configure the prop | `widget`, `region_size`, `region_custom` |

### For site builders

- The prop form now has **four** sections instead of two. **Default Value** is its own section
  rather than a row inside the Value Providers table; **Prop Settings** collects Widget, Region
  Size and Entity Customizable; Formatted Text moved to **Value Modifiers**.
- The component props table shows one column per group, so Widget and Formatted Text are no
  longer listed under "Value Providers".
- **Bug fix:** a nested prop whose only plugins were `widget`, `region_size` or `region_custom`
  (e.g. a `scheme` child inside an object or array prop, which gets `widget` by default) refused
  the value pushed down from its parent and rendered the component's `examples` placeholder
  instead of the authored value. Those plugins source no value and no longer block the pushdown.
- **No migration.** Group is never persisted — stored settings are keyed by plugin id
  (`plugins.<shapeId>.<pluginId>`) — so existing components are unaffected and no update hook
  runs. Pipeline order is unchanged: group is not a sort key, and ordering stays weight-then-label
  across all groups (`default` at weight 1000 still runs last).

### For plugin authors

- **Pick `group:` by role.** Putting a non-sourcing plugin in `providers` makes
  `ChildrenShapeBase::childHasOwnValueProvider()` block a parent's pushdown, which silently
  replaces authored content with the schema's `examples` in every *nested* prop of that type.
- `ComponentShapePluginCollection::getActiveInstances($groupId)` now implements its long-declared
  group filter, so a shape can be asked a behavioral question without naming plugin ids —
  `getActiveInstances('providers')` means "does this shape source its own value?".
  `ChildrenShapeBase::childHasOwnValueProvider()` is now exactly that one call, replacing a
  hardcoded `default`/`formatted_text` id blacklist that had already fallen out of date.
- `ComponentShapePluginBase::onUpdate()` previously called `getActiveInstances('update')`;
  `'update'` was never a group id and was silently ignored while the filter was unimplemented.
  It now correctly passes no argument.
- Plugins with no `group` still default to `providers`, so third-party value plugins keep their
  current behavior with no changes.

## Configurable value-provider processing model

Value providers now expose a standard, site-builder-configurable **Processing**
select that controls what happens after the provider runs, replacing hard-coded
stop/continue behavior.

### For site builders

Each value provider on a prop now has a **Processing** setting with three modes:

- **Stop when a value is found** (default) — if the provider produces a value it
  becomes authoritative (later providers are skipped); if it produces nothing,
  processing falls through to the next provider.
- **Provide, allow later changes** — the provider's value is used but later
  providers may still replace it (and it survives the `default` provider).
- **Always stop (block if empty)** — the provider halts processing even when it
  produced nothing, so the prop renders empty (this provider is the sole source).

In all modes, modifiers (prefix/suffix/format/size/…) still run on the result.

### For plugin authors

- New `ComponentValuePluginInterface::claimValue()` / `hasClaimedValue()` — a
  semantic alias over `stopFurtherProcessing()`/`shouldContinueProcessing()`
  (both retained, fully backward compatible). "Claiming" halts the provider
  search; modifiers still run.
- New `ComponentValueProcessingModeInterface` + `ComponentValueProcessingModeTrait`
  — a provider `implements` the interface and `use`s the trait, appends
  `processingModeDefaultConfiguration()` to its defaults, and calls
  `buildProcessingModeForm()` in its config form. The pipeline then decides
  whether to claim from the chosen mode + `ComponentShapePluginInterface::isProvidedValueEmpty()`.
  Providers no longer hard-code the claim decision. Override
  `processingModeDefault()` to change a provider's default mode.
- `ComponentShapePluginInterface::isProvidedValueEmpty()` — shared "found vs
  empty" test that ignores the `size` sentinel seeded by the media image size
  modifier.
- External plugins that implement `ComponentValuePluginInterface` **directly**
  (rather than extending `ComponentValuePluginBase`) must add `claimValue()` and
  `hasClaimedValue()`.

### Behavior changes

- The `default` value provider is now a true **fallback**: it only fills when the
  value is still empty, instead of overwriting last. A provider that produces a
  value without claiming now survives to render.
- Value providers that previously stopped unconditionally (`entity_reference`,
  `taxonomy_children`) now stop only when they actually produced a value, so an
  empty result falls through to the next provider.
- `entity_reference` weight changed `5` → `4` so it runs before `entity_query`
  when both are enabled on a prop.
- The bespoke `continue` flag on `entity_query`/`entity_filter`/`views` is
  replaced by the standard Processing mode (`continue: true` → "Stop when a value
  is found"; the old `continue: false` default → "Always stop (block if empty)").
  Update hook `neo_alchemist_update_11002()` migrates existing configuration.
