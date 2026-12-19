<?php

namespace Drupal\Tests\openid_connect_cilogon_client\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;

/**
 * Covers D8-3190: visitors must not register ACCESS ID usernames.
 *
 * @group openid_connect_cilogon_client
 */
class ReservedUsernameTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'file',
    'openid_connect',
    'openid_connect_cilogon_client',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('openid_connect', ['openid_connect_authmap']);
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user']);
    $this->config('user.settings')
      ->set('register', 'visitors')
      ->set('verify_mail', FALSE)
      ->save();
    // Take uid 1 so the accounts under test are not the super user.
    User::create(['name' => 'root', 'status' => 1])->save();
  }

  /**
   * Submits a user entity form and returns the form state.
   */
  protected function submit(User $account, string $operation, array $values): FormState {
    $form_object = \Drupal::entityTypeManager()->getFormObject('user', $operation);
    $form_object->setEntity($account);
    $form_state = new FormState();
    $form_state->setValues($values);
    \Drupal::formBuilder()->submitForm($form_object, $form_state);
    return $form_state;
  }

  /**
   * Values for a registration form submission.
   */
  protected function registerValues(string $name): array {
    return [
      'name' => $name,
      'mail' => 'visitor@example.com',
      'pass' => ['pass1' => 'secret-pass', 'pass2' => 'secret-pass'],
      'op' => 'Create new account',
    ];
  }

  /**
   * Switches to anonymous with the permissions the real site grants.
   */
  protected function actAsAnonymous(): void {
    Role::load(RoleInterface::ANONYMOUS_ID)
      ->grantPermission('access content')
      ->grantPermission('change own username')
      ->save();
    $this->setCurrentUser(User::getAnonymousUser());
  }

  /**
   * Reserved names that must be rejected.
   */
  public static function reservedNamesProvider(): array {
    return [
      'plain' => ['jsmith@access-ci.org'],
      'upper-case domain' => ['jsmith@ACCESS-CI.org'],
      'accented domain' => ['jsmith@áccess-ci.org'],
      'sharp s' => ['x@accesß-ci.org'],
      'sharp s doubled' => ['x@acceßs-ci.org'],
    ];
  }

  /**
   * Anonymous registration of a reserved name is rejected.
   *
   * @dataProvider reservedNamesProvider
   */
  public function testAnonymousRegistrationRejected(string $name): void {
    $this->actAsAnonymous();
    $form_state = $this->submit(User::create([]), 'register', $this->registerValues($name));
    $this->assertArrayHasKey('name', $form_state->getErrors());
    $this->assertEmpty(\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => 'visitor@example.com']));
  }

  /**
   * Anonymous registration with an ordinary name still works.
   */
  public function testAnonymousRegistrationOrdinaryName(): void {
    $this->actAsAnonymous();
    $form_state = $this->submit(User::create([]), 'register', $this->registerValues('ordinary_visitor'));
    $this->assertSame([], $form_state->getErrors());
    $this->assertCount(1, \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => 'ordinary_visitor']));
  }

  /**
   * A user cannot rename themselves to a reserved name.
   */
  public function testEditOwnAccountRejected(): void {
    $account = $this->createUser(['change own username'], 'plainuser');
    $this->setCurrentUser($account);
    $values = [
      'name' => 'jsmith@access-ci.org',
      'mail' => $account->getEmail(),
    ];
    $form_state = $this->submit(User::load($account->id()), 'default', $values);
    $this->assertArrayHasKey('name', $form_state->getErrors());
    $this->assertSame('plainuser', User::load($account->id())->getAccountName());
  }

  /**
   * A real ACCESS account can save its form with the name unchanged.
   */
  public function testExistingReservedNameUnchangedAllowed(): void {
    $account = $this->createUser(['change own username'], 'jsmith@access-ci.org', FALSE, ['mail' => 'jsmith@example.com']);
    $this->setCurrentUser($account);
    $values = [
      'name' => 'jsmith@access-ci.org',
      'mail' => 'jsmith@example.com',
    ];
    $form_state = $this->submit(User::load($account->id()), 'default', $values);
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * Administrators can set reserved names on both forms.
   */
  public function testAdministratorBypass(): void {
    $admin = $this->createUser(['administer users']);
    $this->setCurrentUser($admin);

    $values = $this->registerValues('admin1@access-ci.org');
    $values['status'] = 1;
    $form_state = $this->submit(User::create([]), 'register', $values);
    $this->assertSame([], $form_state->getErrors());
    $this->assertCount(1, \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => 'admin1@access-ci.org']));

    $other = $this->createUser([], 'someone');
    $values = [
      'name' => 'admin2@access-ci.org',
      'mail' => $other->getEmail(),
    ];
    $form_state = $this->submit(User::load($other->id()), 'default', $values);
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * The login/import path saves reserved names without form validation.
   */
  public function testProgrammaticSaveAllowed(): void {
    $account = User::create(['mail' => 'imp@example.com', 'status' => 1]);
    $account->setUsername('imported@access-ci.org');
    $account->save();
    $this->assertSame('imported@access-ci.org', User::load($account->id())->getAccountName());
  }

  /**
   * Tests the helper's negative cases.
   */
  public function testHelperNegatives(): void {
    $this->assertFalse(openid_connect_cilogon_client_is_reserved_username('jsmith'));
    $this->assertFalse(openid_connect_cilogon_client_is_reserved_username('jsmith@example.com'));
    $this->assertFalse(openid_connect_cilogon_client_is_reserved_username('x@access-ci.org.example.com'));
    $this->assertTrue(openid_connect_cilogon_client_is_reserved_username(' x@access-ci.org '));
  }

}
