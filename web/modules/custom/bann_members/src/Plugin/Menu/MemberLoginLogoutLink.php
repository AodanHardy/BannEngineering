<?php

namespace Drupal\bann_members\Plugin\Menu;

use Drupal\user\Plugin\Menu\LoginLogoutMenuLink;

/**
 * Labels Drupal's access-aware login link for members.
 */
final class MemberLoginLogoutLink extends LoginLogoutMenuLink {

  /**
   * {@inheritdoc}
   */
  public function getTitle() {
    return $this->currentUser->isAuthenticated() ? $this->t('Log out') : $this->t('Member sign-in');
  }

}
