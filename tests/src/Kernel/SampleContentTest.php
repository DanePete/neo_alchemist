<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\field\Entity\FieldConfig;
use Drupal\media\Entity\MediaType;
use Drupal\neo_alchemist\ComponentInstanceInterface;
use Drupal\neo_alchemist\Entity\Component;
use Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the sample content a component added in the editor starts with.
 *
 * The author's examples fill it while it is being added, and what that showed
 * is stored when it is saved. PlaceholderExamplesTest pins the other half: a
 * placement never reads its examples.
 *
 * @see \Drupal\neo_alchemist\SampleContent
 * @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::resolveSeed()
 */
#[Group('neo_alchemist')]
class SampleContentTest extends HybridFieldKernelTestBase {

  use UserCreationTrait;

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
    'link',
    'options',
    'filter',
    'text',
    'entity_test',
    'neo_settings',
    'neo_alchemist',
    'neo_alchemist_test',
  ];

  /**
   * The fixture component id.
   */
  private const ID = 'na_placeholder_probe';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['image', 'filter']);
    $mediaType = MediaType::create(['id' => 'image', 'label' => 'Image', 'source' => 'image']);
    $mediaType->save();
    $sourceField = $mediaType->getSource()->createSourceField($mediaType);
    $sourceField->getFieldStorageDefinition()->save();
    $sourceField->save();
    $mediaType->set('source_configuration', ['source_field' => $sourceField->getName()])->save();

    $this->createFixtureComponent(self::ID);
    $field = FieldConfig::loadByName('entity_test', 'entity_test', static::FIELD_NAME);
    $field->setSetting('allow_custom', TRUE);
    $field->setSetting('defaults', []);
    $field->save();
    $this->resetFieldCaches(self::ID);
  }

  /**
   * An instance being added starts from its author's examples.
   */
  public function testAddingStartsFromAuthorExamples(): void {
    $values = $this->values($this->adding());
    $this->assertSame('https://example.com/authored.png', $values['authored_photo']['src'] ?? NULL);
    $this->assertSame('SIZED TITLE', $values['sized']['title'] ?? NULL);
    $this->assertSame('EXAMPLE ROW', $values['rows'][0]['label'] ?? NULL);
  }

  /**
   * What an instance being added does not start from.
   */
  public function testAddingLeavesTheRestAlone(): void {
    $values = $this->values($this->adding());
    $this->assertEmpty($values['photo'] ?? NULL, "A prop-def's placeholder is not sample content.");
    $this->assertEmpty($values['title'] ?? NULL);
    $this->assertEmpty($values['empty_photo'] ?? NULL, 'An explicit empty list stays empty.');
    $this->assertEmpty($values['rows'][0]['logo'] ?? NULL, 'A row without an example logo gets none.');
    $this->assertSame('class="text-left"', trim((string) $values['centered']), 'A style starts from its default.');
  }

  /**
   * The `default` wins over the examples, object keys merged.
   */
  public function testDefaultMergesOverExamples(): void {
    $values = $this->values($this->adding());
    $this->assertSame('DEFAULT LABEL', $values['labelled'] ?? NULL);
    $this->assertSame('MERGED TITLE', $values['merged']['title'] ?? NULL, 'The example title stays.');
    $this->assertStringContainsString('title-xl', (string) $values['merged']['size'], "The default's size wins.");
  }

  /**
   * An instance made in code is not being added.
   */
  public function testPlacementMadeInCodeHasNoSamples(): void {
    $instance = $this->item()->createComponent(Component::load(self::ID));
    $this->assertEmpty($this->values($instance)['authored_photo'] ?? NULL);
  }

  /**
   * What the add preview showed is stored, and stays.
   */
  public function testKeptSamplesSurviveSaving(): void {
    $instance = $this->adding();
    // As the form submits it: the image on its default, which stores nothing.
    $instance->setValues([
      'status' => 1,
      'props' => [
        'authored_photo' => $this->onDefault('authored_photo', 'image'),
        'authored_video' => $this->onDefault('authored_video', 'remote_video'),
        'authored_file' => $this->onDefault('authored_file', 'file'),
        'photo' => $this->onDefault('photo', 'image'),
        'photo_rows' => [
          'ref' => 'array',
          'value' => [
            ['image' => [], 'label' => ['value' => 'ONE']],
            ['image' => [], 'label' => ['value' => 'TWO']],
          ],
          'options' => [
            'photo_rows~image~0' => ['default' => 1],
            'photo_rows~image~1' => ['default' => 1],
          ],
        ],
      ],
    ]);
    $before = $this->values($instance);
    $this->assertSame('https://example.com/row.png', $before['photo_rows'][0]['image']['src'] ?? NULL, 'Premise: the add preview shows the row sample.');

    $kept = $this->inRenderContext(fn () => $this->container->get('neo_alchemist.sample_content')->keep($instance));
    $this->assertSame('https://example.com/authored.png', $kept['props']['authored_photo']['value']['src'] ?? NULL, 'A media sample is stored whole.');
    $this->assertSame('https://example.com/row.png', $kept['props']['photo_rows']['value'][0]['image']['src'] ?? NULL);
    $instance->setAdding(FALSE);
    $instance->setValues($kept);
    $after = $this->values($instance);

    $this->assertSame('https://example.com/authored.png', $after['authored_photo']['src'] ?? NULL);
    $this->assertSame('https://example.com/row.png', $after['photo_rows'][0]['image']['src'] ?? NULL);
    $this->assertSame('https://www.youtube.com/watch?v=authored', $after['authored_video']['src'] ?? NULL);
    $this->assertSame('https://example.com/authored.pdf', $after['authored_file']['src'] ?? NULL);
    $this->assertEmpty($after['photo_rows'][1]['image'] ?? NULL, 'A row added without an image gets none.');
    $this->assertEmpty($after['photo'] ?? NULL);
    $this->assertSame(1, $kept['props']['photo']['options']['photo']['default'], 'A prop with no sample stays on its default.');
    $this->assertArrayNotHasKey('sized', $kept['props'], 'A prop the form did not offer is not stored.');
  }

  /**
   * Samples left in a placement are found, and edited ones are not.
   */
  public function testLeftovers(): void {
    // Rendering asks for access to the host entity.
    $this->setCurrentUser($this->createUser(['view test entity']));
    $service = $this->container->get('neo_alchemist.sample_content');
    $item = $this->item();
    $item->addComponent('left', self::ID, $this->row('EXAMPLE ROW'));
    $item->addComponent('edited', self::ID, $this->row('My row'));
    $hidden = $this->row('EXAMPLE ROW');
    $hidden['props']['rows']['options'] = ['rows' => ['empty' => 1]];
    $item->addComponent('hidden', self::ID, $hidden);
    $this->assertSame(['left'], array_keys($service->leftovers($item)));
  }

  /**
   * A media prop as the form submits it when left on its default.
   */
  private function onDefault(string $prop, string $ref): array {
    return ['ref' => $ref, 'value' => [], 'options' => [$prop => ['empty' => 0, 'default' => 1]]];
  }

  /**
   * A placement's values with one stored row.
   */
  private function row(string $label): array {
    $rows = ['ref' => 'array', 'value' => [['label' => ['value' => $label]]]];
    return ['status' => 1, 'props' => ['rows' => $rows]];
  }

  /**
   * An instance as the add form opens it.
   */
  private function adding(): ComponentInstanceInterface {
    return $this->item()->createComponent(Component::load(self::ID))->setAdding();
  }

  /**
   * A saved entity's empty layout.
   */
  private function item(): ComponentTreeItem {
    $items = $this->createTestEntity()->get(static::FIELD_NAME);
    $item = $items->first() ?? $items->appendItem(['tree' => [], 'props' => []]);
    $this->assertInstanceOf(ComponentTreeItem::class, $item);
    return $item;
  }

  /**
   * Resolves an instance's prop values as rendering does.
   */
  private function values(ComponentInstanceInterface $instance): array {
    return $this->inRenderContext(function () use ($instance) {
      $instance->getPropShapesAll(NULL, TRUE);
      return $instance->getPropValues();
    });
  }

  /**
   * Runs a callable in a render context: the markup modifier renders.
   */
  private function inRenderContext(callable $callable): array {
    return $this->container->get('renderer')->executeInRenderContext(new RenderContext(), $callable);
  }

}
