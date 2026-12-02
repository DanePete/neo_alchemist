<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Unit;

use Drupal\neo_alchemist\ComponentTwigLinter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A lint that cries wolf is worse than no lint at all.
 *
 * `neo:alchemist:validate` reports warnings and still exits 0, so a detector
 * that over-matches never breaks a build — it teaches people to skim past the
 * whole command, taking the real finding on the next line with it. Two
 * regressions on record, both of that shape, and both pinned below:
 *
 * - Declared **slots** and `{% macro %}` parameters were absent from the
 *   safe-list, so every slotted component and every template that factored
 *   markup into a macro reported phantom "undeclared prop" warnings. One real
 *   header emitted four in a row.
 * - The mismatched-tag detector captured its condition with `(.+?)` under
 *   `/s`, which happily ran past `%}` and swallowed the rest of the file — so
 *   a correct template was reported as broken, with the whole template quoted
 *   back as the "condition".
 *
 * Everything here is a pure string function, so the service is constructed
 * directly with no container.
 *
 * @see \Drupal\neo_alchemist\ComponentTwigLinter
 */
#[Group('neo_alchemist')]
final class ComponentTwigLinterTest extends UnitTestCase {

  /**
   * The linter under test.
   */
  private ComponentTwigLinter $linter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->linter = new ComponentTwigLinter();
  }

  /**
   * A declared slot is not an undeclared prop.
   */
  public function testSlotsAreNotUndeclared(): void {
    $twig = '{% if content %}<div>{% block content %}{% endblock %}</div>{% endif %}';
    $findings = $this->linter->lint($twig, NULL, [], ['content']);
    $this->assertSame([], $this->checks($findings, 'undeclared_var'));

    // …but with the slot undeclared it is still reported.
    $findings = $this->linter->lint($twig, NULL, [], []);
    $this->assertNotSame([], $this->checks($findings, 'undeclared_var'));
  }

  /**
   * Macro parameters are locals, not props.
   */
  public function testMacroParamsAreNotUndeclared(): void {
    $twig = <<<'TWIG'
    {% macro nav(items, level) %}
      {% for item in items %}
        {% if level == 0 %}<span>{{ item.title }}</span>{% endif %}
      {% endfor %}
    {% endmacro %}
    TWIG;
    $this->assertSame(
      ['items', 'level'],
      $this->linter->macroParams('{% macro nav(items, level) %}'),
    );
    $findings = $this->linter->lint($twig, NULL, [], []);
    $this->assertSame([], $this->checks($findings, 'undeclared_var'));
  }

  /**
   * A macro parameter carrying a default value is still a parameter.
   */
  public function testMacroParamDefaultsAreStripped(): void {
    $this->assertSame(
      ['items', 'level'],
      $this->linter->macroParams('{% macro nav(items, level = 0) %}'),
    );
  }

  /**
   * A genuine typo is still reported.
   */
  public function testUndeclaredVarIsReported(): void {
    $findings = $this->linter->lint('{% if lnik %}x{% endif %}', NULL, ['link'], []);
    $this->assertCount(1, $this->checks($findings, 'undeclared_var'));
  }

  /**
   * The condition capture must not run past the end of its own tag.
   *
   * The regression: `(.+?)` under `/s` matched across `%}` until it found a
   * `%}` that happened to be followed by `<a`, so the captured "condition"
   * was most of the template and two identical conditions compared unequal.
   */
  public function testMatchingTagConditionsAreNotReported(): void {
    $twig = <<<'TWIG'
    {% if heading or description %}
      <div class="head">{{ heading.title }}</div>
    {% endif %}
    {% for item in items %}
      {% if item.link and item.link.access %}
        <a class="card" href="{{ neo_uri(item.link.uri) }}" target="{{ item.link.target }}">
      {% else %}
        <div class="card">
      {% endif %}
        <span>{{ item.text }}</span>
      {% if item.link and item.link.access %}
        </a>
      {% else %}
        </div>
      {% endif %}
    {% endfor %}
    TWIG;
    $this->assertSame([], $this->linter->mismatchedTagConditions($twig));
  }

  /**
   * An open and close that disagree produce mismatched markup.
   */
  public function testMismatchedTagConditionsAreReported(): void {
    $twig = <<<'TWIG'
    {% if item.link and item.link.access %}
      <a href="{{ neo_uri(item.link.uri) }}" target="{{ item.link.target }}">
    {% else %}
      <div>
    {% endif %}
      <span>{{ item.text }}</span>
    {% if item.link %}
      </a>
    {% else %}
      </div>
    {% endif %}
    TWIG;
    $found = $this->linter->mismatchedTagConditions($twig);
    $this->assertCount(1, $found);
    $this->assertSame('a', $found[0]['tag']);
    $this->assertSame('item.link and item.link.access', $found[0]['open']);
    $this->assertSame('item.link', $found[0]['close']);
  }

  /**
   * An <a> with no {% else %} branch is not a conditional tag pair.
   */
  public function testUnconditionalAnchorIsIgnored(): void {
    $twig = '{% if heading.anchor %}<a name="{{ heading.anchor }}"></a>{% endif %}';
    $this->assertSame([], $this->linter->mismatchedTagConditions($twig));
  }

  /**
   * A self-closed anchor earlier in the file must not become the open tag.
   *
   * The regression: the tag-body alternation allowed `{% … %}` to contain
   * anything, so from the heading's `<a name=…></a>` the body ran on through
   * `{% endif %}` and the whole carousel until it reached a `>` followed by
   * `{% else %}`. That paired the heading anchor's condition against the
   * card's, and reported a correct template as mismatched.
   */
  public function testEarlierAnchorIsNotPairedWithLaterTag(): void {
    $twig = <<<'TWIG'
    {% if heading.anchor %}<a name="{{ heading.anchor }}" title="{{ heading.title }}"></a>{% endif %}
    <div{{ heading.size }}><h2>{{ heading.title }}</h2></div>
    {% for item in items %}
      {% if item.link and item.link.access %}
        <a class="card" href="{{ neo_uri(item.link.uri) }}" target="{{ item.link.target }}">
      {% else %}
        <div class="card">
      {% endif %}
        <span>{{ item.text }}</span>
      {% if item.link and item.link.access %}
        </a>
      {% else %}
        </div>
      {% endif %}
    {% endfor %}
    TWIG;
    $this->assertSame([], $this->linter->mismatchedTagConditions($twig));
  }

  /**
   * A `spacing` prop with no `gap` prop is the pre-`gap` carrier.
   */
  public function testLegacySectionCarrierIsReported(): void {
    $yml = ['props' => ['properties' => ['spacing' => ['type' => 'spacing']]]];
    $twig = '<div{{ attributes }}><div class="container-content py-component">x</div></div>';
    $findings = $this->linter->lint($twig, $yml, ['spacing'], []);
    $messages = $this->messages($findings, 'legacy_section_carrier');
    $this->assertCount(1, $messages);
    // The hand-written carrier is named, so the fix is obvious.
    $this->assertStringContainsString('py-component', $messages[0]);
  }

  /**
   * A scheme-bearing component may declare its deliberate fixed shades.
   */
  public function testFixedShadesAreExcused(): void {
    $props = ['props' => ['properties' => ['scheme' => ['type' => 'scheme']]]];
    $twig = '<span class="bg-primary-500/85 text-accent-500"></span>'
      . '<a class="hover:text-primary-600">x</a>';

    $findings = $this->linter->lint($twig, $props, ['scheme'], []);
    $this->assertCount(1, $this->messages($findings, 'numbered_role_shade'));

    // Only the listed classes are excused; a shade the yml does not name
    // still warns, and the message names only that one.
    $yml = $props + ['fixed_shades' => ['bg-primary-500', 'text-accent-500']];
    $messages = $this->messages(
      $this->linter->lint($twig, $yml, ['scheme'], []),
      'numbered_role_shade',
    );
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('hover:text-primary-600', $messages[0]);
    $this->assertStringNotContainsString('text-accent-500', $messages[0]);

    $yml['fixed_shades'][] = 'hover:text-primary-600';
    $findings = $this->linter->lint($twig, $yml, ['scheme'], []);
    $this->assertSame([], $this->checks($findings, 'numbered_role_shade'));
  }

  /**
   * A migrated component reports nothing.
   */
  public function testGapPropSatisfiesTheCarrierCheck(): void {
    $yml = [
      'props' => [
        'properties' => [
          'spacing' => ['type' => 'spacing'],
          'gap' => ['type' => 'gap'],
        ],
      ],
    ];
    $twig = '<div{{ attributes }}><div class="container-content">x</div></div>';
    $findings = $this->linter->lint($twig, $yml, ['spacing', 'gap'], []);
    $this->assertSame([], $this->checks($findings, 'legacy_section_carrier'));
    $this->assertSame([], $this->checks($findings, 'channel_aware_inner_spacing'));
  }

  /**
   * A component with no `spacing` prop is not a stacking section.
   */
  public function testNonSectionIsNotAskedForGap(): void {
    $yml = ['props' => ['properties' => ['title' => ['type' => 'string']]]];
    $findings = $this->linter->lint('<div>x</div>', $yml, ['title'], []);
    $this->assertSame([], $this->checks($findings, 'legacy_section_carrier'));
  }

  /**
   * On a migrated component a base-size carrier is channel-aware inner spacing.
   */
  public function testChannelAwareInnerSpacingIsReported(): void {
    $yml = [
      'props' => [
        'properties' => [
          'spacing' => ['type' => 'spacing'],
          'gap' => ['type' => 'gap'],
        ],
      ],
    ];
    $twig = '<div{{ attributes }}><div class="mt-component">x</div></div>';
    $findings = $this->linter->lint($twig, $yml, ['spacing', 'gap'], []);
    $this->assertCount(1, $this->checks($findings, 'channel_aware_inner_spacing'));

    // component-spacing-reset is the documented immunisation.
    $safe = '<div{{ attributes }}><div class="component-spacing-reset"><div class="mt-component">x</div></div></div>';
    $findings = $this->linter->lint($safe, $yml, ['spacing', 'gap'], []);
    $this->assertSame([], $this->checks($findings, 'channel_aware_inner_spacing'));
  }

  /**
   * The relative size variants are immune and must not be flagged.
   */
  public function testRelativeSpacingVariantsAreNotCarriers(): void {
    $this->assertSame([], $this->linter->channelSpacingUtilities('<div class="mt-component-sm py-component-lg">x</div>'));
    $this->assertSame(['py-component'], $this->linter->channelSpacingUtilities('<div class="py-component">x</div>'));
  }

  /**
   * The title is optional, so printing it unguarded emits an empty tag.
   */
  public function testUnguardedHeadingTitleIsReported(): void {
    $props = ['heading' => ['type' => 'heading']];
    $twig = '<h2>{{ heading.title }}</h2>';
    $this->assertSame(['heading'], $this->linter->unguardedHeadingTitles($twig, $props));
  }

  /**
   * Guarding the title anywhere is taken as the author having considered it.
   */
  public function testGuardedHeadingTitleIsNotReported(): void {
    $props = ['heading' => ['type' => 'heading']];
    $twig = <<<'TWIG'
    {% if heading.anchor %}<a name="{{ heading.anchor }}" title="{{ heading.title }}"></a>{% endif %}
    {% if heading.title %}<h2>{{ heading.title }}</h2>{% endif %}
    TWIG;
    $this->assertSame([], $this->linter->unguardedHeadingTitles($twig, $props));
  }

  /**
   * A literal h1 is reported; the heading's own tag and comments are not.
   */
  public function testLiteralH1IsReported(): void {
    $checks = fn(string $twig) => array_column($this->linter->lint($twig, NULL, ['heading'], []), 'check');
    $this->assertContains('literal_h1', $checks('<h1 class="component-title">{{ heading.title }}</h1>'));
    $this->assertNotContains('literal_h1', $checks('<{{ heading.tag }} class="component-title">{{ heading.title }}</{{ heading.tag }}>'));
    $this->assertNotContains('literal_h1', $checks('{# was <h1> #}<h2>{{ heading.title }}</h2>'));
  }

  /**
   * A non-heading prop named `title` is not a heading shape.
   */
  public function testOnlyHeadingShapesAreChecked(): void {
    $props = ['heading' => ['type' => 'string']];
    $this->assertSame([], $this->linter->unguardedHeadingTitles('<h2>{{ heading.title }}</h2>', $props));
  }

  /**
   * The addClass() helper takes one array; extras are dropped silently.
   */
  public function testMultiArgAddClassIsReported(): void {
    $this->assertTrue($this->linter->multiArgAddClass("{{ attributes.addClass('a', 'b') }}"));
  }

  /**
   * The correct forms must not be flagged.
   */
  public function testCorrectAddClassFormsAreNotReported(): void {
    $this->assertFalse($this->linter->multiArgAddClass("{{ attributes.addClass(['a', 'b']) }}"));
    $this->assertFalse($this->linter->multiArgAddClass('{{ attributes.addClass(classes) }}'));
    $this->assertFalse($this->linter->multiArgAddClass("{{ attributes.addClass('a') }}"));
  }

  /**
   * A bg-neutral-0 section root silently keeps the doubled gap.
   */
  public function testNonCollapsingSurfaceIsReported(): void {
    $twig = "{% set classes = ['bg-neutral-0', 'component-bg'] %}<div{{ attributes.addClass(classes) }}></div>";
    $this->assertSame(['bg-neutral-0'], $this->linter->nonCollapsingSurfaces($twig));
  }

  /**
   * The same token on an inner element is a card, not a section surface.
   *
   * Only a class group that also carries the `component-bg` marker is a
   * background section; a card painting bg-neutral-0 inside one never took part
   * in seam collapsing and is not a finding.
   */
  public function testNonCollapsingSurfaceOffTheRootIsIgnored(): void {
    $twig = <<<'TWIG'
    {% set classes = ['bg-default', 'component-bg'] %}
    <div{{ attributes.addClass(classes) }}><div class="card bg-neutral-0">x</div></div>
    TWIG;
    $this->assertSame([], $this->linter->nonCollapsingSurfaces($twig));
  }

  /**
   * Foreground tokens are only readable over their own paired background.
   */
  public function testOrphanContentTokenIsReported(): void {
    $twig = '<form class="bg-accent-900"><input class="text-neutral-900-content"></form>';
    $found = $this->linter->orphanContentTokens($twig);
    $this->assertCount(1, $found);
    $this->assertSame('text-neutral-900-content', $found[0]['token']);
    $this->assertSame('bg-neutral-900', $found[0]['background']);
  }

  /**
   * A correctly paired token is not a finding.
   */
  public function testPairedContentTokenIsNotReported(): void {
    $twig = '<div class="bg-accent-500 text-accent-500-content">x</div>';
    $this->assertSame([], $this->linter->orphanContentTokens($twig));
  }

  /**
   * A variant prefix does not hide the pairing.
   */
  public function testPrefixedContentTokenResolvesItsBackground(): void {
    $twig = '<div class="bg-primary text-primary-content placeholder:text-primary-content">x</div>';
    $this->assertSame([], $this->linter->orphanContentTokens($twig));
  }

  /**
   * Twig comments never apply a class, so documentation must not trip a check.
   */
  public function testCommentsAreIgnored(): void {
    $twig = '{# Never write bg-neutral-0 with component-bg, or py-component. #}<div class="bg-default">x</div>';
    $this->assertSame([], $this->linter->nonCollapsingSurfaces($twig));
    $this->assertSame([], $this->linter->channelSpacingUtilities($twig));
  }

  /**
   * Existing detectors keep working after the move off the command class.
   */
  public function testMovedDetectorsStillWork(): void {
    $this->assertTrue($this->linter->hasDynamicClasses('<div class="bg-{{ color }}-500">'));
    $this->assertFalse($this->linter->hasDynamicClasses('<div class="bg-primary">'));
    $this->assertSame(
      ['text-accent-500', 'hover:bg-primary-600'],
      $this->linter->numberedRoleShadeClasses('<div class="text-accent-500 hover:bg-primary-600 text-primary">'),
    );
    // Base is scheme-scoped and deliberately not matched.
    $this->assertSame([], $this->linter->numberedRoleShadeClasses('<div class="bg-neutral-100">'));
    $this->assertSame(
      ['item.link'],
      $this->linter->hrefsWithoutTarget('<a href="{{ neo_uri(item.link.uri, item.link.options) }}">x</a>'),
    );
    $this->assertSame(
      [],
      $this->linter->hrefsWithoutTarget('<a href="{{ neo_uri(item.link.uri) }}" target="{{ item.link.target }}">x</a>'),
    );
  }

  /**
   * An href built with no `.access` guard open above it is reported.
   */
  public function testUnguardedLinkAccessIsReported(): void {
    $twig = '{% if item.link %}<a href="{{ neo_uri(item.link.uri) }}">x</a>{% endif %}';
    $this->assertSame(['item.link'], $this->linter->unguardedLinkAccess($twig));
  }

  /**
   * The guard clears the check whichever branch of the condition builds it.
   */
  public function testGuardedLinkAccessIsNotReported(): void {
    $twig = '{% if item.link and item.link.access %}<a href="{{ neo_uri(item.link.uri) }}">x</a>{% endif %}';
    $this->assertSame([], $this->linter->unguardedLinkAccess($twig));
  }

  /**
   * The `{% set href = … %}` idiom is read like an inline anchor.
   */
  public function testUnguardedLinkAccessReadsSetExpressions(): void {
    $twig = '{% set href = item.link.uri ? neo_uri(item.link.uri) : null %}{% if href %}<a href="{{ href }}">x</a>{% endif %}';
    $this->assertSame(['item.link'], $this->linter->unguardedLinkAccess($twig));

    $guarded = '{% set href = (item.link.access and item.link.uri) ? neo_uri(item.link.uri) : null %}';
    $this->assertSame([], $this->linter->unguardedLinkAccess($guarded));
  }

  /**
   * Guarding one loop does not excuse another that goes bare.
   *
   * The shape a file-wide search would clear, and the reason the check walks
   * the open-condition stack instead.
   */
  public function testUnguardedLinkAccessIsScopedToTheOpenGuards(): void {
    $twig = <<<'TWIG'
      {% for item in links %}
        {% if item.link %}<a href="{{ neo_uri(item.link.uri) }}">x</a>{% endif %}
      {% endfor %}
      {% for item in items %}
        {% if item.link and item.link.access %}<a href="{{ neo_uri(item.link.uri) }}">y</a>{% endif %}
      {% endfor %}
      TWIG;
    $this->assertSame(['item.link'], $this->linter->unguardedLinkAccess($twig));
  }

  /**
   * An {% else %} branch is not covered by the condition it hangs off.
   */
  public function testUnguardedLinkAccessIgnoresTheElseBranch(): void {
    $twig = '{% if item.link.access %}<span>x</span>{% else %}<a href="{{ neo_uri(item.link.uri) }}">x</a>{% endif %}';
    $this->assertSame(['item.link'], $this->linter->unguardedLinkAccess($twig));
  }

  /**
   * A guard opened further out still counts once nested conditions intervene.
   */
  public function testUnguardedLinkAccessSeesOuterGuards(): void {
    $twig = '{% if item.link.access %}{% if item.icon %}<a href="{{ neo_uri(item.link.uri) }}">x</a>{% endif %}{% endif %}';
    $this->assertSame([], $this->linter->unguardedLinkAccess($twig));
  }

  /**
   * Menu items are access-filtered before render, so they need no guard.
   */
  public function testMenuLinksAreExemptFromTheAccessGuard(): void {
    $twig = '{% for item in nav %}<a href="{{ neo_uri(item.url.uri) }}">x</a>{% endfor %}';
    $props = ['nav' => ['type' => 'menu']];
    // Without the prop map there is nothing to exempt against.
    $this->assertSame(['item.url'], $this->linter->unguardedLinkAccess($twig));
    $this->assertSame([], $this->linter->unguardedLinkAccess($twig, $props));
  }

  /**
   * The exemption follows a menu into nested levels and recursive macros.
   */
  public function testMenuExemptionFollowsNestingAndMacros(): void {
    $nested = '{% for col in links %}{% for link in col.below %}<a href="{{ neo_uri(link.url.uri) }}">x</a>{% endfor %}{% endfor %}';
    $macro = '{% macro nav(items, level) %}{% for item in items %}<a href="{{ neo_uri(item.url.uri) }}">x</a>{{ menus.nav(item.below, level + 1) }}{% endfor %}{% endmacro %}{{ menus.nav(links, 0) }}';
    $props = ['links' => ['type' => 'menu']];
    $this->assertSame([], $this->linter->unguardedLinkAccess($nested, $props));
    $this->assertSame([], $this->linter->unguardedLinkAccess($macro, $props));
  }

  /**
   * A menu prop does not excuse an unrelated link prop in the same template.
   */
  public function testMenuExemptionDoesNotCoverSiblingLinkProps(): void {
    $twig = '{% for item in nav %}<a href="{{ neo_uri(item.url.uri) }}">x</a>{% endfor %}'
      . '{% if card.link %}<a href="{{ neo_uri(card.link.uri) }}">y</a>{% endif %}';
    $this->assertSame(
      ['card.link'],
      $this->linter->unguardedLinkAccess($twig, [
        'nav' => ['type' => 'menu'],
        'card' => ['type' => 'object'],
      ]),
    );
  }

  /**
   * A card link whose title only gates an arrow is reported.
   *
   * The shape list_s2 shipped with: a sibling CTA loop printing the same
   * `item.link.title` expression must not clear the card loop.
   */
  public function testUnusedLinkTitleIsReported(): void {
    $twig = <<<'TWIG'
      {% for item in items %}
        {% if item.link and item.link.access %}<a href="{{ neo_uri(item.link.uri) }}" target="{{ item.link.target }}">{% endif %}
        {% if item.link and item.link.title %}<span>→</span>{% endif %}
      {% endfor %}
      {% for item in links %}
        <a href="{{ neo_uri(item.link.uri) }}">{{ item.link.title }}</a>
      {% endfor %}
      TWIG;
    $props = $this->linkProps();
    $this->assertSame(['items[].link'], $this->linter->unusedLinkTitles($twig, $props));
    $yml = ['props' => ['properties' => $props]];
    $findings = $this->linter->lint($twig, $yml, ['items', 'links'], []);
    $this->assertCount(1, $this->checks($findings, 'unused_link_title'));
  }

  /**
   * A printed title, or one assigned for later, is in use.
   */
  public function testUsedLinkTitleIsNotReported(): void {
    $props = $this->linkProps();
    $printed = '{% for item in items %}<a title="{{ item.link.title }}" href="{{ neo_uri(item.link.uri) }}">x</a>{% endfor %}';
    $set = '{% for item in items %}{% set label = item.link.title|default("More") %}<a href="{{ neo_uri(item.link.uri) }}">{{ label }}</a>{% endfor %}';
    $this->assertSame([], $this->linter->unusedLinkTitles($printed, $props));
    $this->assertSame([], $this->linter->unusedLinkTitles($set, $props));
  }

  /**
   * A link, or its loop item, handed on whole may be printed elsewhere.
   */
  public function testLinkPassedWholeIsNotReported(): void {
    $props = $this->linkProps();
    $link = '{% for item in items %}{% set target = item.link.access ? item.link : null %}<a href="{{ neo_uri(target.uri) }}">x</a>{% endfor %}';
    $item = '{% for item in items %}{{ cards.card(item) }}{% endfor %}';
    $include = '{% for item in items %}<a href="{{ neo_uri(item.link.uri) }}">{{ include("front:label") }}</a>{% endfor %}';
    $this->assertSame([], $this->linter->unusedLinkTitles($link, $props));
    $this->assertSame([], $this->linter->unusedLinkTitles($item, $props));
    $this->assertSame([], $this->linter->unusedLinkTitles($include, $props));
  }

  /**
   * An include that cannot see the context does not excuse the link.
   */
  public function testIsolatedIncludeStillReports(): void {
    $twig = '{% for item in items %}<a href="{{ neo_uri(item.link.uri) }}">{{ include("front:monogram", {text: item.title}, with_context = false) }}</a>{% endfor %}';
    $this->assertSame(['items[].link'], $this->linter->unusedLinkTitles($twig, $this->linkProps()));
  }

  /**
   * Top-level links are checked; `url` props and unlooped arrays are not.
   */
  public function testUnusedLinkTitleScope(): void {
    $props = ['cta' => ['type' => 'link'], 'more' => ['type' => 'url']];
    $twig = '<a href="{{ neo_uri(cta.uri) }}">x</a><a href="{{ neo_uri(more.uri) }}">y</a>';
    $this->assertSame(['cta'], $this->linter->unusedLinkTitles($twig, $props));
    $this->assertSame([], $this->linter->unusedLinkTitles('{{ items|length }}', $this->linkProps()));
  }

  /**
   * An `items[].link` and `links[].link` prop map.
   *
   * @return array
   *   The raw `props.properties` map.
   */
  private function linkProps(): array {
    $array = static fn (): array => [
      'type' => 'array',
      'items' => [
        'type' => 'object',
        'properties' => ['link' => ['type' => 'link']],
      ],
    ];
    return ['items' => $array(), 'links' => $array()];
  }

  /**
   * Returns the findings matching a check id.
   *
   * @param array $findings
   *   Findings as returned by lint().
   * @param string $check
   *   The check id to filter on.
   *
   * @return array
   *   The matching findings.
   */
  private function checks(array $findings, string $check): array {
    return array_values(array_filter(
      $findings,
      static fn (array $f): bool => $f['check'] === $check,
    ));
  }

  /**
   * Returns the messages of the findings matching a check id.
   *
   * @param array $findings
   *   Findings as returned by lint().
   * @param string $check
   *   The check id to filter on.
   *
   * @return string[]
   *   The matching messages.
   */
  private function messages(array $findings, string $check): array {
    return array_map(
      static fn (array $f): string => $f['message'],
      $this->checks($findings, $check),
    );
  }

}
