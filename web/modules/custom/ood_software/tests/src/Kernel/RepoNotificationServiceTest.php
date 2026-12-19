<?php

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;

/**
 * @covers \Drupal\ood_software\Service\RepoNotificationService
 * @group ood_software
 */
class RepoNotificationServiceTest extends KernelTestBase {

  use AssertMailTrait {
    getMails as drupalGetMails;
  }

  /**
   * The guard test writes the dead domain.config.* name, which has no schema.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'options',
    'datetime',
    'link',
    'path',
    'path_alias',
    'content_moderation',
    'workflows',
    'content_moderation_notifications',
    // ood_software.gh depends on the `key` module's key.repository service.
    'key',
    // ood_software_node_insert() on appverse_app nodes calls the `flag` service.
    'flag',
    // ood_software.review_seeder depends on file.repository.
    'file',
    // _ood_software_mail_url() loads the Hub's domain record (D8-2891).
    'domain',
    // _ood_software_mail_sender() reads the Hub's system.site override
    // through domain_config, whose language manager needs core's.
    'language',
    'domain_config',
    'ood_software',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);

    // Install core base configs first.
    $this->installConfig([
      'system',
      'filter',
      'user',
      'node',
      'content_moderation',
      'workflows',
    ]);
    // The site name is empty after installConfig(); mail bodies use it.
    $this->config('system.site')->set('name', 'Test Site')->save();

    // The Repo bundle, its fields, and the appverse_editorial
    // workflow live in sites/default/config/default — not the module's
    // config/install. Import the bundles + field storages BEFORE
    // installing ood_software's own config (which has a field.field
    // attached to the appverse_repo bundle).
    $this->importProdConfig([
      'node.type.appverse_repo',
      // appverse_app bundle is needed for
      // testAppBundleTransitionDoesNotNotify; without it
      // Node::create(['type' => 'appverse_app', ...]) fails.
      'node.type.appverse_app',
      'workflows.workflow.appverse_editorial',
      // Field storage + field configs that the notification code reads.
      'field.storage.node.field_repo_url',
      'field.field.node.appverse_repo.field_repo_url',
      // appverse_app field configs touched by the app-bundle test.
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
      // Bring in the contrib notification config so the 3B suppression
      // test can verify hook_content_moderation_notification_mail_data_alter
      // actually blocks the contrib email. Without this, the alter has
      // nothing to suppress and the test gives a false positive.
      'content_moderation_notifications.content_moderation_notification.appverse_review_requested',
    ]);

    // ood_software's own field_repo_shape lives in module config/install
    // — import via entity API so the field-storage table is created.
    // We skip installConfig(['ood_software']) because the module's install dir
    // also contains ultimate_cron.job.ood_software which has no schema in the
    // kernel-test environment.
    $moduleSource = new FileStorage(
      DRUPAL_ROOT . '/modules/custom/ood_software/config/install'
    );
    $configManager = \Drupal::service('config.manager');
    $entityTypeManager = \Drupal::entityTypeManager();
    foreach ([
      'field.storage.node.field_repo_shape',
      'field.field.node.appverse_repo.field_repo_shape',
    ] as $name) {
      $data = $moduleSource->read($name);
      if ($data === FALSE) {
        throw new \RuntimeException("Missing ood_software install config: $name");
      }
      $entityTypeId = $configManager->getEntityTypeIdByName($name);
      $storage = $entityTypeManager->getStorage($entityTypeId);
      $idKey = $storage->getEntityType()->getKey('id');
      $existingId = $data[$idKey] ?? NULL;
      if ($existingId && $storage->load($existingId)) {
        continue;
      }
      assert($storage instanceof ConfigEntityStorageInterface);
      $entity = $storage->createFromStorageRecord($data);
      $entity->save();
    }
  }

  /**
   * Import config objects from the prod default snapshot.
   *
   * Uses the entity-storage API for config-entity types so the
   * corresponding DB schema (field storage tables, etc.) is created.
   * Falls back to raw config writes for simple config (non-entity).
   *
   * @param string[] $names
   *   Config object names (without .yml).
   */
  protected function importProdConfig(array $names): void {
    $source = new FileStorage(
      DRUPAL_ROOT . '/sites/default/config/default'
    );
    $target = \Drupal::service('config.storage');
    $configManager = \Drupal::service('config.manager');
    $entityTypeManager = \Drupal::entityTypeManager();
    foreach ($names as $name) {
      $data = $source->read($name);
      if ($data === FALSE) {
        throw new \RuntimeException("Missing prod config: $name");
      }
      // Strip third_party_settings from any module we haven't enabled in this
      // kernel test (e.g. menu_ui on node.type configs). The ConfigSchemaChecker
      // requires schema for every key, and missing modules don't ship theirs.
      if (isset($data['third_party_settings']) && is_array($data['third_party_settings'])) {
        foreach (array_keys($data['third_party_settings']) as $module) {
          if (!\Drupal::moduleHandler()->moduleExists($module)) {
            unset($data['third_party_settings'][$module]);
          }
        }
      }
      // Same scrub for module dependencies — drop unmet ones so config
      // import doesn't fail dependency validation.
      if (isset($data['dependencies']['module']) && is_array($data['dependencies']['module'])) {
        $data['dependencies']['module'] = array_values(array_filter(
          $data['dependencies']['module'],
          fn($m) => \Drupal::moduleHandler()->moduleExists($m)
        ));
      }
      $entityTypeId = $configManager->getEntityTypeIdByName($name);
      if ($entityTypeId) {
        $storage = $entityTypeManager->getStorage($entityTypeId);
        // If already exists (e.g. created by installConfig), skip.
        $idKey = $storage->getEntityType()->getKey('id');
        $existingId = $data[$idKey] ?? NULL;
        if ($existingId && $storage->load($existingId)) {
          continue;
        }
        assert($storage instanceof ConfigEntityStorageInterface);
        $entity = $storage->createFromStorageRecord($data);
        $entity->save();
      }
      else {
        $target->write($name, $data);
      }
    }
  }

  /**
   * Create a role with 'administer appverse content' permission.
   */
  protected function createAdminRole(): string {
    $rid = strtolower($this->randomMachineName(8));
    \Drupal::entityTypeManager()->getStorage('user_role')->create([
      'id' => $rid,
      'label' => 'Admin',
      'permissions' => ['administer appverse content'],
    ])->save();
    return $rid;
  }

  /**
   * Create an admin user with 'administer appverse content' permission.
   */
  protected function createAdminUser(string $mail = 'admin@example.com'): User {
    $admin = User::create([
      'name' => $this->randomMachineName(),
      'mail' => $mail,
      'status' => 1,
    ]);
    $admin->addRole($this->createAdminRole());
    $admin->save();
    return $admin;
  }

  /**
   * Create a contributor user.
   */
  protected function createContributor(string $mail = 'contributor@example.com'): User {
    $user = User::create([
      'name' => $this->randomMachineName(),
      'mail' => $mail,
      'status' => 1,
    ]);
    $user->save();
    return $user;
  }

  /**
   * Create a Repo node in the given moderation state.
   */
  protected function createRepo(int $ownerId, string $state = 'draft', string $title = 'Test Repo'): Node {
    $node = Node::create([
      'type' => 'appverse_repo',
      'title' => $title,
      'uid' => $ownerId,
      'moderation_state' => $state,
      'field_repo_url' => ['uri' => 'https://github.com/example/test'],
    ]);
    $node->save();
    return $node;
  }

  /**
   * The OOD Hub's domain record, as _ood_software_mail_url() reads it.
   *
   * Mirrors domain.record.openondemand_cyberinfrastructure_org.yml.
   */
  protected function createHubDomain(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('domain')
      ->create([
        'id' => 'openondemand_cyberinfrastructure_org',
        'hostname' => 'openondemand.connectci.org',
        'name' => 'Open OnDemand',
        'scheme' => 'https',
        'status' => TRUE,
        'is_default' => FALSE,
        'weight' => 15,
      ])
      ->save();
  }

  /**
   * The Hub's system.site override, stored the way the site stores it.
   *
   * Domain 3.x keeps per-domain overrides in a config collection,
   * domain.<domain id>, under the overridden name (config/default/domain/
   * openondemand_cyberinfrastructure_org/system.site.yml), not under a
   * domain.config.<id>.<name> key in the default collection.
   */
  protected function seedHubSiteOverride(): void {
    $this->container->get('config.storage')
      ->createCollection('domain.openondemand_cyberinfrastructure_org')
      ->write('system.site', [
        'name' => 'Open OnDemand Community Hub',
        'mail' => 'info@mg.openondemand.org',
      ]);
  }

  /**
   * Flatten a captured mail body (array of strings) for substring checks.
   *
   * @param array<string, mixed> $mail
   */
  protected function mailBody(array $mail): string {
    if (is_array($mail['body'])) {
      return implode("\n", array_map('strval', $mail['body']));
    }
    return (string) $mail['body'];
  }

  /**
   * Assert that draft → ready_for_review emails admins.
   */
  public function testReadyForReviewNotifiesAdmins(): void {
    $admin = $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');

    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    // Filter for our key (ignore contrib mails which should be suppressed).
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software'));
    $this->assertCount(1, $oodMails, 'Exactly one ood_software mail fires on ready_for_review.');
    $this->assertSame('admin@example.com', $oodMails[0]['to']);
    $this->assertStringContainsString('submitted for review', $oodMails[0]['subject']);
  }

  /**
   * The sender is the OOD Hub, not whatever domain happens to be active.
   *
   * Under cron and drush there is no request to negotiate a domain from, so
   * domain_config leaves system.site on the default domain and every Appverse
   * mail went out branded with it (D8-2891). No active domain is set here,
   * which is the cron case.
   */
  public function testMailIsSentAsTheOodHubWhateverDomainIsActive(): void {
    // What domain_config would overlay on the OOD domain, and the unrelated
    // ambient values a cron run actually resolves.
    $this->seedHubSiteOverride();
    $this->config('system.site')
      ->set('name', 'ACCESS Support')
      ->set('mail', 'noreply@mg.support.access-ci.org')
      ->save();

    $admin = $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');
    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = array_values(array_filter(
      $this->drupalGetMails(),
      static fn (array $m): bool => $m['module'] === 'ood_software',
    ));
    $this->assertCount(1, $mails);
    $this->assertSame(
      'Open OnDemand Community Hub <info@mg.openondemand.org>',
      $mails[0]['from'],
      'The From is the OOD Hub, not the ambient default domain.',
    );
    $this->assertStringContainsString('[Open OnDemand Community Hub]', $mails[0]['subject']);
    $this->assertStringNotContainsString('ACCESS Support', $mails[0]['subject']);
    $this->assertStringNotContainsString('access-ci.org', (string) $mails[0]['from']);
  }

  /**
   * Body links are built on the Hub's host (D8-2891).
   *
   * Url's 'absolute' option resolves against the current request and cron has
   * none, so links came out on the default domain the same way the From did.
   * _ood_software_mail_url() prefixes the Hub's own scheme and hostname from
   * its domain record instead.
   *
   * A real domain entity is created here so the helper's actual path runs,
   * rather than falling through its no-record branch.
   */
  public function testMailLinksAreBuiltOnTheHubHost(): void {
    $this->createHubDomain();
    $this->seedHubSiteOverride();
    $this->config('system.site')
      ->set('name', 'ACCESS Support')
      ->set('mail', 'noreply@mg.support.access-ci.org')
      ->save();

    $admin = $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');
    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = array_values(array_filter(
      $this->drupalGetMails(),
      static fn (array $m): bool => $m['module'] === 'ood_software',
    ));
    $this->assertCount(1, $mails);
    $body = $this->mailBody($mails[0]);

    $this->assertStringContainsString(
      'https://openondemand.connectci.org/appverse/manage-repos?title=Test%20Repo',
      $body,
      'The queue link, filtered to the repo, is absolute on the Hub host.',
    );
    $this->assertStringNotContainsString('access-ci.org', $body);
  }

  /**
   * Without the Hub's domain record, links are left as paths (D8-2891).
   */
  public function testMailLinksFallBackToPathsWithoutTheDomainRecord(): void {
    $admin = $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');
    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = array_values(array_filter(
      $this->drupalGetMails(),
      static fn (array $m): bool => $m['module'] === 'ood_software',
    ));
    $this->assertCount(1, $mails);
    $body = $this->mailBody($mails[0]);

    $this->assertStringContainsString('/appverse/manage-repos?title=Test%20Repo', $body);
    $this->assertStringNotContainsString('access-ci.org', $body);
  }

  /**
   * The pre-domain-3.x override name no longer brands the mail.
   *
   * The domain 2.x name, domain.config.<id>.system.site, is not read by
   * anything now. Seeded alone, it must not stand in for the collection.
   */
  public function testTheOldOverrideNameDoesNotBrandTheMail(): void {
    $this->config('domain.config.openondemand_cyberinfrastructure_org.system.site')
      ->set('name', 'Open OnDemand Community Hub')
      ->set('mail', 'info@mg.openondemand.org')
      ->save();
    $this->config('system.site')->set('name', 'ACCESS Support')->save();

    $message = $this->buildOodSoftwareMail('ready_for_review', [
      'node' => $this->createRepo((int) $this->createContributor()->id(), 'draft'),
    ]);

    $this->assertStringContainsString('[ACCESS Support]', (string) $message['subject']);
    $this->assertArrayNotHasKey('from', $message);
  }

  /**
   * Without the OOD override, the From is left to core rather than guessed.
   */
  public function testMailFallsBackToCoreWhenTheOodOverrideIsAbsent(): void {
    $this->config('system.site')->set('name', 'Fallback Site')->save();

    $admin = $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');
    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = array_values(array_filter(
      $this->drupalGetMails(),
      static fn (array $m): bool => $m['module'] === 'ood_software',
    ));
    $this->assertCount(1, $mails);
    $this->assertStringContainsString('[Fallback Site]', $mails[0]['subject']);
  }

  /**
   * Invoke ood_software_mail() directly for the given key/params.
   *
   * The full moderation-transition path (as used by the other tests here)
   * captures mail through MailManager, which runs the message through the
   * active mail plugin's format() — for the 'test_mail_collector' plugin
   * used under kernel tests, that's the inherited core PhpMail::format(),
   * which joins body parts and converts them to plain text before storage.
   * That's fine for the plain substring checks the other tests do, but it
   * throws away the raw HTML structure (the <p>/<a href> markup) that this
   * fix is actually about — MailManager's format() runs upstream of the
   * test_mail_collector capture, so the array of markup parts is never
   * observable through drupalGetMails(). Calling the hook directly gives
   * the untouched $message['body'] array of TranslatableMarkup/Markup
   * objects that symfony_mailer's LegacyMailerHelper::formatBody() (the
   * production mailer) renders from.
   *
   * @param string $key
   *   The mail key (e.g. 'ready_for_review').
   * @param array<string, mixed> $params
   *   The mail params, including 'node'.
   *
   * @return array<string, mixed>
   *   The built $message array.
   */
  protected function buildOodSoftwareMail(string $key, array $params): array {
    $message = ['subject' => '', 'body' => []];
    ood_software_mail($key, $message, $params);
    return $message;
  }

  /**
   * The raw HTML body parts for ready_for_review are well-formed.
   *
   * Every part is its own <p>...</p> block with real <a href> links, so mail
   * clients cannot auto-link a bare URL into the following word.
   */
  public function testReadyForReviewBodyPartsAreHtmlParagraphsWithRealLinks(): void {
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');
    $repoUrl = 'https://github.com/example/test';

    $message = $this->buildOodSoftwareMail('ready_for_review', ['node' => $node]);

    $this->assertIsArray($message['body']);
    $this->assertNotEmpty($message['body']);
    foreach ($message['body'] as $part) {
      $partString = (string) $part;
      $this->assertStringStartsWith('<p>', $partString, 'Every body part must be wrapped in a <p> tag.');
      $this->assertStringEndsWith('</p>', $partString, 'Every body part must be wrapped in a <p> tag.');
    }
    $body = $this->mailBody($message);
    $this->assertStringContainsString('href="' . $repoUrl . '"', $body);
    $this->assertStringContainsString('/appverse/manage-repos?title=Test%20Repo&amp;moderation_state=All"', $body);
    $this->assertStringNotContainsString($repoUrl . 'The repo', $body, 'The repo URL must not run into the following word.');
  }

  /**
   * The _ood_software_suppress_notifications runtime flag silences the
   * publish notification (used by the inferred-repo backfill, which publishes
   * many repos as a data migration and must not email each owner).
   */
  public function testSuppressFlagSilencesPublishNotification(): void {
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');

    // Same transition that normally emails the owner — but flagged.
    // @phpstan-ignore-next-line — transient runtime signal set as a dynamic property, read by ood_software_node_update().
    $node->_ood_software_suppress_notifications = TRUE;
    $node->set('moderation_state', 'published');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software'));
    $this->assertCount(0, $oodMails, 'Suppress flag must prevent any ood_software notification on publish.');
  }

  /**
   * Assert that the contrib `appverse_review_requested` email is suppressed
   * for Repo bundles via hook_content_moderation_notification_mail_data_alter.
   */
  public function testRepoSendForReviewDoesNotTriggerContribMail(): void {
    $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');

    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    foreach ($mails as $mail) {
      $this->assertStringNotContainsString(
        'New Appverse App submitted',
        (string) $mail['subject'],
        'Contrib App-flavored email must not fire for Repo bundle.'
      );
    }
  }

  /**
   * Needs_adjustment with comment via runtime property.
   */
  public function testNeedsAdjustmentEmailsOwnerWithCommentFromRuntimeProperty(): void {
    $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'ready_for_review');

    $node->set('moderation_state', 'needs_adjustment');
    $node->setNewRevision(TRUE);
    // @phpstan-ignore-next-line — transient runtime signal set as a dynamic property, read by ood_software_node_update().
    $node->_ood_software_review_comment = 'fix X';
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software' && $m['key'] === 'needs_adjustment'));
    $this->assertCount(1, $oodMails);
    $this->assertSame('owner@example.com', $oodMails[0]['to']);
    $body = $this->mailBody($oodMails[0]);
    $this->assertStringContainsString('fix X', $body);
    $this->assertStringContainsString("Reviewer's note", $body);
  }

  /**
   * Needs_adjustment falls back to revision log when no runtime property.
   */
  public function testNeedsAdjustmentFallsBackToRevisionLogWhenNoRuntimeProperty(): void {
    $this->createAdminUser();
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'ready_for_review');

    $node->set('moderation_state', 'needs_adjustment');
    $node->setRevisionLogMessage('fix Y');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software' && $m['key'] === 'needs_adjustment'));
    $this->assertCount(1, $oodMails);
    $body = $this->mailBody($oodMails[0]);
    $this->assertStringContainsString('fix Y', $body);
    $this->assertStringContainsString("Reviewer's note", $body);
  }

  /**
   * Needs_adjustment with no comment omits the note block.
   */
  public function testNeedsAdjustmentWithNoCommentOmitsNoteBlock(): void {
    $this->createAdminUser();
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'ready_for_review');

    $node->set('moderation_state', 'needs_adjustment');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software' && $m['key'] === 'needs_adjustment'));
    $this->assertCount(1, $oodMails);
    $body = $this->mailBody($oodMails[0]);
    $this->assertStringNotContainsString("Reviewer's note", $body);
  }

  /**
   * A multi-line reviewer comment keeps its own line breaks as <br> tags.
   *
   * Checked on the raw HTML body part — see buildOodSoftwareMail() for why
   * this is checked on the direct hook_mail() output rather than the
   * plain-text-converted drupalGetMails() capture.
   */
  public function testNeedsAdjustmentMultiLineCommentPreservesLineBreaks(): void {
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'ready_for_review');

    $message = $this->buildOodSoftwareMail('needs_adjustment', [
      'node' => $node,
      'comment' => "line one\nline two",
    ]);

    $body = $this->mailBody($message);
    $this->assertMatchesRegularExpression('/line one<br\s*\/?\s*>\s*line two/', $body, 'Line breaks in the reviewer comment must become <br> tags.');
  }

  /**
   * A reviewer comment containing markup is HTML-escaped, not rendered.
   *
   * Checked on the raw HTML body part.
   */
  public function testNeedsAdjustmentCommentIsEscaped(): void {
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'ready_for_review');

    $message = $this->buildOodSoftwareMail('needs_adjustment', [
      'node' => $node,
      'comment' => '<script>alert(1)</script>',
    ]);

    $body = $this->mailBody($message);
    $this->assertStringNotContainsString('<script>', $body, 'A malicious comment must not be rendered as raw markup.');
    $this->assertStringContainsString('&lt;script&gt;', $body, 'A malicious comment must be HTML-escaped.');
  }

  /**
   * Publish notifies owner with catalog URL.
   */
  public function testPublishedNotifiesOwner(): void {
    $this->createAdminUser();
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'ready_for_review');

    $node->set('moderation_state', 'published');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software' && $m['key'] === 'published'));
    $this->assertCount(1, $oodMails);
    $this->assertSame('owner@example.com', $oodMails[0]['to']);
    $this->assertStringContainsString('Your Repo is published', $oodMails[0]['subject']);
    $body = $this->mailBody($oodMails[0]);
    $this->assertStringContainsString('published to the Test Site catalog', $body);
    // No alias on this repo, so the share route is not usable: hash fallback.
    $this->assertStringContainsString('/appverse#/repo/', $body);
  }

  /**
   * The raw HTML body for published contains a real <a href> anchor.
   *
   * The href points at the catalog repo path rather than being bare link
   * text — see buildOodSoftwareMail() for why this is checked on the direct
   * hook_mail() output.
   */
  public function testPublishedBodyHasCatalogHrefAnchor(): void {
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'published');

    \Drupal\path_alias\Entity\PathAlias::create(['path' => '/node/' . $node->id(), 'alias' => '/repo/test-repo'])->save();
    \Drupal::state()->set('router.path_roots', ['node']);
    \Drupal::service('path_alias.prefix_list')->clear();
    \Drupal::service('path_alias.manager')->cacheClear();

    $message = $this->buildOodSoftwareMail('published', ['node' => $node]);

    $body = $this->mailBody($message);
    $this->assertMatchesRegularExpression('~href="[^"]*/appverse/repo/test-repo"~', $body, 'The href attribute must point at the shareable repo route.');
  }

  /**
   * Archived → published uses the published template.
   */
  public function testArchivedToPublishedUsesPublishedTemplate(): void {
    $this->createAdminUser();
    $contributor = $this->createContributor('owner@example.com');
    $node = $this->createRepo((int) $contributor->id(), 'published');

    // Move to archived first.
    $node->set('moderation_state', 'archived');
    $node->setNewRevision(TRUE);
    $node->save();

    // Reset captured mails before the transition under test.
    \Drupal::state()->set('system.test_mail_collector', []);

    $node->set('moderation_state', 'published');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software' && $m['key'] === 'published'));
    $this->assertCount(1, $oodMails);
    $this->assertStringContainsString('Your Repo is published', $oodMails[0]['subject']);
  }

  /**
   * App bundle transitions do not trigger Repo notifier.
   */
  public function testAppBundleTransitionDoesNotNotify(): void {
    $this->createAdminUser();
    $contributor = $this->createContributor();

    $app = Node::create([
      'type' => 'appverse_app',
      'title' => 'Test App',
      'uid' => $contributor->id(),
      'moderation_state' => 'draft',
    ]);
    $app->save();

    $app->set('moderation_state', 'ready_for_review');
    $app->setNewRevision(TRUE);
    $app->save();

    $mails = $this->drupalGetMails();
    // No ood_software mails should fire for app-bundle transitions.
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software'));
    $this->assertCount(0, $oodMails, 'ood_software mails must not fire for appverse_app transitions.');
  }

  /**
   * Same-state save does not trigger notifier.
   */
  public function testSameStateSaveDoesNotNotify(): void {
    $this->createAdminUser();
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'draft');

    // Save without changing moderation_state.
    $node->setTitle('Updated title');
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software'));
    $this->assertCount(0, $oodMails, 'No mail should fire when moderation_state is unchanged.');
  }

  /**
   * Resubmit (needs_adjustment → ready_for_review) fires another admin email,
   * as a resubmission (appverse-planning#47).
   */
  public function testResubmitFiresAnotherAdminEmail(): void {
    $this->createAdminUser('admin@example.com');
    $contributor = $this->createContributor();
    $node = $this->createRepo((int) $contributor->id(), 'needs_adjustment');

    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $mails = $this->drupalGetMails();
    $oodMails = array_values(array_filter($mails, fn($m) => $m['module'] === 'ood_software' && $m['key'] === 'resubmitted'));
    $this->assertCount(1, $oodMails);
    $this->assertSame('admin@example.com', $oodMails[0]['to']);
    $this->assertStringContainsString('resubmitted for review', $oodMails[0]['subject']);
  }

  /**
   * An is-admin (all-permissions) role is included in reviewer resolution.
   *
   * Guards the is-admin branch of the role-scoped recipient query: a role
   * flagged is_admin grants the permission without listing it, so it would be
   * missed by a naive "roles that list the permission" query. This test fails
   * if that branch is dropped from rolesGranting(). It also confirms a user
   * with no granting role is not emailed.
   *
   * Note: this is a functional-correctness guard, not a performance guard — it
   * asserts the recipient SET, which is identical under the old load-all code
   * and the new role-scoped code. The bounded-query property (not O(all users))
   * is covered by testRolesGrantingIsScopedAndExcludesPseudoRoles below and by
   * the bounded query itself, not by this recipient-set assertion.
   */
  public function testReadyForReviewIsRoleScoped(): void {
    // A role flagged is_admin grants the permission implicitly (never lists it).
    $adminAllRid = strtolower($this->randomMachineName(8));
    $adminAllRole = \Drupal::entityTypeManager()->getStorage('user_role')->create([
      'id' => $adminAllRid,
      'label' => 'Superadmin',
      'is_admin' => TRUE,
    ]);
    $adminAllRole->save();
    $superadmin = User::create([
      'name' => $this->randomMachineName(),
      'mail' => 'superadmin@example.com',
      'status' => 1,
    ]);
    $superadmin->addRole($adminAllRid);
    $superadmin->save();

    // A plain contributor with no reviewer/admin role must NOT be emailed,
    // even though under the old load-all-then-filter code it would have been
    // loaded and scanned.
    $contributor = $this->createContributor('plain@example.com');

    $node = $this->createRepo((int) $contributor->id(), 'draft');
    $node->set('moderation_state', 'ready_for_review');
    $node->setNewRevision(TRUE);
    $node->save();

    $oodMails = array_values(array_filter(
      $this->drupalGetMails(),
      fn($m) => $m['module'] === 'ood_software',
    ));
    $recipients = array_map(fn($m) => $m['to'], $oodMails);

    $this->assertContains('superadmin@example.com', $recipients, 'An is-admin (all-permissions) role must be reached by the role-scoped query.');
    $this->assertNotContains('plain@example.com', $recipients, 'A user with no granting role must not be emailed.');
  }

  /**
   * rolesGranting() returns exactly the granting roles and no pseudo-roles.
   *
   * This is the mechanism-level guard for the recipient query being bounded to
   * role-holders rather than scanning all users. It asserts on the resolved
   * role set directly (via reflection, since the method is protected), so it
   * fails if someone reverts to a load-all-and-filter approach that ignores
   * roles, drops the is-admin branch, or stops excluding anonymous/authenticated
   * (excluding 'authenticated' is correctness-critical: were it granted the
   * permission, an all-authenticated broadcast/scan must not be produced here).
   */
  public function testRolesGrantingIsScopedAndExcludesPseudoRoles(): void {
    // A role that explicitly lists the permission.
    $listedRid = $this->createAdminRole();
    // A role flagged is_admin (grants all permissions without listing them).
    $adminAllRid = strtolower($this->randomMachineName(8));
    \Drupal::entityTypeManager()->getStorage('user_role')->create([
      'id' => $adminAllRid,
      'label' => 'Superadmin',
      'is_admin' => TRUE,
    ])->save();
    // A role that grants an unrelated permission — must NOT be returned.
    $unrelatedRid = strtolower($this->randomMachineName(8));
    \Drupal::entityTypeManager()->getStorage('user_role')->create([
      'id' => $unrelatedRid,
      'label' => 'Unrelated',
      'permissions' => ['access content'],
    ])->save();

    $service = \Drupal::service('ood_software.repo_notifier');
    $method = new \ReflectionMethod($service, 'rolesGranting');
    $method->setAccessible(TRUE);
    $roleIds = $method->invoke($service, 'administer appverse content');

    $this->assertContains($listedRid, $roleIds, 'A role listing the permission must be returned.');
    $this->assertContains($adminAllRid, $roleIds, 'An is-admin role must be returned.');
    $this->assertNotContains($unrelatedRid, $roleIds, 'A role without the permission must not be returned.');
    $this->assertNotContains('anonymous', $roleIds, 'The anonymous pseudo-role must be excluded.');
    $this->assertNotContains('authenticated', $roleIds, 'The authenticated pseudo-role must be excluded.');
  }

  /**
   * A transition on a repo whose owner was deleted must not fatal.
   *
   * getOwner() is typed non-nullable, but at runtime a node pointing at a
   * deleted user account resolves to null. sendToOwner() must tolerate that
   * (log and skip) rather than fatal on ->getEmail(), because it runs inside
   * the moderation-transition save. Guards against removing the null check.
   */
  public function testTransitionSurvivesDeletedOwner(): void {
    // Point the repo at a uid with no corresponding user account — the same
    // state a node is left in after its owner is deleted (getOwner() resolves
    // to null at runtime despite the non-nullable return type). Using a
    // never-created uid avoids triggering user-deletion hooks in the kernel
    // harness while reproducing the exact null-owner condition.
    $node = $this->createRepo(999999, 'ready_for_review');

    // The transition save must complete without throwing.
    $nodeStorage = \Drupal::entityTypeManager()->getStorage('node');
    $nid = (int) $node->id();
    $nodeStorage->resetCache([$nid]);
    $node = $nodeStorage->load($nid);
    $node->set('moderation_state', 'published');
    $node->setNewRevision(TRUE);
    $node->save();

    $nodeStorage->resetCache([$nid]);
    $reloaded = $nodeStorage->load($nid);
    $this->assertSame('published', $reloaded->get('moderation_state')->value, 'The transition must complete even when the owner was deleted.');
  }

}
