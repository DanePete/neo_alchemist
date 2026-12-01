<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Unit;

use Drupal\Core\Theme\ComponentPluginManager;
use Drupal\neo_alchemist\ComponentYmlDefaultWriter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins that the 3.0 migration writes `default:` without disturbing a yml.
 *
 * @see \Drupal\neo_alchemist\ComponentYmlDefaultWriter
 */
#[Group('neo_alchemist')]
class ComponentYmlDefaultWriterTest extends UnitTestCase {

  /**
   * A component yml as authors write them: comments, quoting, nesting.
   */
  private const YML = <<<'YML'
$schema: 'https://git.drupalcode.org/project/drupal/-/raw/10.1.x/core/modules/sdc/src/metadata.schema.json'
name: 'Probe'
# A comment that must survive.
props:
  type: object
  properties:
    height:
      type: style
      title: Height
      # Keep this comment too.
      examples:
        - auto
    heading:
      type: heading
      title: Heading
      examples:
        title: 'Hello: world'
        size: xl
    rows:
      type: array
      title: Rows
      examples:
        - label: 'Row one'
      items:
        type: object
        properties:
          examples:
            type: string
            title: 'A property called examples'
            examples: 'nested, never taken'
    empty:
      type: image
      title: Empty
      examples: []
    defaulted:
      type: string
      title: Defaulted
      default: 'already'
      examples: 'other'
    nothing:
      type: string
      title: Nothing
YML;

  /**
   * The temporary file under test.
   */
  private string $file;

  /**
   * The writer.
   */
  private ComponentYmlDefaultWriter $writer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->file = tempnam(sys_get_temp_dir(), 'na_yml_');
    file_put_contents($this->file, self::YML);
    $this->writer = new ComponentYmlDefaultWriter($this->createMock(ComponentPluginManager::class));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    @unlink($this->file);
    parent::tearDown();
  }

  /**
   * The prop's properties as the file now says.
   */
  private function prop(string $name): array {
    return Yaml::parse(file_get_contents($this->file))['props']['properties'][$name];
  }

  /**
   * A list example becomes its first value, inserted beside `examples:`.
   */
  public function testListExampleBecomesItsFirstValue(): void {
    $this->assertSame(ComponentYmlDefaultWriter::ADDED, $this->writer->addDefaultToFile($this->file, 'height'));
    $this->assertSame('auto', $this->prop('height')['default']);
    $this->assertSame(['auto'], $this->prop('height')['examples'], 'The examples are untouched.');
    $this->assertStringContainsString("      # Keep this comment too.\n      default: auto\n      examples:\n", file_get_contents($this->file));
  }

  /**
   * An object example is copied whole, quoted where it must be.
   */
  public function testObjectExampleIsCopiedWhole(): void {
    $this->assertSame(ComponentYmlDefaultWriter::ADDED, $this->writer->addDefaultToFile($this->file, 'heading'));
    $this->assertSame(['title' => 'Hello: world', 'size' => 'xl'], $this->prop('heading')['default']);
  }

  /**
   * An array prop's examples are its rows; a nested `examples` is ignored.
   */
  public function testArrayRowsAndNestedNamesake(): void {
    $this->assertSame(ComponentYmlDefaultWriter::ADDED, $this->writer->addDefaultToFile($this->file, 'rows'));
    $this->assertSame([['label' => 'Row one']], $this->prop('rows')['default']);
    $this->assertArrayNotHasKey('default', $this->prop('rows')['items']['properties']['examples'], 'The property called examples is not touched.');
  }

  /**
   * Nothing is written where there is nothing to write.
   */
  public function testNothingToWrite(): void {
    $before = file_get_contents($this->file);
    $this->assertSame(ComponentYmlDefaultWriter::NO_EXAMPLES, $this->writer->addDefaultToFile($this->file, 'empty'));
    $this->assertSame(ComponentYmlDefaultWriter::EXISTS, $this->writer->addDefaultToFile($this->file, 'defaulted'));
    $this->assertSame(ComponentYmlDefaultWriter::NO_EXAMPLES, $this->writer->addDefaultToFile($this->file, 'nothing'));
    $this->assertSame(ComponentYmlDefaultWriter::NOT_FOUND, $this->writer->addDefaultToFile($this->file, 'missing'));
    $this->assertSame($before, file_get_contents($this->file));
  }

  /**
   * Everything else in the file is left exactly as it was.
   */
  public function testOnlyOneLineIsAdded(): void {
    $this->writer->addDefaultToFile($this->file, 'height');
    $before = explode("\n", self::YML);
    $after = explode("\n", file_get_contents($this->file));
    $this->assertSame(count($before) + 1, count($after));
    $this->assertSame(['      default: auto'], array_values(array_diff($after, $before)));
  }

}
