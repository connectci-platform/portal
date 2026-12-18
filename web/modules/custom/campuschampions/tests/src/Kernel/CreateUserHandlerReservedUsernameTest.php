<?php

declare(strict_types=1);

namespace Drupal\Tests\campuschampions\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\WebformSubmissionForm;
use Drupal\webform\WebformSubmissionInterface;

/**
 * The join form must not create accounts named like an ACCESS ID.
 *
 * The first CILogon login links to an account by username, so a username
 * ending in @access-ci.org registered through the public join form would let
 * its owner take over that ACCESS identity.
 *
 * @group campuschampions
 */
class CreateUserHandlerReservedUsernameTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'path',
    'path_alias',
    'webform',
    'views',
    'views_bulk_operations',
    'taxonomy',
    'text',
    'file',
    'openid_connect',
    'openid_connect_cilogon_client',
    'campuschampions',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['webform']);

    // The multisite domain helper lives outside this repo's kernel
    // environment. Stub it.
    $sitetools = new class {

      /**
       * Returns the stubbed domain id.
       */
      public function getDomainId(): string {
        return 'campuschampions_cyberinfrastructure_org';
      }

    };
    \Drupal::getContainer()->set('access_misc.sitetools', $sitetools);

    Role::create([
      'id' => 'research_computing_facilitator',
      'label' => 'Research computing facilitator',
    ])->save();

    // The user fields CreateUserHandler::createUser() writes.
    foreach (['field_user_first_name', 'field_user_last_name', 'field_carnegie_code', 'field_institution'] as $name) {
      $this->addUserField($name, 'string');
    }
    $this->addUserField('field_access_organization', 'integer');

    $webform = Webform::create([
      'id' => 'join_campus_champions',
      'title' => 'Join Campus Champions',
      'elements' => <<<YAML
status:
  '#type': textfield
  '#title': Status
user_email:
  '#type': textfield
  '#title': Email
username:
  '#type': textfield
  '#title': Username
user_first_name:
  '#type': textfield
  '#title': First name
user_last_name:
  '#type': textfield
  '#title': Last name
carnegie_classification:
  '#type': textfield
  '#title': Carnegie
YAML,
    ]);
    $webform->save();
    $handler = \Drupal::service('plugin.manager.webform.handler')->createInstance('create_user', [
      'handler_id' => 'create_user',
      'label' => 'Create User',
      'status' => TRUE,
      'weight' => 0,
      'settings' => [],
    ]);
    $webform->addWebformHandler($handler);
    $webform->save();
  }

  /**
   * Adds a single-value user field.
   */
  private function addUserField(string $name, string $type): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'user',
      'type' => $type,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'user',
      'bundle' => 'user',
    ])->save();
  }

  /**
   * Builds submission data for the join form.
   *
   * @return array<string, string>
   *   The element data.
   */
  private function data(string $username, string $email = 'applicant@example.com'): array {
    return [
      'status' => 'new',
      'user_email' => $email,
      'username' => $username,
      'user_first_name' => 'Ada',
      'user_last_name' => 'Applicant',
      'carnegie_classification' => '0',
    ];
  }

  /**
   * Switches the current user.
   */
  private function setUser(AccountInterface $account): void {
    \Drupal::currentUser()->setAccount($account);
  }

  /**
   * Runs a callback in a render context.
   *
   * The handler renders the welcome email outside a request, which Drupal
   * only allows inside a render context.
   */
  private function inRenderContext(callable $callback) {
    return \Drupal::service('renderer')->executeInRenderContext(new RenderContext(), $callback);
  }

  /**
   * Submits the join form through real form validation and submission.
   *
   * @param array<string, string> $data
   *   The element data.
   *
   * @return array<string, mixed>|\Drupal\webform\WebformSubmissionInterface
   *   Errors keyed by element, or the saved submission.
   */
  private function submit(array $data) {
    return $this->inRenderContext(fn () => WebformSubmissionForm::submitFormValues([
      'webform_id' => 'join_campus_champions',
      'data' => $data,
    ]));
  }

  /**
   * Counts the user accounts with a given username.
   */
  private function countUsers(string $name): int {
    return (int) \Drupal::entityTypeManager()->getStorage('user')->getQuery()
      ->accessCheck(FALSE)
      ->condition('name', $name)
      ->count()
      ->execute();
  }

  /**
   * Counts the saved join submissions.
   */
  private function countSubmissions(): int {
    return (int) \Drupal::entityTypeManager()->getStorage('webform_submission')->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /**
   * Reserved usernames, including case and accent variants of the domain.
   *
   * @return array<string, array<int, string>>
   *   Test cases.
   */
  public static function reservedUsernameProvider(): array {
    return [
      'plain' => ['victim@access-ci.org'],
      'upper case' => ['victim@ACCESS-CI.ORG'],
      'accented' => ['victim@áccess-ci.org'],
      'surrounding whitespace' => [' victim@access-ci.org '],
    ];
  }

  /**
   * An anonymous applicant cannot register a reserved username.
   *
   * @dataProvider reservedUsernameProvider
   */
  public function testAnonymousReservedUsernameRejected(string $username): void {
    $this->setUser(User::getAnonymousUser());
    $result = $this->submit($this->data($username));

    $this->assertIsArray($result);
    $this->assertArrayHasKey('username', $result);
    $this->assertSame(0, $this->countUsers($username));
    $this->assertSame(0, $this->countUsers(trim($username)));
    $this->assertSame(0, $this->countSubmissions());
    $this->assertEmpty(\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => 'applicant@example.com']));
  }

  /**
   * An anonymous applicant with an ordinary username gets an account.
   */
  public function testAnonymousOrdinaryUsernameCreatesAccount(): void {
    $this->setUser(User::getAnonymousUser());
    $result = $this->submit($this->data('ordinary_user'));

    $this->assertInstanceOf(WebformSubmissionInterface::class, $result);
    $this->assertSame(1, $this->countUsers('ordinary_user'));
    $this->assertSame(1, $this->countSubmissions());
  }

  /**
   * An ACCESS user (whose account holds the reserved name) can submit.
   */
  public function testLoggedInAccessUserCanSubmit(): void {
    $account = User::create([
      'name' => 'real@access-ci.org',
      'mail' => 'real@example.com',
      'status' => 1,
    ]);
    $account->save();
    $this->setUser($account);

    $result = $this->submit($this->data('real@access-ci.org', 'real@example.com'));

    $this->assertInstanceOf(WebformSubmissionInterface::class, $result);
    $this->assertSame(1, $this->countUsers('real@access-ci.org'));
    $this->assertSame(1, $this->countSubmissions());
  }

  /**
   * Editing a submission cannot switch the username to a reserved, unused one.
   */
  public function testEditToReservedUsernameRejected(): void {
    $this->setUser(User::getAnonymousUser());
    $submission = $this->submit($this->data('ordinary_user'));
    $this->assertInstanceOf(WebformSubmissionInterface::class, $submission);

    $submission = WebformSubmission::load($submission->id());
    $submission->setElementData('username', 'victim@access-ci.org');
    $errors = WebformSubmissionForm::validateWebformSubmission($submission);

    $this->assertIsArray($errors);
    $this->assertArrayHasKey('username', $errors);
    $this->assertSame(0, $this->countUsers('victim@access-ci.org'));
  }

  /**
   * Staff editing an ACCESS user's submission is not blocked.
   */
  public function testEditOfExistingAccessAccountSubmissionAllowed(): void {
    User::create([
      'name' => 'real@access-ci.org',
      'mail' => 'real@example.com',
      'status' => 1,
    ])->save();
    $this->setUser(User::getAnonymousUser());

    $errors = WebformSubmissionForm::validateWebformSubmission(WebformSubmission::create([
      'webform_id' => 'join_campus_champions',
      'data' => $this->data('real@access-ci.org', 'real@example.com'),
    ]));

    $this->assertEmpty($errors);
  }

  /**
   * The preSave backstop creates no account for a reserved username.
   *
   * It covers saves that skip form validation.
   */
  public function testPreSaveBackstopCreatesNoAccount(): void {
    $submission = WebformSubmission::create([
      'webform_id' => 'join_campus_champions',
      'data' => $this->data('victim@access-ci.org'),
    ]);
    $this->inRenderContext(fn () => $submission->save());

    $this->assertSame(0, $this->countUsers('victim@access-ci.org'));
    $this->assertEmpty(\Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => 'applicant@example.com']));
    $this->assertSame(1, $this->countSubmissions());
  }

  /**
   * A directly saved submission with an ordinary username still gets one.
   */
  public function testPreSaveCreatesAccountForOrdinaryUsername(): void {
    $submission = WebformSubmission::create([
      'webform_id' => 'join_campus_champions',
      'data' => $this->data('ordinary_user'),
    ]);
    $this->inRenderContext(fn () => $submission->save());

    $this->assertSame(1, $this->countUsers('ordinary_user'));
  }

}
