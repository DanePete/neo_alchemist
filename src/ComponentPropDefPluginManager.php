<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\Plugin\Discovery\ContainerDerivativeDiscoveryDecorator;
use Drupal\Core\Plugin\Discovery\YamlDiscovery;
use Drupal\Core\Plugin\Factory\ContainerFactory;

/**
 * Defines a plugin manager to deal with neo_component_prop_defs.
 *
 * Modules can define neo_component_prop_defs in a
 * MODULE_NAME.neo_component_prop_defs.yml file contained in the module's base
 * directory. Each neo_component_prop_def has the following structure:
 *
 * @code
 *   MACHINE_NAME:
 *     title: STRING
 *     type: STRING
 *     required: ARRAY
 *     properties: ARRAY
 *     format: STRING
 *     pattern: STRING
 *     examples: ARRAY
 *     default: MIXED
 * @endcode
 *
 * `examples` fill previews only: a prop that takes its examples from a def
 * shows them in the library and SDC previews, and a placement never starts
 * from them (a required prop excepted). `default`, the JSON Schema keyword,
 * is what a placement starts with. Give a def a `default` only when its value
 * is one every placement should get, as the style defs' are (spacing `md`,
 * scheme `default`); content defs (a placeholder image, "Example title") have
 * none.
 *
 * @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::getDefaultSchemaValue()
 *
 * @see \Drupal\neo_alchemist\PropDefDefault
 * @see \Drupal\neo_alchemist\PropDefInterface
 */
final class ComponentPropDefPluginManager extends DefaultPluginManager {

  /**
   * {@inheritdoc}
   */
  protected $defaults = [
    'id' => '',
    'title' => '',
    'type' => '',
    'required' => [],
    'properties' => [],
    'examples' => [],
    'format' => '',
    'pattern' => '',
  ];

  /**
   * Constructs PropDefPluginManager object.
   */
  public function __construct(ModuleHandlerInterface $module_handler, CacheBackendInterface $cache_backend) {
    $this->factory = new ContainerFactory($this);
    $this->moduleHandler = $module_handler;
    $this->alterInfo('neo_component_prop_def_info');
    $this->setCacheBackend($cache_backend, 'neo_component_prop_def_plugins');
  }

  /**
   * {@inheritdoc}
   */
  protected function getDiscovery() {
    if (!isset($this->discovery)) {
      $discovery = new YamlDiscovery('neo_component_prop_defs', $this->moduleHandler->getModuleDirectories());
      $discovery->addTranslatableProperty('title', 'title_context');
      $discovery->addTranslatableProperty('description', 'description_context');
      $this->discovery = new ContainerDerivativeDiscoveryDecorator($discovery);
    }
    return $this->discovery;
  }

  /**
   * Invokes the hook to alter the definitions if the alter hook is set.
   *
   * @param array $definitions
   *   The discovered plugin definitions.
   */
  protected function alterDefinitions(&$definitions) {
    if ($this->alterHook) {
      $this->moduleHandler->alter($this->alterHook, $definitions);
    }
  }

}
