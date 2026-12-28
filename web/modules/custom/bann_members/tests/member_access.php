<?php

use Drupal\node\Entity\Node;
use Drupal\media_library\MediaLibraryState;
use Drupal\user\Entity\User;
use GuzzleHttp\Cookie\CookieJar;

if (getenv('IS_DDEV_PROJECT') !== 'true') {
  throw new \RuntimeException('Run this test only in a DDEV development environment.');
}
$nodes = [];
$users = [];
$password = bin2hex(random_bytes(24));
$suffix = bin2hex(random_bytes(8));
$base = \Drupal::request()->getSchemeAndHttpHost();
$client = \Drupal::httpClient();
$jar = new CookieJar();
$request = static function (string $method, string $path, array $options = []) use ($client, $jar, $base) {
  return $client->request($method, $base . $path, $options + ['cookies' => $jar, 'http_errors' => FALSE, 'allow_redirects' => FALSE]);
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
  $media_ids = $media_storage->getQuery()->accessCheck(FALSE)->condition('bundle', 'image')->condition('status', 1)->range(0, 1)->execute();
  $media = $media_ids ? $media_storage->load(reset($media_ids)) : NULL;
  $assert((bool) $media, 'A published image is available for the Media Library test');
  $b->set('field_main_image', $media->id())->save();
  $assert((string) $media->getOwnerId() !== (string) $member->id(), 'Selected image belongs to another account');
  $assert($media && !$media->access('update', $member) && !$media->access('delete', $member), 'Members cannot edit or delete another organisation’s media');
  $assert(!\Drupal::entityTypeManager()->getAccessControlHandler('media')->createAccess('image', $member), 'Members cannot create media');
  $stateFor = static fn($node) => MediaLibraryState::create('media_library.opener.field_widget', ['image'], 'image', 1, [
    'entity_type_id' => 'node', 'bundle' => 'member_business', 'field_name' => 'field_main_image', 'entity_id' => (string) $node->id(),
  ]);
  $ui = \Drupal::service('media_library.ui_builder');
  $assert($media->access('view', $member) && $ui->checkAccess($member, $stateFor($a))->isAllowed(), 'Members can select existing images for their linked business');
  $assert(!$ui->checkAccess($member, $stateFor($b))->isAllowed(), 'Media Library cannot be opened for another business');

  $assert($request('GET', '/my-business')->getStatusCode() === 403, 'Anonymous visitors cannot access My business');
  $response = $request('GET', '/user/login');
  $login = $formFields((string) $response->getBody(), 'user-login-form');
  $login['name'] = $member->getAccountName();
  $login['pass'] = $password;
  $login['op'] = 'Log in';
  $response = $request('POST', '/user/login', ['form_params' => $login]);
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE), 'Temporary member can sign in');
  $assert($request('GET', '/media/' . $media->id() . '/edit')->getStatusCode() === 403 && $request('GET', '/media/' . $media->id() . '/delete')->getStatusCode() === 403, 'Direct requests cannot edit or delete another account’s image');

  $response = $request('GET', '/my-business');
  $html = (string) $response->getBody();
  $assert($response->getStatusCode() === 200 && str_contains($html, '/node/' . $a->id() . '/edit') && !str_contains($html, $b->label()), 'My business links only to the assigned business');
  $assert($request('GET', '/user/' . $other->id() . '/edit')->getStatusCode() === 403, 'Member cannot edit another account');
  $assert($request('GET', '/node/' . $b->id() . '/edit')->getStatusCode() === 403, 'Direct request to another business edit form is denied');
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
  $values['op'] = 'Save';
  $assert($request('POST', '/node/' . $b->id() . '/edit', ['form_params' => $values])->getStatusCode() === 403, 'Direct POST to another business is denied');
  $response = $request('POST', '/node/' . $a->id() . '/edit', ['form_params' => $values]);
  $assert(in_array($response->getStatusCode(), [302, 303], TRUE), 'Linked business edit can be saved');
  \Drupal::entityTypeManager()->getStorage('node')->resetCache([$a->id()]);
  $updated = Node::load($a->id());
  $assert($updated->get('field_member_summary')->value === 'Changed test summary', 'Allowed summary change is saved');
  $assert($updated->label() === $a->label() && (int) $updated->get('field_featured')->value === 0 && $updated->isPublished() && (string) $updated->getOwnerId() === (string) $a->getOwnerId(), 'Forged title, Featured, status and ownership changes are ignored');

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
