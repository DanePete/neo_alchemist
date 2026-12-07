<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Kernel;

use Drupal\entity_test\Entity\EntityTest;
use Drupal\neo_alchemist\ExampleDefaultsReport;
use PHPUnit\Framework\Attributes\Group;

/**
 * The defaults report resolves a shared default layout once per group.
 *
 * It took hours on a site with tens of thousands of entities behind one
 * locked layout: every entity of the entity type was loaded and resolved
 * twice, the bundles without a tree field included. Pinned here: only the
 * field's bundles are read; entities storing no layout are grouped by which
 * of their fields are filled, and one stands for its group in the placement
 * counts; an entity that stores a layout is resolved itself; and resolving
 * every entity reports the same rows.
 */
#[Group('neo_alchemist')]
class ExampleDefaultsReportGroupingTest extends HybridFieldKernelTestBase {

  /**
   * The report row of the seed leaf's unstored `text` prop.
   */
  private const ROW = 'neo_alchemist_test:na_leaf.text';

  /**
   * {@inheritdoc}
   *
   * The seed leaf stores nothing for `text`, so it took its example in 2.x.
   */
  protected function defaultLayout(): array {
    $layout = parent::defaultLayout();
    $layout['props'][static::SEED_UUID]['props'] = [];
    return $layout;
  }

  /**
   * Runs the report, recording the steps of each progress stage.
   *
   * @return array{0: array, 1: array<string, int>, 2: array<string, int>}
   *   The rows, the steps taken per stage, and the total each announced.
   */
  private function collect(bool $every = FALSE): array {
    $steps = [];
    $totals = [];
    $rows = $this->container->get('neo_alchemist.example_defaults_report')->collect(
      NULL,
      function (string $stage, int $total) use (&$steps, &$totals) {
        $steps[$stage] = ($steps[$stage] ?? 0) + 1;
        $totals[$stage] = $total;
      },
      $every,
    );
    return [$rows, $steps, $totals];
  }

  /**
   * Creates the entities: three named, one unnamed, one of another bundle.
   */
  private function createEntities(): void {
    foreach (['a', 'b', 'c', NULL] as $name) {
      EntityTest::create(['name' => $name])->save();
    }
    // No tree field on this bundle: nothing to read.
    EntityTest::create(['type' => 'other', 'name' => 'd'])->save();
  }

  /**
   * Entities sharing the default layout are resolved once per group.
   */
  public function testSharedDefaultLayoutIsResolvedOncePerGroup(): void {
    $this->createEntities();

    [$rows, $steps, $totals] = $this->collect();

    $this->assertSame(4, $totals[ExampleDefaultsReport::STAGE_SCAN], 'Only the bundle carrying the tree field is read.');
    $this->assertSame(4, $steps[ExampleDefaultsReport::STAGE_SCAN]);
    // Two groups (name filled, name empty), each resolved under both rules.
    $this->assertSame(4, $totals[ExampleDefaultsReport::STAGE_RESOLVE]);
    $this->assertSame(4, $steps[ExampleDefaultsReport::STAGE_RESOLVE]);

    $this->assertArrayHasKey(self::ROW, $rows);
    $this->assertSame(4, $rows[self::ROW]['placements'], 'A resolved entity counts for every entity of its group.');
    $this->assertSame('"EXAMPLE LEAF TEXT"', $rows[self::ROW]['example']);
  }

  /**
   * Resolving every entity gives the same rows, without the grouping pass.
   */
  public function testEveryEntityReportsTheSameRows(): void {
    $this->createEntities();

    [$grouped] = $this->collect();
    [$rows, $steps, $totals] = $this->collect(TRUE);

    $this->assertArrayNotHasKey(ExampleDefaultsReport::STAGE_SCAN, $steps);
    $this->assertSame(8, $totals[ExampleDefaultsReport::STAGE_RESOLVE]);
    $this->assertSame(8, $steps[ExampleDefaultsReport::STAGE_RESOLVE]);
    $this->assertEquals($grouped, $rows);
  }

  /**
   * An entity storing a layout of its own is never folded into a group.
   */
  public function testEntityWithItsOwnLayoutIsResolvedItself(): void {
    $this->createEntities();
    $custom = EntityTest::create(['name' => 'e']);
    $custom->save();
    $this->authorRegionContent(
      $this->reloadEntity($custom),
      [['uuid' => 'own-leaf-uuid', 'component' => 'na_leaf']],
      ['own-leaf-uuid' => ['status' => TRUE, 'props' => []]],
    );

    [$rows, , $totals] = $this->collect();

    $this->assertSame(5, $totals[ExampleDefaultsReport::STAGE_SCAN]);
    // The two groups and the customized entity, under both rules.
    $this->assertSame(6, $totals[ExampleDefaultsReport::STAGE_RESOLVE]);
    // Its own leaf replaced the seed, and takes the example the same way.
    $this->assertSame(5, $rows[self::ROW]['placements']);
  }

}
