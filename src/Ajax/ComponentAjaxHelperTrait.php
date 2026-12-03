<?php

namespace Drupal\neo_alchemist\Ajax;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\HtmlCommand;
use Drupal\neo_alchemist\ComponentInstanceInterface;
use Drupal\neo_alchemist\ComponentManageHelper;
use Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\neo_modal\Ajax\NeoModalCloseCommand;

/**
 * Provides a helper to update component build pages via ajax.
 *
 * @internal
 */
trait ComponentAjaxHelperTrait {

  /**
   * Gets an AJAX response for component management operations.
   *
   * @param string|null $manageId
   *   The ID of the management container element to target with iframe
   *   commands.
   * @param string|null $draftId
   *   The ID of the draft element to focus on.
   * @param \Drupal\neo_alchemist\ComponentInstanceInterface|\Drupal\neo_alchemist\Plugin\Field\FieldType\ComponentTreeItem|null $instance
   *   The component instance or tree item being managed.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   The AJAX response with UI update commands.
   */
  protected function getComponentReponse(
    ?string $manageId = NULL,
    ?string $draftId = NULL,
    ComponentInstanceInterface|ComponentTreeItem|null $instance = NULL,
  ): AjaxResponse {
    $response = new AjaxResponse();

    // Add iframe command if management ID is provided.
    if ($manageId !== NULL) {
      $response->addCommand(new InstanceComponentManageIframeCommand('#' . $manageId . ' iframe'));
    }

    // Always add modal close command.
    $response->addCommand(new NeoModalCloseCommand());

    // What the write said ("Updated component Hero S5 successfully…") goes up
    // as toasts under the editor's header. Left in the messenger, it showed
    // in whatever rendered next: the inspector's next form, at its top.
    foreach ($this->messenger()->deleteAll() as $type => $messages) {
      foreach ($messages as $message) {
        $response->addCommand(new InstanceComponentManageToastCommand(
          PlainTextOutput::renderFromHtml((string) $message),
          $type === 'error' ? 'error' : 'status',
        ));
      }
    }

    // Update dynamic operations if instance is provided.
    if ($instance !== NULL) {
      $item = $instance instanceof ComponentInstanceInterface
        ? $instance->getFieldItem()
        : $instance;

      $selector = '#' . ComponentManageHelper::getId($item) . ' .neo-alchemist-manage--top-save';
      $operations = ComponentManageHelper::buildDynamicOperations($item);
      $response->addCommand(new HtmlCommand($selector, $operations));
      // The status line follows the draft, and Undo and Redo name the step a
      // write just made or took back.
      if (!$item->belongsToFieldConfig()) {
        $selector = '#' . ComponentManageHelper::getId($item) . ' .neo-alchemist-manage--top-status';
        $response->addCommand(new HtmlCommand($selector, ComponentManageHelper::buildDraftStatus($item)));
        $selector = '#' . ComponentManageHelper::getId($item) . ' .neo-alchemist-manage--top-history';
        $response->addCommand(new HtmlCommand($selector, ComponentManageHelper::buildHistoryOperations($item)));
      }
    }

    // Last: the inspector runs what was waiting on its Apply when this lands
    // (opening Save's dialog, say), which needs the re-rendered header and
    // must not be closed by the command above.
    if ($draftId !== NULL) {
      $response->addCommand(new InstanceComponentManageFocusCommand($draftId));
    }

    return $response;
  }

}
