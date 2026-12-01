<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\field\Entity\FieldConfig;
use Drupal\media\Entity\MediaType;
use Drupal\neo_alchemist\Entity\Component;
use Drupal\neo_alchemist\Plugin\DataType\ComponentTreeStructure;
use Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins what a placement starts from: `default`, then an author's examples.
 *
 * `examples` are sample content for previews; `default` (the JSON Schema
 * keyword) is what a placement starts with. A prop-def's examples are
 * scaffolding (a placehold.co image, "Example title", lorem ipsum), but every
 * value used to start from the examples, so a placement rendered them
 * wherever it stored nothing: a prop added to a component after the
 * placement was saved (hero_s1's crest appeared on every existing hero), a
 * library entry's prop that nothing binds, or an image an editor saved while
 * it was still on its default. Measured on the old code, such a placement
 * showed a placehold.co photo, lorem ipsum, "Example supertitle/title/
 * subtitle", a link titled "Example title" to "/", and a placehold.co logo on
 * the author's example row.
 *
 * The rule (ComponentShapePluginBase::resolveSeed()): outside a placement,
 * examples, else default. In a placement, default, else the author's own
 * examples (still a default until authors move to `default`), else nothing;
 * a required prop keeps its examples so SDC never gets it empty. Style
 * prop-defs carry a `default`, so styles start where they always did.
 *
 * Red/green proof performed during development: with resolveSeed() returning
 * the examples in a placement as before (`return $schema['examples'] ??
 * NULL;` as its only line), testPlacementWithNothingStoredDropsPlaceholders
 * goes red on every one of those five values and
 * testSavedImageOnItsDefaultGetsNoPlaceholder and testDefaultIsWhatAPlacement
 * StartsWith go red; the preview test and the guards stay green.
 *
 * @see \Drupal\neo_alchemist\Shape\ComponentShapePluginBase::resolveSeed()
 * @see \Drupal\neo_alchemist\ComponentPluginManager::alterProp()
 */
#[Group('neo_alchemist')]
class PlaceholderExamplesTest extends HybridFieldKernelTestBase {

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
   * The placement's instance uuid.
   */
  private const UUID = 'placeholder-probe';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['image', 'filter']);
    $mediaType = MediaType::create([
      'id' => 'image',
      'label' => 'Image',
      'source' => 'image',
    ]);
    $mediaType->save();
    $sourceField = $mediaType->getSource()->createSourceField($mediaType);
    $sourceField->getFieldStorageDefinition()->save();
    $sourceField->save();
    $mediaType->set('source_configuration', ['source_field' => $sourceField->getName()])->save();

    $this->createFixtureComponent(self::ID);
    // Custom mode, so the entity owns its tree.
    $field = FieldConfig::loadByName('entity_test', 'entity_test', static::FIELD_NAME);
    $field->setSetting('allow_custom', TRUE);
    $field->setSetting('defaults', []);
    $field->save();
    $this->resetFieldCaches(self::ID);
  }

  /**
   * The library preview still shows the scaffolding.
   *
   * Premise for the placement tests: without it they could pass because the
   * placeholders were never there.
   */
  public function testLibraryPreviewKeepsPlaceholders(): void {
    $values = $this->previewValues();
    $this->assertStringContainsString('placehold.co', $values['photo']['src'] ?? '');
    $this->assertStringContainsString('Duis in neque', (string) ($values['body'] ?? ''));
    $this->assertSame('Example title', $values['title']['title'] ?? NULL);
    $this->assertSame('Example title', $values['cta']['title'] ?? NULL);
    $this->assertStringContainsString('placehold.co', $values['rows'][0]['logo']['src'] ?? '');
  }

  /**
   * A placement that stored nothing renders no scaffolding.
   *
   * This is a prop added after the placement was saved: the hero_s1 crest.
   */
  public function testPlacementWithNothingStoredDropsPlaceholders(): void {
    $values = $this->placementValues([]);
    $this->assertEmpty($values['photo'] ?? NULL, 'An image on its default shows no placeholder.');
    $this->assertEmpty($values['body'] ?? NULL, 'Markup shows no lorem ipsum.');
    $this->assertEmpty($values['title'] ?? NULL, 'A heading shows no example text.');
    $this->assertEmpty($values['cta']['title'] ?? NULL, 'A link has no example title.');
    $this->assertEmpty($values['rows'][0]['logo'] ?? NULL, 'An example row is not given a placeholder logo.');

    $html = $this->renderPlacement([]);
    $this->assertStringNotContainsString('placehold.co/100x100', $html);
    $this->assertStringNotContainsString('Example title', $html);
    $this->assertStringNotContainsString('Duis in neque', $html);
  }

  /**
   * An image an editor saved on its default gets no placeholder.
   *
   * An image starts on its default, and the editor stores that option. With no
   * example of the component's own, a placement saved that way rendered the
   * image def's placehold.co picture (measured on the old code). Customized
   * and left empty, it was already empty.
   */
  public function testSavedImageOnItsDefaultGetsNoPlaceholder(): void {
    $values = $this->placementValues([
      'photo' => [
        'ref' => 'image',
        'value' => [],
        'options' => ['photo' => ['empty' => 0, 'default' => 1]],
      ],
    ]);
    $this->assertEmpty($values['photo'] ?? NULL);
  }

  /**
   * Guard: a stored row without a logo stays without one.
   *
   * A row the placement saved never took the placeholder (measured on the old
   * code, with and without options): its child resolves against the stored
   * row, not the examples. Pinned so the child-example handling cannot start
   * handing it one.
   */
  public function testStoredRowWithoutLogoGetsNoPlaceholder(): void {
    $values = $this->placementValues([
      'rows' => [
        'ref' => 'array',
        'value' => [['label' => ['value' => 'MY ROW']]],
        'options' => ['rows~logo~0' => ['empty' => 0, 'default' => 1]],
      ],
    ]);
    $this->assertSame('MY ROW', $values['rows'][0]['label'] ?? NULL);
    $this->assertEmpty($values['rows'][0]['logo'] ?? NULL);
  }

  /**
   * What the rule must leave alone, in a placement.
   */
  public function testAuthoredExamplesStylesAndRequiredPropsAreKept(): void {
    $values = $this->placementValues([]);
    $preview = $this->previewValues();
    $this->assertSame('https://example.com/authored.png', $values['authored_photo']['src'] ?? NULL, "An author's own example is not a placeholder (that is a separate decision).");
    $this->assertEmpty($values['empty_photo'] ?? NULL, 'An explicit empty list stays empty.');
    $this->assertSame('class="text-left"', trim((string) ($preview['align'] ?? '')), 'Premise: the style default is a real value.');
    $this->assertSame((string) $preview['align'], (string) ($values['align'] ?? ''), "A style's prop-def default still applies.");
    $this->assertStringContainsString('placehold.co', $values['required_photo']['src'] ?? '', 'A required prop keeps its fallback.');
    $this->assertSame('EXAMPLE ROW', $values['rows'][0]['label'] ?? NULL, "The author's example row is kept.");
  }

  /**
   * `default` is what a placement starts with; examples fill the preview.
   */
  public function testDefaultIsWhatAPlacementStartsWith(): void {
    $this->assertSame('EXAMPLE LABEL', $this->previewValues()['labelled'] ?? NULL, 'The preview shows the example.');
    $this->assertSame('DEFAULT LABEL', $this->placementValues([])['labelled'] ?? NULL, 'A placement starts from the default.');
  }

  /**
   * An author's examples still beat a prop-def's default.
   *
   * Until `default` replaces them, an author's examples are how a component
   * gave a default, for a style too (an author centering a component) and for
   * a child the parent's examples size (a hero's `xl` title).
   */
  public function testAuthorExamplesBeatPropDefDefaults(): void {
    $values = $this->placementValues([]);
    $this->assertSame('class="text-center"', trim((string) ($values['centered'] ?? '')));
    $this->assertSame('SIZED TITLE', $values['sized']['title'] ?? NULL);
    $this->assertStringContainsString('title-xl', (string) ($values['sized']['size'] ?? ''));
  }

  /**
   * Resolves the bare component, as the library preview does.
   */
  private function previewValues(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('neo_component');
    $storage->resetCache([self::ID]);
    $component = $storage->load(self::ID);
    $this->assertInstanceOf(Component::class, $component);
    $component->setPreview(TRUE);
    return $this->inRenderContext(fn () => $component->getPropValues());
  }

  /**
   * Resolves the placement's prop values with the given props stored.
   */
  private function placementValues(array $props): array {
    $component = $this->treeItem($props)->getComponent(self::UUID);
    $this->assertNotNull($component);
    return $this->inRenderContext(fn () => $component->getPropValues());
  }

  /**
   * Runs a callable in a render context: the markup modifier renders.
   */
  private function inRenderContext(callable $callable): array {
    return $this->container->get('renderer')->executeInRenderContext(new RenderContext(), $callable);
  }

  /**
   * Renders the placement to HTML.
   */
  private function renderPlacement(array $props): string {
    $build = $this->treeItem($props)->renderComponent(self::UUID);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Saves an entity holding one placement and returns its tree item.
   */
  private function treeItem(array $props): ComponentTreeItem {
    $entity = $this->createTestEntity();
    $entity->set(static::FIELD_NAME, [
      [
        'tree' => [
          ComponentTreeStructure::ROOT_UUID => [['uuid' => self::UUID, 'component' => self::ID]],
        ],
        'props' => [self::UUID => ['status' => TRUE, 'props' => $props]],
      ],
    ]);
    $entity->save();
    $entity = $this->reloadEntity($entity);
    assert($entity instanceof ContentEntityInterface);
    $item = $entity->get(static::FIELD_NAME)->first();
    $this->assertInstanceOf(ComponentTreeItem::class, $item);
    return $item;
  }

}
