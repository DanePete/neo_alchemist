<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Plugin\Component;
use Drupal\Core\Render\RenderableInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\neo_alchemist\Access\ComponentAccessInterface;
use Drupal\neo_alchemist\Filter\ComponentFilterInterface;
use Drupal\neo_alchemist\Shape\ComponentShapePluginInterface;
use Drupal\neo_alchemist\Slot\ComponentSlotInterface;

/**
 * Provides an interface defining a component entity type.
 */
interface ComponentInterface extends ConfigEntityInterface, RenderableInterface, CacheableResponseInterface {

  /**
   * Props with no stored setting are editable.
   */
  const PROP_EDITABILITY_OPEN = 'open';

  /**
   * Props with no stored setting are not editable.
   */
  const PROP_EDITABILITY_GUARDED = 'guarded';

  /**
   * No prop is editable, regardless of its stored setting.
   */
  const PROP_EDITABILITY_LOCKED = 'locked';

  /**
   * Get the component description.
   *
   * @return string
   *   The description.
   */
  public function getDescription(): string;

  /**
   * Get the component group.
   *
   * @return string
   *   The group.
   */
  public function getGroup(): string;

  /**
   * Get the component group label.
   *
   * @return \Drupal\Component\Render\MarkupInterface|string
   *   The group label.
   */
  public function getGroupLabel(): MarkupInterface|string;

  /**
   * Get the component group description.
   *
   * @return \Drupal\Component\Render\MarkupInterface|string
   *   The group description.
   */
  public function getGroupDescription(): MarkupInterface|string;

  /**
   * Get the component expression.
   *
   * @return string
   *   The expression.
   */
  public function getExpression(): string;

  /**
   * Generates a combined expression string from the component's shapes.
   *
   * This method retrieves all shapes associated with the component, extracts
   * their individual expressions, sorts them, and then concatenates them into
   * a single string separated by the '~' character.
   *
   * @return string
   *   The combined expression string.
   */
  public function generateExpression(): string;

  /**
   * Whether the stored schema no longer matches the SDC's.
   *
   * The stored schema is a snapshot, read on save to tell which props
   * changed. Rendering reads the SDC itself, so a stale snapshot shows
   * nothing wrong, but it leaves an untrue copy in exported config.
   *
   * @return bool
   *   TRUE when the snapshot differs from the current definition.
   */
  public function hasStaleSchema(): bool;

  /**
   * Checks if the component is published.
   *
   * @return bool
   *   TRUE if the component is published, FALSE otherwise.
   */
  public function isPublished(): bool;

  /**
   * Checks if the component props are aggregated.
   *
   * @return bool
   *   TRUE if the component is an aggregate, FALSE otherwise.
   */
  public function isAggregate(): bool;

  /**
   * Get the prop editability mode.
   *
   * @return string
   *   One of the self::PROP_EDITABILITY_* constants.
   */
  public function getPropEditability(): string;

  /**
   * Set the prop editability mode.
   *
   * @param string $mode
   *   One of the self::PROP_EDITABILITY_* constants.
   *
   * @return $this
   */
  public function setPropEditability(string $mode): self;

  /**
   * Checks how a prop with no stored 'editable' setting should default.
   *
   * A prop has no stored setting when the component's template has just grown
   * it, or when its shape changed. Which way it defaults is this component's
   * policy rather than a hardcoded answer.
   *
   * @return bool
   *   TRUE if such a prop should default to editable, FALSE otherwise.
   */
  public function getPropEditableDefault(): bool;

  /**
   * Checks if every prop is locked regardless of its stored setting.
   *
   * The per-prop 'editable' settings are left intact while locked and take
   * effect again as soon as the component leaves this mode.
   *
   * @return bool
   *   TRUE if all props are locked, FALSE otherwise.
   */
  public function arePropsLocked(): bool;

  /**
   * Gets the component plugin machine name.
   *
   * @return string
   *   The component plugin machine name.
   *
   * @see \Drupal\Core\Plugin\Component::$machineName
   */
  public function getComponentId(): string;

  /**
   * Get the component.
   *
   * @return \Drupal\Core\Plugin\Component
   *   The component.
   */
  public function getComponent(): ?Component;

  /**
   * Get the component schema.
   *
   * @return array
   *   The schema.
   */
  public function getComponentSchema(): ?array;

  /**
   * Get the component slots.
   *
   * @return array
   *   The slots.
   */
  public function getComponentSlots(): array;

  /**
   * Gets the component size.
   *
   * @return string|null
   *   The size.
   */
  public function getSize(): ?string;

  /**
   * Gets the thumbnail id.
   *
   * @return string|null
   *   The thumbnail.
   */
  public function getThumbnailId(): ?string;

  /**
   * Retrieves the default thumbnail path for the component.
   *
   * @return string|null
   *   The path to the default thumbnail, or NULL if not available.
   */
  public function getDefaultThumbnail(): ?string;

  /**
   * Retrieves the thumbnail URL for the component.
   *
   * This method attempts to load a thumbnail image associated with the
   * component. If a thumbnail image is found, it generates and returns the
   * absolute URL of the image. If no thumbnail image is found, it returns the
   * URL of a default thumbnail image.
   *
   * @return string|null
   *   The absolute URL of the thumbnail image, or the URL of the default
   *   thumbnail image.
   */
  public function getThumbnail(): ?string;

  /**
   * Gets the component path.
   *
   * This method retrieves the path of the component, which is typically the
   * directory where the component's files are located.
   *
   * @return string
   *   The path of the component.
   */
  public function getPath(): string;

  /**
   * Gets the scope of the component.
   *
   * @return string
   *   The scope of the component.
   */
  public function getScope(): string;

  /**
   * Sets the preview status of the component.
   *
   * @param bool $preview
   *   The preview status to set.
   *
   * @return $this
   *   The current instance of the component.
   */
  public function setPreview(bool $preview): self;

  /**
   * Checks if the component is in preview mode.
   *
   * @return bool
   *   TRUE if the component is in preview mode, FALSE otherwise.
   */
  public function isPreview(): bool;

  /**
   * Sets the instance preview status of the component.
   *
   * @param bool $preview
   *   The preview status to set.
   *
   * @return $this
   *   The current instance of the component.
   */
  public function setInstancePreview(bool $preview): self;

  /**
   * Checks if the component is in instance preview mode.
   *
   * This method determines if the component is being displayed in component
   * management mode within the Alchemist interface. This is true when viewing
   * an individual component instance in preview mode.
   *
   * @return bool
   *   TRUE if the component is in instance preview mode, FALSE otherwise.
   */
  public function isInstancePreview(): bool;

  /**
   * Marks the instance as the one the layout editor's inspector has open.
   *
   * Unlike instance preview, it stays a layout render: it keeps the layout
   * editor's markers and its regions render their children. It is also an
   * editor preview, so the form's prop markers and scoping root are stamped
   * and the canvas can answer a click with its field.
   *
   * @param bool $inspected
   *   Whether the inspector has this instance open.
   *
   * @return $this
   *   The current instance of the component.
   */
  public function setInspected(bool $inspected): self;

  /**
   * Whether the inspector would show the current user a field to edit.
   *
   * The same test the inspector's form applies: a prop the user may update,
   * or an editable filter. A component failing it has an inspector with
   * nothing in it, so the editor's canvas passes clicks through it.
   *
   * @return bool
   *   TRUE when there is at least one field.
   */
  public function hasInspectorFields(): bool;

  /**
   * Checks whether the layout editor's inspector has this instance open.
   *
   * @return bool
   *   TRUE when it does.
   */
  public function isInspected(): bool;

  /**
   * Checks if the component is in Alchemist preview mode.
   *
   * This method determines if the component is being displayed in component
   * management mode within the Alchemist interface. This is typically true
   * when the component is being previewed or edited in the Alchemist UI.
   *
   * Route-derived, but the entity does not read the ambient request: a route
   * handed in — at the render boundary — resolves the answer and caches it as
   * an in-memory flag; a call with no route reads that cached flag, which is
   * FALSE until a route has resolved it.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface|null $routeMatch
   *   The route to resolve the flag from, or NULL to read the cached flag.
   *
   * @return bool
   *   TRUE if the component is in Alchemist preview mode, FALSE otherwise.
   */
  public function isComponentPreview(?RouteMatchInterface $routeMatch = NULL): bool;

  /**
   * Checks if the component is in management preview mode.
   *
   * This method determines if the component is being displayed in management
   * mode within the Alchemist interface. This is typically true when the
   * component is being previewed in the Alchemist UI but not in the component
   * management preview.
   *
   * @return bool
   *   TRUE if the component is in management preview mode, FALSE otherwise.
   */
  public function isManagePreview(): bool;

  /**
   * Checks if the component is in a single-component editor preview.
   *
   * TRUE only for the previews paired with a component form — the instance
   * add/edit iframe and the SDC/config-scope workspace frames. FALSE for the
   * live front end, for the page-builder canvas (which has its own overlay
   * system), and for CLI renders.
   *
   * @return bool
   *   TRUE if the component is in an editor preview, FALSE otherwise.
   */
  public function isEditorPreview(): bool;

  /**
   * Set the component as rebuilding.
   *
   * @param bool $rebuilding
   *   TRUE if the component is rebuilding, FALSE otherwise.
   *
   * @return $this
   */
  public function setRebuilding(bool $rebuilding): self;

  /**
   * Checks if the component is rebuilding.
   *
   * Will be true if the component is being rebuilt without being saved.
   *
   * @return bool
   *   TRUE if the component is rebuilding, FALSE otherwise.
   */
  public function isRebuilding();

  /**
   * Retrieves the settings for the component.
   *
   * @return array
   *   An array of settings. If no settings are defined, an empty array is
   *   returned.
   */
  public function getSettings(): array;

  /**
   * Retrieves a setting value by its key.
   *
   * @param string $key
   *   The key of the setting to retrieve.
   * @param mixed $default
   *   (optional) The default value to return if the setting is not found.
   *   Defaults to NULL.
   *
   * @return mixed
   *   The value of the setting if it exists, otherwise the default value.
   */
  public function getSetting(string $key, $default = NULL): mixed;

  /**
   * Sets a specific setting for the component.
   *
   * @param string $key
   *   The key of the setting to be set.
   * @param mixed $value
   *   The value to be set for the specified key.
   *
   * @return $this
   *   The current instance of the component for method chaining.
   */
  public function setSetting(string $key, $value): self;

  /**
   * Get the component definition.
   *
   * @return array
   *   The component definition.
   */
  public function getComponentDefinition(): array;

  /**
   * Gets the target entity type ID.
   *
   * @return string
   *   The target entity type ID.
   */
  public function getTargetEntityTypeId(): ?string;

  /**
   * Get the target entity type definition.
   *
   * @return \Drupal\Core\Entity\EntityTypeInterface|null
   *   The target entity type definition.
   */
  public function getTargetEntityTypeDefinition(): ?EntityTypeInterface;

  /**
   * Gets the target entity bundle.
   *
   * @return string
   *   The target entity bundle.
   */
  public function getTargetEntityBundle(): ?string;

  /**
   * Retrieves the parent entity.
   *
   * Never returns NULL, and the entity is frequently a placeholder rather than
   * a host the component was bound to. In order of preference it is the
   * configured preview entity, an unsaved placeholder of the component's
   * target entity type, or — for a component bound to no entity type, which is
   * the common case — an unsaved throwaway node. Callers that need a real host
   * should test isNew() rather than assume a saved entity.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The parent entity, saved or placeholder.
   *
   * @throws \Drupal\neo_alchemist\MissingHostEntityException
   *   Thrown when the component declares a target entity type that no
   *   placeholder can be built for, and when no entity type is available to
   *   stand in for an unbound component.
   */
  public function getTargetEntity(): ContentEntityInterface;

  /**
   * Sets the target preview entity for the component.
   *
   * This method sets the preview entity for the component if the component is
   * not new and the target entity type ID is available. It loads the entity
   * using the provided entity ID and stores the entity ID in the state system.
   *
   * @param string $entityId
   *   The ID of the entity to be set as the preview entity.
   *
   * @return bool
   *   TRUE if the preview entity was successfully set, FALSE otherwise.
   */
  public function setTargetPreviewEntity(string $entityId): bool;

  /**
   * Retrieves the target preview entity associated with this component.
   *
   * This method checks the state storage for a preview entity ID associated
   * with this component and loads the corresponding entity if it exists.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The target preview entity if it exists, or NULL otherwise.
   */
  public function getTargetPreviewEntity(): ?ContentEntityInterface;

  /**
   * Drops every cached value derived from the component's settings.
   *
   * Prop shapes, slots, filters and access instances are built lazily from the
   * settings and memoised, so a change to what feeds them leaves the memo
   * describing the previous state. The SDC preview store calls this after
   * writing a prop-value override so the same request re-derives against the
   * new overrides.
   */
  public function invalidateDerivedSettings(): void;

  /**
   * Load prop shapes.
   *
   * @param array $schema
   *   The schema.
   *
   * @return \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface[]
   *   The shapes.
   */
  public function loadPropShapes(array $schema): array;

  /**
   * Check if the component has a prop shape with the specified plugin.
   *
   * @param string $pluginId
   *   The ID of the plugin.
   *
   * @return bool
   *   TRUE if the plugin exists, FALSE otherwise.
   */
  public function hasPropShapeWithPlugin(string $pluginId): bool;

  /**
   * Gets all property shapes associated with the component.
   *
   * @param array|null $schema
   *   (optional) The schema to use for loading the property shapes. If not
   *   provided, the default schema will be used.
   *
   * @return \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface[]
   *   An array of property shape plugin instances.
   */
  public function getPropShapes(?array $schema = NULL): array;

  /**
   * Get a prop shape.
   *
   * @param string $id
   *   The prop shape ID.
   *
   * @return \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface|null
   *   The prop shape.
   */
  public function getPropShape(string $id): ?ComponentShapePluginInterface;

  /**
   * Get prop values.
   *
   * These values are ready for use with SDC rendering.
   *
   * @return array
   *   The prop values.
   */
  public function getPropValues(): array;

  /**
   * Retrieves all property shape settings.
   *
   * This method returns an array of property shape settings from the
   * component's settings. If no settings are found, an empty array is returned.
   *
   * @return array
   *   An array of property shape settings.
   */
  public function getAllPropShapeSettings(): array;

  /**
   * Retrieves the shape settings for a given property ID.
   *
   * @param string $propId
   *   The ID of the property for which to get the shape settings.
   *
   * @return array
   *   An array of shape settings for the specified property ID. If the property
   *   ID does not exist, an empty array is returned.
   */
  public function getPropShapeSettings(string $propId): array;

  /**
   * Sets the shape settings for a component.
   *
   * This method configures the shape settings for a component by extracting
   * various properties and plugin configurations from the provided shape
   * plugin interface. It handles nested shapes and their expanded states,
   * ensuring that only the relevant settings are retained.
   *
   * @param \Drupal\neo_alchemist\Plugin\ComponentShapePluginInterface $shape
   *   The shape plugin interface from which to extract settings.
   *
   * @return $this
   *   The current instance of the component with updated shape settings.
   */
  public function setPropShapeSettings(ComponentShapePluginInterface $shape): self;

  /**
   * Retrieves a flat array of all shapes keyed by their nested ID.
   *
   * This method iterates through the provided shapes and collects them into an
   * associative array. If a shape has child shapes, it collects those as well.
   *
   * @param \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface[] $shapes
   *   An array of shape objects to process.
   * @param bool $includeDeltas
   *   If TRUE, include shapes with deltas in the result.
   *
   * @return \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface[]
   *   An associative array of all shapes, with keys being the shape's nested ID
   *   (and optionally the reference) and values being the shape objects.
   */
  public function getPropShapesAll(?array $shapes = NULL, ?bool $includeDeltas = FALSE): array;

  /**
   * Sets a context value for a specific prop shape type and shape.
   *
   * @param string $type
   *   The context type.
   * @param \Drupal\neo_alchemist\Shape\ComponentShapePluginInterface $shape
   *   The shape plugin instance.
   * @param mixed $value
   *   The context value to set.
   *
   * @return $this
   *   The current instance.
   */
  public function setPropShapeContext(string $type, ComponentShapePluginInterface $shape, mixed $value): self;

  /**
   * Gets the contexts for a specific prop shape type.
   *
   * @param string $type
   *   The context type.
   * @param bool $build
   *   Whether to build the prop shapes first so contexts are applied. Pass
   *   FALSE from code that can run during shape construction itself — a value
   *   plugin resolving at shape init — where forcing a rebuild would recurse
   *   endlessly. Such callers see only contexts already registered by
   *   earlier-declared shapes, which is their documented ordering contract.
   *
   * @return array
   *   An array of contexts for the specified context type.
   */
  public function getPropShapeContexts(string $type, bool $build = TRUE): array;

  /**
   * Retrieves the slots for the component.
   *
   * This method initializes the slots array if it is not already set. It uses
   * the neo_component.slot.factory service to create slot instances based on
   * the component's slot schema. The slots are then stored in the $slots
   * property and returned.
   *
   * @return \Drupal\neo_alchemist\Slot\ComponentSlotInterface[]
   *   An array of slots for the component.
   */
  public function getSlots(): array;

  /**
   * Retrieves the slot with the given name.
   *
   * @param string $slotName
   *   The name of the slot to retrieve.
   *
   * @return \Drupal\neo_alchemist\Slot\ComponentSlotInterface|null
   *   The slot object if found, or NULL if the slot does not exist.
   */
  public function getSlot(string $slotName): ?ComponentSlotInterface;

  /**
   * Retrieves the slot settings for a specific slot.
   *
   * @param \Drupal\neo_alchemist\Slot\ComponentSlotInterface $slot
   *   The slot for which the settings are being retrieved.
   *
   * @return array
   *   An associative array of settings for the specified slot.
   */
  public function getSlotSettings(ComponentSlotInterface $slot): array;

  /**
   * Sets the settings for a specific slot.
   *
   * @param \Drupal\neo_alchemist\Slot\ComponentSlotInterface $slot
   *   The slot for which the settings are being set.
   * @param array $settings
   *   An associative array of settings to be applied to the slot.
   *
   * @return $this
   *   The current instance of the Component entity.
   */
  public function setSlotSettings(ComponentSlotInterface $slot, array $settings): self;

  /**
   * Sets a filter for the component.
   *
   * This method assigns a filter to the component. If the filter is new, a UUID
   * is generated for it; otherwise, the existing UUID of the filter is used.
   * The filter is then converted to an array and stored in the component's
   * settings.
   *
   * @param \Drupal\neo_alchemist\Filter\ComponentFilterInterface $filter
   *   The filter to be set for the component.
   *
   * @return \Drupal\neo_alchemist\Filter\ComponentFilterInterface
   *   The filter.
   */
  public function setFilter(ComponentFilterInterface $filter): ComponentFilterInterface;

  /**
   * Retrieves a filter by its UUID.
   *
   * @param string $uuid
   *   The UUID of the filter to retrieve.
   *
   * @return \Drupal\neo_alchemist\Filter\ComponentFilterInterface|null
   *   The filter associated with the given UUID, or NULL if no filter is found.
   */
  public function getFilter(string $uuid): ?ComponentFilterInterface;

  /**
   * Deletes a filter from the settings based on the provided UUID.
   *
   * @param string $uuid
   *   The UUID of the filter to be deleted.
   *
   * @return self
   *   The current instance of the Component entity.
   */
  public function deleteFilter(string $uuid): self;

  /**
   * Retrieves the filters for the component.
   *
   * This method initializes the filters if they are not already set. It checks
   * if there are any filters defined in the settings and uses the neo_component
   * filter factory service to create filter instances based on the settings.
   *
   * @return \Drupal\neo_alchemist\Filter\ComponentFilterInterface[]
   *   An array of filters for the component.
   */
  public function getFilters(): array;

  /**
   * Sets a access for the component.
   *
   * This method assigns a access to the component. If the access is new, a UUID
   * is generated for it; otherwise, the existing UUID of the access is used.
   * The access is then converted to an array and stored in the component's
   * settings.
   *
   * @param \Drupal\neo_alchemist\Access\ComponentAccessInterface $access
   *   The access to be set for the component.
   *
   * @return \Drupal\neo_alchemist\Access\ComponentAccessInterface
   *   The access.
   */
  public function setAccess(ComponentAccessInterface $access): ComponentAccessInterface;

  /**
   * Retrieves a access by its UUID.
   *
   * @param string $uuid
   *   The UUID of the access to retrieve.
   *
   * @return \Drupal\neo_alchemist\Access\ComponentAccessInterface|null
   *   The access associated with the given UUID, or NULL if no access is found.
   */
  public function getAccess(string $uuid): ?ComponentAccessInterface;

  /**
   * Deletes a access from the settings based on the provided UUID.
   *
   * @param string $uuid
   *   The UUID of the access to be deleted.
   *
   * @return self
   *   The current instance of the Component entity.
   */
  public function deleteAccess(string $uuid): self;

  /**
   * Retrieves the accesss for the component.
   *
   * This method initializes the accesss if they are not already set. It checks
   * if there are any accesss defined in the settings and uses the neo_component
   * access factory service to create access instances based on the settings.
   *
   * @return \Drupal\neo_alchemist\Access\ComponentAccessInterface[]
   *   An array of accesss for the component.
   */
  public function getAccessInstances(): array;

}
