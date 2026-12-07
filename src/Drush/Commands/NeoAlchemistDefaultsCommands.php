<?php

declare(strict_types=1);

namespace Drupal\neo_alchemist\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\neo_alchemist\ComponentYmlDefaultWriter;
use Drupal\neo_alchemist\ExampleDefaultsReport;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The 3.0 migration: from examples-as-defaults to `default:`.
 */
final class NeoAlchemistDefaultsCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    #[Autowire(service: 'neo_alchemist.example_defaults_report')]
    private readonly ExampleDefaultsReport $report,
    #[Autowire(service: 'neo_alchemist.component_yml_default_writer')]
    private readonly ComponentYmlDefaultWriter $writer,
  ) {
    parent::__construct();
  }

  /**
   * Lists the props whose placements took their author's examples.
   *
   * From neo_alchemist 3.0 a placement starts from a prop's `default:` and
   * never from its `examples:`, which fill previews only. Under 2.x an
   * author's examples were a placement's starting value wherever it stored
   * nothing for the prop. This resolves every placement on the site both ways
   * and lists each component prop whose value changes, with how many
   * placements, a sample page, and whether the value looks like scaffolding
   * (placehold.co, "Example title", lorem ipsum).
   *
   * Entities that store no layout of their own (a locked layout, a hybrid or
   * custom one nobody has edited) all render their bundle's default layout,
   * so one is resolved for each set of them with the same fields filled in,
   * and it counts for the rest. `--all` resolves every one instead: slow on
   * a site with thousands of them, and only finds more where a bound prop
   * reads through a reference (a media's alt text, say) that some lack.
   *
   * For each prop whose example was meant as a real default, `--fix` writes
   * `default:` (the example's value) into the component's yml, beside its
   * `examples:`, without reformatting the file. `--styles` does that for
   * every style prop listed. `--fix` copies the whole example: when only part
   * of an object was meant (a heading's size, an image's alt beside a
   * placeholder src), write a partial `default:` by hand instead. Leave
   * scaffolding alone: losing it is the point. Then clear caches, re-run the
   * report, and commit the theme's ymls with the update.
   */
  #[CLI\Command(name: 'neo:alchemist:defaults', aliases: ['neoa-defaults'])]
  #[CLI\Option(name: 'component', description: 'Only this SDC, e.g. front:hero_s1.')]
  #[CLI\Option(name: 'fix', description: 'Comma-separated <sdc>.<prop> to give a default equal to their examples, e.g. front:hero_s1.height.')]
  #[CLI\Option(name: 'styles', description: 'Give every listed style prop a default equal to its examples.')]
  #[CLI\Option(name: 'all', description: 'Resolve every entity, not one for each group sharing a default layout.')]
  #[CLI\FieldLabels(labels: [
    'prop' => 'Prop',
    'kind' => 'Kind',
    'placements' => 'Placements',
    'scaffolding' => 'Scaffolding',
    'example' => 'Value in 2.x',
    'now' => 'Value in 3.0',
    'sample' => 'Sample page',
    'entries' => 'Library entries',
  ])]
  #[CLI\DefaultFields(fields: ['prop', 'kind', 'placements', 'scaffolding', 'example', 'sample'])]
  #[CLI\Usage(name: 'drush neo:alchemist:defaults', description: 'What 3.0 changes on this site.')]
  #[CLI\Usage(name: 'drush neoa-defaults --all', description: 'The same, resolving every entity (slow on a large site).')]
  #[CLI\Usage(name: 'drush neoa-defaults --styles', description: 'Give every style prop listed a default.')]
  #[CLI\Usage(name: 'drush neoa-defaults --fix=front:site_header.logo,front:galleria_item_page.gallery', description: 'Give those props a default.')]
  public function defaults(
    array $options = [
      'component' => NULL,
      'fix' => NULL,
      'styles' => FALSE,
      'all' => FALSE,
      'format' => 'table',
    ],
  ): RowsOfFields {
    $stderr = $this->io()->getErrorStyle();
    $labels = [
      ExampleDefaultsReport::STAGE_SCAN => dt('Grouping entities that share a default layout'),
      ExampleDefaultsReport::STAGE_RESOLVE => dt('Resolving placements under the 2.x and 3.0 rules'),
    ];
    $bars = [];
    $totals = [];
    $rows = $this->report->collect(
      $options['component'] ?: NULL,
      function (string $stage, int $total) use (&$bars, &$totals, $labels, $stderr) {
        if (!isset($bars[$stage])) {
          foreach ($bars as $bar) {
            $bar->finish();
            $stderr->newLine();
          }
          $stderr->writeln($labels[$stage] ?? $stage);
          $totals[$stage] = $total;
          $bars = [$stage => $stderr->createProgressBar($total)];
          $bars[$stage]->start();
        }
        $bars[$stage]->advance();
      },
      (bool) $options['all'],
    );
    foreach ($bars as $bar) {
      $bar->finish();
      $stderr->newLine();
    }
    $scanned = $totals[ExampleDefaultsReport::STAGE_SCAN] ?? 0;
    $resolved = intdiv($totals[ExampleDefaultsReport::STAGE_RESOLVE] ?? 0, 2);
    if ($scanned > $resolved) {
      $this->logger()->notice(dt('Resolved @resolved of @scanned entities: each of the rest renders a default layout with the same fields filled in as one of them. --all resolves every entity.', [
        '@resolved' => $resolved,
        '@scanned' => $scanned,
      ]));
    }

    $targets = array_filter(array_map('trim', explode(',', (string) $options['fix'])));
    if ($options['styles']) {
      foreach ($rows as $key => $row) {
        if ($row['kind'] === 'style') {
          $targets[] = $key;
        }
      }
    }
    if ($targets) {
      foreach (array_unique($targets) as $target) {
        $dot = strrpos($target, '.');
        if ($dot === FALSE) {
          $this->logger()->error(dt('@target is not <sdc>.<prop>.', ['@target' => $target]));
          continue;
        }
        $result = $this->writer->addDefault(substr($target, 0, $dot), substr($target, $dot + 1));
        $method = $result === ComponentYmlDefaultWriter::ADDED ? 'success' : 'warning';
        $this->logger()->{$method}(dt('@target: @result', ['@target' => $target, '@result' => $result]));
      }
      $this->logger()->notice(dt('Clear caches (drush cr) and run this again to see what is left.'));
    }

    $out = [];
    foreach ($rows as $key => $row) {
      $out[$key] = [
        'prop' => $key,
        'kind' => $row['kind'],
        'placements' => $row['placements'],
        'scaffolding' => $row['scaffolding'] ? 'yes' : '',
        'example' => $row['example'],
        'now' => $row['now'],
        'sample' => $row['sample'],
        'entries' => implode(', ', $row['entries']),
      ];
    }
    if (!$out) {
      $this->logger()->success(dt('No placement takes a value from examples: nothing changes in 3.0.'));
    }
    return new RowsOfFields($out);
  }

}
