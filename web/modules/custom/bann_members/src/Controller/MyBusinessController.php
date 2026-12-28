<?php

namespace Drupal\bann_members\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Displays the current member's linked business.
 */
final class MyBusinessController extends ControllerBase {

  /**
   * Builds the member's business page.
   */
  public function page(): array {
    $user = $this->entityTypeManager()->getStorage('user')->load($this->currentUser()->id());
    $build = [
      '#cache' => [
        'contexts' => ['user', 'user.permissions'],
        'tags' => $user ? $user->getCacheTags() : [],
      ],
    ];
    $node = $user?->get('field_member_business')->entity;
    if (!$node instanceof NodeInterface || !$node->access('update', $this->currentUser())) {
      $build['message'] = ['#plain_text' => $this->t('No editable business is linked to your account. Please contact the network administrator.')];
      return $build;
    }

    $build['#cache']['tags'] = array_merge($build['#cache']['tags'], $node->getCacheTags());
    $build['name'] = ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => $node->label()];
    $build['edit'] = [
      '#type' => 'link',
      '#title' => $this->t('Edit business'),
      '#url' => Url::fromRoute('entity.node.edit_form', ['node' => $node->id()]),
    ];
    return $build;
  }

}
