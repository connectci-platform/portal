<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Session\AccountInterface;
use Drupal\flag\Entity\Flagging;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Controller\AppverseHubController;
use Drupal\ood_software\Form\ReviewPageForm;
use Drupal\ood_software\Form\TurnDownReviewForm;
use Drupal\ood_software\Service\ReviewAssignment;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A repo's assigned reviewer works its review without the permission.
 *
 * Covers D8-3095: a user without "administer appverse content" can work an
 * Appverse review when they are the repo's assigned reviewer and not its
 * owner. Only users with the permission can change who that is.
 *
 * @group ood_software
 */
class AssignedReviewerAccessTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias', 'file',
    'content_moderation', 'workflows', 'key', 'flag',
    'entity_reference_revisions', 'paragraphs', 'ood_software', 'dblog',
  ];

  /**
   * A project manager with the permission.
   */
  protected UserInterface $pm;

  /**
   * A plain authenticated user, assigned in most tests.
   */
  protected UserInterface $alice;

  /**
   * Another plain authenticated user.
   */
  protected UserInterface $bob;

  /**
   * The repo's owner, a plain user.
   */
  protected UserInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('ood_software', ['ood_software_review_claim', 'ood_software_review_save_log']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'content_moderation', 'workflows']);
    $names = [
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_review',
      'workflows.workflow.appverse_editorial',
      'workflows.workflow.appverse_review_workflow',
      'paragraphs.paragraphs_type.review_verdict',
      'paragraphs.paragraphs_type.review_finding',
      'paragraphs.paragraphs_type.review_note',
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
    ];
    $dir = DRUPAL_ROOT . '/sites/default/config/default';
    $patterns = [
      'storage.node.field_arv_',
      'field.node.appverse_review.',
      'storage.node.field_review_',
      'field.node.appverse_repo.field_review_',
      'storage.node.field_repo_url',
      'field.node.appverse_repo.field_repo_url',
      'storage.node.field_repo_assigned_reviewer',
      'field.node.appverse_repo.field_repo_assigned_reviewer',
      'storage.paragraph.field_rv',
      'field.paragraph.review_',
    ];
    foreach ($patterns as $pattern) {
      foreach (glob($dir . '/field.' . $pattern . '*.yml') as $file) {
        $names[] = basename($file, '.yml');
      }
    }
    $this->importProdConfig(array_values(array_unique($names)));
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('name', 'Appverse')->set('mail', 'site@example.org')->save();
    Role::create(['id' => 'appverse_pm', 'label' => 'Appverse PM'])
      ->grantPermission('administer appverse content')->grantPermission('access content')->save();
    // User 1 bypasses access checks, so take that id first.
    $this->createUser([], 'admin');
    $this->pm = $this->createUser([], 'pm', FALSE, ['mail' => 'pm@example.com', 'roles' => ['appverse_pm']]);
    $this->alice = $this->createUser(['access content'], 'alice', FALSE, ['mail' => 'alice@example.com']);
    $this->bob = $this->createUser(['access content'], 'bob', FALSE, ['mail' => 'bob@example.com']);
    $this->owner = $this->createUser(['access content'], 'owner', FALSE, ['mail' => 'owner@example.com']);
    $this->setCurrentUser($this->pm);
  }

  /**
   * The review assignment service.
   */
  protected function assignment(): ReviewAssignment {
    return $this->container->get('ood_software.review_assignment');
  }

  /**
   * Creates an unpublished repo, optionally assigned.
   */
  protected function repo(?UserInterface $assignee = NULL): NodeInterface {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => 'example/repo',
      'uid' => $this->owner->id(),
      'moderation_state' => 'ready_for_review',
      'field_repo_url' => 'https://github.com/example/repo',
      'field_repo_assigned_reviewer' => $assignee?->id(),
    ]);
    // A runtime flag ood_software_node_update() reads, not a field.
    $repo->_ood_software_suppress_notifications = TRUE;
    $repo->save();
    return $repo;
  }

  /**
   * Creates an unpublished review of a repo.
   */
  protected function review(NodeInterface $repo): NodeInterface {
    $review = Node::create([
      'type' => 'appverse_review',
      'title' => 'Review: example/repo',
      'uid' => $this->pm->id(),
      'status' => 0,
      'field_arv_repo' => $repo->id(),
      'field_arv_reviewed_at' => 1700000000,
    ]);
    $review->save();
    return $review;
  }

  /**
   * Whether an account may view a node, past the access static cache.
   */
  protected function canView(NodeInterface $node, AccountInterface $account): bool {
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('node');
    $handler->resetCache();
    return $handler->access(Node::load($node->id()), 'view', $account);
  }

  /**
   * Whether a named route's access check lets an account through.
   *
   * @param string $route
   *   The route name.
   * @param \Drupal\node\NodeInterface $node
   *   The node the route is about.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account asking.
   * @param string $query
   *   Query string of the request, such as a CSRF token.
   */
  protected function routeAllows(string $route, NodeInterface $node, AccountInterface $account, string $query = ''): bool {
    $request = Request::create('/appverse/test' . $query);
    $this->container->get('request_stack')->push($request);
    $allowed = $this->container->get('access_manager')->checkNamedRoute($route, ['node' => $node->id()], $account);
    $this->container->get('request_stack')->pop();
    return $allowed;
  }

  /**
   * Whether an account may view the review's report fields.
   */
  protected function canViewReports(NodeInterface $review, AccountInterface $account): bool {
    $review = Node::load($review->id());
    foreach (['field_arv_report_md', 'field_arv_report_html', 'field_arv_report_pdf'] as $field) {
      if (!$review->get($field)->access('view', $account)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Builds the review page form as a user.
   *
   * @return array<string, mixed>
   *   The form render array.
   */
  protected function buildPage(UserInterface $user, NodeInterface $review): array {
    $this->setCurrentUser($user);
    $request = Request::create('/appverse/review/' . $review->id());
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $form = $this->container->get('form_builder')->getForm(ReviewPageForm::class, Node::load($review->id()));
    $this->container->get('request_stack')->pop();
    return $form;
  }

  /**
   * The project manager works every review (D8-3095).
   *
   * The permission still opens unpublished reviews and lets canReview() pass,
   * whether the repo is unassigned or assigned to someone else.
   */
  public function testPmReviewsAnyRepo(): void {
    $unassigned = $this->review($this->repo());
    $assigned = $this->review($this->repo($this->alice));
    foreach ([$unassigned, $assigned] as $review) {
      $this->assertTrue($this->canView($review, $this->pm));
      $this->assertTrue($this->assignment()->canReview($this->pm, $review)->isAllowed());
    }
  }

  /**
   * The assigned reviewer gets the reviewer's access without the permission.
   *
   * D8-3095: view of the unpublished review and repo, canReview(), the review
   * decision and review status routes, and the report fields.
   */
  public function testAssignedReviewerHasReviewerAccess(): void {
    $repo = $this->repo($this->alice);
    $review = $this->review($repo);
    $this->assertFalse($this->alice->hasPermission('administer appverse content'));
    $this->assertTrue($this->canView($review, $this->alice));
    $this->assertTrue($this->canView($repo, $this->alice));
    $this->assertTrue($this->assignment()->canReview($this->alice, $review)->isAllowed());
    $this->assertTrue($this->assignment()->canReview($this->alice, $repo)->isAllowed());
    $this->assertTrue($this->routeAllows('ood_software.review_decision', $review, $this->alice));
    $this->assertTrue($this->routeAllows('ood_software.repo_review_status', $repo, $this->alice));
    $this->assertTrue($this->canViewReports($review, $this->alice));
  }

  /**
   * The assigned reviewer's page is the reviewer's, without the picker.
   *
   * D8-3095: the review page form renders the edit view, not the public
   * summary, and the assignee element is not accessible to the reviewer. For
   * the project manager it is.
   */
  public function testReviewPageFormForAssignedReviewerAndPm(): void {
    $review = $this->review($this->repo($this->alice));

    $form = $this->buildPage($this->alice, $review);
    $this->assertSame('appverse_review_form', $form['#theme']);
    $this->assertNotSame('appverse_review_summary', $form['#theme']);
    $this->assertTrue($form['#is_reviewer']);
    $this->assertArrayHasKey('assignee', $form);
    $this->assertFalse($form['assignee']['#access']);

    $form = $this->buildPage($this->pm, $review);
    $this->assertSame('appverse_review_form', $form['#theme']);
    $this->assertArrayHasKey('assignee', $form);
    $this->assertTrue($form['assignee']['#access']);
  }

  /**
   * Users who are not the assigned reviewer get nothing of the reviewer's.
   *
   * D8-3095: another user, and the same user on a repo assigned to nobody, are
   * denied view of the unpublished review, the decision and status routes, the
   * report fields, and canReview().
   */
  public function testUnassignedUsersAreDenied(): void {
    $assignedToAlice = $this->repo($this->alice);
    $unassigned = $this->repo();
    $cases = [
      [$this->bob, $this->review($assignedToAlice), $assignedToAlice],
      [$this->alice, $this->review($unassigned), $unassigned],
    ];
    foreach ($cases as [$account, $review, $repo]) {
      $name = $account->getAccountName() . ' on repo ' . $repo->id();
      $this->assertFalse($this->canView($review, $account), $name);
      $this->assertFalse($this->routeAllows('ood_software.review_decision', $review, $account), $name);
      $this->assertFalse($this->routeAllows('ood_software.repo_review_status', $repo, $account), $name);
      $this->assertFalse($this->canViewReports($review, $account), $name);
      $this->assertFalse($this->assignment()->canReview($account, $review)->isAllowed(), $name);
      $this->assertFalse($this->assignment()->canReview($account, $repo)->isAllowed(), $name);
    }
  }

  /**
   * The assigned reviewer cannot change who reviews (D8-3095).
   *
   * The assign route is for the permission only, and the review form gates its
   * assignee element and its submit on canAssign(). No existing test submits
   * ReviewPageForm, so the submit gate is asserted at the service level: the
   * form only calls assign() when canAssign() is TRUE.
   */
  public function testAssignedReviewerCannotChangeTheReviewer(): void {
    $repo = $this->repo($this->alice);
    $query = '?token=' . $this->container->get('csrf_token')->get('appverse/repo/' . $repo->id() . '/assign');
    $this->assertFalse($this->routeAllows('ood_software.repo_assign', $repo, $this->alice, $query));
    $this->assertTrue($this->routeAllows('ood_software.repo_assign', $repo, $this->pm, $query));
    $this->assertFalse($this->assignment()->canAssign($this->alice));
    $this->assertFalse($this->assignment()->canAssign($this->bob));
    $this->assertTrue($this->assignment()->canAssign($this->pm));
    // The form's assignee element is hidden from the reviewer, so its value
    // never reaches the repo.
    $form = $this->buildPage($this->alice, $this->review($repo));
    $this->assertFalse($form['assignee']['#access']);
    $this->assertSame((int) $this->alice->id(), (int) Node::load($repo->id())->get('field_repo_assigned_reviewer')->target_id);
  }

  /**
   * The assigned reviewer turns a review down, and the PMs hear (D8-3196).
   *
   * It unassigns them and nobody else: the page is the assignee's alone.
   */
  public function testAssignedReviewerTurnsTheReviewDown(): void {
    $repo = $this->repo($this->alice);
    $route = 'ood_software.repo_turn_down';
    $this->assertTrue($this->routeAllows($route, $repo, $this->alice));
    $this->assertCacheability($this->container->get('class_resolver')->getInstanceFromDefinition(AppverseHubController::class)->assigneeRepoAccess($this->alice, $repo), $repo);
    foreach ([$this->bob, $this->owner, $this->pm, User::getAnonymousUser()] as $other) {
      $this->assertFalse($this->routeAllows($route, $repo, $other), $other->getAccountName());
    }
    $this->assertFalse($this->routeAllows($route, $this->review($repo), $this->alice), 'repos only');

    $form_state = $this->turnDown($this->alice, $repo);
    $this->assertSame('base:appverse', $form_state->getRedirect()->toUriString());
    $this->assertSame(['You turned down the review of example/repo. The Appverse project managers have been told.'], $this->statuses());
    $repo = Node::load($repo->id());
    $this->assertNull($this->assignment()->assignee($repo));
    $this->assertSame('ready_for_review', $repo->get('moderation_state')->value, 'it stays in review');
    $this->assertFalse($this->routeAllows($route, $repo, $this->alice));

    $mails = $this->container->get('state')->get('system.test_mail_collector', []);
    $this->assertSame([['pm@example.com', 'ood_software_review_turned_down']], array_map(fn (array $mail): array => [$mail['to'], $mail['id']], $mails));
    $this->assertStringContainsString('alice', $mails[0]['body']);
    $this->assertStringContainsString('Needs a reviewer', $mails[0]['subject']);
  }

  /**
   * Leaving after the decision does not ask for a new reviewer (D8-3196).
   */
  public function testLeavingAFinishedReview(): void {
    $repo = $this->repo($this->alice);
    $review = $this->review($repo);
    // A runtime flag ood_software_node_update() reads, not a field.
    $repo->_ood_software_suppress_notifications = TRUE;
    $repo->set('moderation_state', 'declined')->save();
    $this->assertFalse($this->buildPage($this->alice, $review)['turn_down']['#access']);

    $this->turnDown($this->alice, $repo);
    $this->assertNull($this->assignment()->assignee(Node::load($repo->id())));
    $mails = $this->container->get('state')->get('system.test_mail_collector', []);
    $this->assertSame(['pm@example.com'], array_column($mails, 'to'));
    $this->assertStringNotContainsString('Needs a reviewer', $mails[0]['subject']);
    $this->assertStringContainsString('No review is waiting', (string) preg_replace('/\s+/', ' ', $mails[0]['body']));
  }

  /**
   * With nobody to email, the person is told so, and it is logged.
   */
  public function testTurningDownWithNobodyToTell(): void {
    $repo = $this->repo($this->pm);
    $form_state = $this->turnDown($this->pm, $repo);
    // A project manager goes back to the repos they manage.
    $this->assertSame('base:appverse/manage-repos', $form_state->getRedirect()->toUriString());
    $this->assertSame([], $this->container->get('state')->get('system.test_mail_collector', []));
    $this->assertSame(['You turned down the review of example/repo. No Appverse project manager could be emailed, so please let one know.'], $this->statuses());
    $logged = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['message'])
      ->condition('severity', RfcLogLevel::WARNING)->execute()->fetchCol();
    $this->assertNotEmpty(array_filter($logged, fn (string $m): bool => str_contains($m, 'turned down')));
  }

  /**
   * Confirms the turn-down page as a user.
   */
  protected function turnDown(UserInterface $user, NodeInterface $repo): FormState {
    $this->setCurrentUser($user);
    $this->container->get('messenger')->deleteAll();
    $form_state = (new FormState())->addBuildInfo('args', [$repo]);
    $form_state->setValues(['op' => 'Turn down', 'confirm' => 1]);
    $this->container->get('form_builder')->submitForm(TurnDownReviewForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    // getRedirect() gives nothing for a form submitted in code.
    return $form_state->setProgrammed(FALSE);
  }

  /**
   * The status messages shown, as plain text.
   *
   * @return string[]
   *   The messages.
   */
  protected function statuses(): array {
    return array_map(fn ($message): string => strip_tags((string) $message), $this->container->get('messenger')->messagesByType('status'));
  }

  /**
   * Whose skills match is shown to a PM and never to the reviewer (D8-3196).
   */
  public function testReviewPageNamesMatchesToPmsOnly(): void {
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('flagging');
    $this->installSchema('flag', ['flag_counts']);
    $this->importProdConfig([
      'node.type.appverse_software',
      'taxonomy.vocabulary.tags',
      'field.storage.node.field_appverse_software_implemen',
      'field.field.node.appverse_app.field_appverse_software_implemen',
      'field.storage.node.field_tags',
      'field.field.node.appverse_software.field_tags',
      'flag.flag.skill',
    ]);
    $tag = Term::create(['vid' => 'tags', 'name' => 'python']);
    $tag->save();
    Flagging::create(['flag_id' => 'skill', 'uid' => $this->pm->id(), 'entity_type' => 'taxonomy_term', 'entity_id' => $tag->id(), 'global' => 0])->save();
    $software = Node::create(['type' => 'appverse_software', 'title' => 'Software', 'field_tags' => [$tag->id()]]);
    $software->save();
    $repo = $this->repo($this->alice);
    Node::create([
      'type' => 'appverse_app',
      'title' => 'App',
      'field_appverse_repo' => $repo->id(),
      'field_appverse_software_implemen' => $software->id(),
      'moderation_state' => 'draft',
    ])->save();
    $review = $this->review($repo);

    $form = $this->buildPage($this->pm, $review);
    $this->assertStringContainsString('Matching skills: pm (python)', (string) $this->container->get('renderer')->renderInIsolation($form));
    foreach (['flagging_list', 'user_list', 'taxonomy_term_list'] as $cacheTag) {
      $this->assertContains($cacheTag, $form['#cache']['tags']);
    }
    $form = $this->buildPage($this->alice, $review);
    $this->assertNull($form['assignee']['#description']);
    $this->assertStringNotContainsString('Matching skills', (string) $this->container->get('renderer')->renderInIsolation($form));
  }

  /**
   * The review page offers it to an assigned reviewer who is not a PM.
   *
   * A PM has the Reviewer box, which shows whose skills match instead.
   */
  public function testReviewPageOffersTurningDown(): void {
    $repo = $this->repo($this->alice);
    $review = $this->review($repo);
    $form = $this->buildPage($this->alice, $review);
    $this->assertTrue($form['turn_down']['#access']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($form);
    $this->assertSame(1, substr_count($html, '/appverse/repo/' . $repo->id() . '/turn-down'));
    $this->assertStringContainsString('Turn down this review', $html);

    $form = $this->buildPage($this->pm, $review);
    $this->assertFalse($form['turn_down']['#access']);
    $this->assertStringNotContainsString('/turn-down', (string) $this->container->get('renderer')->renderInIsolation($form));
  }

  /**
   * Reassigning moves the access, and the result carries its cacheability.
   *
   * D8-3095: after assign() to another user the old reviewer is denied and the
   * new one allowed, and canReview() varies by user and by the repo's tag.
   */
  public function testReassignmentMovesAccess(): void {
    $repo = $this->repo($this->alice);
    $review = $this->review($repo);
    $this->assertTrue($this->canView($review, $this->alice));
    $this->assertFalse($this->canView($review, $this->bob));

    $this->setCurrentUser($this->pm);
    $this->assertTrue($this->assignment()->assign($repo, (int) $this->bob->id()));
    // The review loaded earlier holds the repo it referenced, so drop the
    // in-memory copies, as a new request would, before reloading.
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $repo = Node::load($repo->id());
    $review = Node::load($review->id());
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();

    $this->assertFalse($this->canView($review, $this->alice));
    $this->assertTrue($this->canView($review, $this->bob));
    $this->assertFalse($this->assignment()->canReview($this->alice, $review)->isAllowed());
    $result = $this->assignment()->canReview($this->bob, $review);
    $this->assertTrue($result->isAllowed());
    $this->assertCacheability($result, $repo);
  }

  /**
   * Asserts a result varies by user and carries the repo's cache tag.
   */
  protected function assertCacheability(AccessResultInterface $result, NodeInterface $repo): void {
    $this->assertInstanceOf(CacheableDependencyInterface::class, $result);
    $this->assertContains('user', $result->getCacheContexts());
    $this->assertContains('node:' . $repo->id(), $result->getCacheTags());
  }

  /**
   * The repo's owner never reviews their own repo (D8-3095).
   *
   * Even with the owner written straight onto the field, bypassing assign(),
   * canReview() forbids, canBeAssigned() is FALSE and assign() refuses.
   */
  public function testOwnerCannotReviewOwnRepo(): void {
    $repo = $this->repo($this->owner);
    $review = $this->review($repo);
    $this->assertSame((int) $this->owner->id(), (int) $repo->getOwnerId());
    $this->assertSame((int) $this->owner->id(), (int) $this->assignment()->assignee($repo)->id());
    $this->assertTrue($this->assignment()->canReview($this->owner, $review)->isForbidden());
    $this->assertTrue($this->assignment()->canReview($this->owner, $repo)->isForbidden());
    $this->assertFalse($this->assignment()->canBeAssigned((int) $this->owner->id(), $repo));
    $other = $this->repo();
    $this->assertFalse($this->assignment()->assign($other, (int) $this->owner->id()));
    $this->assertNull($this->assignment()->assignee(Node::load($other->id())));
  }

  /**
   * Who can be assigned: any active, authenticated user (D8-3095).
   */
  public function testCanBeAssigned(): void {
    $repo = $this->repo();
    $blocked = $this->createUser([], 'blocked');
    $blocked->block()->save();
    $this->assertFalse($this->assignment()->canBeAssigned((int) $blocked->id(), $repo));
    $this->assertFalse($this->assignment()->canBeAssigned(0, $repo));
    // Someone who cannot open Manage Repos has nothing to open until the repo
    // has a review, so they wait for it (D8-3196). A PM does not.
    $this->assertFalse($this->assignment()->canBeAssigned((int) $this->alice->id(), $repo));
    $this->assertTrue($this->assignment()->canBeAssigned((int) $this->pm->id(), $repo));
    $this->review($repo);
    $this->assertTrue($this->assignment()->canBeAssigned((int) $this->alice->id(), $repo));
  }

}
