<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Unit;

use Drupal\neo_alchemist\Lint\ExampleDefaultLinter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins what validate says about `examples` and `default` from 3.0.
 *
 * The definition is what the SDC plugin manager holds (prop-def keys merged
 * in); the yml is what the author wrote. The linter needs both: an author's
 * `examples: []` and a prop with no examples look the same once merged.
 *
 * @see \Drupal\neo_alchemist\Lint\ExampleDefaultLinter
 */
#[Group('neo_alchemist')]
class ExampleDefaultLinterTest extends UnitTestCase {

  /**
   * The component yml, as the author wrote it.
   */
  private const YML = <<<'YML'
name: Probe
props:
  type: object
  properties:
    bare: { type: string, title: Bare }
    deliberate: { type: image, title: Deliberate, examples: [] }
    placeholder: { type: image, title: Placeholder }
    sample: { type: string, title: Sample, examples: ['Sample copy'] }
    height:
      type: style
      title: Height
      styles: { auto: { label: Auto, value: '' }, full: { label: Full, value: h-full } }
      examples: [full]
    spacing: { type: spacing, title: Spacing, examples: [lg] }
    agreed: { type: spacing, title: Agreed, examples: [md] }
    written: { type: spacing, title: Written, default: lg, examples: [lg] }
    scheme: { type: scheme, title: Scheme, examples: [dark] }
    body: { type: region, title: Body }
YML;

  /**
   * The temporary yml.
   */
  private string $file;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->file = tempnam(sys_get_temp_dir(), 'na_lint_') . '.component.yml';
    file_put_contents($this->file, self::YML);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    @unlink($this->file);
    parent::tearDown();
  }

  /**
   * The findings for the probe, keyed by the prop each names.
   */
  private function findings(): array {
    $spacing = [
      'type' => 'string',
      'ref' => 'spacing',
      'styles' => ['xs' => [], 'md' => [], 'lg' => []],
    ];
    // As the SDC plugin manager holds it: prop-def examples and defaults
    // merged in, the author's own keys winning.
    $definition = [
      '_discovered_file_path' => $this->file,
      'props' => [
        'properties' => [
          'attributes' => ['type' => 'object'],
          'bare' => ['type' => 'string', 'examples' => []],
          'deliberate' => ['type' => 'object', 'ref' => 'image', 'examples' => []],
          'placeholder' => [
            'type' => 'object',
            'ref' => 'image',
            'examples' => ['src' => 'https://placehold.co/1.png'],
            'examples_from_def' => TRUE,
          ],
          'sample' => ['type' => 'string', 'examples' => ['Sample copy']],
          'height' => [
            'type' => 'string',
            'ref' => 'style',
            'styles' => ['auto' => [], 'full' => []],
            'examples' => ['full'],
          ],
          'spacing' => $spacing + ['examples' => ['lg'], 'default' => 'md', 'default_from_def' => TRUE],
          'agreed' => $spacing + ['examples' => ['md'], 'default' => 'md', 'default_from_def' => TRUE],
          'written' => $spacing + ['examples' => ['lg'], 'default' => 'lg'],
          'scheme' => [
            'type' => 'string',
            'ref' => 'scheme',
            'examples' => ['dark'],
            'default' => 'default',
            'default_from_def' => TRUE,
          ],
          'body' => ['type' => 'object', 'ref' => 'region'],
        ],
      ],
    ];
    $byProp = [];
    foreach ((new ExampleDefaultLinter())->lint('probe:probe', $definition) as $finding) {
      $this->assertSame('warning', $finding['severity']);
      preg_match('/`([a-z_]+)`/', $finding['message'], $match);
      $byProp[$match[1]][] = $finding['message'];
    }
    return $byProp;
  }

  /**
   * Only a prop whose preview is really empty is reported for it.
   */
  public function testEmptyPreviewIsReportedOnlyWhenItIs(): void {
    $findings = $this->findings();
    $this->assertStringContainsString('previews show it empty', $findings['bare'][0] ?? '');
    $this->assertArrayNotHasKey('deliberate', $findings, 'An explicit `examples: []` is deliberate.');
    $this->assertArrayNotHasKey('placeholder', $findings, "The prop-def's placeholder fills the preview.");
    $this->assertArrayNotHasKey('sample', $findings);
    $this->assertArrayNotHasKey('body', $findings, 'A region is filled in the editor.');
  }

  /**
   * A style example that new placements will not start from is reported.
   */
  public function testStyleExampleThatIsNotTheDefault(): void {
    $findings = $this->findings();
    $this->assertStringContainsString('new placements start with none', $findings['height'][0] ?? '');
    $this->assertStringContainsString('default: full', $findings['height'][0] ?? '');
    $this->assertStringContainsString('start from `md`', $findings['spacing'][0] ?? '');
    $this->assertStringContainsString('--fix=probe:probe.spacing', $findings['spacing'][0] ?? '');
    $this->assertStringContainsString('start from `default`', $findings['scheme'][0] ?? '');
    $this->assertArrayNotHasKey('agreed', $findings, 'The example is the default anyway.');
    $this->assertArrayNotHasKey('written', $findings, 'The author wrote a default.');
  }

}
