<?php

namespace Drupal\neo_alchemist;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Theme\Component\ComponentValidator;
use Drupal\Core\Theme\Component\SchemaCompatibilityChecker;
use Drupal\Core\Theme\ComponentNegotiator;
use Drupal\Core\Theme\ComponentPluginManager as ThemeComponentPluginManager;
use Drupal\Core\Theme\ThemeManagerInterface;

/**
 * Defines a plugin manager to deal with components.
 */
class ComponentPluginManager extends ThemeComponentPluginManager {

  /**
   * Whether the plugin manager is recursing.
   *
   * @var bool
   */
  protected static bool $isRecursing = FALSE;

  /**
   * {@inheritdoc}
   *
   * The cache backend is set by core's constructor, which this one calls; the
   * rule only looks for the call in this class.
   *
   * @phpstan-ignore pluginManagerSetsCacheBackend.missingCacheBackend
   */
  public function __construct(
    ModuleHandlerInterface $module_handler,
    protected ThemeHandlerInterface $themeHandler,
    CacheBackendInterface $cacheBackend,
    protected ConfigFactoryInterface $configFactory,
    protected ThemeManagerInterface $themeManager,
    protected ComponentNegotiator $componentNegotiator,
    protected FileSystemInterface $fileSystem,
    protected SchemaCompatibilityChecker $compatibilityChecker,
    protected ComponentValidator $componentValidator,
    protected string $appRoot,
    protected readonly ComponentPropDefPluginManager $propDefManager,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($module_handler, $themeHandler, $cacheBackend, $configFactory, $themeManager, $componentNegotiator, $fileSystem, $compatibilityChecker, $componentValidator, $appRoot);
  }

  /**
   * {@inheritdoc}
   */
  protected function setCachedDefinitions($definitions): array {
    parent::setCachedDefinitions($definitions);

    // Do not auto-create/update XB configuration when syncing config/deploying.
    // @todo Introduce a "XB development mode" similar to Twig's: https://www.drupal.org/node/3359728
    if (\Drupal::isConfigSyncing()) {
      return $definitions;
    }

    // TRICKY: Component::save() calls SdcPropKeysConstraintValidator, which
    // will also call this plugin manager! Avoid recursively creating Component
    // config entities.
    if (self::$isRecursing) {
      return $definitions;
    }
    self::$isRecursing = TRUE;

    /** @var \Drupal\neo_alchemist\ComponentInterface[] $components */
    $components = $this->entityTypeManager->getStorage('neo_component')->loadMultiple();
    foreach ($components as $component) {
      // Never re-derive from an SDC that is not in this rebuild. The expression
      // and the props skeleton are both generated from the component's schema,
      // so with no SDC to read they come out empty — and saving that empty
      // result silently destroys every value provider, slot and filter the site
      // builder configured. That is not hypothetical: it is one `drush cr`
      // during a half-applied rename, or a theme uninstalled for a moment, or a
      // component directory that has not been deployed yet. A stale pointer is
      // recoverable; the settings it wipes are not.
      if (!isset($definitions[$component->getComponentId()])) {
        // \Drupal:: rather than an injected channel: this manager is built
        // during theme initialization and its service definition belongs to
        // core, matching the isConfigSyncing() call above.
        \Drupal::logger('neo_alchemist')->warning('Component "@id" points at "@component", which does not exist. Its configuration has been left untouched — restore the component or fix the id.', [
          '@id' => $component->id(),
          '@component' => $component->getComponentId(),
        ]);
        continue;
      }
      if ($component->getExpression() !== $component->generateExpression()) {
        $component->save();
      }
    }

    self::$isRecursing = FALSE;

    return $definitions;
  }

  /**
   * {@inheritdoc}
   */
  protected function alterDefinitions(&$definitions) {
    foreach ($definitions as &$definition) {
      if (!empty($definition['props']['properties'])) {
        $definition['props']['properties'] = array_map([$this, 'alterProp'], $definition['props']['properties']);
      }
    }
    parent::alterDefinitions($definitions);
  }

  /**
   * Alters a prop definition.
   *
   * @param array $prop
   *   The prop definition.
   *
   * @return array
   *   The altered prop definition.
   */
  protected function alterProp(array $prop): array {
    $propDefinitions = $this->propDefManager->getDefinitions();
    $type = is_array($prop['type']) ? reset($prop['type']) : $prop['type'];
    if (isset($propDefinitions[$type])) {
      $prop['ref'] = $type;
      $propDef = $propDefinitions[$type];
      // Where this prop's examples and default come from, decided before the
      // merge while the author's own keys are still visible. A def's examples
      // only fill previews, so a prop that takes them is marked
      // `examples_from_def` and a placement does not start from them. An
      // author who wrote examples (even `[]`) but no default has, until
      // `default` replaces that, made those examples the default, so the def's
      // default does not override them. A def reached transitively sees the
      // examples an outer def supplied: those are not the author's.
      // @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::getDefaultSchemaValue()
      $authorExamples = array_key_exists('examples', $prop) && empty($prop['examples_from_def']);
      $examplesFromDef = !array_key_exists('examples', $prop) && !empty($propDef['examples']);
      $propRequired = [
        'type' => $propDef['type'],
        'format' => $propDef['format'],
        'pattern' => $propDef['pattern'],
      ];
      $propOptional = [
        'title' => $propDef['title'] ?? '',
        'description' => $propDef['description'] ?? '',
      ];
      $propOptional = array_diff_key($propDefinitions[$type], array_flip([
        'id',
        'provider',
        'properties',
        'required',
        // Set below from where the examples came from, never copied.
        'examples_from_def',
      ]));
      if ($authorExamples && !array_key_exists('default', $prop)) {
        unset($propOptional['default']);
      }
      if ($propDef['properties']) {
        $propRequired['properties'] = array_map([__CLASS__, 'alterProp'], $propDef['properties']);
      }
      if ($propDef['required']) {
        $propRequired['required'] = $propDef['required'];
      }
      $prop = $propRequired + $prop + $propOptional;
      if ($examplesFromDef) {
        $prop['examples_from_def'] = TRUE;
      }
      $propDefType = $propDef['type'];
      if (is_array($propDefType)) {
        $propDefType = reset($propDefType);
      }
      if (isset($propDefinitions[$propDefType])) {
        $prop = $this->alterProp($prop);
      }
    }
    elseif (isset($prop['properties'])) {
      $prop['properties'] = array_map([__CLASS__, 'alterProp'], $prop['properties']);
    }
    if (!empty($prop['items']['properties'])) {
      $prop['items']['properties'] = array_map([__CLASS__, 'alterProp'], $prop['items']['properties']);
    }
    elseif (!empty($prop['items'])) {
      $prop['items'] = array_map([__CLASS__, 'alterProp'], ['items' => $prop['items']])['items'];
    }

    // Gracefully handle a prop whose type references a prop def (or class)
    // that does not exist on this site — e.g. an SDC pulled from another
    // project that used a custom prop type. Left unresolved, core's
    // ComponentValidator treats the unknown type as a class name and throws an
    // InvalidComponentException, breaking the whole component. Fall back to a
    // permissive string so the component still loads; the prop simply gets no
    // specialized widget/handling until the missing prop def is provided.
    $rootType = is_array($prop['type'] ?? NULL) ? reset($prop['type']) : ($prop['type'] ?? NULL);
    if (is_string($rootType) && $rootType !== ''
      && !in_array($rootType, ['string', 'number', 'integer', 'boolean', 'object', 'array', 'null'], TRUE)
      && !isset($propDefinitions[$rootType])
      && !class_exists($rootType)
      && !interface_exists($rootType)
    ) {
      \Drupal::logger('neo_alchemist')->warning('Unknown component prop type %type; falling back to "string". A module or theme providing this prop definition may be missing.', ['%type' => $rootType]);
      $prop['type'] = 'string';
      unset($prop['ref']);
    }

    // Drop an empty `required` array. JSON Schema (and core's SDC validator)
    // requires `required` to hold at least one property name, so `required: []`
    // is invalid. It can slip in from a component yml or the editor declaring
    // the key with no entries — this was previously masked whenever a prop def
    // merged in its own non-empty `required`, and surfaces once that def omits
    // it.
    if (isset($prop['required']) && is_array($prop['required']) && $prop['required'] === []) {
      unset($prop['required']);
    }

    return $prop;
  }

  /**
   * Gets the root type of a prop.
   *
   * @param string $type
   *   The prop type.
   * @param array $propDefinitions
   *   The prop definitions.
   *
   * @return string
   *   The root type.
   */
  protected function getRootType($type, $propDefinitions) {
    if (isset($propDefinitions[$type])) {
      return $this->getRootType($propDefinitions[$type]['type'], $propDefinitions);
    }
    return $type;
  }

  /**
   * Gets the root type of a prop.
   *
   * @param string $type
   *   The prop type.
   * @param array $propDefinitions
   *   The prop definitions.
   *
   * @return string
   *   The root type.
   */
  protected function getRootRef($type, $propDefinitions) {
    if (isset($propDefinitions[$type])) {
      return $this->getRootType($propDefinitions[$type]['type'], $propDefinitions);
    }
    return $type;
  }

}
