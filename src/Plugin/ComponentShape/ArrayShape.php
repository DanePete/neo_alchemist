<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist\Plugin\ComponentShape;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\neo_alchemist\Attribute\ComponentShape;
use Drupal\neo_alchemist\Shape\ComponentShapeExpandedPluginInterface;
use Drupal\neo_alchemist\Shape\ComponentShapeInterablePluginInterface;
use Drupal\neo_alchemist\Shape\ComponentShapePluginInterface;
use Drupal\neo_alchemist\Drush\Generators\NeoComponentPropGeneratorInterface;
use Drupal\neo_alchemist\Drush\Generators\NeoComponentTwig;
use DrupalCodeGenerator\InputOutput\Interviewer;
use DrupalCodeGenerator\Validator\Required;

/**
 * Plugin implementation of the neo_component_shape.
 */
#[ComponentShape(
  prop: 'array',
  label: new TranslatableMarkup('Array'),
)]
class ArrayShape extends ChildrenShapeBase implements ComponentShapeInterablePluginInterface, ComponentShapeExpandedPluginInterface {

  /**
   * The single prop shape.
   *
   * @var \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface|null
   */
  protected ?ComponentShapePluginInterface $singlePropShape;

  /**
   * The uninitialized item shape used only for value resolution.
   *
   * @var \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface|null
   */
  protected ?ComponentShapePluginInterface $itemValueResolverShape = NULL;

  /**
   * Whether the item value resolver shape has been loaded.
   */
  protected bool $itemValueResolverShapeLoaded = FALSE;

  /**
   * {@inheritDoc}
   */
  public function init(): ComponentShapePluginInterface {
    $this->getOptionEmpty()->setAccess(FALSE, 'Array shapes cannot be set as empty.');
    return parent::init();
  }

  /**
   * {@inheritDoc}
   */
  public function allowExpanded(): bool {
    return TRUE;
  }

  /**
   * {@inheritDoc}
   */
  protected function getDefaultFieldType(): string {
    return 'map';
  }

  /**
   * {@inheritDoc}
   */
  public function getDefaultSchemaValue(): mixed {
    $examples = parent::getDefaultSchemaValue();
    if ($examples) {
      foreach ($examples as $delta => $exampleValue) {
        // If true is the example, we convert it to an empty array so that it
        // will be converted to an item with properties.
        if ($exampleValue === TRUE) {
          $examples[$delta] = [];
        }
      }
      // Arrays can supply defaults on the array itself OR the property can
      // supply defaults. If the array supplies the defaults, we merge in
      // the property defaults.
      if (!empty($this->schema['items']['properties'])) {
        $properties = $this->schema['items']['properties'];
        $required = $this->schema['items']['required'] ?? [];
        foreach ($properties as $propName => $prop) {
          // An example row is topped up with what the child itself starts
          // from, by the same rule as any prop: in a placement never a
          // prop-def's examples, which is how the author's example row, with
          // no logo, got the image def's placehold.co one. A lone property is
          // required by loadChildSchema(), so it keeps its examples.
          $childRequired = count($properties) === 1 || in_array($propName, $required, TRUE);
          $childSeed = $this->resolveSeed($prop, $childRequired);
          if ($childSeed) {
            foreach ($examples as $delta => $example) {
              // Only an item that is itself a property map can be topped up
              // with a missing property. A scalar item belongs to a
              // single-prop array (isSingleProp(), where the item IS the
              // value) and has no room for one — and writing into it was a
              // hard TypeError, taking down every screen that loads this
              // component's shapes rather than degrading the one prop.
              if (!is_array($example)) {
                continue;
              }
              if (!isset($example[$propName])) {
                $examples[$delta][$propName] = $childSeed;
              }
            }
          }
        }
      }
    }
    return $examples;
  }

  /**
   * {@inheritDoc}
   *
   * Array values are keyed by delta, not by child property name, so each
   * item is routed through the item shape rather than the value itself.
   */
  public function resolveValue(mixed $value): mixed {
    if (!is_array($value) || !$value) {
      return $value;
    }
    if ($shape = $this->getItemValueResolverShape()) {
      foreach ($value as $delta => $item) {
        if (is_int($delta)) {
          $value[$delta] = $shape->resolveValue($item);
        }
      }
    }
    return $value;
  }

  /**
   * Get the uninitialized item shape used for value resolution.
   *
   * Passes the full items schema so `ref` (e.g. an array of `image` items,
   * where alterProp() has set `ref: image` and expanded the image's own
   * sub-properties into `items.properties`) picks the media plugin rather
   * than a plain object — unlike loadChildSchema(), which only carries
   * `type`. Plain object items resolve to an ObjectShape, which recurses
   * into each item property.
   *
   * @return \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface|null
   *   The item shape, or NULL when the items schema cannot resolve one.
   */
  protected function getItemValueResolverShape(): ?ComponentShapePluginInterface {
    if (!$this->itemValueResolverShapeLoaded) {
      $this->itemValueResolverShapeLoaded = TRUE;
      $items = $this->getSchema()['items'] ?? [];
      if (!empty($items['type']) || !empty($items['ref'])) {
        $items += ['type' => 'object'];
        $shapes = $this->getChildShapesFromSchema([
          'type' => 'object',
          'properties' => ['value' => $items],
        ]);
        $this->itemValueResolverShape = reset($shapes) ?: NULL;
      }
    }
    return $this->itemValueResolverShape;
  }

  /**
   * Check if the schema is a single property.
   *
   * A bare prop-def item type — `items: {type: image}`, and likewise for
   * every other object-typed def (link, heading, address, file, media,
   * video…) — is single-prop even though it has properties. alterProp()
   * inlines the def's own sub-properties into `items` and records the def on
   * `items.ref`, so the row IS that one shape rather than a set of columns.
   * Without the `ref` test those defs read as ordinary object rows: the row's
   * `src`/`alt`/`width`/`height` become loose scalar children, no ImageShape
   * is ever built, and so the `media` plugin it declares never attaches and
   * the prop cannot hold a media reference.
   *
   * An author-written object row (`items: {type: object, properties: …}`)
   * carries no `ref`, because `object` is not a prop def — so it keeps the
   * multi-column behaviour.
   *
   * @return bool
   *   Whether the schema is a single property.
   */
  public function isSingleProp(): bool {
    $items = $this->getSchema()['items'] ?? [];
    return empty($items['properties']) || !empty($items['ref']);
  }

  /**
   * Get keyed child shapes.
   *
   * @param array|null $values
   *   (optional) The values to set on the child shapes. If empty, will use
   *   the field item value.
   *
   * @return array
   *   The child shapes keyed by delta.
   */
  protected function getChildShapeList($values = NULL): array {
    $keyedShapes = [];
    $values = $values ?? $this->getFieldItemValue();
    foreach ($values as $delta => $value) {
      if (is_int($delta)) {
        // Passing $value here was implemented as a way to carry values into
        // the children shapes.
        $shapes = $this->getChildShapes((int) $delta, $value);
        foreach ($shapes as $shapeName => $shape) {
          $keyedShapes[$delta][$shapeName] = $shape;
        }
      }
    }
    return $keyedShapes;
  }

  /**
   * {@inheritDoc}
   */
  protected function getChildSchemaProperties(): array {
    // A single-prop row is one shape, not a set of mappable columns. Saying
    // otherwise would offer children-match four names (src/alt/width/height)
    // that no shape is ever built for — a silent mis-mapping surface.
    if ($this->isSingleProp()) {
      return [];
    }
    $schema = $this->getSchema();
    return $schema['items']['properties'] ?? [];
  }

  /**
   * {@inheritDoc}
   */
  protected function loadChildSchema(int|null $delta = 0): array {
    $schema = $this->getSchema();
    $defaultValue = $this->getDefaultValue();

    if (empty($schema['items'])) {
      return [];
    }
    if ($this->isSingleProp()) {
      // Carry the WHOLE items schema onto the synthesized child, exactly as
      // getItemValueResolverShape() does, so `ref` picks the right shape
      // plugin (and with it the media plugin) instead of degrading to a
      // plain object. Copy first: the assignment replaces `properties`, and
      // a media def's own src/alt/width/height live in there.
      $items = $schema['items'] + ['type' => 'object'];
      $schema['items']['properties'] = ['value' => $items];
    }
    elseif (count($schema['items']['properties']) === 1) {
      // When we only have a single property, we make that property required
      // because it is the only way to have a value for the array item.
      $schema['items']['required'][] = key($schema['items']['properties']);
    }
    // Merge in any examples set on array.
    $examples = $this->getSeedForChildren();
    foreach ($schema['items']['properties'] as $propName => &$prop) {
      // A row's child: buildValue() drops a row whose required child resolves
      // to nothing, so a required child need not fall back to its examples.
      // @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::resolveSeed()
      $prop['array_row_child'] = TRUE;
      if ($this->isSingleProp()) {
        $this->setChildExamples($prop, $defaultValue[$delta] ?? $examples[$delta] ?? NULL);
      }
      else {
        $this->setChildExamples($prop, $defaultValue[$delta][$propName] ?? $examples[$delta][$propName] ?? NULL);
      }
    }
    return $schema['items'];
  }

  /**
   * Get the single prop shape.
   *
   * @return \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface|null
   *   The single prop shape.
   */
  protected function getSinglePropShape(): ?ComponentShapePluginInterface {
    if (!isset($this->singlePropShape)) {
      $this->singlePropShape = NULL;
      if ($this->isSingleProp()) {
        $shapes = $this->getChildShapes(0);
        $this->singlePropShape = reset($shapes) ?: NULL;
      }
    }
    return $this->singlePropShape;
  }

  /**
   * {@inheritDoc}
   */
  public function getMaxItems(): int {
    return (int) ($this->getSchema()['maxItems'] ?? 0);
  }

  /**
   * {@inheritDoc}
   */
  public function getMinItems(): int {
    return (int) ($this->getSchema()['minItems'] ?? 0);
  }

  /**
   * Builds the raw array value without per-item child-shape processing.
   *
   * @param \Drupal\Core\Template\Attribute|null $renderAttributes
   *   The wrapper attributes when the value is being built for rendering, NULL
   *   when it is not.
   *
   * @return mixed
   *   The denormalized field item value, before child shapes are applied.
   */
  protected function buildRawValue(?Attribute $renderAttributes = NULL): mixed {
    return parent::buildValue($renderAttributes);
  }

  /**
   * {@inheritDoc}
   */
  protected function buildValue(?Attribute $renderAttributes = NULL): mixed {
    $values = $this->buildRawValue($renderAttributes);
    $forceChildDefaultValue = $this->forceChildDefaultValues();
    foreach ($this->getChildShapeList($values) as $delta => $shapes) {
      // A scalar-items array (`items: {type: string}` — a list of labels, of
      // ids…) has no named children to process: the delta value IS the item.
      // Without this guard the loop below treats the string as a child map and
      // `unset($values[$delta][$shapeName])` fatals on a string offset.
      if (isset($values[$delta]) && !is_array($values[$delta])) {
        continue;
      }
      /** @var \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface[] $shapes */
      foreach ($shapes as $shapeName => $shape) {
        $allowUnsetEmpty = $shape->allowUnsetEmpty();
        if (!isset($values[$delta][$shapeName]) && $allowUnsetEmpty) {
          // No value was provided and the shape is not required so we skip it.
          unset($values[$delta][$shapeName]);
          continue;
        }
        // "Empty" throughout this loop follows isProvidedValueEmpty(), the
        // module's value-emptiness contract: 0, '0' and FALSE are values a
        // number or boolean child can legitimately hold. Using PHP's empty()
        // here silently dropped whole items whose required child held a
        // falsy-but-real value.
        if ($forceChildDefaultValue || $shape->getOptionDefault()->isEnabled()) {
          // Compute the default first and only adopt it when it carries a
          // value — an unusable default must not clobber the raw slice, which
          // the branches below still need.
          $default = $shape->buildDefaultValue($renderAttributes);
          if (!$shape->isProvidedValueEmpty($default)) {
            $values[$delta][$shapeName] = $default;
            continue;
          }
          // The child is set to use its default and that default resolves to
          // nothing: treat it as explicitly empty.
          if ($shape->isRequired()) {
            unset($values[$delta]);
            continue 2;
          }
          unset($values[$delta][$shapeName]);
          continue;
        }
        if (
          isset($values[$delta][$shapeName]) &&
          $values[$delta][$shapeName] === [] &&
          $allowUnsetEmpty
        ) {
          // The provided value is an empty array. This means we don't want this
          // value. This happens before we get the actual value from the shape.
          unset($values[$delta][$shapeName]);
          continue;
        }
        $values[$delta][$shapeName] = $shape->getValue($renderAttributes);
        if ($shape->isProvidedValueEmpty($values[$delta][$shapeName])) {
          if ($shape->isRequired()) {
            // Required value cannot be empty. If allowed to continue, the
            // component will not be valid. We remove the entire item until
            // it passes validation.
            unset($values[$delta]);
            continue 2;
          }
          if (is_array($values[$delta][$shapeName]) && $allowUnsetEmpty) {
            // The shape resolved to an empty array (no value). Omit it rather
            // than passing an empty array to the component, which would fail
            // validation for scalar props (e.g. an unset icon on a menu item).
            unset($values[$delta][$shapeName]);
            continue;
          }
        }
        if ($this->isSingleProp()) {
          // Collapse the synthesized wrapper whenever the child value
          // survived — including falsy-but-real values, which previously
          // skipped this and produced a heterogeneous list.
          $values[$delta] = $values[$delta][$shapeName];
        }
      }
    }
    if ($renderAttributes !== NULL) {
      usort($values, function ($a, $b) {
        $weightA = isset($a['_weight']) ? (int) $a['_weight'] : 0;
        $weightB = isset($b['_weight']) ? (int) $b['_weight'] : 0;
        return $weightA <=> $weightB;
      });
      $values = array_values($values);
    }
    return $values;
  }

  /**
   * {@inheritDoc}
   */
  protected function form(array $form, FormStateInterface $form_state): array {
    $parents = array_merge($form['#parents'] ?? [], [$this->getName()]);
    $id = $form['#id'];

    $values = $form_state->get($id) ?? $this->buildValue();

    // A delta has been flagged for removal.
    $remove = $form_state->get($id . '-remove');
    if (!is_null($remove)) {
      unset($values[$remove]);
      $values = array_values($values);
      $form_state->set($id . '-remove', NULL);
    }

    // Ensure we have the requested item count.
    $pendingCount = $form_state->get($id . '-count');
    if (!is_null($pendingCount)) {
      $pendingCount = (int) $pendingCount;
      $values = array_slice($values, 0, $pendingCount);
      for ($i = 0; $i < $pendingCount; $i++) {
        if (!isset($values[$i])) {
          $values[] = [];
        }
      }
    }
    $form_state->set($id, $values);

    $shapeList = $this->getChildShapeList($values);
    $count = count($shapeList);
    $max = $this->getMaxItems();
    $min = $this->getMinItems();
    $itemLabel = $this->getSchema()['items']['title'] ?? $this->t('Item');
    if (!$form_state->get($id . '-count')) {
      $form_state->set($id . '-count', $count);
    }
    $description = [];
    if ($desc = $this->getDescription()) {
      $description[] = $desc;
    }
    if ($max || $min) {
      if ($max && $min) {
        $description[] = $this->t('Must have between <strong>@min</strong> and <strong>@max</strong> items.', [
          '@min' => $min,
          '@max' => $max,
        ]);
      }
      elseif ($max) {
        $description[] = $this->t('Must have no more than <strong>@max</strong> items.', ['@max' => $max]);
      }
      else {
        $description[] = $this->t('Must have at least <strong>@min</strong> items.', ['@min' => $min]);
      }
    }

    $form['#type'] = 'fieldset';
    $form['#title'] = $this->getTitle();
    $form['#description'] = implode('<br>', $description);
    $form['#description_display'] = 'before';
    $form['#required'] = $this->isRequired();

    if ($count > 1) {
      $form['nav'] = $this->buildItemNav($itemLabel);
    }

    if (!empty($shapeList)) {
      $addNew = FALSE;
      if ($trigger = $form_state->getTriggeringElement()) {
        if ($trigger['#op'] ?? '' === 'add') {
          $addNew = TRUE;
        }
      }
      $total = count($shapeList);
      $lastKey = array_key_last($shapeList);
      foreach ($shapeList as $delta => $shapes) {
        /** @var \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface[] $shapes */
        $form[$delta] = [
          '#type' => 'details',
          '#neo_size' => 'xs',
          '#title' => $this->t('@label @delta', [
            '@label' => $itemLabel,
            '@delta' => $delta + 1,
          ]),
          '#attributes' => [
            'class' => ['neo-alchemist-draggable-item'],
          ],
        ];
        if ($total > 1) {
          if ($delta === 0) {
            $form[$delta]['#prefix'] = '<div class="neo-alchemist-draggable-list mb-2">';
          }
          elseif ($delta === $lastKey) {
            $form[$delta]['#suffix'] = '</div>';
          }
          $form[$delta]['drag'] = [
            '#type' => 'neo_icon',
            '#icon' => 'arrows-alt',
            '#icon_attributes' => [
              'class' => [
                'neo-alchemist-draggable-handle',
                'text-sm mr-1 border rounded block p-1 cursor-move bg-neutral-100',
              ],
            ],
            '#neo_region' => 'legend_end',
          ];
          $form[$delta]['_weight'] = [
            '#type' => 'hidden',
            '#title' => $this->t('Weight for @label @delta', [
              '@label' => $itemLabel,
              '@delta' => $delta + 1,
            ]),
            '#title_display' => 'invisible',
            '#default_value' => $delta,
            '#attributes' => [
              'class' => ['neo-alchemist-draggable-weight'],
            ],
          ];
        }
        if ($addNew && $delta === $lastKey) {
          $form[$delta]['#open'] = TRUE;
        }
        if ($min < $count) {
          $form[$delta]['remove'] = [
            '#type' => 'submit',
            '#name' => $id . '-remove-' . $delta,
            '#value' => $this->t('Remove'),
            '#neo_region' => 'legend_end',
            '#description' => $this->t('Remove this item.'),
            '#widget_parents' => array_merge($form['#parents'], [$delta]),
            '#submit' => [[get_class($this), 'removeItemSubmit']],
            '#attributes' => [
              'class' => ['icon-only btn btn-xs'],
            ],
            '#limit_validation_errors' => [],
            '#disabled' => $count <= $min,
            '#parents' => array_merge(['remove_shape'], $parents, [$delta]),
            '#ajax' => [
              'callback' => [get_class($this), 'removeItemAjax'],
              'wrapper' => $id,
            ],
          ];
        }
        foreach ($shapes as $shape) {
          $form[$delta][$shape->getName()] = [
            '#parents' => array_merge($form['#parents'], [$delta]),
            '#neo_size' => 'xs',
          ];
          $form[$delta][$shape->getName()] = $this->getArrayItemForm($shape, $form[$delta][$shape->getName()], $form_state, $delta);
        }
      }
    }

    if (!$max || $count < $max) {
      // "Add card", not "Add Card": the button is a sentence and the item
      // title a noun in it. A leading acronym ("FAQ") keeps its case.
      $addLabel = (string) $itemLabel;
      if (preg_match('/^\p{Lu}\p{Ll}/u', $addLabel)) {
        $addLabel = mb_strtolower(mb_substr($addLabel, 0, 1)) . mb_substr($addLabel, 1);
      }
      $form['add'] = [
        '#type' => 'submit',
        '#value' => $this->t('Add @label', [
          '@label' => $addLabel,
        ]),
        '#op' => 'add',
        '#neo_size' => 'xs',
        '#submit' => [[get_class($this), 'addMoreSubmit']],
        '#limit_validation_errors' => [],
        '#parents' => array_merge(['shape_add'], $parents),
        '#ajax' => [
          'callback' => [get_class($this), 'addMoreAjax'],
          'wrapper' => $id,
        ],
      ];
    }
    return $form;
  }

  /**
   * The stepper that walks the preview through items shown one at a time.
   *
   * Hidden until the preview says otherwise. A component that shows every item
   * at once — which is most of them — never reports anything off screen, so
   * component-parent.ts leaves this without its `is-active` class and it stays
   * out of the way. There is no server-side test that could stand in for that:
   * whether items appear one at a time is a fact about the rendered component,
   * not about the prop.
   *
   * It sits in the legend beside the label, ahead of the Default/Hide chips:
   * the count belongs to the label — "Slides 2 / 5" — where the chips are the
   * field's state, a different register. The legend is a wrapping flex row, so
   * the controls have to stay narrow or they take a line of their own and
   * outshout the field they belong to; hence icon-only buttons with their
   * wording carried on `title` and `aria-label` rather than rendered.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $itemLabel
   *   What one item is called, for the button labels.
   *
   * @return array
   *   The render array.
   */
  protected function buildItemNav($itemLabel): array {
    $button = function (string $step, $title, string $icon): array {
      return [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => neo_icon_admin(NULL, $icon)->render(),
        '#attributes' => [
          // Never a submit: this moves the preview, it does not change a
          // value, and a stray form submission here would discard the edit in
          // progress.
          'type' => 'button',
          // Deliberately not `btn`: the legend's own register is 11px
          // borderless chips, and a button at button scale beside them reads
          // as the loudest thing in a row it is only annotating.
          'class' => ['neo-alchemist-array-nav--step'],
          'data-neo-alchemist-step' => $step,
          'title' => $title,
          'aria-label' => $title,
        ],
      ];
    };
    return [
      '#type' => 'container',
      '#neo_region' => 'legend_end',
      // Ahead of the Default/Hide chips, which carry -10.
      '#weight' => -20,
      '#attributes' => [
        'class' => ['neo-alchemist-array-nav'],
      ],
      'prev' => $button('prev', $this->t('Show the previous @label', [
        '@label' => $itemLabel,
      ]), 'chevron-left'),
      'count' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => '',
        '#attributes' => [
          'class' => ['neo-alchemist-array-nav--count'],
          // The preview is the authority on which item is showing, so this
          // arrives over the message channel rather than being rendered here —
          // and it changes without the form being rebuilt.
          'aria-live' => 'polite',
        ],
      ],
      'next' => $button('next', $this->t('Show the next @label', [
        '@label' => $itemLabel,
      ]), 'chevron-right'),
    ];
  }

  /**
   * Get the form for an array item shape.
   *
   * @param \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface $shape
   *   The shape to get the form for.
   * @param array $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param int $delta
   *   The delta of the array item.
   *
   * @return array
   *   The form array for the shape.
   */
  protected function getArrayItemForm(ComponentShapePluginInterface $shape, array $form, FormStateInterface $form_state, int $delta): array {
    return $shape->getForm($form, $form_state);
  }

  /**
   * {@inheritDoc}
   */
  public function validateForm(array $form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    $shapeList = $this->getChildShapeList($values);
    foreach ($shapeList as $delta => $shapes) {
      foreach ($shapes as $shapeName => $shape) {
        if (isset($form[$delta][$shapeName])) {
          $subform_state = SubformState::createForSubform($form[$delta][$shapeName], $form, $form_state);
          $shape->validateForm($form[$delta][$shapeName], $subform_state);
        }
      }
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritDoc}
   */
  public function massageFormValues(array $values, array $original_values, array $form, FormStateInterface $form_state): ?array {
    foreach ($values as $delta => $value) {
      $shapes = $this->getChildShapes((int) $delta, $value);
      foreach ($shapes as $shapeName => $shape) {
        $shapeValue = $values[$delta][$shapeName] ?? [];
        // If the shape value is an array, continue the massage process.
        if (isset($form[$delta][$shapeName]) && is_array($shapeValue)) {
          $subform_state = SubformState::createForSubform($form[$delta][$shapeName], $form, $form_state);
          unset($shapeValue['_options']);
          $shapeOriginalValues = $original_values[$shapeName] ?? [];
          if (!is_array($shapeOriginalValues)) {
            $shapeOriginalValues = [$shapeOriginalValues];
          }
          $values[$delta][$shapeName] = $shape->massageFormValues($shapeValue, $shapeOriginalValues, $form[$delta][$shapeName], $subform_state);
        }
      }
    }
    return parent::massageFormValues($values, $original_values, $form, $form_state);
  }

  /**
   * {@inheritDoc}
   */
  public function massageFinalValues(array $values): ?array {
    // This is insane. In order to avoid unncessary complexity, sorting only
    // changes the order of elements in the dom. It is only when they are
    // submitted that we actually change the saved order. As a result, we have
    // to make sure the 'options' are assigned to the correct delta.
    // @todo change when and how the nested option map is calculated.
    $options = $this->getNestedOptionMap();
    $originalValue = $values['value'] ?? [];
    $originalOptions = $values['options'] ?? [];
    $newValue = [];
    $newOptions = [];
    foreach ($originalValue as $delta => $value) {
      if (isset($value['_weight'])) {
        $newDelta = $value['_weight'];
        unset($value['_weight']);
        $newValue[$newDelta] = $value;
        foreach ($value as $name => $val) {
          $from = $options->childKey($name, $delta);
          $to = $options->childKey($name, $newDelta);
          if (isset($originalOptions[$from])) {
            $newOptions[$to] = $originalOptions[$from];
          }
          // A row's descendants are keyed beneath it, so their options move
          // with it too. Without this a heading's per-sub-prop options stay
          // pinned to the position the row was dragged away from.
          $prefix = $from . '~';
          foreach ($originalOptions as $key => $option) {
            if (str_starts_with((string) $key, $prefix)) {
              $newOptions[$to . '~' . substr((string) $key, strlen($prefix))] = $option;
            }
          }
        }
      }
    }
    ksort($newValue);
    $newValue = array_values($newValue);
    $values['value'] = array_values($newValue + $originalValue);
    $values['options'] = $newOptions + $originalOptions;

    return $values;
  }

  /**
   * Submission handler for the "Add another item" button.
   */
  public static function addMoreSubmit(array $form, FormStateInterface $form_state) {
    $button = $form_state->getTriggeringElement();

    // Go one level up in the form, to the widgets container.
    $element = NestedArray::getValue($form, array_slice($button['#array_parents'], 0, -1));
    $count = ((int) $form_state->get($element['#id'] . '-count') ?: 0) + 1;
    $form_state->set($element['#id'] . '-count', $count);

    $form_state->setRebuild();
  }

  /**
   * Ajax callback for the "Add another item" button.
   *
   * This returns the new page content to replace the page content made obsolete
   * by the form submission.
   */
  public static function addMoreAjax(array $form, FormStateInterface $form_state) {
    $button = $form_state->getTriggeringElement();

    // Go one level up in the form, to the widgets container.
    $element = NestedArray::getValue($form, array_slice($button['#array_parents'], 0, -1));
    return $element;
  }

  /**
   * Submission handler for the "Add another item" button.
   */
  public static function removeItemSubmit(array $form, FormStateInterface $form_state) {
    $button = $form_state->getTriggeringElement();
    // #widget_parents is a form *values* path: it addresses the submitted user
    // input, not the form structure.
    $rowParents = $button['#widget_parents'];
    $parents = array_slice($rowParents, 0, -1);
    $delta = end($rowParents);

    // Go one level up in the form, to the widgets container. This must be
    // located by the button's position in the form structure, because for a
    // nested shape the value path above does not match it (the structure
    // carries an intermediate "values" key and no trailing shape name).
    // Indexing $form with the value path found nothing, so the flags below
    // were stored under a bogus key and form() never saw them — the removed
    // item simply came back. removeItemAjax() already resolves the same
    // container this way.
    $element = NestedArray::getValue($form, array_slice($button['#array_parents'], 0, -2));
    $form_state->set($element['#id'] . '-remove', $delta);

    // Decrement the count.
    $count = max(((int) $form_state->get($element['#id'] . '-count') ?: 0) - 1, 0);
    $form_state->set($element['#id'] . '-count', $count);

    // Removed the currently removed item from user input and re-index the
    // array.
    $userInput = $form_state->getUserInput();
    NestedArray::unsetValue($userInput, $rowParents);
    NestedArray::setValue($userInput, $parents, array_values(NestedArray::getValue($userInput, $parents) ?? []));
    $form_state->setUserInput($userInput);

    $form_state->setRebuild();
  }

  /**
   * Ajax callback for the "Add another item" button.
   *
   * This returns the new page content to replace the page content made obsolete
   * by the form submission.
   */
  public static function removeItemAjax(array $form, FormStateInterface $form_state) {
    $button = $form_state->getTriggeringElement();

    // Go one level up in the form, to the widgets container.
    $element = NestedArray::getValue($form, array_slice($button['#array_parents'], 0, -2));
    return $element;
  }

  /**
   * {@inheritDoc}
   */
  public function supportsFieldProperties(FieldDefinitionInterface $entityFieldDefinition, array $entityFieldProperties): bool {
    if ($entityFieldDefinition->getFieldStorageDefinition()->getCardinality() !== 1) {
      // Fields that support multiple values might be supported by child shapes.
      foreach ($this->getChildShapes() as $childShape) {
        if (!$childShape->allowFieldDefinition($entityFieldDefinition)) {
          continue;
        }
        if ($childShape->supportsFieldDefinition($entityFieldDefinition)) {
          return TRUE;
        }
        if ($childShape->supportsFieldProperties($entityFieldDefinition, $entityFieldProperties)) {
          return TRUE;
        }
      }
    }
    return parent::supportsFieldProperties($entityFieldDefinition, $entityFieldProperties);
  }

  /**
   * {@inheritDoc}
   */
  protected function getFieldDefinitionForSupportCheck(): FieldDefinitionInterface {
    if ($singlePropShape = $this->getSinglePropShape()) {
      // Use the single prop shape field definition.
      return $singlePropShape->getFieldItem()->getFieldDefinition();
    }
    return parent::getFieldDefinitionForSupportCheck();
  }

  /**
   * {@inheritDoc}
   */
  public static function onGeneration(array &$prop, array $vars, Interviewer $ir, NeoComponentPropGeneratorInterface $generator, array $parents) {
    // Only act on array props.
    if ($prop['type'] !== 'array') {
      return;
    }
    $parents[$prop['name']] = $prop['title'];
    $parentLabels = implode(' → ', ['Root'] + $parents);

    $items = [];
    $items['type'] = 'object';
    $items['title'] = $ir->ask(\sprintf('%s: Array item title', $parentLabels), 'Item', new Required());
    $items['properties'] = [];
    if ($ir->confirm(\sprintf('%s: Need component props?', $parentLabels))) {
      do {
        $objectProp = $generator->askProp($vars, $ir, $parents, ['item']);
        $items['properties'][] = $objectProp;
      } while ($ir->confirm(\sprintf('%s: Add another prop?', $parentLabels)));
    }
    $prop['examples'] = [];
    $example = [];
    foreach ($items['properties'] as $key => $p) {
      $example[$p['name']] = $p['examples'] ?? '';
      if (!empty($p['examples'])) {
        $items['properties'][$key]['examples'] = FALSE;
      }
    }
    $prop['examples'][] = $example;
    $prop['examples'][] = $example;
    $prop['items'] = $items;
  }

  /**
   * {@inheritDoc}
   */
  public static function onGenerateTwig(NeoComponentTwig $twig) {
    $twig->setPrefix([
      '{% if ' . $twig->getName() . ' %}',
      '<div>',
      '{% for item in ' . $twig->getName() . ' %}',
      '  <div>',
    ]);
    $twig->setSuffix([
      '  </div>',
      '{% endfor %}',
      '</div>',
      '{% endif %}',
    ]);
  }

}
