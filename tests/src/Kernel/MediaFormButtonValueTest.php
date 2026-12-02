<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\field\Entity\FieldConfig;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure;
use PHPUnit\Framework\Attributes\Group;

/**
 * A media prop that stored only its "Add media" button reads as empty.
 *
 * The button is a submit element inside the prop's value, and Drupal puts
 * every button's label into the submitted values, so a row saved without
 * a media pick stored `{"override": "Add media"}` as its image (jost, ten
 * placements). The row's parent offered that to its media child, which
 * refused it while holding nothing, and the dropped-content assertion
 * turned the page into a 500 wherever assertions run.
 *
 * @see \Drupal\neo_alchemist\Plugin\ComponentShape\MediaShapeBase::getPresentationalValueKeys()
 */
#[Group('neo_alchemist')]
class MediaFormButtonValueTest extends HybridFieldKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'options',
    'entity_test',
    'neo_icon',
    'neo_tooltip',
    'neo_settings',
    'neo_alchemist',
    'neo_alchemist_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['image']);
    $this->createFixtureComponent('na_array_object_media');
    // Custom mode, so the entity owns its own tree.
    $field = FieldConfig::loadByName('entity_test', 'entity_test', static::FIELD_NAME);
    $field->setSetting('allow_custom', TRUE);
    $field->setSetting('defaults', []);
    $field->save();
    $this->resetFieldCaches('na_array_object_media');
  }

  /**
   * The stored button label renders as no image, beside its caption.
   */
  public function testStoredButtonLabelIsNoImage(): void {
    $entity = $this->createTestEntity();
    $row = [
      'status' => TRUE,
      'props' => [
        'images' => [
          'ref' => 'array',
          'value' => [
            ['image' => ['override' => 'Add media'], 'caption' => 'Glenbrook South'],
          ],
        ],
      ],
    ];
    $tree = [ComponentTreeStructure::ROOT_UUID => [['uuid' => 'row', 'component' => 'na_array_object_media']]];
    $entity->set(static::FIELD_NAME, [['tree' => $tree, 'props' => ['row' => $row]]]);
    $entity->save();
    $entity = $this->reloadEntity($entity);
    $component = $entity->get(static::FIELD_NAME)->first()->getComponent('row');

    // As rendering does: every nested shape is built before values are read.
    $values = $this->container->get('renderer')->executeInRenderContext(new RenderContext(), function () use ($component) {
      $component->getPropShapesAll(NULL, TRUE);
      return $component->getPropValues();
    });

    $row = $values['images'][0] ?? [];
    $this->assertSame('Glenbrook South', $row['caption'] ?? NULL);
    $this->assertEmpty($row['image']['src'] ?? NULL, 'The button label is not an image.');
  }

}
