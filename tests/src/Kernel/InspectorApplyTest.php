<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Kernel;

use Drupal\Core\Render\Element;
use Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * The inspector offers Apply only where applying cannot be undone.
 *
 * An entity's layout has a draft and an undo history, so the inspector applies
 * by itself as the author moves on. A field's default layout goes live as it
 * is written, so there Apply and Cancel stay the author's to press.
 *
 * @see \Drupal\neo_alchemist\Form\InstanceComponentForm::actions()
 */
#[Group('neo_alchemist')]
class InspectorApplyTest extends HybridFieldKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The actions of the inspector's form for a component.
   */
  private function actions(ComponentTreeItem $item, string $uuid, bool $dock = TRUE): array {
    $instance = $item->getComponent($uuid);
    $form = $this->container->get('entity.form_builder')->getForm($instance->getTargetEntity(), 'alchemist_edit', [
      'neo_component_instance' => $instance,
      'neo_alchemist_dock' => $dock,
    ]);
    return $form['footer']['actions'];
  }

  /**
   * On an entity's layout the submit is there to be pressed, but not shown.
   */
  public function testEntityLayoutAppliesByItself(): void {
    $item = $this->createTestEntity()->get(static::FIELD_NAME)->first();
    $actions = $this->actions($item, static::SEED_UUID);
    $this->assertContains('hidden', $actions['#attributes']['class'], 'The author is shown no Apply.');
    $this->assertSame(['submit'], Element::children($actions), 'The submit the inspector presses remains, and no Cancel.');
  }

  /**
   * Opened on its own, the form has no inspector to press its button.
   */
  public function testStandaloneFormKeepsItsButtons(): void {
    $item = $this->createTestEntity()->get(static::FIELD_NAME)->first();
    $actions = $this->actions($item, static::SEED_UUID, FALSE);
    $this->assertNotContains('hidden', $actions['#attributes']['class'] ?? [], 'Save is shown.');
    $this->assertArrayHasKey('cancel', $actions, 'So is Cancel.');
  }

  /**
   * A default layout has no undo, so applying stays a decision.
   */
  public function testDefaultLayoutKeepsApplyAndCancel(): void {
    $item = $this->assertFieldIsHybrid($this->createTestEntity())->getFieldItem();
    $actions = $this->actions($item, static::HOST_UUID);
    $this->assertNotContains('hidden', $actions['#attributes']['class'] ?? [], 'Apply is shown.');
    $this->assertSame('Apply', (string) $actions['submit']['#value']);
    $this->assertArrayHasKey('cancel', $actions, 'So is Cancel.');
  }

}
