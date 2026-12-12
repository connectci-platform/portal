<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\AppverseReviewService;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;

/**
 * A contributor keeps fixing a sent-back update without re-submitting it.
 *
 * On a live repo, a reviewer's changes request sits on a forward revision in
 * needs_adjustment. The keep_adjusting transition (needs_adjustment to
 * needs_adjustment) lets the author save in between sessions: still a forward
 * revision, no email, no new AI run, and the reviewer's note stays (D8-2882).
 *
 * @group ood_software
 */
class LiveUpdateKeepAdjustingTest extends KernelTestBase {

  use AssertMailTrait;
  use ProdConfigTrait;
  use UserCreationTrait;

  private const PERMISSION = 'use appverse_editorial transition keep_adjusting';

  private const NOTE = 'Please add a license.';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias', 'file',
    'content_moderation', 'workflows', 'key', 'flag', 'ood_software',
  ];

  /**
   * The repo's owner, the contributor.
   */
  protected UserInterface $owner;

  /**
   * What the node-update hook asked the dispatcher, one entry per save.
   *
   * Each is the previous state it reported and whether the real dispatcher
   * would have started a run for it.
   *
   * @var array<int, array{0: string|null, 1: bool}>
   */
  protected array $transitions = [];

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
    $this->installConfig(['system', 'filter', 'user', 'node', 'content_moderation', 'workflows']);
    $this->importProdConfig([
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_review',
      'workflows.workflow.appverse_editorial',
      'field.storage.node.field_arv_repo',
      'field.field.node.appverse_review.field_arv_repo',
      'field.storage.node.field_arv_decision_sent_at',
      'field.field.node.appverse_review.field_arv_decision_sent_at',
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
      'field.storage.node.field_review_status',
      'field.field.node.appverse_repo.field_review_status',
    ]);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('name', 'Appverse')->set('mail', 'site@example.org')->save();
    // User 1 bypasses access checks, so take that id first.
    $this->createUser([], 'admin');
    $this->createUser(['administer appverse content'], 'reviewer', FALSE, ['mail' => 'reviewer@example.com']);
    $this->owner = $this->createUser([], 'owner', FALSE, ['mail' => 'owner@example.com']);
    $this->setCurrentUser($this->owner);

    // What the authenticated role gets from the production config.
    $prod = (new FileStorage(DRUPAL_ROOT . '/sites/default/config/default'))->read('user.role.authenticated');
    $this->assertContains(self::PERMISSION, $prod['permissions'], 'Production config grants keep_adjusting to authenticated.');
    $authenticated = Role::load('authenticated');
    $authenticated->grantPermission(self::PERMISSION)->save();

    $real = $this->container->get('ood_software.review_dispatcher');
    $dispatcher = $this->createMock(AppverseReviewService::class);
    $dispatcher->method('onTransition')->willReturnCallback(function (NodeInterface $node, ?string $previous) use ($real): void {
      $this->transitions[] = [$previous, $real->shouldDispatchOnTransition($node, $previous)];
    });
    $dispatcher->expects($this->never())->method('dispatchForNode');
    $this->container->set('ood_software.review_dispatcher', $dispatcher);
  }

  /**
   * The author saves a sent-back update again and again, still held back.
   */
  public function testContributorKeepsAdjusting(): void {
    [$repo, $liveVid] = $this->sentBackRepo();

    $this->assertTrue($this->transitionValid($repo, 'needs_adjustment', 'needs_adjustment'), 'The transition is allowed for the contributor.');

    for ($session = 1; $session <= 2; $session++) {
      $latest = $this->latest($repo);
      $latest->set('title', "Fixed in session $session");
      $latest->set('moderation_state', 'needs_adjustment');
      $latest->setNewRevision(TRUE);
      $latest->setRevisionLogMessage('');
      $this->assertSame([], $this->stateViolations($latest), 'The contributor can save it.');
      $latest->save();

      $default = $this->fresh($repo);
      $this->assertEquals($liveVid, $default->getRevisionId(), 'The live revision stays the default.');
      $this->assertTrue($default->isPublished());
      $this->assertSame('published', $default->get('moderation_state')->value);
      $this->assertSame('example/live', $default->label(), 'The live content is untouched.');

      $latest = $this->latest($repo);
      $this->assertSame('needs_adjustment', $latest->get('moderation_state')->value);
      $this->assertGreaterThan((int) $liveVid, (int) $latest->getRevisionId());
      $this->assertSame("Fixed in session $session", $latest->label(), 'The edit is kept.');
      $this->assertSame(self::NOTE, $latest->getRevisionLogMessage(), "The reviewer's note is still what the hub card reads.");
      $this->assertSame(self::NOTE, $this->hubNote($repo));
    }

    $this->assertSame([], $this->getMails(), 'Nobody is emailed.');
    $this->assertSame([['needs_adjustment', FALSE], ['needs_adjustment', FALSE]], $this->transitions, 'Both saves read as needs_adjustment to needs_adjustment, and neither starts a run.');
  }

  /**
   * A reviewer who asks again replaces the note.
   */
  public function testNewRequestReplacesTheNote(): void {
    [$repo] = $this->sentBackRepo();
    $latest = $this->latest($repo);
    $latest->set('moderation_state', 'needs_adjustment');
    $latest->setNewRevision(TRUE);
    $latest->setRevisionLogMessage('Also fix the README.');
    $latest->save();

    $this->assertSame('Also fix the README.', $this->hubNote($repo));
  }

  /**
   * Only needs_adjustment has the transition.
   */
  public function testNotFromOtherStates(): void {
    [$repo] = $this->sentBackRepo();
    foreach (['published', 'draft', 'ready_for_review', 'declined', 'archived'] as $from) {
      $this->assertFalse($this->transitionValid($repo, $from, 'needs_adjustment', 'keep_adjusting'), "Not from $from.");
    }

    // A live node edited by the contributor cannot use it to go sideways.
    $live = $this->makeRepo('published');
    $live->set('moderation_state', 'needs_adjustment');
    $this->assertNotSame([], $this->stateViolations($live), 'published to needs_adjustment is not the contributor\'s to make.');
  }

  /**
   * Declined has no such transition: it leaves only by re-submit or restore.
   */
  public function testKeepAdjustingIsOnlyFromNeedsAdjustment(): void {
    $workflow = \Drupal::entityTypeManager()->getStorage('workflow')->load('appverse_editorial');
    $transitions = $workflow->getTypePlugin()->getTransitions();
    $this->assertSame(['needs_adjustment'], array_map(fn ($state) => $state->id(), array_values($transitions['keep_adjusting']->from())));
    $this->assertSame('needs_adjustment', $transitions['keep_adjusting']->to()->id());
  }

  /**
   * Whether the contributor may move between two states.
   */
  protected function transitionValid(NodeInterface $node, string $from, string $to, ?string $id = NULL): bool {
    $workflow = \Drupal::entityTypeManager()->getStorage('workflow')->load('appverse_editorial');
    $type = $workflow->getTypePlugin();
    foreach ($type->getTransitionsForState($from) as $transition) {
      if ($transition->to()->id() === $to
        && ($id === NULL || $transition->id() === $id)
        && $this->owner->hasPermission('use appverse_editorial transition ' . $transition->id())) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The moderation_state violations validating a node as the contributor gives.
   *
   * @return string[]
   *   The messages.
   */
  protected function stateViolations(NodeInterface $node): array {
    $messages = [];
    foreach ($node->validate() as $violation) {
      if (str_starts_with($violation->getPropertyPath(), 'moderation_state')) {
        $messages[] = (string) $violation->getMessage();
      }
    }
    return $messages;
  }

  /**
   * The note the hub card shows: the newest revision's log.
   */
  protected function hubNote(NodeInterface $repo): ?string {
    $row = \Drupal::database()->select('node_revision', 'nr')
      ->fields('nr', ['revision_log'])
      ->condition('nid', $repo->id())
      ->orderBy('vid', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return $row['revision_log'] ?? NULL;
  }

  /**
   * A live repo whose update was sent back, as the review leaves it.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: int|string|null}
   *   The repo and its live revision id.
   */
  protected function sentBackRepo(): array {
    $repo = $this->makeRepo('published');
    $liveVid = $repo->getRevisionId();
    $latest = $this->latest($repo);
    $latest->set('moderation_state', 'needs_adjustment');
    $latest->setNewRevision(TRUE);
    $latest->setRevisionLogMessage(self::NOTE);
    // The reviewer's request is silent here; its email is not under test.
    // @phpstan-ignore-next-line
    $latest->_ood_software_suppress_notifications = TRUE;
    $latest->save();
    $this->assertSame('needs_adjustment', _ood_software_pending_state($this->fresh($repo)), 'Precondition.');
    $this->transitions = [];
    return [$repo, $liveVid];
  }

  /**
   * The newest revision of a node.
   */
  protected function latest(NodeInterface $node): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertInstanceOf(NodeInterface::class, $latest);
    return $latest;
  }

  /**
   * A node loaded fresh (the default revision).
   */
  protected function fresh(NodeInterface $node): NodeInterface {
    $fresh = \Drupal::entityTypeManager()->getStorage('node')->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $fresh);
    return $fresh;
  }

  /**
   * Creates a repo owned by the contributor.
   */
  protected function makeRepo(string $state): NodeInterface {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => 'example/live',
      'uid' => $this->owner->id(),
      'moderation_state' => $state,
    ]);
    $repo->save();
    return $repo;
  }

}
