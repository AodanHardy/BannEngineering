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
      '#attached' => ['library' => ['bann_members/member_pages']],
      '#prefix' => '<div class="bann-member-page">',
      '#suffix' => '</div>',
    ];
    $node = $user?->get('field_member_business')->entity;
    if (!$node instanceof NodeInterface || !$node->access('update', $this->currentUser())) {
      $build['message'] = ['#plain_text' => $this->t('No editable business is linked to your account. Please contact the network administrator.')];
      return $build;
    }

    $build['#cache']['tags'] = array_merge($build['#cache']['tags'], $node->getCacheTags());
    $build['name'] = ['#type' => 'html_tag', '#tag' => 'h2', '#plain_text' => $node->label()];
    if ($node->access('view', $this->currentUser())) {
      $build['profile'] = [
        '#type' => 'link',
        '#title' => $this->t('View public profile'),
        '#url' => $node->toUrl(),
      ];
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $state = $latest->get('moderation_state')->value;
    $status = match ($state) {
      'published' => $this->t('Published'),
      'needs_review' => $this->t('Awaiting review'),
      default => $this->t('Draft'),
    };
    $build['status'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['bann-member-page__status']],
      '#plain_text' => $this->t('Editing status: @status', ['@status' => $status]),
    ];
    $build['instructions'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#plain_text' => $this->t('Choose Draft to save changes privately, or Needs review to submit them to network staff. Your published profile remains visible until changes are approved.'),
    ];
    $build['edit'] = [
      '#type' => 'link',
      '#title' => $this->t('Edit business'),
      '#url' => Url::fromRoute('entity.node.edit_form', ['node' => $node->id()]),
      '#attributes' => ['class' => ['bann-member-page__button']],
    ];
    return $build;
  }

}
