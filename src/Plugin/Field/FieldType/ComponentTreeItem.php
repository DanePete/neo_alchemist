<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist\Plugin\Field\FieldType;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\RenderableInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Theme\ComponentPluginManager;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\Core\Url;
use Drupal\neo_alchemist\ComponentInstanceInterface;
use Drupal\neo_alchemist\ComponentInterface;
use Drupal\neo_alchemist\ComponentSizesInterface;
use Drupal\neo_alchemist\EditorState\DraftConflictException;
use Drupal\neo_alchemist\EditorState\EditorHistory;
use Drupal\neo_alchemist\EditorState\SharedDraftStore;
use Drupal\neo_alchemist\EmptySectionPolicy;
use Drupal\neo_alchemist\Entity\Component;
use Drupal\neo_alchemist\Entity\ComponentFieldConfig;
use Drupal\neo_alchemist\Plugin\DataType\ComponentPropsValues;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeHydrated;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure;
use Drupal\neo_alchemist\Plugin\Field\NeoComponentTreeList;

/**
 * Plugin implementation of the 'component_tree' field type.
 *
 * @todo Implement PreconfiguredFieldUiOptionsInterface?
 * @todo How to achieve https://www.previousnext.com.au/blog/pitchburgh-diaries-decoupled-layout-builder-sprint-1-2?
 * @see https://git.drupalcode.org/project/metatag/-/blob/2.0.x/src/Plugin/Field/FieldType/MetatagFieldItem.php
 */
#[FieldType(
  id: "neo_component_tree",
  label: new TranslatableMarkup("Alchemist"),
  description: new TranslatableMarkup("Field to store Alchemist components."),
  default_formatter: "neo_component_tree",
  constraints: [
    'ValidComponentTree' => [],
  ],
  column_groups: [
    'props' => [
      'label' => new TranslatableMarkup('Component property values'),
      'translatable' => TRUE,
    ],
    'tree' => [
      'label' => new TranslatableMarkup('Component tree'),
      'translatable' => TRUE,
    ],
  ],
  cardinality: 1,
  list_class: NeoComponentTreeList::class,
)]
class ComponentTreeItem extends FieldItemBase implements RenderableInterface, ComponentSizesInterface {

  /**
   * The data definition.
   *
   * @var \Drupal\Core\Field\TypedData\FieldItemDataDefinition
   */
  protected $definition;

  /**
   * Flag to indicate if the item is a draft.
   *
   * @var bool
   */
  protected $draft = FALSE;

  /**
   * The shared-draft version this session loaded, or NULL when unguarded.
   *
   * Carried onto the item by the editor and publish forms from the hidden field
   * they round-trip, and handed to the shared draft store on write so a save
   * against a version a colleague has moved past is refused rather than
   * silently winning. NULL means the write is not version-checked — the default
   * for structural ops and non-session callers that carry no loaded version.
   *
   * @var int|null
   */
  protected ?int $loadedDraftVersion = NULL;

  /**
   * How the next draft write is named in the undo history, or NULL.
   *
   * `label` and `uuid`, set by whoever is about to write (describeStep()) and
   * consumed by that write. A write nobody described is still a step, named
   * after the layout.
   *
   * @var array|null
   */
  protected ?array $historyStep = NULL;

  /**
   * Flag to indicate if the item is in preview mode.
   *
   * @var bool
   */
  protected bool $preview = FALSE;

  /**
   * The Neo component.
   *
   * @var \Drupal\neo_alchemist\ComponentInterface[]
   */
  protected array $components = [];

  /**
   * Entity-owned instance UUIDs as a set, memoised per tree value.
   *
   * @var array|null
   *
   * @see self::getEntityOwnedUuidSet()
   */
  protected ?array $entityOwnedUuids = NULL;

  /**
   * The raw tree JSON the ownership memo was computed from.
   *
   * @var string|null
   */
  protected ?string $entityOwnedUuidsFor = NULL;

  /**
   * The custom-region anchors the ownership memo was computed from.
   *
   * @var array|null
   */
  protected ?array $entityOwnedUuidsAnchors = NULL;

  /**
   * {@inheritdoc}
   */
  public static function defaultFieldSettings() {
    return [
      'allow_custom' => FALSE,
      'sizes' => [],
      'defaults' => [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function fieldSettingsForm(array $form, FormStateInterface $form_state) {
    $element = parent::fieldSettingsForm($form, $form_state);
    $settings = $this->getSettings();

    $element['allow_custom'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Allow each entity to have its layout customized.'),
      '#default_value' => $settings['allow_custom'] ?? FALSE,
    ];

    // Turning customization off is silent and lossy-looking: the customized
    // layouts stop rendering but stay in the database, invisible. Say so
    // before the save, while it is still a choice.
    $definition = $this->getFieldDefinition();
    if (!empty($settings['allow_custom']) && $definition->getTargetBundle()) {
      $stored = \Drupal::service('neo_alchemist.inert_component_data')->countStored(
        $definition->getTargetEntityTypeId(),
        $definition->getTargetBundle(),
        $definition->getName(),
      );
      if ($stored) {
        $element['allow_custom_warning'] = [
          '#type' => 'container',
          '#states' => [
            'visible' => [
              ':input[name="settings[allow_custom]"]' => ['checked' => FALSE],
            ],
          ],
          'message' => [
            '#theme' => 'status_messages',
            '#message_list' => [
              'warning' => [
                $this->formatPlural(
                  $stored,
                  '1 entity has a customized layout. Turning this off means the default layout renders instead — the customized one is kept but never shown, and turning this back on would restore it. To delete it for good, use "Purge stored data" on this field\'s Layout page after saving.',
                  '@count entities have customized layouts. Turning this off means the default layout renders instead — the customized ones are kept but never shown, and turning this back on would restore them. To delete them for good, use "Purge stored data" on this field\'s Layout page after saving.',
                ),
              ],
            ],
          ],
        ];
      }
    }

    $element['sizes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Supported component sizes'),
      '#description' => $this->t('Select the sizes that can be assigned to regions in this field. If no sizes are selected, all sizes will be available.'),
      '#options' => self::getSizeOptions(),
      '#default_value' => $settings['sizes'] ?? [],
      '#element_validate' => [[__CLASS__, 'validateSizes']],
      '#tooltip' => FALSE,
    ];

    $element['defaults'] = [
      '#type' => 'value',
      '#value' => $settings['defaults'] ?? [],
    ];

    return $element;
  }

  /**
   * Validates the sizes selection.
   */
  public static function validateSizes(array $element, FormStateInterface $form_state) {
    $form_state->setValue($element['#parents'], array_filter($form_state->getValue($element['#parents'])));
  }

  /**
   * {@inheritdoc}
   */
  public static function fieldSettingsSummary(FieldDefinitionInterface $field_definition): array {
    $summary = parent::fieldSettingsSummary($field_definition);
    $settings = $field_definition->getSettings();
    $summary[] = new FormattableMarkup('Allow customization: @value', [
      '@value' => !empty($settings['allow_custom']) ? 'Yes' : 'No',
    ]);
    if (!empty($settings['sizes'])) {
      $sizes = self::getSizeOptions();
      $size_options = [];
      foreach ($settings['sizes'] as $size) {
        $size_options[] = $sizes[$size] ?? $size;
      }
      $summary[] = new FormattableMarkup('Supported sizes: @sizes', [
        '@sizes' => implode(', ', $size_options),
      ]);
    }
    return $summary;
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition) {
    return [
      'columns' => [
        'tree' => [
          'description' => 'The component tree structure.',
          'type' => 'json',
          'pgsql_type' => 'jsonb',
          'mysql_type' => 'json',
          'sqlite_type' => 'json',
          'not null' => FALSE,
        ],
        'props' => [
          'description' => 'The prop values for each component in the component tree.',
          'type' => 'json',
          'pgsql_type' => 'jsonb',
          'mysql_type' => 'json',
          'sqlite_type' => 'json',
          'not null' => FALSE,
        ],
      ],
      'indexes' => [],
      'foreign keys' => [
        // @todo Add the "hash" part the proposal at https://www.drupal.org/project/drupal/issues/3440578
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName() {
    return 'tree';
  }

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition) {
    $properties['tree'] = DataDefinition::create('neo_component_tree_structure')
      ->setLabel(new TranslatableMarkup('A component tree without props values.'))
      ->setRequired(TRUE);

    $properties['props'] = DataDefinition::create('neo_component_props_values')
      ->setLabel(new TranslatableMarkup('Prop values for each component in the component tree'))
      ->setRequired(TRUE);

    $properties['hydrated'] = DataDefinition::create('neo_component_tree_hydrated')
      ->setLabel(new TranslatableMarkup('The hydrated component tree: structure + props values combined — provides render tree for client side or render array for server side.'))
      ->setComputed(TRUE)
      ->setInternal(FALSE)
      ->setReadOnly(TRUE)
      ->setRequired(TRUE);

    return $properties;
  }

  /**
   * Gets the URL object for the item.
   *
   * @param string $rel
   *   The link relationship type, for example: canonical or edit-form. If none
   *   is provided, canonical is assumed, or edit-form if no canonical link
   *   exists.
   * @param array $options
   *   See \Drupal\Core\Routing\UrlGeneratorInterface::generateFromRoute() for
   *   the available options.
   *
   * @return \Drupal\Core\Url
   *   The URL object.
   *
   * @throws \Drupal\Core\Entity\EntityMalformedException
   * @throws \Drupal\Core\Entity\Exception\UndefinedLinkTemplateException
   */
  public function toUrl($rel = NULL, array $options = []): Url {
    $fieldName = $this->getFieldDefinition()->getName();
    if ($this->belongsToFieldConfig()) {
      return $this->getFieldDefinition()->toUrl($rel, $options);
    }
    $fieldKey = ComponentFieldConfig::getKeyFromFieldname($fieldName);
    return match($rel) {
      'collection' => $this->getEntity()->toUrl(),
      'preview' => $this->getEntity()->toUrl("alchemist.preview")->setRouteParameter('neo_field', $fieldKey),
      // Pass $options through so the positional library contract (before/after,
      // parent) rides as query parameters on the generated URL. See
      // ComponentFieldConfig::toUrl() for the field-config/block equivalent.
      'library' => $this->getEntity()->toUrl("alchemist.library", $options)->setRouteParameter('neo_field', $fieldKey),
      'add' => $this->getEntity()->toUrl("alchemist.add")->setRouteParameter('neo_field', $fieldKey),
      'publish' => $this->getEntity()->toUrl("alchemist.publish")->setRouteParameter('neo_field', $fieldKey),
      'revert' => $this->getEntity()->toUrl("alchemist.revert")->setRouteParameter('neo_field', $fieldKey),
      'reset' => $this->getEntity()->toUrl("alchemist.reset")->setRouteParameter('neo_field', $fieldKey),
      // The caller names the panel: ->setRouteParameter('panel', $panelId).
      'panel' => $this->getEntity()->toUrl("alchemist.panel")->setRouteParameter('neo_field', $fieldKey),
      // The caller names the direction: undo or redo.
      'history' => $this->getEntity()->toUrl("alchemist.history")->setRouteParameter('neo_field', $fieldKey),
      default => $this->getEntity()->toUrl("alchemist.manage")->setRouteParameter('neo_field', $fieldKey)
    };
  }

  /**
   * {@inheritDoc}
   */
  public function access($operation, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $account = $account ?? \Drupal::currentUser();
    if ($operation === 'publish') {
      $entity = $this->getEntity();
      $allow = $this->hasDraft();
      if (!$allow && $entity instanceof RevisionableInterface) {
        $allow = !$entity->isDefaultRevision();
      }
      $access = AccessResult::allowedIf($allow)->andIf($this->getEntity()->access('update', $account, TRUE));
    }
    else {
      $access = match(TRUE) {
        $operation === 'create' && $this->belongsToFieldConfig() => AccessResult::allowedIfHasPermission($account, 'administer ' . $this->getEntity()->getEntityTypeId() . ' fields'),
        $operation === 'create' => AccessResult::allowedIf($this->getSetting('allow_custom') || $this->getFieldDefinition()->isHybrid())->andIf($this->getEntity()->access('update', $account, TRUE)),
        $operation === 'revert' => AccessResult::allowedIf($this->hasDraft())->andIf($this->getEntity()->access('update', $account, TRUE)),
        $operation === 'reset' => AccessResult::allowedIf(!$this->belongsToFieldConfig() && !$this->getParent()->isDefault())->andIf($this->getEntity()->access('update', $account, TRUE)),
        // Purging stored entity data is a field-administration act, not an
        // edit of any one entity, and it only means anything while the field
        // is locked — that is the only mode whose rows nothing reads back.
        // Deliberately no row count here: whether data exists decides whether
        // the BUTTON shows, not whether the route is permitted.
        $operation === 'purge' => AccessResult::allowedIf(
          $this->belongsToFieldConfig()
          && !$this->getSetting('allow_custom')
          && !$this->getFieldDefinition()->isHybrid()
        )->andIf($this->getFieldDefinition()->access('update', $account, TRUE)),
        // Restructuring the tree — reordering, removing or duplicating an
        // instance — is an edit of the host entity, never a delete of it and
        // never an operation the host defines itself. Left to the default arm,
        // 'delete' would demand node-delete permission just to drop one
        // component, and 'clone' is not an entity operation at all, so the host
        // returns neutral and only accounts that bypass access entirely ever
        // see the button.
        in_array($operation, ['sort', 'delete', 'clone'], TRUE) => $this->getEntity()->access('update', $account, TRUE),
        default => $this->getEntity()->access($operation, $account, TRUE),
      };
    }
    return $return_as_object ? $access : $access->isAllowed();
  }

  /**
   * Sets the preview status of the items.
   *
   * @param bool $preview
   *   The preview status to set.
   *
   * @return $this
   *   The current instance of the component.
   */
  public function setPreview(bool $preview): self {
    $this->preview = $preview;
    return $this;
  }

  /**
   * Checks if the component is in preview mode.
   *
   * @return bool
   *   TRUE if the component is in preview mode, FALSE otherwise.
   */
  public function isPreview(): bool {
    return $this->preview;
  }

  /**
   * {@inheritdoc}
   *
   * @return \Drupal\neo_alchemist\ComponentFieldConfigInterface
   *   The field configuration.
   */
  public function getFieldDefinition() {
    return $this->definition->getFieldDefinition();
  }

  /**
   * {@inheritdoc}
   *
   * @return \Drupal\neo_alchemist\Plugin\Field\NeoComponentTreeList
   *   The field item list.
   */
  public function getParent() {
    return $this->parent;
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty() {
    // If either `tree` or `props` is not set, consider this not empty, because
    // it is not empty in a *valid* way. If considered empty, the
    // NotNullConstraintValidator would apply some magic that prevents detailed
    // validation.
    // @see \Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraintValidator::validate()
    if ($this->get('tree')->getValue() === NULL || $this->get('props')->getValue() === NULL) {
      return FALSE;
    }

    $tree = $this->get('tree')->getValue();
    return $tree === '' || $tree === Json::encode([]);
  }

  /**
   * {@inheritdoc}
   */
  public function toArray() {
    // Return the raw property values, avoid the magic of parent Map::toArray().
    // This is necessary to allow validating a component tree in detail.
    // @see \Drupal\experience_builder\Plugin\Validation\Constraint\ValidComponentTreeConstraintValidator::validate()
    return $this->values;
  }

  /**
   * The component tree structure, paired with its props companion.
   *
   * Binding the pair is what makes tree↔props parity a postcondition of every
   * operation that removes an instance, rather than a rule each call site has
   * to remember. The properties are memoised by Map::get(), so binding on
   * every access costs nothing.
   *
   * @return \Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure
   *   The bound tree structure.
   */
  protected function getTreeStructure(): ComponentTreeStructure {
    $tree = $this->get('tree');
    assert($tree instanceof ComponentTreeStructure);
    $props = $this->get('props');
    assert($props instanceof ComponentPropsValues);
    return $tree->bindProps($props);
  }

  /**
   * Reads one section's "uuid,component" tuples.
   *
   * @param string|null $parentUuid
   *   The UUID of the parent component. Defaults to the root UUID.
   * @param string|null $slot
   *   The slot within the parent component.
   *
   * @return array
   *   The tuples placed in that section.
   *
   * @throws \InvalidArgumentException
   *   Thrown when addressing a non-root parent without naming a slot.
   */
  protected function getSectionTuples(?string $parentUuid, ?string $slot): array {
    if ($parentUuid !== ComponentTreeStructure::ROOT_UUID && $slot === NULL) {
      throw new \InvalidArgumentException('When addressing a non-root parent, a slot is required.');
    }
    if (empty($parentUuid)) {
      $parentUuid = ComponentTreeStructure::ROOT_UUID;
    }
    return $this->getTreeStructure()->getComponentsBySection($parentUuid, $slot);
  }

  /**
   * Lists every instance placed in a section, resolvable or not.
   *
   * The sibling of ::toOptions(), and the one reorder callers want.
   * ::toOptions() is a labelling concern: it can only offer a row for an
   * instance whose `neo_component` config still loads, so it necessarily
   * omits broken ones. Using it as the source of ordering made a
   * presentation-layer decision into a data change.
   *
   * @param string|null $parentUuid
   *   The UUID of the parent component. Defaults to the root UUID.
   * @param string|null $slot
   *   The slot within the parent component.
   *
   * @return string[]
   *   The placed component instance UUIDs, in section order.
   */
  public function getPlacedUuids(?string $parentUuid = ComponentTreeStructure::ROOT_UUID, ?string $slot = NULL): array {
    return array_column($this->getSectionTuples($parentUuid, $slot), 'uuid');
  }

  /**
   * Generates an array of options for a given parent UUID.
   *
   * This method retrieves the component tree structure and iterates through the
   * components associated with the specified parent UUID. It loads each
   * component and adds its label to the options array.
   *
   * Instances whose component config no longer loads have no label and are
   * therefore absent from the result. That makes this a labelling helper and
   * nothing more — use ::getPlacedUuids() when the question is what is placed.
   *
   * @param string|null $parentUuid
   *   The UUID of the parent component. Defaults to the root UUID.
   * @param string|null $slot
   *   The slot within the parent component. If provided, only components within
   *   that slot will be included.
   *
   * @return array
   *   An associative array where the keys are component UUIDs and the values
   *   are component labels.
   */
  public function toOptions(?string $parentUuid = ComponentTreeStructure::ROOT_UUID, ?string $slot = NULL) {
    $options = [];
    foreach ($this->getSectionTuples($parentUuid, $slot) as $data) {
      $instance = $this->getComponent($data['uuid']);
      if ($instance) {
        $options[$data['uuid']] = $instance->label();
      }
    }
    return $options;
  }

  /**
   * Checks if the item belongs to a field config.
   *
   * @return bool
   *   TRUE if the item belongs to an actual entity, FALSE otherwise.
   */
  public function belongsToFieldConfig(): bool {
    return $this->getParent()->belongsToFieldConfig();
  }

  /**
   * Checks if the item is the default value.
   *
   * @return bool
   *   TRUE if the item is the default value, FALSE otherwise.
   */
  protected function isDefault(): bool {
    return $this->getParent()->isDefault();
  }

  /**
   * Retrieves the class name of the component instance.
   *
   * @return string
   *   The fully qualified class name of the component instance.
   */
  protected function getComponentInstanceClass(): string {
    if ($this->belongsToFieldConfig()) {
      return 'Drupal\neo_alchemist\Entity\ComponentField';
    }
    return 'Drupal\neo_alchemist\Entity\ComponentEntity';
  }

  /**
   * Create a new component instance.
   *
   * @param \Drupal\neo_alchemist\ComponentInterface $neoComponent
   *   The Neo component.
   * @param string|null $parentUuid
   *   The parent UUID.
   * @param string|null $slot
   *   The slot.
   *
   * @return \Drupal\neo_alchemist\ComponentInstanceInterface
   *   The component instance.
   */
  public function createComponent(ComponentInterface $neoComponent, ?string $parentUuid = NULL, ?string $slot = NULL): ComponentInstanceInterface {
    $value = $neoComponent->toArray();
    // Clear UUID so that a new one will be generated on creation.
    $value['uuid'] = NULL;
    $value['fieldItem'] = $this;
    $entity_class = $this->getComponentInstanceClass();
    $instance = new $entity_class($value, 'neo_component');
    if ($parentUuid && $slot) {
      $instance->setParent($parentUuid, $slot);
    }
    $instance->enforceIsNew();
    return $instance;
  }

  /**
   * Clone a component instance along with its children.
   *
   * @param \Drupal\neo_alchemist\ComponentInstanceInterface $component
   *   The component instance to clone.
   *
   * @return $this
   *   The current instance of the component tree item.
   */
  public function cloneComponent(ComponentInstanceInterface $component): ComponentInstanceInterface {
    $tree = $this->getTreeStructure();
    $parentUuid = $component->getParentUuid();
    $slot = $component->getParentSlot();
    $cloned = $this->createComponent($component, $parentUuid, $slot);
    $this->addComponent($cloned->uuid(), $cloned->id(), $component->getValues(), $parentUuid, $slot);
    $this->moveComponent($cloned->uuid(), $component->uuid(), 'after', $parentUuid, $slot);

    // Clone the full subtree from a one-time snapshot of the tree. The
    // snapshot is safe because every clone gets a fresh uuid, so the adds
    // below never touch the source sections being iterated. Reading the
    // source's own sections (rather than getComponentsBySection() with the
    // slot the source happens to SIT IN) is what keeps each child in its own
    // slot — the old lookup threw whenever the two slot names differed and
    // only ever cloned one level, silently dropping grandchildren.
    $this->cloneComponentChildren($tree->getTree(), $component->uuid(), $cloned->uuid());

    return $cloned;
  }

  /**
   * Recursively clones a component's children under a cloned parent.
   *
   * @param array $treeData
   *   A decoded snapshot of the tree, taken before any clones were added.
   * @param string $sourceUuid
   *   The uuid of the component whose children are being cloned.
   * @param string $targetUuid
   *   The uuid of the freshly cloned parent receiving the copies.
   */
  protected function cloneComponentChildren(array $treeData, string $sourceUuid, string $targetUuid): void {
    foreach (ComponentTreeStructure::collectChildTuples($treeData, $sourceUuid) as $slotName => $tuples) {
      foreach ($tuples as $tuple) {
        $childUuid = $tuple['uuid'];
        $child = $this->getComponent($childUuid);
        if (!$child) {
          continue;
        }
        $clonedChild = $this->createComponent($child, $targetUuid, $slotName);
        $this->addComponent($clonedChild->uuid(), $clonedChild->id(), $child->getValues(), $targetUuid, $slotName);
        $this->cloneComponentChildren($treeData, $childUuid, $clonedChild->uuid());
      }
    }
  }

  /**
   * Add a component to the component tree.
   *
   * @param string $uuid
   *   The UUID of the component instance.
   * @param string $neoComponentId
   *   The ID of the component.
   * @param array $propValues
   *   The prop values for the component instance.
   * @param string $parentUuid
   *   The UUID of the parent component instance.
   * @param string|null $slot
   *   The slot ID when not appending to the root.
   *
   * @return $this
   */
  public function addComponent(string $uuid, string $neoComponentId, array $propValues = [], string $parentUuid = ComponentTreeStructure::ROOT_UUID, $slot = NULL): self {
    $propValues = $this->normalizePropValues($neoComponentId, $propValues);
    $this->getTreeStructure()->addComponent($uuid, $neoComponentId, $parentUuid, $slot, $propValues);
    return $this;
  }

  /**
   * Retrieves a Neo component instance.
   *
   * @param string $uuid
   *   The UUID.
   *
   * @return \Drupal\neo_alchemist\ComponentInstanceInterface|null
   *   The Neo component instance.
   */
  public function getComponent(string $uuid): ?ComponentInstanceInterface {
    $key = $uuid . ':' . $this->getParent()->getScope();
    if (!isset($this->components[$key])) {
      $tree = $this->getTreeStructure();
      $props = $this->get('props');
      assert($props instanceof ComponentPropsValues);
      $id = $tree->getComponentId($uuid);
      if ($id) {
        $neoComponent = Component::load($id);
        if ($neoComponent) {
          $value = $neoComponent->toArray();
          $value['uuid'] = $uuid;
          $value['fieldItem'] = $this;
          $value['values'] = $props->getComponentPropsSources($uuid);
          $entity_class = $this->getComponentInstanceClass();
          $instance = new $entity_class($value, 'neo_component');
          $instance->setParent($tree->getComponentParentUuid($uuid), $tree->getComponentSlot($uuid));
          $instance->setPreview($this->isPreview());
        }
      }
      $this->components[$key] = $instance ?? NULL;
    }
    return $this->components[$key];
  }

  /**
   * Retrieves the component instances.
   *
   * @param string $parentUuid
   *   The UUID of the parent section. Defaults to the root section.
   *
   * @return \Drupal\neo_alchemist\ComponentInstanceInterface[]
   *   An array of component instances.
   */
  public function getComponents(string $parentUuid = ComponentTreeStructure::ROOT_UUID): array {
    $components = [];
    foreach ($this->getTreeStructure()->getComponentsBySection($parentUuid) as $data) {
      if ($component = $this->getComponent($data['uuid'])) {
        $components[$data['uuid']] = $component;
      }
    }
    return $components;
  }

  /**
   * Checks if the component with the given UUID exists in the tree.
   *
   * @param string $uuid
   *   The UUID of the component to check.
   *
   * @return bool
   *   TRUE if the component exists in the tree, FALSE otherwise.
   */
  public function hasComponent(string $uuid): bool {
    return in_array($uuid, $this->getTreeStructure()->getComponentInstanceUuids());
  }

  /**
   * Reorders the components within a section of the tree structure.
   *
   * Permutes only the UUIDs it is given; anything else placed in the section
   * keeps its position. Replaces the destructive `sortComponents()`, which
   * rebuilt the section from the supplied list and so could delete an
   * instance the caller merely failed to mention.
   *
   * @param array $componentInstanceIds
   *   The component instance UUIDs to permute, in their new relative order.
   * @param string $parentUuid
   *   (optional) The UUID of the parent component. Defaults to the root UUID.
   * @param mixed $slot
   *   (optional) The slot within the parent component where the components
   *   should be reordered.
   *
   * @see \Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure::reorderComponents()
   */
  public function reorderComponents(array $componentInstanceIds, string $parentUuid = ComponentTreeStructure::ROOT_UUID, $slot = NULL): self {
    if (empty($parentUuid)) {
      $parentUuid = ComponentTreeStructure::ROOT_UUID;
    }
    $this->getTreeStructure()->reorderComponents($componentInstanceIds, $parentUuid, $slot);
    return $this;
  }

  /**
   * Moves a component to a position in its own container or another one.
   *
   * @param string $uuid
   *   The UUID of the component to move.
   * @param string|null $parentUuid
   *   The UUID of the target container's owner; NULL or empty for the root.
   * @param string|null $slot
   *   The target slot (the region's shape id). Required unless the root.
   * @param string|null $siblingUuid
   *   A component in the target container to place it next to; without one
   *   it goes at the end.
   * @param string $position
   *   Where it goes next to the sibling: 'before' or 'after'.
   *
   * @return bool
   *   TRUE when it moved; FALSE for a move the tree refuses (into itself).
   *
   * @see \Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure::relocateComponent()
   */
  public function relocateComponent(string $uuid, ?string $parentUuid = NULL, ?string $slot = NULL, ?string $siblingUuid = NULL, string $position = 'after'): bool {
    return $this->getTreeStructure()->relocateComponent($uuid, $parentUuid ?: ComponentTreeStructure::ROOT_UUID, $slot ?: NULL, $siblingUuid ?: NULL, $position);
  }

  /**
   * Moves a component to a new position within the component tree.
   *
   * @param string $uuid
   *   The UUID of the component to move.
   * @param string $positionUuid
   *   The UUID of the component that determines the new position.
   * @param string $position
   *   The position relative to the $positionUuid component. Can be 'before' or
   *   'after'. Defaults to 'after'.
   * @param string $parentUuid
   *   The UUID of the parent component. Defaults to the root UUID.
   * @param mixed $slot
   *   An optional slot identifier.
   *
   * @return self
   *   Returns the current instance for method chaining.
   */
  public function moveComponent(string $uuid, string $positionUuid, string $position = 'after', string $parentUuid = ComponentTreeStructure::ROOT_UUID, $slot = NULL): self {
    $componentInstanceIds = $this->getTreeStructure()->getComponentInstanceUuids($parentUuid, $slot);
    if (in_array($uuid, $componentInstanceIds)) {
      // Remove the UUID from its current position.
      $componentInstanceIds = array_values(array_diff($componentInstanceIds, [$uuid]));

      if ($position === 'before') {
        $beforeIndex = array_search($positionUuid, $componentInstanceIds);
        if ($beforeIndex !== FALSE) {
          $componentInstanceIds = array_merge(
            array_slice($componentInstanceIds, 0, $beforeIndex),
            [$uuid],
            array_slice($componentInstanceIds, $beforeIndex)
          );
        }
      }
      elseif ($position === 'after') {
        $afterIndex = array_search($positionUuid, $componentInstanceIds);
        if ($afterIndex !== FALSE) {
          $componentInstanceIds = array_merge(
            array_slice($componentInstanceIds, 0, $afterIndex + 1),
            [$uuid],
            array_slice($componentInstanceIds, $afterIndex + 1)
          );
        }
      }
      $this->reorderComponents($componentInstanceIds, $parentUuid, $slot);
    }
    return $this;
  }

  /**
   * Update the prop values for a component instance.
   *
   * @param string $uuid
   *   The UUID of the component instance.
   * @param array $propValues
   *   The prop values for the component instance.
   *
   * @return $this
   */
  public function updateComponent(string $uuid, array $propValues): self {
    $propValues = $this->normalizePropValues($this->getTreeStructure()->getComponentId($uuid), $propValues);
    $props = $this->get('props');
    assert($props instanceof ComponentPropsValues);
    $props->setComponent($uuid, $propValues);
    return $this;
  }

  /**
   * Converts raw prop values written in code into their stored form.
   *
   * Values already in stored form, which is every write the editor makes,
   * return untouched without loading the component.
   *
   * @param string|null $neoComponentId
   *   The placed component's id, NULL when the instance is not in the tree.
   * @param array $propValues
   *   The placement's values.
   *
   * @return array
   *   The values, with raw props converted.
   *
   * @throws \InvalidArgumentException
   *   When a raw prop cannot be stored.
   *
   * @see \Drupal\neo_alchemist\ComponentPropValueNormalizer
   */
  protected function normalizePropValues(?string $neoComponentId, array $propValues): array {
    /** @var \Drupal\neo_alchemist\ComponentPropValueNormalizer $normalizer */
    $normalizer = \Drupal::service('neo_alchemist.prop_value_normalizer');
    if (!$normalizer->hasRawProps($propValues)) {
      return $propValues;
    }
    $component = $neoComponentId ? Component::load($neoComponentId) : NULL;
    if (!$component) {
      throw new \InvalidArgumentException(sprintf('Cannot convert raw prop values: component "%s" does not exist.', $neoComponentId ?? ''));
    }
    return $normalizer->normalize($component, $propValues);
  }

  /**
   * Remove a component from the component tree.
   *
   * The tree owns the pair, so the descendant subtree and every descendant's
   * prop values go with the instance as a postcondition.
   *
   * Preserve is the policy an editing session wants: a creator who empties a
   * region has made a decision, and hybrid storage reads an empty flagged slot
   * as exactly that. Collapse belongs to the config-scope paths, where the
   * structure validator rejects an empty slot outright.
   *
   * @param string $uuid
   *   The UUID of the component instance.
   *
   * @return $this
   *
   * @see \Drupal\neo_alchemist\EmptySectionPolicy
   */
  public function removeComponent(string $uuid): self {
    $this->getTreeStructure()->removeComponent($uuid, EmptySectionPolicy::Preserve);
    return $this;
  }

  /**
   * Resets the components by setting the parent value to NULL.
   *
   * @return self
   *   The current instance of the class for method chaining.
   */
  public function resetComponents(): self {
    $this->getParent()->setValue(NULL);
    return $this;
  }

  /**
   * Saves the components.
   *
   * When saving existing entities, the entity is assumed to be complete,
   * partial updates of entities are not supported.
   *
   * @return int
   *   Either SAVED_NEW or SAVED_UPDATED, depending on the operation performed.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   In case of failures an exception is thrown.
   */
  public function saveComponents(): int {
    // Remove non-existing components.
    $tree = $this->getTreeStructure();

    foreach ($tree->getComponentInstanceUuids() as $uuid) {
      if (!$this->getComponent($uuid)) {
        $this->removeComponent($uuid);
      }
    }

    if ($this->belongsToFieldConfig()) {
      return (int) $this->getFieldDefinition()->setComponentValuesFromFieldItem($this)->save();
    }
    else {
      if ($this->isDraft()) {
        // Every layout draft write is an undo step: what the layout was just
        // before it, and the version it was at.
        $drafts = $this->getSharedDraftStore();
        $before = $drafts->get($this) ?? $this->savedValue();
        if ($this->getEditorHistory()->sameLayout($before, $this->getValue())) {
          // Nothing changed, so nothing is written: the inspector applies as
          // the author moves on, and a word typed and taken out again must
          // not leave a draft (or move the version on) behind it.
          $this->historyStep = NULL;
          return SAVED_UPDATED;
        }
        $versionBefore = $drafts->version($this);
        $drafts->set($this, $this->getValue(), $this->loadedDraftVersion);
        $step = $this->historyStep ?? ['label' => (string) $this->t('Edit layout'), 'uuid' => NULL];
        $this->historyStep = NULL;
        $this->getEditorHistory()->record($this, $before, $versionBefore, $step['label'], $step['uuid']);
        return SAVED_UPDATED;
      }
      // Editor panels' drafted data goes live with the layout, so it is read
      // before the delete below consumes the draft. The delete is the version
      // guard: a refused (stale) publish throws there, before any panel has
      // touched the entity and before anything is saved.
      $panelData = $this->getSharedDraftStore()->panels($this);
      $this->getSharedDraftStore()->delete($this, $this->loadedDraftVersion);
      $this->getEditorHistory()->clear($this);
      $entity = $this->getEntity();
      $fieldName = $this->getFieldDefinition()->getName();
      $list = $this->getParent();
      if ($entity->get($fieldName) !== $list) {
        // This item belongs to a detached copy created by the route param
        // converter (typically carrying a committed draft): carry the copy's
        // value onto the entity before persisting. A hybrid list flagged as
        // default (reset) syncs as NULL so the entity returns to the field
        // default — its value holds the default layout, which must not be
        // persisted as entity-owned. Everything else syncs the list value
        // (empty after a non-hybrid reset).
        $empty = $this->isHybridScope() && $this->isDefault();
        $entity->set($fieldName, $empty ? NULL : $list->getValue(), FALSE);
      }
      if ($panelData && $entity instanceof ContentEntityInterface) {
        \Drupal::service('plugin.manager.neo_alchemist_panel')->publish($this, $entity, $panelData, \Drupal::currentUser());
      }
      if ($entity instanceof EntityChangedInterface) {
        // Update the changed time to ensure that the entity is marked as
        // updated.
        $entity->setChangedTime(\Drupal::time()->getRequestTime());
      }
      return (int) $entity->save();
    }
  }

  /**
   * Names the next draft write in the undo history.
   *
   * @param string|\Stringable $label
   *   What the write does, as Undo and Redo name it ("Delete Hero S5").
   * @param string|null $uuid
   *   The component it acts on, selected again after undo and redo.
   * @param bool $overwrite
   *   (optional) FALSE keeps a name a caller further out already gave the
   *   write: a clone saves through the instance, which would otherwise name
   *   it an add. Defaults to TRUE.
   *
   * @return self
   *   The current instance for chaining.
   */
  public function describeStep(string|\Stringable $label, ?string $uuid = NULL, bool $overwrite = TRUE): self {
    if ($overwrite || $this->historyStep === NULL) {
      $this->historyStep = ['label' => (string) $label, 'uuid' => $uuid];
    }
    return $this;
  }

  /**
   * The layout as saved, before any draft: what the editor opens with none.
   *
   * Read from storage, the way the route param converter reads it (the latest
   * revision, an empty item for an empty field): the entity this item hangs
   * off may already carry the edit, once a form round-trip has rebuilt it.
   *
   * @return array
   *   The saved item value.
   *
   * @see \Drupal\neo_alchemist\Routing\FieldParamConverter::convert()
   */
  public function savedValue(): array {
    $entity = $this->getEntity();
    if ($entity->isNew()) {
      return [];
    }
    $storage = \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId());
    // Clears the static entity and revision caches before it loads.
    $saved = $storage->loadUnchanged($entity->id());
    if ($storage instanceof RevisionableStorageInterface && $entity->getEntityType()->isRevisionable()) {
      $latest = $storage->getLatestRevisionId($entity->id());
      if ($latest !== NULL && $saved instanceof RevisionableInterface && $saved->getRevisionId() !== $latest) {
        $saved = $storage->loadRevision($latest);
      }
    }
    if (!$saved instanceof FieldableEntityInterface) {
      return [];
    }
    $list = clone $saved->get($this->getFieldDefinition()->getName());
    if ($list->isEmpty()) {
      $list->appendItem([]);
    }
    return $list->first()->getValue();
  }

  /**
   * Checks if the current item has a draft version.
   *
   * Draft existence is owned by the shared draft store: this is a thin
   * read-through predicate over it, kept on the item because the draft-mode
   * flow and the access checks consult it. Whether a draft is stored — and the
   * rule that a config-scope item never has one — lives in the store, not here.
   *
   * @return bool
   *   TRUE if the item has a draft version, FALSE otherwise.
   */
  public function hasDraft(): bool {
    return $this->getSharedDraftStore()->has($this);
  }

  /**
   * The shared draft's current version.
   *
   * A read-through to the store, kept on the item because the editor and
   * publish forms embed it as the version the session loaded and round-trip it
   * back on save. The store owns the counter; this is only how the forms reach
   * it without holding the store themselves.
   *
   * @return int
   *   The current draft version, or 0 when no draft is stored.
   */
  public function draftVersion(): int {
    return $this->getSharedDraftStore()->version($this);
  }

  /**
   * The shared draft's last editor, or NULL when no draft is stored.
   *
   * A read-through to the store, kept on the item so the layout editor's
   * presence indicator ("@editor edited this @time ago") reads the shared
   * artifact through the same item the rest of the editor holds, rather than
   * reaching for the store itself. The store owns the metadata; this is only
   * how the surface reaches it.
   *
   * @return int|null
   *   The last editor's user id, or NULL when no draft is stored.
   */
  public function draftLastEditor(): ?int {
    return $this->getSharedDraftStore()->lastEditor($this);
  }

  /**
   * The shared draft's last-modified timestamp, or NULL when none is stored.
   *
   * A read-through to the store, paired with draftLastEditor() to drive the
   * layout editor's presence indicator — the "how recently" half of who else
   * has been in the draft.
   *
   * @return int|null
   *   The last-modified Unix timestamp, or NULL when no draft is stored.
   */
  public function draftLastModified(): ?int {
    return $this->getSharedDraftStore()->lastModified($this);
  }

  /**
   * The shared draft's accumulated contributor user ids.
   *
   * A read-through to the store, kept on the item so the publish confirmation
   * can name the other contributors before releasing the draft as a whole. The
   * set is cleared with the record on publish, discard and revert, so publish
   * never names a contributor from an already-released cycle.
   *
   * @return int[]
   *   The contributor user ids in first-write order, empty when no draft is
   *   stored.
   */
  public function draftContributors(): array {
    return $this->getSharedDraftStore()->contributors($this);
  }

  /**
   * The conflict a save carrying $loadedVersion would hit, or NULL if clear.
   *
   * The read-only pre-check the publish form runs while validating, so a stale
   * publish is refused with a form-level error rather than throwing mid-submit
   * (the component form checks the layout: draftLayoutConflict()). It delegates
   * to the store, which owns the comparison and the last-editor attribution the
   * write-time guard uses too.
   *
   * @param int|null $loadedVersion
   *   The draft version the session loaded, or NULL for no check.
   *
   * @return \Drupal\neo_alchemist\EditorState\DraftConflictException|null
   *   The refusal a save would raise, or NULL when the save would be clear.
   */
  public function draftConflict(?int $loadedVersion): ?DraftConflictException {
    return $this->getSharedDraftStore()->conflict($this, $loadedVersion);
  }

  /**
   * The draft layout's own version, which only a layout write moves.
   *
   * What the component form round-trips: a panel's write (the SEO scores
   * after every layout write) moves draftVersion() but not this, so it never
   * makes an open form stale.
   *
   * @return int
   *   The current layout version, or 0 when no draft is stored.
   */
  public function draftLayoutVersion(): int {
    return $this->getSharedDraftStore()->layoutVersion($this);
  }

  /**
   * As draftConflict(), for a layout save carrying the layout version.
   *
   * @param int|null $loadedVersion
   *   The layout version the session loaded, or NULL for no check.
   *
   * @return \Drupal\neo_alchemist\EditorState\DraftConflictException|null
   *   The refusal a layout save would raise, or NULL when it would be clear.
   */
  public function draftLayoutConflict(?int $loadedVersion): ?DraftConflictException {
    return $this->getSharedDraftStore()->layoutConflict($this, $loadedVersion);
  }

  /**
   * Carries the version this session loaded onto the item for the next write.
   *
   * The save path hands this to the shared draft store, which refuses the write
   * when the stored version has moved past it: a draft save compares it with
   * the layout version (draftLayoutVersion()), a publish with the draft's
   * (draftVersion()). Passing NULL leaves the write unguarded: a structural op
   * with no form round-trip, or a non-session caller.
   *
   * @param int|null $version
   *   The loaded version, or NULL to leave the next write unguarded.
   *
   * @return self
   *   The current instance for chaining.
   */
  public function carryDraftVersion(?int $version): self {
    $this->loadedDraftVersion = $version;
    return $this;
  }

  /**
   * Enforces the current item as a draft.
   *
   * @param bool $enforce
   *   (optional) Whether to enforce the item as a draft. Defaults to TRUE.
   *
   * @return self
   *   The current instance for chaining.
   */
  public function enforceAsDraft(bool $enforce = TRUE): self {
    $this->draft = $enforce;
    if ($enforce) {
      if ($draftValue = $this->getSharedDraftStore()->get($this)) {
        $list = $this->getParent();
        if ($this->isHybridScope()) {
          // Normalize the stashed draft against the current field default
          // layout so structural changes made since the draft was stashed
          // (e.g. a header edit or a new footer) are reflected immediately.
          $draftValue = $list->composeHybridItemValue($draftValue);
        }
        $this->setValue($draftValue);
      }
    }
    return $this;
  }

  /**
   * Checks if the current item is a draft.
   *
   * @return bool
   *   TRUE if the item is a draft, FALSE otherwise.
   */
  public function isDraft(): bool {
    return $this->draft;
  }

  /**
   * {@inheritdoc}
   */
  public function setValue($values, $notify = TRUE): void {
    // This field type does not want either:
    // - the parent FieldItemBase::setValue()'s behavior, which assigns $values
    //   to the first property if $values is not an array.
    // - the grandparent Map::setValue() removes key-value pairs from
    //   $this->values that are assigned to a n on-computed property.
    // Both of those behaviors prevent strict validation. Instead, perform *no*
    // magic transformations, just respect the `tree` and `props` key-value
    // pairs, if they are provided.
    if (is_array($values)) {
      // Store the exact values passed in to be assigned to the contained
      // properties.
      $this->values = $values;
      // Assign the values to the contained properties.
      // Both are JSON objects keyed by uuid. An empty PHP array would encode
      // as a JSON list (`[]`), which the props property rejects: a field
      // default whose components were all deleted ends up exactly like that.
      if (array_key_exists('tree', $values)) {
        if (is_array($values['tree'])) {
          $values['tree'] = $values['tree'] === [] ? '{}' : Json::encode($values['tree']);
        }
        $this->set('tree', $values['tree'], FALSE);
      }
      if (array_key_exists('props', $values)) {
        if (is_array($values['props'])) {
          $values['props'] = $values['props'] === [] ? '{}' : Json::encode($values['props']);
        }
        $this->set('props', $values['props'], FALSE);
      }
    }

    // If they are missing, fall back to the default value of the non-computed
    // properties `tree` and `props`. This avoids a *repeated* validation error:
    // if there already is a validation error for a missing key, another
    // validation error for an invalid value is not helpful.
    // @see \Drupal\experience_builder\Plugin\Validation\Constraint\ValidComponentTreeConstraintValidator
    foreach ($this->getProperties(FALSE) as $property_name => $property) {
      if (!is_array($values) || !array_key_exists($property_name, $values)) {
        $property->applyDefaultValue(FALSE);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(): void {
    $tree = $this->getTreeStructure();
    $props = $this->get('props');
    assert($props instanceof ComponentPropsValues);

    // Belt and braces. Parity is a postcondition of every tree operation that
    // adds or removes an instance, so reaching this is a bug in a caller that
    // assembled a value by hand rather than through the seam — which is why it
    // stays an exception rather than a repair.
    // @see \Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure
    $componentInstanceIds = $tree->getComponentInstanceUuids();
    if (array_intersect($componentInstanceIds, $props->getComponentInstanceUuids()) !== $componentInstanceIds) {
      throw new \LogicException(sprintf(
        'The component UUIDs in the tree and props values do not match. Tree-only UUIDs: %s. This value was assembled without going through ComponentTreeStructure, which maintains the pair.',
        implode(', ', array_diff($componentInstanceIds, $props->getComponentInstanceUuids())) ?: '(none)',
      ));
    }
  }

  /**
   * Check if a component has props.
   *
   * @param string $component_id
   *   A Component config entity ID.
   *
   * @return bool
   *   TRUE if the component has props, FALSE otherwise.
   */
  protected static function componentHasProps(string $component_id): bool {
    $component_manager = \Drupal::service(ComponentPluginManager::class);
    $component = $component_manager->find($component_id);
    return !empty($component->metadata->schema['properties']);
  }

  /**
   * {@inheritdoc}
   */
  public function toRenderable(): array {
    $hydrated = $this->get('hydrated');
    assert($hydrated instanceof ComponentTreeHydrated);
    return $hydrated->toRenderable();
  }

  /**
   * Renders one component instance of this tree, as the full tree would.
   *
   * @param string $uuid
   *   The component instance uuid.
   *
   * @return array
   *   The render array, empty when the instance would not render.
   *
   * @see \Drupal\neo_alchemist\Plugin\DataType\ComponentTreeHydrated::renderComponent()
   */
  public function renderComponent(string $uuid): array {
    $hydrated = $this->get('hydrated');
    assert($hydrated instanceof ComponentTreeHydrated);
    return $hydrated->renderComponent($uuid);
  }

  /**
   * Gets the shared draft store.
   *
   * The field item is not a service — it is created by the field system — so it
   * reaches the store the way it reaches state: through the container. All
   * draft storage, key derivation and cache-tag invalidation live behind the
   * store, so the item never constructs a key or invalidates a tag by hand.
   *
   * @return \Drupal\neo_alchemist\EditorState\SharedDraftStore
   *   The shared draft store.
   */
  protected function getSharedDraftStore(): SharedDraftStore {
    return \Drupal::service('neo_alchemist.shared_draft_store');
  }

  /**
   * Gets the undo history, reached through the container like the draft store.
   *
   * @return \Drupal\neo_alchemist\EditorState\EditorHistory
   *   The editor history.
   */
  protected function getEditorHistory(): EditorHistory {
    return \Drupal::service('neo_alchemist.editor_history');
  }

  /**
   * {@inheritDoc}
   */
  public function setSizes(array $sizes): self {
    $settings['sizes'] = $sizes;
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function getSizes(): array {
    $settings = $this->getSettings();
    return $settings['sizes'] ?? [];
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
   * Checks whether this item is a hybrid field's value on an actual entity.
   *
   * The predicate lives on the list, but callers hold an item — which is why
   * it was hand-rolled as `!belongsToFieldConfig() && …->isHybrid()` in five
   * places, each of which would fatal on a field definition that is not a
   * ComponentFieldConfig. Ask instead.
   *
   * @return bool
   *   TRUE when hybrid and entity scope, FALSE otherwise.
   */
  public function isHybridScope(): bool {
    $list = $this->getParent();
    return $list instanceof NeoComponentTreeList && $list->isHybridScope();
  }

  /**
   * Gets the UUIDs of the entity-owned component instances (hybrid mode).
   *
   * Entity-owned instances are the components living inside the field's
   * entity-customizable regions, including nested descendants. Everything
   * else in the tree is inherited from the field default layout.
   *
   * @return string[]
   *   The entity-owned component instance UUIDs.
   */
  public function getEntityOwnedUuids(): array {
    return array_keys($this->getEntityOwnedUuidSet());
  }

  /**
   * The entity-owned UUIDs as a set, memoised per tree value.
   *
   * The editor chrome asks several access questions per instance while
   * rendering a layout, and each one used to re-decode the tree JSON and
   * re-walk the whole ownership closure. Ownership is a property of the value,
   * so compute it once per value: the raw JSON is the cache key, which means a
   * tree written since the last call recomputes without any explicit
   * invalidation.
   *
   * @return array
   *   TRUE values keyed by entity-owned component instance UUID.
   */
  protected function getEntityOwnedUuidSet(): array {
    // Ownership is a function of both inputs, and the anchors can move
    // mid-request: a field-scope save rewrites the defaults on the shared,
    // EntityFieldManager-cached definition and drops its anchor memo. Keying
    // on the tree alone would keep answering from the layout as it was.
    $raw = (string) ($this->get('tree')->getValue() ?? '');
    $anchors = $this->getFieldDefinition()->getCustomRegions();
    if ($this->entityOwnedUuids !== NULL && $this->entityOwnedUuidsFor === $raw && $this->entityOwnedUuidsAnchors === $anchors) {
      return $this->entityOwnedUuids;
    }
    $owned = [];
    if ($anchors) {
      $tree = Json::decode($raw) ?: [];
      $owned = array_fill_keys(ComponentTreeStructure::collectAnchorClosure($tree, $anchors), TRUE);
    }
    $this->entityOwnedUuidsFor = $raw;
    $this->entityOwnedUuidsAnchors = $anchors;
    return $this->entityOwnedUuids = $owned;
  }

  /**
   * Checks if an instance is inherited from the field default layout.
   *
   * Only meaningful in hybrid mode on an actual entity; every instance that
   * is not entity-owned is inherited.
   *
   * @param string $uuid
   *   The component instance UUID.
   *
   * @return bool
   *   TRUE when the instance is inherited, FALSE when entity-owned.
   */
  public function isInheritedInstance(string $uuid): bool {
    return !isset($this->getEntityOwnedUuidSet()[$uuid]);
  }

  /**
   * Checks if a tree section may be customized per entity (hybrid mode).
   *
   * A section is customizable when it is a flagged custom region of the field
   * default layout, or any region inside an entity-owned component.
   *
   * @param string|null $parentUuid
   *   The parent component instance UUID, or NULL/root for the tree root.
   * @param string|null $slot
   *   The region shape ID within the parent.
   *
   * @return bool
   *   TRUE when the section is entity-customizable, FALSE otherwise.
   */
  public function isCustomTarget(?string $parentUuid, ?string $slot): bool {
    if (!$parentUuid || $parentUuid === ComponentTreeStructure::ROOT_UUID) {
      return FALSE;
    }
    $anchors = $this->getFieldDefinition()->getCustomRegions();
    if (isset($anchors[$parentUuid])) {
      return $slot && in_array($slot, $anchors[$parentUuid]['slots'], TRUE);
    }
    // Any region inside an entity-owned component is freely editable.
    return !$this->isInheritedInstance($parentUuid);
  }

  /**
   * Gets the size options.
   *
   * @return array
   *   An array of size options.
   */
  public static function getSizeOptions(): array {
    return array_map(
      fn ($size) => $size['label'],
      \Drupal::service('plugin.manager.neo_component_size')->getDefinitions()
    );
  }

}
