<?php

use Drupal\node\Entity\Node;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media_library\MediaLibraryState;
use Drupal\user\Entity\User;
use GuzzleHttp\Cookie\CookieJar;

if (getenv('IS_DDEV_PROJECT') !== 'true') {
  throw new \RuntimeException('Run this test only in a DDEV development environment.');
}
$nodes = [];
$users = [];
$testMedia = NULL;
$testFile = NULL;
$password = bin2hex(random_bytes(24));
$suffix = bin2hex(random_bytes(8));
$base = \Drupal::request()->getSchemeAndHttpHost();
$client = \Drupal::httpClient();
$jar = new CookieJar();
$request = static function (string $method, string $path, array $options = []) use ($client, $jar, $base) {
  return $client->request($method, $base . $path, $options + ['cookies' => $jar, 'http_errors' => FALSE, 'allow_redirects' => FALSE]);
};
$staffJar = new CookieJar();
$staffRequest = static function (string $method, string $path, array $options = []) use ($client, $staffJar, $base) {
  return $client->request($method, $base . $path, $options + ['cookies' => $staffJar, 'http_errors' => FALSE, 'allow_redirects' => FALSE]);
};
$anonymousRequest = static function (string $path) use ($client, $base) {
  return $client->request('GET', $base . $path, ['http_errors' => FALSE, 'allow_redirects' => FALSE]);
};
$logoSource = static function (string $html): string {
  $dom = new DOMDocument();
  $previous = libxml_use_internal_errors(TRUE);
  try {
    $dom->loadHTML($html);
  }
  finally {
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
  }
  $xpath = new DOMXPath($dom);
  $image = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " member-profile__logo ")]//img')->item(0);
  return $image ? $image->getAttribute('src') : '';
};
$assert = static function (bool $result, string $message): void {
  if (!$result) {
    throw new \RuntimeException($message);
  }
  echo "PASS: $message\n";
};
$formFields = static function (string $html, string $id): array {
  $dom = new DOMDocument();
  $previous = libxml_use_internal_errors(TRUE);
  try {
    $loaded = $dom->loadHTML($html);
  }
  finally {
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
  }
  if (!$loaded) {
    throw new \RuntimeException('Could not parse the response form.');
  }
  $xpath = new DOMXPath($dom);
  $forms = $xpath->query('//form[@id="' . $id . '"]');
  if ($forms->length !== 1) {
    throw new \RuntimeException('Expected form was not found: ' . $id);
  }
  $values = [];
  foreach ($xpath->query('.//input[@name]', $forms->item(0)) as $input) {
    $type = strtolower($input->getAttribute('type'));
    if (in_array($type, ['submit', 'button', 'file', 'image'], TRUE) || (in_array($type, ['checkbox', 'radio'], TRUE) && !$input->hasAttribute('checked'))) {
      continue;
    }
    $values[$input->getAttribute('name')] = $input->getAttribute('value');
  }
  foreach ($xpath->query('.//textarea[@name]', $forms->item(0)) as $input) {
    $values[$input->getAttribute('name')] = $input->textContent;
  }
  foreach ($xpath->query('.//select[@name]', $forms->item(0)) as $select) {
    $selected = $xpath->query('./option[@selected]', $select)->item(0) ?: $xpath->query('./option', $select)->item(0);
    if ($selected) {
      $values[$select->getAttribute('name')] = $selected->getAttribute('value');
    }
  }
  return $values;
};

try {
  foreach (['A', 'B'] as $name) {
    $node = Node::create([
      'type' => 'member_business',
      'title' => "Temporary member test $name $suffix",
      'status' => 1,
      'moderation_state' => 'published',
      'field_member_summary' => 'Original test summary',
      'field_featured' => 0,
    ]);
    $node->save();
    $nodes[] = $node;
    $user = User::create([
      'name' => "member-test-$name-$suffix",
      'mail' => "member-$name-$suffix@example.invalid",
      'status' => 1,
      'roles' => ['member'],
      'field_member_business' => $node->id(),
    ]);
    $user->setPassword($password);
    $user->save();
    $users[] = $user;
  }
  [$a, $b] = $nodes;
  [$member, $other] = $users;
  $assert($a->access('update', $member) && !$b->access('update', $member), 'Members can update only their linked business');
  $assert(!$a->access('update', $other) && $b->access('update', $other), 'The second member is isolated');
  foreach (['title', 'field_featured', 'status', 'uid', 'path'] as $field) {
    $assert(!$a->get($field)->access('edit', $member), "Restricted field $field denies edit access");
  }
  foreach (['field_main_image', 'field_member_summary', 'field_body', 'field_county', 'field_town', 'field_specialisms', 'field_website', 'field_public_email', 'field_telephone'] as $field) {
    $assert($a->get($field)->access('edit', $member), "Editable field $field permits edit access");
  }
  $assert(!$member->get('field_member_business')->access('edit', $member), 'Account business link denies member edits');
  $assert(!$member->get('roles')->access('edit', $member), 'Account roles deny member edits');
  $assert(!\Drupal::entityTypeManager()->getAccessControlHandler('node')->createAccess('member_business', $member), 'Members cannot create businesses');
  $assert(!$a->access('delete', $member), 'Members cannot delete businesses');
  $admin = User::load(1);
  $assert($member->get('field_member_business')->access('edit', $admin), 'Account administrators can manage the business link');
  $media_storage = \Drupal::entityTypeManager()->getStorage('media');
  $media_ids = array_values($media_storage->getQuery()->accessCheck(FALSE)->condition('bundle', 'image')->condition('status', 1)->range(0, 2)->execute());
  $media = isset($media_ids[0]) ? $media_storage->load($media_ids[0]) : NULL;
  $replacement = isset($media_ids[1]) ? $media_storage->load($media_ids[1]) : NULL;
  $assert((bool) $media && (bool) $replacement, 'Two published images are available for the Media Library test');
  $a->set('field_main_image', $media->id())->save();
  $b->set('field_main_image', $media->id())->save();
  $b->setNewRevision(TRUE);
  $b->set('moderation_state', 'draft');
  $b->set('field_member_summary', 'Private test revision for business B')->save();
  $extra = User::create([
    'name' => "member-extra-$suffix",
    'mail' => "member-extra-$suffix@example.invalid",
    'status' => 1,
    'roles' => ['member', 'content_editor'],
    'field_member_business' => $a->id(),
  ]);
  $extra->setPassword($password);
  $extra->save();
  $users[] = $extra;
  $assert(!$b->access('view revision', $extra), 'A member with another role cannot view another business revision');
  $assert((string) $media->getOwnerId() !== (string) $member->id(), 'Selected image belongs to another account');
  $assert($media && !$media->access('update', $member) && !$media->access('delete', $member), 'Members cannot edit or delete another organisation’s media');
  $assert(!\Drupal::entityTypeManager()->getAccessControlHandler('media')->createAccess('image', $member), 'Members cannot create media');
  $sourceFile = $media->get('field_media_image')->entity;
  $uri = \Drupal::service('file_system')->copy($sourceFile->getFileUri(), 'temporary://bann-member-test-' . $suffix . '-' . basename($sourceFile->getFileUri()));
  $testFile = File::create(['uri' => $uri, 'uid' => $member->id(), 'status' => 1]);
  $testFile->save();
  $testMedia = Media::create([
    'bundle' => 'image',
    'name' => 'Temporary member test logo ' . $suffix,
    'uid' => 1,
    'status' => 1,
    'field_media_image' => ['target_id' => $testFile->id(), 'alt' => 'Temporary test logo'],
  ]);
  $testMedia->save();
  $assert(!$testFile->access('delete', $member) && !$testFile->access('update', $member), 'Members cannot delete or update even their own file while media uses it');
  $stateFor = static fn($node) => MediaLibraryState::create('media_library.opener.field_widget', ['image'], 'image', 1, [
    'entity_type_id' => 'node', 'bundle' => 'member_business', 'field_name' => 'field_main_image', 'entity_id' => (string) $node->id(),
  ]);
  $ui = \Drupal::service('media_library.ui_builder');
  $assert($media->access('view', $member) && $ui->checkAccess($member, $stateFor($a))->isAllowed(), 'Members can select existing images for their linked business');
  $assert(!$ui->checkAccess($member, $stateFor($b))->isAllowed(), 'Media Library cannot be opened for another business');

  $assert($request('GET', '/my-business')->getStatusCode() === 403, 'Anonymous visitors cannot access My business');
  $assert($anonymousRequest('/member-reviews')->getStatusCode() === 403, 'Anonymous visitors cannot access the review queue');
  $assert(!\Drupal::moduleHandler()->moduleExists('jsonapi') && !\Drupal::moduleHandler()->moduleExists('rest'), 'JSON:API and REST are disabled');
  $assert(\Drupal::config('user.settings')->get('register') === 'admin_only', 'Public account registration remains disabled');
  $anonymousHome = (string) $anonymousRequest('/')->getBody();
  $assert(str_contains($anonymousHome, 'Member sign-in') && !str_contains($anonymousHome, 'My business'), 'Anonymous navigation shows sign-in but not My business');
  $publicBefore = (string) $anonymousRequest('/node/' . $a->id())->getBody();
  $originalLogo = $logoSource($publicBefore);
  $assert(str_contains($publicBefore, 'Original test summary') && $originalLogo !== '', 'The public profile shows its original text and logo');
  $response = $request('GET', '/user/login');
  $login = $formFields((string) $response->getBody(), 'user-login-form');
  $login['name'] = $member->getAccountName();
  $login['pass'] = $password;
  $login['op'] = 'Log in';
  $response = $request('POST', '/user/login', ['form_params' => $login]);
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE), 'Temporary member can sign in');
  $assert($request('GET', '/media/' . $media->id() . '/edit')->getStatusCode() === 403 && $request('GET', '/media/' . $media->id() . '/delete')->getStatusCode() === 403, 'Direct requests cannot edit or delete another account’s image');
  $assert($request('GET', '/file/' . $testFile->id() . '/delete')->getStatusCode() === 403, 'Direct requests cannot delete a file used by media');

  $response = $request('GET', '/my-business');
  $html = (string) $response->getBody();
  $assert($response->getStatusCode() === 200 && str_contains($html, '/node/' . $a->id() . '/edit') && !str_contains($html, $b->label()), 'My business links only to the assigned business');
  $assert(str_contains($html, 'My business') && str_contains($html, 'Log out') && !str_contains($html, 'Member sign-in'), 'Member navigation shows My business and logout without leaking anonymous links');
  $assert($request('GET', '/user/' . $other->id() . '/edit')->getStatusCode() === 403, 'Member cannot edit another account');
  $assert($request('GET', '/node/' . $b->id() . '/edit')->getStatusCode() === 403, 'Direct request to another business edit form is denied');
  $assert($request('GET', '/node/' . $b->id() . '/revisions/' . $b->getRevisionId() . '/view')->getStatusCode() === 403, 'Direct request to another business revision is denied');
  $assert($request('GET', '/node/' . $b->id() . '/latest')->getStatusCode() === 403, 'Direct request to another business latest revision is denied');
  $assert($request('GET', '/member-reviews')->getStatusCode() === 403 && $request('GET', '/member-reviews/' . $b->id() . '/' . $b->getRevisionId())->getStatusCode() === 403, 'Members cannot access the staff review queue or another business review');
  $extraJar = new CookieJar();
  $extraRequest = static function (string $method, string $path, array $options = []) use ($client, $extraJar, $base) {
    return $client->request($method, $base . $path, $options + ['cookies' => $extraJar, 'http_errors' => FALSE, 'allow_redirects' => FALSE]);
  };
  $extraLogin = $formFields((string) $extraRequest('GET', '/user/login')->getBody(), 'user-login-form');
  $extraLogin['name'] = $extra->getAccountName();
  $extraLogin['pass'] = $password;
  $extraLogin['op'] = 'Log in';
  $extraRequest('POST', '/user/login', ['form_params' => $extraLogin]);
  $assert($extraRequest('GET', '/node/' . $b->id() . '/revisions/' . $b->getRevisionId() . '/view')->getStatusCode() === 403, 'A member with another editor role cannot open another business revision URL');
  $extra->set('field_member_business', NULL)->save();
  $assert(str_contains((string) $extraRequest('GET', '/my-business')->getBody(), 'No editable business is linked'), 'An unlinked member sees useful account guidance');
  $response = $request('GET', '/node/' . $a->id() . '/edit');
  $html = (string) $response->getBody();
  $assert($response->getStatusCode() === 200, 'Linked business edit form is available');
  $assert(!str_contains($html, 'name="title[0][value]"') && !str_contains($html, 'name="field_featured[value]"') && !str_contains($html, 'name="status[value]"'), 'Restricted fields are not exposed in the form');
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['field_member_summary[0][value]'] = 'Changed test summary';
  $values['title[0][value]'] = 'Forged title';
  $values['field_featured[value]'] = '1';
  $values['status[value]'] = '0';
  $values['uid[0][target_id]'] = '1';
  $values['moderation_state[0][state]'] = 'draft';
  $values['op'] = 'Save or submit';
  $assert($request('POST', '/node/' . $b->id() . '/edit', ['form_params' => $values])->getStatusCode() === 403, 'Direct POST to another business is denied');
  $response = $request('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE), 'Linked business edit can be saved');
  \Drupal::entityTypeManager()->getStorage('node')->resetCache([$a->id()]);
  $storage = \Drupal::entityTypeManager()->getStorage('node');
  $updated = $storage->loadRevision($storage->getLatestRevisionId($a->id()));
  $published = Node::load($a->id());
  $assert($updated->get('field_member_summary')->value === 'Changed test summary' && $updated->get('moderation_state')->value === 'draft', 'Allowed summary change is saved as a draft');
  $assert($published->get('field_member_summary')->value === 'Original test summary' && $published->isPublished(), 'The published profile remains unchanged');
  $assert($updated->label() === $a->label() && (int) $updated->get('field_featured')->value === 0 && (string) $updated->getOwnerId() === (string) $a->getOwnerId(), 'Forged title, Featured, status and ownership changes are ignored');
  $html = (string) $request('GET', '/my-business')->getBody();
  $assert(str_contains($html, 'Editing status: Draft') && str_contains($html, 'saved as a draft'), 'My business reports a saved draft');
  $response = $request('GET', '/node/' . $a->id() . '/edit');
  $html = (string) $response->getBody();
  $assert(str_contains($html, 'Changed test summary'), 'The edit form loads the latest draft rather than the published revision');
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['moderation_state[0][state]'] = 'published';
  $values['field_member_summary[0][value]'] = 'Forged published change';
  $values['op'] = 'Save or submit';
  $draftRevisionId = $updated->getRevisionId();
  $request('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $storage->resetCache([$a->id()]);
  $assert((string) $storage->getLatestRevisionId($a->id()) === (string) $draftRevisionId, 'A forged member publish transition is rejected');

  $updated->setNewRevision(TRUE);
  $updated->set('field_main_image', $replacement->id());
  $updated->save();
  $html = (string) $request('GET', '/node/' . $a->id() . '/edit')->getBody();
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['moderation_state[0][state]'] = 'needs_review';
  $values['op'] = 'Save or submit';
  $response = $request('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE), 'Member can submit the latest draft for review');
  $storage->resetCache([$a->id()]);
  $submitted = $storage->loadRevision($storage->getLatestRevisionId($a->id()));
  $assert($submitted->get('moderation_state')->value === 'needs_review' && (string) $submitted->getRevisionUserId() === (string) $member->id(), 'Submission records its state and member author');
  $assert((string) $submitted->get('field_main_image')->target_id === (string) $replacement->id(), 'The pending revision references separate replacement media');
  $html = (string) $request('GET', '/node/' . $a->id() . '/edit')->getBody();
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['moderation_state[0][state]'] = 'published';
  $values['op'] = 'Save or submit';
  $request('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $storage->resetCache([$a->id()]);
  $assert((string) $storage->getLatestRevisionId($a->id()) === (string) $submitted->getRevisionId(), 'A member cannot invoke the staff publish transition on a submitted revision');
  $publicPending = (string) $anonymousRequest('/node/' . $a->id())->getBody();
  $assert(str_contains($publicPending, 'Original test summary') && !str_contains($publicPending, 'Changed test summary') && $logoSource($publicPending) === $originalLogo, 'Anonymous visitors retain the original text and logo while changes are pending');
  $assert($anonymousRequest('/member-reviews/' . $a->id() . '/' . $submitted->getRevisionId())->getStatusCode() === 403, 'Anonymous visitors cannot view the submitted revision');
  $assert(str_contains((string) $request('GET', '/my-business')->getBody(), 'Awaiting review'), 'My business reports a submitted revision');

  $staff = User::create([
    'name' => "network-staff-$suffix",
    'mail' => "network-staff-$suffix@example.invalid",
    'status' => 1,
    'roles' => ['network_staff'],
  ]);
  $staff->setPassword($password);
  $staff->save();
  $users[] = $staff;
  $assert(!$staff->hasPermission('administer users') && !$staff->hasPermission('bypass node access') && !$staff->hasPermission('view any unpublished content'), 'Review staff do not receive broad user, content or unpublished access');
  $login = $formFields((string) $staffRequest('GET', '/user/login')->getBody(), 'user-login-form');
  $login['name'] = $staff->getAccountName();
  $login['pass'] = $password;
  $login['op'] = 'Log in';
  $assert(in_array($staffRequest('POST', '/user/login', ['form_params' => $login])->getStatusCode(), [302, 303], TRUE), 'Temporary network staff can sign in');
  $response = $staffRequest('GET', '/member-reviews');
  $html = (string) $response->getBody();
  $reviewPath = '/member-reviews/' . $a->id() . '/' . $submitted->getRevisionId();
  $assert($response->getStatusCode() === 200 && str_contains($html, $a->label()) && str_contains($html, $member->getAccountName()) && str_contains($html, $reviewPath), 'Review queue shows the business, submitter and pending revision link');
  $response = $staffRequest('GET', $reviewPath);
  $html = (string) $response->getBody();
  $assert($response->getStatusCode() === 200 && str_contains($html, 'Changed test summary') && $logoSource($html) !== $originalLogo, 'Staff can review the pending text and replacement logo');
  $html = (string) $staffRequest('GET', '/node/' . $a->id() . '/edit')->getBody();
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['moderation_state[0][state]'] = 'draft';
  $values['op'] = 'Save or submit';
  $response = $staffRequest('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $storage->resetCache([$a->id()]);
  $returned = $storage->loadRevision($storage->getLatestRevisionId($a->id()));
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE) && $returned->get('moderation_state')->value === 'draft', 'Staff can return a submission to draft (HTTP ' . $response->getStatusCode() . ', state ' . $returned->get('moderation_state')->value . ')');
  $assert($staffRequest('GET', $reviewPath)->getStatusCode() === 403, 'A stale review link cannot show an outdated submission');
  $html = (string) $request('GET', '/node/' . $a->id() . '/edit')->getBody();
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['moderation_state[0][state]'] = 'needs_review';
  $values['op'] = 'Save or submit';
  $request('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $html = (string) $staffRequest('GET', '/node/' . $a->id() . '/edit')->getBody();
  $values = $formFields($html, 'node-member-business-edit-form');
  $values['moderation_state[0][state]'] = 'published';
  $values['op'] = 'Save or submit';
  $response = $staffRequest('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $storage->resetCache([$a->id()]);
  $publicAfter = (string) $anonymousRequest('/node/' . $a->id())->getBody();
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE) && Node::load($a->id())->get('moderation_state')->value === 'published', 'Staff can publish a submitted revision');
  $assert(str_contains($publicAfter, 'Changed test summary') && $logoSource($publicAfter) !== '' && $logoSource($publicAfter) !== $originalLogo, 'Approved text and replacement logo become public');
  $queueHtml = (string) $staffRequest('GET', '/member-reviews')->getBody();
  $queueDom = new DOMDocument();
  $previous = libxml_use_internal_errors(TRUE);
  try {
    $queueDom->loadHTML($queueHtml);
  }
  finally {
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
  }
  $queueTable = (new DOMXPath($queueDom))->query('//table')->item(0);
  $assert($queueTable && !str_contains($queueTable->textContent, $a->label()), 'Published submissions leave the review queue');

  $response = $request('GET', '/user/' . $member->id() . '/edit');
  $html = (string) $response->getBody();
  $assert($response->getStatusCode() === 200 && !str_contains($html, 'name="field_member_business[0][target_id]"'), 'Account form hides the business link');
  $values = $formFields($html, 'user-form');
  $values['current_pass'] = $password;
  $values['field_member_business[0][target_id]'] = $b->id();
  $values['roles[administrator]'] = 'administrator';
  $values['op'] = 'Save';
  $response = $request('POST', '/user/' . $member->id() . '/edit', ['form_params' => $values]);
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE), 'Valid account form accepts save despite forged restricted values');
  \Drupal::entityTypeManager()->getStorage('user')->resetCache([$member->id()]);
  $reloaded = User::load($member->id());
  $assert((string) $reloaded->get('field_member_business')->target_id === (string) $a->id() && !$reloaded->hasRole('administrator'), 'Forged account business and role changes are rejected');
  $reloaded->set('field_member_business', $b->id())->save();
  $html = (string) $request('GET', '/my-business')->getBody();
  $assert(str_contains($html, '/node/' . $b->id() . '/edit') && !str_contains($html, $a->label()), 'My business reflects staff reassignment without a stale cached link');
}
finally {
  if ($testMedia && !$testMedia->isNew()) {
    $testMedia->delete();
  }
  if ($testFile && !$testFile->isNew()) {
    $testFile->delete();
  }
  foreach ($users as $user) {
    if (!$user->isNew()) {
      $user->delete();
    }
  }
  foreach ($nodes as $node) {
    if (!$node->isNew()) {
      $node->delete();
    }
  }
}
