<?php

namespace Drupal\bann_members\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Lists and displays submitted member business revisions for reviewers.
 */
final class MemberReviewController extends ControllerBase {

  /**
   * Builds the review queue.
   */
  public function listing(): array {
    $storage = $this->entityTypeManager()->getStorage('node');
    $revisions = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'member_business')
      ->latestRevision()
      ->execute();
    $rows = [];
    foreach ($storage->loadMultipleRevisions(array_keys($revisions)) as $revision) {
      if ($revision->get('moderation_state')->value !== 'needs_review' || !$revision->access('update', $this->currentUser())) {
        continue;
      }
      $submitter = $revision->getRevisionUser();
      $rows[] = [
        'name' => $revision->label(),
        'submitter' => $submitter ? $submitter->getDisplayName() : $this->t('Deleted account'),
        'date' => \Drupal::service('date.formatter')->format($revision->getRevisionCreationTime(), 'short'),
        'state' => $this->t('Needs review'),
        'review' => [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Review'),
            '#url' => Url::fromRoute('bann_members.review', [
              'node' => $revision->id(),
              'revision' => $revision->getRevisionId(),
            ]),
          ],
        ],
      ];
    }
    return [
      '#attached' => ['library' => ['bann_members/member_pages']],
      '#prefix' => '<div class="bann-member-page">',
      '#suffix' => '</div>',
      '#cache' => ['contexts' => ['user', 'user.permissions'], 'tags' => ['node_list'], 'max-age' => 0],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Business'), $this->t('Submitted by'), $this->t('Submitted'), $this->t('State'), $this->t('Action')],
        '#rows' => $rows,
        '#empty' => $this->t('There are no member businesses awaiting review.'),
        '#attributes' => ['class' => ['bann-member-page__table']],
      ],
    ];
  }

  /**
   * Restricts review to the current submitted revision of a business.
   */
  public function access(NodeInterface $node, $revision, AccountInterface $account): AccessResultInterface {
    $storage = $this->entityTypeManager()->getStorage('node');
    $latest_id = $storage->getLatestRevisionId($node->id());
    $latest = $latest_id ? $storage->loadRevision($latest_id) : NULL;
    $allowed = $account->hasPermission('review member businesses')
      && $node->bundle() === 'member_business'
      && (string) $latest_id === (string) $revision
      && $latest
      && $latest->get('moderation_state')->value === 'needs_review'
      && $latest->access('update', $account);
    return AccessResult::allowedIf((bool) $allowed)
      ->cachePerUser()
      ->cachePerPermissions()
      ->addCacheableDependency($node)
      ->setCacheMaxAge(0);
  }

  /**
   * Renders the pending revision and links to the moderation form.
   */
  public function review(NodeInterface $node, $revision): array {
    $pending = $this->entityTypeManager()->getStorage('node')->loadRevision($revision);
    return [
      '#attached' => ['library' => ['bann_members/member_pages']],
      '#cache' => ['max-age' => 0, 'contexts' => ['user', 'user.permissions'], 'tags' => $node->getCacheTags()],
      'instructions' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['bann-member-page']],
        'text' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#plain_text' => $this->t('This is the submitted revision, not the public profile. Edit it and choose Published to approve it or Draft to return it to the member.'),
        ],
        'edit' => [
          '#type' => 'link',
          '#title' => $this->t('Review and decide'),
          '#url' => Url::fromRoute('entity.node.edit_form', ['node' => $node->id()]),
          '#attributes' => ['class' => ['bann-member-page__button']],
        ],
      ],
      'revision' => $this->entityTypeManager()->getViewBuilder('node')->view($pending, 'full'),
    ];
  }

}
