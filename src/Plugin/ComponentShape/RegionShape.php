<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist\Plugin\ComponentShape;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\neo_alchemist\Attribute\ComponentShape;
use Drupal\neo_alchemist\ComponentInstanceInterface;
use Drupal\neo_alchemist\Shape\ComponentShapeRegionPluginInterface;
use Drupal\neo_alchemist\ComponentSizesInterface;
use Drupal\neo_icon\IconTrait;

/**
 * Plugin implementation of the neo_component_shape.
 */
#[ComponentShape(
  prop: 'region',
  label: new TranslatableMarkup('Region'),
)]
class RegionShape extends ArrayShape implements ComponentShapeRegionPluginInterface, ComponentSizesInterface {

  use IconTrait;

  /**
   * The sizes allowed for this region.
   *
   * @var array
   */
  protected array $sizes = [];

  /**
   * Whether this region is entity-customizable.
   *
   * Set by the 'region_custom' value plugin. When TRUE and the host field does
   * not allow per-entity layout customization, entities may still manage this
   * region's components ("hybrid" mode).
   *
   * @var bool
   */
  protected bool $entityCustomizable = FALSE;

  /**
   * {@inheritDoc}
   */
  public function buildSchema($schema): array {
    $schema = parent::buildSchema($schema);
    $schema['examples'] = $schema['examples'] ?? [];
    return $schema;
  }

  /**
   * {@inheritDoc}
   */
  protected function buildValue(?Attribute $renderAttributes = NULL): mixed {
    // A region stores a flat list of child component UUIDs. They are resolved
    // into renderables by preRenderValue(). The per-item child-shape processing
    // in ArrayShape::buildValue() is intended for keyed/typed array items and
    // does not apply to region component references.
    $values = $this->buildRawValue($renderAttributes);
    return is_array($values) ? array_values($values) : [];
  }

  /**
   * {@inheritDoc}
   */
  public function allowExpanded(): bool {
    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  public function allowUnsetEmpty(): bool {
    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  public function allowRequired(): bool {
    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  protected function checkAccess(string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation === 'create_nested') {
      return AccessResult::forbidden('Cannnot nest regions within regions.');
    }
    return parent::checkAccess($operation, $account);
  }

  /**
   * {@inheritDoc}
   */
  public function allowValuePlugin(array $definition): bool {
    return in_array('region', $definition['ref_types'] ?? [], TRUE);
  }

  /**
   * {@inheritDoc}
   */
  public function setSizes(array $sizes): self {
    $this->sizes = $sizes;
    return $this;
  }

  /**
   * {@inheritDoc}
   *
   * Falls back to a `sizes` key on the prop's own schema, so a component can
   * declare what its region accepts in the *.component.yml:
   *
   * @code
   * region:
   *   type: region
   *   title: Content
   *   sizes: [xs, sm, md]
   * @endcode
   *
   * The `region_size` value plugin is the only other way to set this, and it
   * is configured from ComponentManageForm's props table — which is built from
   * getPropShapes(), i.e. TOP-LEVEL props only. A region nested inside an
   * array prop (one drop zone per repeated item — per section, per tab, per
   * accordion panel) therefore has no row in that table and no way to be
   * configured at all. Declaring the sizes in YAML covers that case, versions
   * the constraint next to the region it constrains, and keeps it an
   * author-time decision. Config still wins where it is set.
   */
  public function getSizes(): array {
    if ($this->sizes) {
      return $this->sizes;
    }
    $schema = $this->getSchema();
    return array_values(array_filter((array) ($schema['sizes'] ?? [])));
  }

  /**
   * {@inheritDoc}
   */
  public function allowSize(?string $size = NULL): bool {
    $sizes = $this->getSizes();
    if (empty($sizes)) {
      return TRUE;
    }
    return in_array($size, $sizes, TRUE);
  }

  /**
   * Flags this region as entity-customizable.
   *
   * @param bool $customizable
   *   (optional) Whether the region is entity-customizable. Defaults to TRUE.
   *
   * @return $this
   */
  public function setEntityCustomizable(bool $customizable = TRUE): self {
    $this->entityCustomizable = $customizable;
    return $this;
  }

  /**
   * Checks if this region is entity-customizable.
   *
   * @return bool
   *   TRUE if entity-customizable, FALSE otherwise.
   */
  public function isEntityCustomizable(): bool {
    return $this->entityCustomizable;
  }

  /**
   * {@inheritDoc}
   */
  protected function preRenderValue(mixed $value, Attribute $attributes): mixed {
    $value = parent::preRenderValue($value, $attributes);
    $component = $this->getComponent();
    $regionAttributes = new Attribute([
      'class' => ['neo-region'],
    ]);
    $newValues = [];
    $message = $this->t('No components have been added to this region.');
    if ($component->isInstancePreview()) {
      $message = $this->t('Component Region');
    }
    // Resolved children, keyed by their original delta. Collected in full
    // before anything is rendered: a child only knows whether it is first or
    // last once the ones that drop out are known, and toRenderable() bakes
    // that answer into the data-component attribute, so it cannot be corrected
    // afterwards.
    $children = [];
    if ($component instanceof ComponentInstanceInterface) {
      foreach ($value as $delta => $uuid) {
        $childComponent = $component->getFieldItem()->getComponent($uuid);
        if (!$childComponent) {
          continue;
        }
        // Capture the child access decision's cacheability onto this region
        // shape; it is merged into the component build via getPropValues().
        // Boolean mode would discard value-provider list/entity tags.
        $accessResult = $childComponent->access('view', NULL, TRUE);
        $this->addCacheableDependency($accessResult);
        if ($accessResult->isAllowed()) {
          $children[$delta] = $childComponent;
        }
      }
    }
    else {
      $message = $this->t('This is a region and supports adding components when used in a content field.');
      // This will happen in config scope.
      foreach ($value as $delta => $componentId) {
        /** @var \Drupal\neo_alchemist\ComponentInterface $childComponent */
        $childComponent = $this->entityTypeManager->getStorage('neo_component')->load($componentId);
        if ($childComponent) {
          $children[$delta] = $childComponent;
        }
      }
    }
    // Compared by key rather than by counting, because the deltas above stay
    // as they were in the stored order and go sparse wherever a child was
    // skipped.
    $firstDelta = array_key_first($children);
    $lastDelta = array_key_last($children);
    foreach ($children as $delta => $childComponent) {
      $newValues[$delta] = $childComponent->toRenderable($delta === $firstDelta, $delta === $lastDelta);
    }
    $value = $newValues;
    if ($component->isPreview()) {
      $data = [
        'id' => $this->id(),
        'label' => $this->getNestedTitle(),
        'custom' => $this->isEntityCustomizable(),
      ];
      $regionAttributes->setAttribute('data-region-uuid', $component->uuid() . '--' . $this->id());
      $regionAttributes->setAttribute('data-region', Json::encode($data));
      if (empty($value)) {
        if ($component->isManagePreview()) {
          // In the layout editor an empty region cannot be populated via the
          // toolbar "Add" (which targets the field root) — and focusing an
          // empty region to add to it is unreliable. Make the placeholder a
          // direct add affordance: the child frame posts the region id to the
          // parent editor, which opens the component library scoped to this
          // region. Once a component exists, the per-component add-before /
          // add-after ops carry the region parent normally.
          $value['empty'] = [
            '#type' => 'inline_template',
            '#template' => '<button type="button" data-region-add class="neo-region-add w-full text-xs p-3 bg-neutral-100 text-neutral-700 border border-dashed text-center cursor-pointer transition-colors hover:bg-neutral-200 hover:text-neutral-900">{{ icon("plus") }}{{ empty_message }}</button>',
            '#context' => [
              'empty_message' => $this->t('Add a component'),
            ],
          ];
        }
        else {
          $value['empty'] = [
            '#type' => 'inline_template',
            '#template' => '<div class="text-xs p-3 bg-neutral-100 text-neutral-700 border border-dashed text-center">{{ icon("info-circle") }}{{ empty_message }}</div>',
            '#context' => [
              'empty_message' => $message,
            ],
          ];
        }
      }
    }
    if ($value) {
      $value['#prefix'] = '<div' . ((string) $regionAttributes) . '>';
      $value['#suffix'] = '</div>';
    }
    return $value;
  }

  /**
   * {@inheritDoc}
   */
  protected function form(array $form, FormStateInterface $form_state): array {
    $form['#access'] = FALSE;
    return $form;
  }

}
