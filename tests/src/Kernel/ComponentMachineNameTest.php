<?php

declare(strict_types=1);

namespace Drupal\Tests\neo_alchemist\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\neo_alchemist\Entity\Component;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A library entry's id: chosen on the add form, generated otherwise.
 *
 * A second entry for the same SDC used to come out as `<sdc>_2` with no way
 * to name it, and the id is config that sticks in exports and code.
 *
 * @group neo_alchemist
 */
final class ComponentMachineNameTest extends KernelTestBase {

  use UserCreationTrait;

  private const SDC = 'neo_alchemist_test:na_falsy_object';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'link',
    'options',
    'entity_test',
    'neo_settings',
    'neo_alchemist',
    'neo_alchemist_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');
    $this->setUpCurrentUser(['uid' => 1], ['administer neo_alchemist']);
  }

  /**
   * Without an id, save() takes the SDC name, then the next `_N`.
   */
  public function testGeneratedIdWhenNoneGiven(): void {
    $this->assertSame('na_falsy_object', $this->createEntry()->id());
    $this->assertSame('na_falsy_object_2', $this->createEntry()->id());
    $this->assertSame('na_falsy_object_3', $this->createEntry()->id());
  }

  /**
   * An id set before the first save is kept.
   */
  public function testChosenIdIsKept(): void {
    $entry = $this->createEntry('na_falsy_object_related');
    $this->assertSame('na_falsy_object_related', $entry->id());
  }

  /**
   * An id that only starts with the SDC name does not block it.
   */
  public function testLookalikeIdDoesNotCollide(): void {
    $this->createEntry('na_falsy_object_dark');
    $this->createEntry('na_falsy_object_2x');
    $this->assertSame('na_falsy_object', $this->createEntry()->id());
  }

  /**
   * The add form asks for the id, prefilled with the free suggestion.
   */
  public function testAddFormOffersTheFreeSuggestion(): void {
    $this->createEntry();
    $form = $this->buildForm($this->newEntry(), 'add');
    $this->assertSame('machine_name', $form['id']['#type']);
    $this->assertSame('na_falsy_object_2', $form['id']['#default_value']);
    $this->assertFalse($form['id']['#disabled']);
    $this->assertSame(['label'], $form['id']['#machine_name']['source']);
  }

  /**
   * On edit the id is shown but cannot change.
   */
  public function testEditFormLocksTheId(): void {
    $entry = $this->createEntry('na_falsy_object_related');
    $form = $this->buildForm($entry, 'edit');
    $this->assertSame('na_falsy_object_related', $form['id']['#default_value']);
    $this->assertTrue($form['id']['#disabled']);
  }

  /**
   * Submitting the add form saves under the name typed in.
   */
  public function testAddFormSavesTheChosenName(): void {
    $this->createEntry();
    $form_state = $this->submit('Related items', 'na_falsy_object_related');
    $this->assertSame([], $form_state->getErrors());
    $this->assertNotNull(Component::load('na_falsy_object_related'));
    $this->assertNull(Component::load('na_falsy_object_2'));
  }

  /**
   * The add form refuses a name another entry already uses.
   */
  public function testAddFormRefusesTakenName(): void {
    $this->createEntry();
    $form_state = $this->submit('Duplicate', 'na_falsy_object');
    $this->assertArrayHasKey('id', $form_state->getErrors());
  }

  /**
   * Creates and saves an entry for the fixture SDC.
   */
  private function createEntry(?string $id = NULL): Component {
    $entry = $this->newEntry();
    if ($id !== NULL) {
      $entry->set('id', $id);
    }
    $entry->save();
    return $entry;
  }

  /**
   * An unsaved entry, as the add controller creates it.
   */
  private function newEntry(): Component {
    return Component::create([
      'label' => 'Machine name fixture',
      'description' => 'Machine name fixture',
      'component' => self::SDC,
      'status' => TRUE,
    ]);
  }

  /**
   * Builds the entity form for an entry.
   */
  private function buildForm(Component $entry, string $operation): array {
    return $this->container->get('entity.form_builder')
      ->getForm($entry, $operation);
  }

  /**
   * Submits the add form for a new entry.
   */
  private function submit(string $label, string $id): FormState {
    $form_object = $this->container->get('entity_type.manager')
      ->getFormObject('neo_component', 'add')
      ->setEntity($this->newEntry());
    $form_state = (new FormState())->setValues([
      'label' => $label,
      'id' => $id,
      'description' => '',
      'op' => 'Save',
    ]);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    return $form_state;
  }

}
