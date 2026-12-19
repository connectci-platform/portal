<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\ood_software\Service\AppverseStates;
use Drupal\ood_software\Service\RepoStates;
use Drupal\user\UserInterface;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\better_exposed_filters\Plugin\views\exposed_form\BetterExposedFilters;
use Drupal\views\Plugin\views\filter\InOperator;
use Drupal\views\ResultRow;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Covers the my_appverse:page_admin filters reworked in D8-2927.
 *
 * Results are compared without de-duplicating: a repo listed once per member
 * app is exactly the defect this ticket fixes, and array_unique() would hide
 * it.
 *
 * @group ood_software
 */
class ManageReposFiltersTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias',
    'content_moderation', 'workflows', 'key', 'flag', 'views', 'file', 'ood_software',
    // page_admin's exposed form is Better Exposed Filters with the Choices
    // widget, and Views has no fallback for a missing exposed-form plugin.
    'better_exposed_filters', 'choices_ui',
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
    $this->installConfig([
      'system', 'filter', 'user', 'node',
      'content_moderation', 'workflows',
    ]);

    $this->importProdConfig([
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_software',
      'workflows.workflow.appverse_editorial',
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
      'field.storage.node.field_appverse_software_implemen',
      'field.field.node.appverse_app.field_appverse_software_implemen',
      'field.storage.node.field_repo_url',
      'field.field.node.appverse_repo.field_repo_url',
      'field.storage.node.field_repo_assigned_reviewer',
      'field.field.node.appverse_repo.field_repo_assigned_reviewer',
      'field.storage.node.field_review_status',
      'field.field.node.appverse_repo.field_review_status',
      'field.storage.node.field_review_recommendation',
      'field.field.node.appverse_repo.field_review_recommendation',
      // The Needs attention option reads each repo's newest review.
      'node.type.appverse_review',
      'field.storage.node.field_arv_repo',
      'field.field.node.appverse_review.field_arv_repo',
      'field.storage.node.field_arv_decision_sent_at',
      'field.field.node.appverse_review.field_arv_decision_sent_at',
      'field.storage.node.field_arv_withdrawn_at',
      'field.field.node.appverse_review.field_arv_withdrawn_at',
      'field.storage.node.field_arv_recommendation',
      'field.field.node.appverse_review.field_arv_recommendation',
    ]);
    $this->importViewConfigRaw('views.view.my_appverse');

    // Burn uid 1, whose superuser access would bypass what the display's own
    // access checks do.
    $this->createUser();
  }

  /**
   * Writes a view config object straight to storage; see
   * ManageReposFilterDefaultsTest::importViewConfigRaw() for why.
   */
  private function importViewConfigRaw(string $name): void {
    $source = new FileStorage(DRUPAL_ROOT . '/sites/default/config/default');
    $data = $source->read($name);
    if ($data === FALSE) {
      throw new \RuntimeException("Missing prod config: $name");
    }
    \Drupal::service('config.storage')->write($name, $data);
  }

  /**
   * An appverse_repo in the review queue unless told otherwise.
   *
   * @param array<string, mixed> $values
   */
  private function makeRepo(string $title, string $moderationState = 'ready_for_review', array $values = []): NodeInterface {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => $title,
      'moderation_state' => $moderationState,
    ] + $values);
    $repo->save();
    return $repo;
  }

  /**
   * A member app of the repo, implementing the given software.
   *
   * @param int[] $softwareNids
   * @param array<string, mixed> $values
   *   Extra values, such as a moderation_state.
   */
  private function makeApp(NodeInterface $repo, array $softwareNids = [], array $values = []): NodeInterface {
    $app = Node::create([
      'type' => 'appverse_app',
      'title' => $repo->label() . ' app ' . random_int(1, 99999),
      'field_appverse_repo' => $repo->id(),
      'field_appverse_software_implemen' => $softwareNids,
    ] + $values);
    $app->save();
    return $app;
  }

  /**
   * A review of the repo: undecided (unpublished, no timestamps) by default.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The repo reviewed.
   * @param array<string, mixed> $values
   *   Values overriding the defaults.
   */
  private function makeReview(NodeInterface $repo, array $values = []): NodeInterface {
    $review = Node::create($values + [
      'type' => 'appverse_review',
      'title' => 'Review of ' . $repo->label(),
      'status' => 0,
      'field_arv_repo' => $repo->id(),
    ]);
    $review->save();
    return $review;
  }

  private function makeSoftware(string $title): NodeInterface {
    $software = Node::create(['type' => 'appverse_software', 'title' => $title]);
    $software->save();
    return $software;
  }

  private function getPageAdminView(): ViewExecutable {
    $view = Views::getView('my_appverse');
    $view->setDisplay('page_admin');
    return $view;
  }

  /**
   * One of the display's list filters, after initHandlers().
   */
  private function inOperator(ViewExecutable $view, string $id): InOperator {
    $filter = $view->filter[$id];
    $this->assertInstanceOf(InOperator::class, $filter);
    return $filter;
  }

  /**
   * The repo nids the display returned, in order, duplicates kept.
   *
   * @return int[]
   */
  private function resultNids(ViewExecutable $view): array {
    return array_map(static fn (ResultRow $row) => (int) $row->_entity->id(), $view->result);
  }

  /**
   * Runs page_admin with the given exposed input and returns resultNids().
   *
   * @param array<string, mixed> $input
   *
   * @return int[]
   */
  private function runPageAdmin(array $input = []): array {
    $view = $this->getPageAdminView();
    $view->setExposedInput($input);
    $view->execute();
    return $this->resultNids($view);
  }

  public function testRepoWithSeveralAppsAppearsOnce(): void {
    $monorepo = $this->makeRepo('Monorepo');
    $this->makeApp($monorepo);
    $this->makeApp($monorepo);
    $this->makeApp($monorepo);
    $single = $this->makeRepo('Single');
    $this->makeApp($single);

    $view = $this->getPageAdminView();
    $view->get_total_rows = TRUE;
    $view->execute();
    $nids = $this->resultNids($view);

    $this->assertCount(1, array_keys($nids, (int) $monorepo->id(), TRUE), 'A repo with three apps must be listed once.');
    $this->assertSame(2, (int) $view->total_rows, 'The pager must count repos, not app rows.');
  }

  public function testSoftwareUsedNarrowsToRepos(): void {
    $a = $this->makeSoftware('Alpha');
    $b = $this->makeSoftware('Beta');
    $unused = $this->makeSoftware('Unused');
    $repo1 = $this->makeRepo('One');
    $this->makeApp($repo1, [(int) $a->id()]);
    $repo2 = $this->makeRepo('Two');
    $this->makeApp($repo2, [(int) $b->id()]);
    $repo3 = $this->makeRepo('Three');
    $this->makeApp($repo3);

    $this->assertSame([(int) $repo1->id()], $this->runPageAdmin(['software' => (string) $a->id()]));
    $this->assertSame([], $this->runPageAdmin(['software' => (string) $unused->id()]));
  }

  public function testSoftwareUsedRepoWithTwoMatchingAppsAppearsOnce(): void {
    $a = $this->makeSoftware('Alpha');
    $repo = $this->makeRepo('Both apps use Alpha');
    $this->makeApp($repo, [(int) $a->id()]);
    $this->makeApp($repo, [(int) $a->id()]);

    $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['software' => (string) $a->id()]));
  }

  public function testSoftwareOptionsAreSoftwareInUse(): void {
    $a = $this->makeSoftware('Alpha');
    $b = $this->makeSoftware('Beta');
    $this->makeSoftware('Unused');
    $repo = $this->makeRepo('Repo');
    $this->makeApp($repo, [(int) $b->id()]);
    $this->makeApp($repo, [(int) $a->id()]);

    $view = $this->getPageAdminView();
    $view->initHandlers();
    $this->assertArrayHasKey('ood_repo_software_used', $view->filter);
    $this->assertSame(
      [(int) $a->id() => 'Alpha', (int) $b->id() => 'Beta'],
      $this->inOperator($view, 'ood_repo_software_used')->getValueOptions(),
    );
  }

  /**
   * The tillicum repo: its title does not contain its GitHub name.
   */
  private function makeTillicum(): NodeInterface {
    return $this->makeRepo('Llama.cpp WebUI', 'ready_for_review', [
      'field_repo_url' => ['uri' => 'https://github.com/UWrc/tillicum-llama-chat'],
    ]);
  }

  public function testSearchMatchesTitle(): void {
    $repo = $this->makeTillicum();
    $this->makeRepo('Something else');
    $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['title' => 'Llama']));
  }

  public function testSearchMatchesRepoUrl(): void {
    $repo = $this->makeTillicum();
    $this->makeRepo('Something else', 'ready_for_review', [
      'field_repo_url' => ['uri' => 'https://github.com/OSC/bc_osc_vmd'],
    ]);
    $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['title' => 'tillicum']));
    $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['title' => 'UWrc']));
  }

  public function testSearchIsCaseInsensitive(): void {
    $repo = $this->makeTillicum();
    $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['title' => 'TILLICUM']));
  }

  public function testSearchWildcardsAreLiteral(): void {
    $this->makeTillicum();
    $this->assertSame([], $this->runPageAdmin(['title' => '%']));
    $this->assertSame([], $this->runPageAdmin(['title' => '_']));
  }

  public function testEmptySearchAddsNothing(): void {
    $repo = $this->makeTillicum();
    $other = $this->makeRepo('Something else');
    $nids = $this->runPageAdmin(['title' => '']);
    sort($nids);
    $this->assertSame([(int) $repo->id(), (int) $other->id()], $nids);
  }

  /**
   * An active user with the reviewer role ReviewAssignment::reviewers() reads.
   */
  private function makeReviewer(string $name): UserInterface {
    if (!Role::load('appverse_pm')) {
      Role::create(['id' => 'appverse_pm', 'label' => 'Appverse PM'])->save();
    }
    $user = $this->createUser([], $name);
    $user->addRole('appverse_pm');
    $user->save();
    return $user;
  }

  private function assignTo(NodeInterface $repo, ?UserInterface $user): void {
    $repo->set('field_repo_assigned_reviewer', $user?->id());
    $repo->save();
  }

  public function testAssignedOptionsListReviewers(): void {
    $zed = $this->makeReviewer('zed');
    $amy = $this->makeReviewer('amy');

    $view = $this->getPageAdminView();
    $view->initHandlers();
    $options = $this->inOperator($view, 'ood_assigned_reviewer')->getValueOptions();

    $this->assertSame(['me', 'none', (int) $amy->id(), (int) $zed->id()], array_keys($options));
    $this->assertSame(['amy', 'zed'], array_map('strval', array_slice(array_values($options), 2)));
  }

  public function testAssignedNamedReviewerReturnsTheirRepos(): void {
    $one = $this->makeReviewer('one');
    $two = $this->makeReviewer('two');
    $repoOne = $this->makeRepo('Repo one');
    $this->assignTo($repoOne, $one);
    $repoTwo = $this->makeRepo('Repo two');
    $this->assignTo($repoTwo, $two);
    $this->makeRepo('Unassigned repo');

    $this->assertSame([(int) $repoOne->id()], $this->runPageAdmin(['assigned' => (string) $one->id()]));
  }

  public function testAssignedMeAndNoneUnchanged(): void {
    $one = $this->makeReviewer('one');
    $repoOne = $this->makeRepo('Repo one');
    $this->assignTo($repoOne, $one);
    $unassigned = $this->makeRepo('Unassigned repo');
    $this->setCurrentUser($one);

    $this->assertSame([(int) $repoOne->id()], $this->runPageAdmin(['assigned' => 'me']));
    $this->assertSame([(int) $unassigned->id()], $this->runPageAdmin(['assigned' => 'none']));
  }

  public function testAssignedToNonReviewerListedUnderAnyNotUnassigned(): void {
    $former = $this->createUser([], 'former_reviewer');
    $repo = $this->makeRepo('Assigned to a former reviewer');
    $this->assignTo($repo, $former);

    $this->assertContains((int) $repo->id(), $this->runPageAdmin([]));
    $this->assertNotContains((int) $repo->id(), $this->runPageAdmin(['assigned' => 'none']));
  }

  public function testAssignedOptionsCarryUserListTag(): void {
    $view = $this->getPageAdminView();
    $view->initHandlers();
    $this->assertContains('user_list', $view->filter['ood_assigned_reviewer']->getCacheTags());
  }

  /**
   * A repo whose automated check has the given run status and recommendation.
   */
  private function makeReported(string $title, ?string $status, ?string $recommendation = NULL): NodeInterface {
    return $this->makeRepo($title, 'ready_for_review', array_filter([
      'field_review_status' => $status,
      'field_review_recommendation' => $recommendation,
    ]));
  }

  public function testAiReportOptions(): void {
    $view = $this->getPageAdminView();
    $view->initHandlers();
    $this->assertArrayHasKey('ood_ai_report', $view->filter);
    $options = array_map('strval', $this->inOperator($view, 'ood_ai_report')->getValueOptions());
    $this->assertSame([
      'not_started' => 'Not started',
      'queued' => 'Queued',
      'running' => 'Running',
      'failed' => 'Failed',
      'accept' => 'Suggests Accept',
      'accept_with_suggestions' => 'Suggests Accept with suggestions',
      'request_changes' => 'Suggests Request changes',
      'reject' => 'Suggests Reject',
    ], $options);
  }

  public function testAiReportEachOptionReturnsItsRepos(): void {
    $repos = [
      'not_started' => $this->makeReported('Never run', NULL),
      'queued' => $this->makeReported('Queued', 'pending'),
      'running' => $this->makeReported('Running', 'in_progress'),
      'failed' => $this->makeReported('Failed', 'error'),
      'accept' => $this->makeReported('Accept', 'complete', 'accepted'),
      'accept_with_suggestions' => $this->makeReported('Accept with suggestions', 'complete', 'accepted_with_suggestions'),
      'request_changes' => $this->makeReported('Request changes', 'complete', 'changes_requested'),
      'reject' => $this->makeReported('Reject', 'complete', 'rejected'),
    ];
    foreach ($repos as $option => $repo) {
      $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['ai_report' => [$option]]), "Option $option");
    }
  }

  public function testAiReportRerunIsQueued(): void {
    // A rerun sets the status to pending and clears the recommendation.
    $repo = $this->makeReported('Rerun', 'pending');
    $this->assertSame([(int) $repo->id()], $this->runPageAdmin(['ai_report' => ['queued']]));
    $this->assertSame([], $this->runPageAdmin(['ai_report' => ['not_started']]));
  }

  public function testAiReportOptionsAreOred(): void {
    $changes = $this->makeReported('Request changes', 'complete', 'changes_requested');
    $failed = $this->makeReported('Failed', 'error');
    $this->makeReported('Running', 'in_progress');
    $nids = $this->runPageAdmin(['ai_report' => ['request_changes', 'failed']]);
    sort($nids);
    $this->assertSame([(int) $changes->id(), (int) $failed->id()], $nids);
  }

  public function testAiReportCompleteWithoutRecommendationMatchesNoSuggestion(): void {
    $this->makeReported('Unrecognized recommendation', 'complete');
    foreach (['accept', 'accept_with_suggestions', 'request_changes', 'reject', 'not_started'] as $option) {
      $this->assertSame([], $this->runPageAdmin(['ai_report' => [$option]]), "Option $option");
    }
  }

  /**
   * Runs page_admin with the given moderation_state value, sorted nids.
   *
   * @param string|string[] $state
   *   One state key, "All", or a list of keys.
   *
   * @return int[]
   *   The repo nids, ascending.
   */
  private function runModeration(string|array $state): array {
    $nids = $this->runPageAdmin(['moderation_state' => $state]);
    sort($nids);
    return $nids;
  }

  /**
   * A repo awaiting review needs attention before any report exists.
   */
  public function testNeedsAttentionIncludesReadyForReviewWithNoReview(): void {
    $ready = $this->makeRepo('Ready', 'ready_for_review');
    $this->makeRepo('Published', 'published');
    $this->assertSame([(int) $ready->id()], $this->runModeration(['needs_attention']));
  }

  /**
   * A live repo whose newest report is undecided needs attention.
   */
  public function testNeedsAttentionIncludesPublishedWithUndecidedNewestReview(): void {
    $repo = $this->makeRepo('Live with a report', 'published');
    $this->makeReview($repo);
    $this->assertSame([(int) $repo->id()], $this->runModeration(['needs_attention']));
  }

  /**
   * A live repo with a resubmitted member app needs attention, listed once.
   */
  public function testNeedsAttentionIncludesPublishedWithMemberAppReadyForReview(): void {
    $repo = $this->makeRepo('Live resubmitted', 'published');
    $this->makeApp($repo, [], ['moderation_state' => 'ready_for_review']);
    $this->makeApp($repo, [], ['moderation_state' => 'ready_for_review']);
    $quiet = $this->makeRepo('Live quiet', 'published');
    $this->makeApp($quiet, [], ['moderation_state' => 'published']);
    // Listed once although two of its apps match.
    $this->assertSame([(int) $repo->id()], $this->runModeration(['needs_attention']));
  }

  /**
   * Only the newest review counts, by created then nid.
   */
  public function testNeedsAttentionExcludesPublishedWhoseNewestReviewIsDecidedEvenIfOlderIsNot(): void {
    $repo = $this->makeRepo('Decided last round', 'published');
    $this->makeReview($repo, ['created' => 1700000000]);
    $this->makeReview($repo, ['created' => 1700000100, 'field_arv_decision_sent_at' => 1700000200]);
    $this->assertSame([], $this->runModeration(['needs_attention']));

    // Same created time: the higher nid is the newer, as latestReviewFor()
    // orders them.
    $tied = $this->makeRepo('Tied reviews', 'published');
    $this->makeReview($tied, ['created' => 1700000000]);
    $this->makeReview($tied, ['created' => 1700000000, 'field_arv_decision_sent_at' => 1700000200]);
    $this->assertSame([], $this->runModeration(['needs_attention']));
  }

  /**
   * A published review from before D8-2788 counts as decided.
   */
  public function testNeedsAttentionExcludesLegacyPublishedReviewWithoutTimestamp(): void {
    $repo = $this->makeRepo('Legacy decided', 'published');
    $this->makeReview($repo, ['status' => 1]);
    $this->assertSame([], $this->runModeration(['needs_attention']));
  }

  /**
   * A sent-back repo whose decision went out no longer needs attention.
   */
  public function testNeedsAttentionExcludesNeedsAdjustmentWithDecisionSent(): void {
    $sent = $this->makeRepo('Sent back', 'needs_adjustment');
    $this->makeReview($sent, ['field_arv_decision_sent_at' => 1700000200]);
    $pending = $this->makeRepo('Sent back, report undecided', 'needs_adjustment');
    $this->makeReview($pending);
    $this->assertSame([(int) $pending->id()], $this->runModeration(['needs_attention']));
  }

  /**
   * A withdrawn newest review is decided.
   */
  public function testNeedsAttentionExcludesWithdrawnNewestReview(): void {
    $repo = $this->makeRepo('Withdrawn', 'published');
    $this->makeReview($repo, ['field_arv_withdrawn_at' => 1700000200]);
    $this->assertSame([], $this->runModeration(['needs_attention']));
  }

  /**
   * Draft and archived repos are left out of the review branch.
   */
  public function testNeedsAttentionExcludesDraftWithUndecidedAdminRun(): void {
    $draft = $this->makeRepo('Draft', 'draft');
    $this->makeReview($draft);
    $archived = $this->makeRepo('Archived', 'archived');
    $this->makeReview($archived);
    $this->assertSame([], $this->runModeration(['needs_attention']));
  }

  /**
   * Runs page_admin without its bundle filter, sorted nids.
   *
   * Page_admin only lists appverse_repo nodes, which would hide a leak from
   * the moderation filter itself; without that filter, whatever the
   * moderation filter lets through comes back.
   *
   * @param string[] $state
   *   The moderation_state value.
   *
   * @return int[]
   *   The nids, ascending.
   */
  private function runModerationWithoutBundleFilter(array $state): array {
    $view = $this->getPageAdminView();
    $view->removeHandler('page_admin', 'filter', 'type');
    /** @var array<string, mixed> $input */
    $input = ['moderation_state' => $state];
    $view->setExposedInput($input);
    $view->execute();
    $this->assertArrayNotHasKey('type', $view->filter, 'The bundle filter is gone.');
    $nids = $this->resultNids($view);
    sort($nids);
    return $nids;
  }

  /**
   * The Needs attention branch never returns an app or other node.
   *
   * Run without page_admin's bundle filter, so only the moderation filter
   * stands between a ready_for_review app and the result.
   */
  public function testNeedsAttentionNeverReturnsNonRepoNodes(): void {
    $repo = $this->makeRepo('Repo', 'draft');
    $app = $this->makeApp($repo, [], ['moderation_state' => 'ready_for_review']);
    $ready = $this->makeRepo('Ready', 'ready_for_review');

    // The draft repo is in because of its ready app, not the app itself.
    $alone = $this->runModerationWithoutBundleFilter(['needs_attention']);
    $this->assertNotContains((int) $app->id(), $alone);
    $this->assertSame([(int) $repo->id(), (int) $ready->id()], $alone);

    // ORed with a state the app is not in, the app still stays out.
    $withDraft = $this->runModerationWithoutBundleFilter(['needs_attention', 'not_submitted']);
    $this->assertNotContains((int) $app->id(), $withDraft);
    $this->assertSame([(int) $repo->id(), (int) $ready->id()], $withDraft);

    // Nor does a Review value. The draft repo itself was never sent.
    $inReview = $this->runModerationWithoutBundleFilter(['in_review']);
    $this->assertSame([(int) $ready->id()], $inReview);

    // With the bundle filter in place, as on the page, no app either way.
    $this->assertSame(
      [(int) $repo->id(), (int) $ready->id()],
      $this->runModeration(['needs_attention', 'in_review']),
    );
  }

  /**
   * Needs attention plus a state returns both sets.
   */
  public function testNeedsAttentionPlusAValueIsTheUnion(): void {
    $ready = $this->makeRepo('Ready', 'ready_for_review');
    $draft = $this->makeRepo('Draft', 'draft');
    $live = $this->makeRepo('Live with a report', 'published');
    $this->makeReview($live);
    $this->makeRepo('Live quiet', 'published');
    $this->makeRepo('Archived', 'archived');

    $this->assertSame([(int) $ready->id(), (int) $live->id()], $this->runModeration(['needs_attention']));
    $this->assertSame([(int) $draft->id()], $this->runModeration(['not_submitted']));
    $this->assertSame(
      [(int) $ready->id(), (int) $draft->id(), (int) $live->id()],
      $this->runModeration(['needs_attention', 'not_submitted']),
    );
  }

  /**
   * The hub emails' "All" link still means every state.
   */
  public function testAllReturnsEveryState(): void {
    $expected = [];
    foreach (['draft', 'ready_for_review', 'needs_adjustment', 'published', 'archived', 'declined'] as $state) {
      $expected[] = (int) $this->makeRepo(ucfirst($state), $state)->id();
    }
    $this->assertSame($expected, $this->runModeration('All'));
  }

  /**
   * Picking a Review value lists exactly that value.
   */
  public function testAValueDoesNotAddNeedsAttention(): void {
    $this->makeRepo('Ready', 'ready_for_review');
    $sent = $this->makeRepo('Sent back, decision sent', 'needs_adjustment');
    $this->makeReview($sent, ['field_arv_decision_sent_at' => 1700000200]);
    $this->assertSame([(int) $sent->id()], $this->runModeration(['changes_requested']));
  }

  /**
   * Both see a live repo's review on its forward revision (D8-2882).
   *
   * ready_for_review is not a default-revision state, so the repo stays
   * published by default; both filters must still list it, and agree.
   */
  public function testNeedsAttentionAgreesWithInReviewOnPendingReview(): void {
    $repo = $this->makeRepo('Live with a pending review', 'published');
    $repo->set('moderation_state', 'ready_for_review');
    $repo->save();
    // The forward revision is not the default one.
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache();
    $default = $storage->load($repo->id());
    $this->assertInstanceOf(NodeInterface::class, $default);
    $this->assertSame('published', $default->get('moderation_state')->value);

    $this->assertSame([(int) $repo->id()], $this->runModeration(['in_review']));
    $this->assertSame([(int) $repo->id()], $this->runModeration(['needs_attention']));
  }

  /**
   * A page load with no moderation_state key gets Needs attention.
   */
  public function testDefaultIsNeedsAttentionOnRealGet(): void {
    $ready = $this->makeRepo('Ready', 'ready_for_review');
    $live = $this->makeRepo('Live with a report', 'published');
    $this->makeReview($live);
    $this->makeRepo('Sent back', 'needs_adjustment');
    $this->makeRepo('Draft', 'draft');
    $this->makeRepo('Live quiet', 'published');

    // A real page load: no moderation_state key in the query at all.
    $request = Request::create('/appverse/manage-repos');
    $request->setSession(\Drupal::request()->getSession());
    \Drupal::requestStack()->push($request);
    try {
      $view = $this->getPageAdminView();
      $view->execute();
      $nids = $this->resultNids($view);
    }
    finally {
      \Drupal::requestStack()->pop();
    }
    sort($nids);
    $this->assertSame([(int) $ready->id(), (int) $live->id()], $nids);
  }

  /**
   * Builds the display's exposed form and returns its render array.
   *
   * @return array<string, mixed>
   */
  private function exposedForm(string $display = 'page_admin'): array {
    $view = Views::getView('my_appverse');
    $view->setDisplay($display);
    $view->build();
    return $view->exposed_widgets;
  }

  public function testPageAdminExposedFormIsBefWithChoices(): void {
    $admin = $this->getPageAdminView();
    $exposedForm = $admin->display_handler->getPlugin('exposed_form');
    $this->assertSame('bef', $exposedForm->getPluginId());
    $this->assertInstanceOf(BetterExposedFilters::class, $exposedForm);
    $bef = $exposedForm->options['bef']['filter'];
    foreach (['moderation_state', 'ood_catalog_state', 'ood_ai_report', 'ood_assigned_reviewer', 'field_repo_organization_target_id', 'ood_repo_software_used', 'field_repo_validation_st_value'] as $filter) {
      $this->assertSame('choices', $bef[$filter]['plugin_id'] ?? NULL, "$filter uses Choices");
    }

    $user = Views::getView('my_appverse');
    $user->setDisplay('page_user');
    $this->assertSame('basic', $user->display_handler->getPlugin('exposed_form')->getPluginId(), 'page_user keeps its own exposed form.');
  }

  /**
   * The Review box offers Needs attention, then the six values.
   */
  public function testReviewOptions(): void {
    $form = $this->exposedForm()['moderation_group'];
    // The Choices widget keeps a plain select; its js-choices class and
    // library are what make it render as one.
    $this->assertSame('select', $form['moderation_state']['#type']);
    $this->assertContains('js-choices', $form['moderation_state']['#attributes']['class'] ?? []);
    $this->assertContains('choices_ui/choices', $form['moderation_state']['#attached']['library'] ?? []);
    $this->assertSame([
      'needs_attention' => 'Needs attention',
      'not_submitted' => 'Not submitted',
      'in_review' => 'In review',
      'changes_requested' => 'Changes requested',
      'accepted' => 'Accepted',
      'declined' => 'Declined',
      'not_reviewed' => 'Not reviewed',
    ], array_map('strval', $form['moderation_state']['#options']));
  }

  /**
   * One repo for each Review value, and one whose two apps differ.
   *
   * @return array<string, \Drupal\node\NodeInterface>
   *   The repos, by the value their card shows, and "mixed".
   */
  private function makeRepoPerValue(): array {
    $repos = [
      'not_submitted' => $this->makeRepo('Draft', 'draft'),
      'in_review' => $this->makeRepo('Sent', 'ready_for_review'),
      'changes_requested' => $this->makeRepo('Sent back', 'needs_adjustment'),
      'accepted' => $this->makeRepo('Accepted', 'published'),
      'declined' => $this->makeRepo('Declined', 'declined'),
      'not_reviewed' => $this->makeRepo('Listed long ago', 'published'),
      'mixed' => $this->makeRepo('Mixed', 'published'),
    ];
    $this->makeReview($repos['accepted'], ['status' => 1]);
    $this->makeApp($repos['mixed'], [], ['moderation_state' => 'published']);
    $this->makeApp($repos['mixed'], [], ['moderation_state' => 'needs_adjustment']);
    return $repos;
  }

  /**
   * Each value lists the repos that show it, on the card or an app row.
   */
  public function testEachReviewValueListsTheReposWhoseCardShowsIt(): void {
    $repos = $this->makeRepoPerValue();
    $expected = [
      'not_submitted' => ['not_submitted'],
      'in_review' => ['in_review'],
      'changes_requested' => ['changes_requested', 'mixed'],
      'accepted' => ['accepted'],
      'declined' => ['declined'],
      'not_reviewed' => ['not_reviewed', 'mixed'],
    ];
    foreach ($expected as $value => $names) {
      $nids = array_map(static fn (string $name): int => (int) $repos[$name]->id(), $names);
      $this->assertSame($nids, $this->runModeration([$value]), $value);
      foreach ($names as $name) {
        $states = $this->container->get('ood_software.repo_states')->forRepo($repos[$name]);
        $shown = [$states['review'], ...array_column($states['apps'], 'review')];
        $this->assertContains($value, $shown, "$name shows $value");
      }
    }
  }

  /**
   * A value no repo has lists nothing, rather than everything.
   */
  public function testReviewValueWithNoReposListsNothing(): void {
    $this->makeRepo('Draft', 'draft');
    $this->assertSame([], $this->runModeration(['declined']));
  }

  /**
   * The default list never works out every repo's Review value.
   */
  public function testDefaultListDoesNotWorkOutEveryRepo(): void {
    $this->makeRepo('Ready', 'ready_for_review');
    $this->assertCount(1, $this->resultNids($this->visitPageAdmin($this->createUser())));
    $this->assertFalse(\Drupal::cache()->get(RepoStates::CACHE_ID));
    // Control: picking a value does.
    $this->runModeration(['in_review']);
    $this->assertNotFalse(\Drupal::cache()->get(RepoStates::CACHE_ID));
  }

  /**
   * In catalog splits the repos three ways.
   */
  public function testCatalogValues(): void {
    $live = $this->makeRepo('Live', 'published');
    $new = $this->makeRepo('New', 'draft');
    $declined = $this->makeRepo('Declined', 'declined');
    $archived = $this->makeRepo('Archived', 'archived');
    $expected = [
      'live' => [$live],
      'not_live' => [$new, $declined],
      'archived' => [$archived],
      'All' => [$live, $new, $declined, $archived],
    ];
    foreach ($expected as $value => $repos) {
      $nids = $this->runPageAdmin(['moderation_state' => 'All', 'catalog' => $value]);
      sort($nids);
      $this->assertSame(array_map(static fn (NodeInterface $repo): int => (int) $repo->id(), $repos), $nids, $value);
      if ($value !== 'All') {
        foreach ($repos as $repo) {
          $this->assertSame($value, $this->container->get('ood_software.repo_states')->forRepo($repo)['catalog']);
        }
      }
    }
  }

  /**
   * A monorepo with one app out of the catalog is listed as both.
   */
  public function testCatalogListsAMixedMonorepoUnderBoth(): void {
    $repo = $this->makeRepo('Mixed', 'published');
    foreach (['published', 'needs_adjustment'] as $i => $state) {
      $app = Node::create([
        'type' => 'appverse_app',
        'title' => "App $i",
        'field_appverse_repo' => $repo->id(),
        'moderation_state' => $state,
      ]);
      $app->setSyncing(TRUE);
      $app->save();
    }
    foreach (['live' => [(int) $repo->id()], 'not_live' => [(int) $repo->id()], 'archived' => []] as $value => $nids) {
      $this->assertSame($nids, $this->runPageAdmin(['moderation_state' => 'All', 'catalog' => $value]), $value);
    }
  }

  /**
   * A live repo whose update was sent back is told from a new one sent back.
   */
  public function testCatalogAndReviewCombine(): void {
    $live = $this->makeRepo('Live, update sent back', 'published');
    foreach (['ready_for_review', 'needs_adjustment'] as $state) {
      $live->set('moderation_state', $state);
      $live->setNewRevision(TRUE);
      $live->save();
    }
    $new = $this->makeRepo('New, sent back', 'needs_adjustment');
    $pick = ['moderation_state' => ['changes_requested']];
    $this->assertSame([(int) $live->id()], $this->runPageAdmin($pick + ['catalog' => 'live']));
    $this->assertSame([(int) $new->id()], $this->runPageAdmin($pick + ['catalog' => 'not_live']));
  }

  /**
   * My Appverse lists everything the user has, whatever the address says.
   */
  public function testMyAppverseHasNeitherFilter(): void {
    $view = Views::getView('my_appverse');
    $view->setDisplay('page_user');
    $view->initHandlers();
    $this->assertArrayNotHasKey('moderation_state', $view->filter);
    $this->assertArrayNotHasKey('ood_catalog_state', $view->filter);
  }

  /**
   * In catalog starts at "- Any -".
   */
  public function testCatalogFilterStartsAtAny(): void {
    $widget = $this->exposedForm()['catalog'];
    $this->assertSame('In catalog', (string) ($widget['#title'] ?? $this->getPageAdminView()->display_handler->getOption('filters')['ood_catalog_state']['expose']['label']));
    $this->assertSame('All', $widget['#default_value']);
    $this->assertSame(
      ['All' => '- Any -', 'live' => 'Live', 'not_live' => 'Not live', 'archived' => 'Archived'],
      array_map('strval', $widget['#options']),
    );
  }

  /**
   * The All link is in the rendered form, and keeps the other filters' values.
   *
   * Asserted on rendered HTML: an element description set on the form array
   * is not printed by every theme's exposed-form template. Its href is the
   * no-JavaScript fallback; with JavaScript the same link selects every chip.
   */
  public function testAllLinkRendersAndKeepsFilters(): void {
    $view = Views::getView('my_appverse');
    $view->setDisplay('page_admin');
    $view->setExposedInput(['title' => 'tillicum', 'assigned' => 'none']);
    $view->build();
    $html = (string) \Drupal::service('renderer')->renderInIsolation($view->exposed_widgets);

    $pattern = '#<a [^>]*class="[^"]*appverse-hub-select-all[^"]*"[^>]*>#';
    $this->assertMatchesRegularExpression($pattern, $html);
    preg_match($pattern, $html, $m);
    $this->assertStringContainsString('data-select-all="moderation_state"', $m[0]);
    preg_match('#href="([^"]*)"#', $m[0], $h);
    parse_str((string) parse_url(html_entity_decode($h[1]), PHP_URL_QUERY), $query);
    $this->assertSame('All', $query['moderation_state'] ?? NULL);
    $this->assertSame('tillicum', $query['title'] ?? NULL);
    $this->assertSame('none', $query['assigned'] ?? NULL);
  }

  /**
   * The "All" chip replaces the old "Show all states" link.
   */
  public function testAllLinkReplacesShowAllStates(): void {
    $group = $this->exposedForm()['moderation_group'];
    $all = $group['moderation_state_links']['all'];
    $this->assertArrayHasKey('clear', $group['moderation_state_links']);
    $this->assertContains('appverse-hub-select-all', $all['#attributes']['class']);
    $this->assertSame('moderation_state', $all['#attributes']['data-select-all']);
    $this->assertSame('All', (string) $all['#title']);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($group);
    $this->assertStringNotContainsString('Show all states', $html);
  }

  /**
   * The other multi-select filters get All and Clear links.
   */
  public function testOtherFiltersHaveAllAndClearLinks(): void {
    $view = Views::getView('my_appverse');
    $view->setDisplay('page_admin');
    $view->build();
    $html = (string) \Drupal::service('renderer')->renderInIsolation($view->exposed_widgets);
    // The form keys are the exposed identifiers. Assigned reviewer and
    // Software used are single selects here, so they get no links.
    foreach (['ai_report'] as $name) {
      $this->assertStringContainsString('data-select-all="' . $name . '"', $html, "$name has All");
      $this->assertStringContainsString('data-select-clear="' . $name . '"', $html, "$name has Clear");
    }
    $this->assertStringNotContainsString('data-select-all="assigned"', $html);
    $this->assertStringContainsString('title="Selecting every report status', $html);
    // An emptied moderation box now applies as All (D8-2930), so it has Clear.
    $this->assertStringContainsString('data-select-clear="moderation_state"', $html);
    // Clear is script-only, so it is hidden beside the All link's href.
    $this->assertMatchesRegularExpression('#<span class="appverse-hub-select-clear-part" hidden>.*?data-select-clear="moderation_state"#s', $html);
  }

  /**
   * An emptied moderation box, submitted, returns every state (D8-2930).
   */
  public function testClearedModerationWithMarkerReturnsEveryState(): void {
    $expected = [];
    foreach (['draft', 'published', 'archived', 'needs_adjustment', 'ready_for_review'] as $state) {
      $expected[] = (int) $this->makeRepo(ucfirst($state), $state)->id();
    }
    sort($expected);
    foreach ([['ms' => '1'], ['ms' => '1', 'moderation_state' => []]] as $input) {
      $nids = $this->runPageAdmin($input);
      sort($nids);
      $this->assertSame($expected, $nids);
    }
  }

  /**
   * Without the marker there is no submitted form, so the default applies.
   */
  public function testNoMarkerKeepsNeedsAttentionDefault(): void {
    $ready = $this->makeRepo('Ready', 'ready_for_review');
    $this->makeRepo('Draft', 'draft');
    $this->assertSame([(int) $ready->id()], $this->runPageAdmin());
    // Another filter's input alone is not a cleared box either.
    $this->assertSame([(int) $ready->id()], $this->runPageAdmin(['title' => 'a']));
  }

  /**
   * A marker with a chosen state keeps that state.
   */
  public function testMarkerWithStateKeepsState(): void {
    $this->makeRepo('Ready', 'ready_for_review');
    $draft = $this->makeRepo('Draft', 'draft');
    $input = ['ms' => '1', 'moderation_state' => ['not_submitted']];
    $this->assertSame([(int) $draft->id()], $this->runPageAdmin($input));
  }

  /**
   * "All", and an emptied box, show the six values and not Needs attention.
   *
   * @param array<string, mixed> $input
   *   The address's query.
   *
   * @dataProvider everyValueInputs
   */
  public function testAllSelectsTheSixReviewStates(array $input): void {
    $view = Views::getView('my_appverse');
    $view->setDisplay('page_admin');
    $view->setExposedInput($input);
    $view->build();
    $element = $view->exposed_widgets['moderation_group']['moderation_state'];
    $this->assertSame(AppverseStates::REVIEW_VALUES, array_values((array) $element['#default_value']));

    // The rendered options are what the reviewer sees: the "All" in the
    // request must not beat the default and leave the box empty (D8-2930).
    $html = (string) \Drupal::service('renderer')->renderInIsolation($view->exposed_widgets);
    $this->assertSame(1, preg_match('#<select[^>]*name="moderation_state\[\]".*?</select>#s', $html, $select));
    preg_match_all('#<option value="([^"]*)"[^>]* selected="selected"#', $select[0], $m);
    $this->assertSame(AppverseStates::REVIEW_VALUES, $m[1]);
    $this->assertMatchesRegularExpression('#<input[^>]*name="ms"[^>]*value="1"|<input[^>]*value="1"[^>]*name="ms"#', $html);
  }

  /**
   * The inputs that mean every state.
   *
   * @return array<string, array{array<string, string>}>
   *   The cases.
   */
  public static function everyValueInputs(): array {
    return ['All' => [['moderation_state' => 'All']], 'an emptied box' => [['ms' => '1']]];
  }

  /**
   * The single selects have no blank option beside All (D8-2930).
   */
  public function testSingleSelectsHaveNoBlankOption(): void {
    $view = Views::getView('my_appverse');
    $view->setDisplay('page_admin');
    $view->build();
    // Organization and Validation status need field config this test does not
    // import, so their widgets are absent here; they take the same code path
    // as the two that are present.
    $names = array_values(array_filter(
      ['catalog', 'assigned', 'organization', 'software', 'validation_status'],
      static fn (string $name) => isset($view->exposed_widgets[$name]),
    ));
    $this->assertContains('catalog', $names);
    $this->assertContains('assigned', $names);
    $this->assertContains('software', $names);
    foreach ($names as $name) {
      $widget = $view->exposed_widgets[$name];
      $this->assertContains('js-choices', $widget['#attributes']['class'] ?? [], $name);
      // All is the option shown when nothing is picked, labeled "- Any -";
      // a placeholder would add a blank row to the Choices dropdown.
      $this->assertSame('- Any -', (string) ($widget['#options']['All'] ?? ''), $name);
      $this->assertArrayNotHasKey('#placeholder', $widget, $name);
      $this->assertArrayNotHasKey('data-placeholder', $widget['#attributes'] ?? [], $name);
    }
    $html = (string) \Drupal::service('renderer')->renderInIsolation($view->exposed_widgets);
    foreach ($names as $name) {
      $this->assertSame(1, preg_match('#<select[^>]*name="' . $name . '"[^>]*>.*?</select>#s', $html, $m), $name);
      $this->assertStringNotContainsString('<option value="">', $m[0], "$name has no blank option");
      $this->assertMatchesRegularExpression('#<option value="All"[^>]*>- Any -</option>#', $m[0], "$name keeps All, labeled - Any -");
    }
  }

  /**
   * Within a state, repos are ordered by title, then nid.
   */
  public function testWithinStateOrderedByTitleThenNid(): void {
    $b = $this->makeRepo('b');
    $a1 = $this->makeRepo('a');
    $a2 = $this->makeRepo('a');
    $this->assertSame([(int) $a1->id(), (int) $a2->id(), (int) $b->id()], $this->runPageAdmin(['moderation_state' => ['in_review']]));
  }

  /**
   * The items-per-page control offers 10, 20, 50, 100 and defaults to 20.
   */
  public function testItemsPerPageOptions(): void {
    $element = $this->exposedForm()['items_per_page'];
    $options = array_map('strval', array_keys($element['#options']));
    $this->assertSame(['10', '20', '50', '100'], $options);
    $this->assertSame('20', (string) $element['#default_value']);
  }

  /**
   * Choosing fifty per page returns up to fifty rows.
   */
  public function testItemsPerPageFiftyReturnsUpToFifty(): void {
    for ($i = 0; $i < 55; $i++) {
      $this->makeRepo(sprintf('Repo %02d', $i));
    }
    $view = $this->getPageAdminView();
    $query = ['moderation_state' => 'All', 'items_per_page' => 50];
    $view->setRequest(Request::create('/appverse/manage-repos', 'GET', $query));
    $view->setExposedInput(['moderation_state' => 'All', 'items_per_page' => 50]);
    $view->execute();
    $this->assertCount(50, $view->result);

    $view = $this->getPageAdminView();
    $view->setExposedInput(['moderation_state' => 'All']);
    $view->execute();
    $this->assertCount(20, $view->result, 'Twenty by default.');
  }

  /**
   * Repos that tie on the sort columns still page in one stable order.
   *
   * Many imported repos share a created time; without a final tiebreaker the
   * database may order ties differently for each page's query, repeating
   * some repos across pages and never showing others.
   */
  public function testPagingIsStableWhenSortColumnsTie(): void {
    $view = $this->getPageAdminView();
    $sorts = array_keys($view->display_handler->getOption('sorts'));
    $this->assertSame('nid', end($sorts), 'The last sort must be the node id.');

    $created = 1752600000;
    $expected = [];
    for ($i = 0; $i < 25; $i++) {
      $expected[] = (int) $this->makeRepo("Tied $i", 'published', ['created' => $created])->id();
    }
    $seen = [];
    foreach ([0, 1] as $page) {
      $view = $this->getPageAdminView();
      $view->setExposedInput(['moderation_state' => 'All']);
      $view->setCurrentPage($page);
      $view->execute();
      $seen = array_merge($seen, $this->resultNids($view));
    }
    sort($seen);
    $this->assertSame($expected, $seen, 'Two pages must list every repo exactly once.');
  }

  /**
   * The exported view carries the cache metadata its handlers declare.
   *
   * Views uses the stored copy when there is one, and a config import does
   * not recompute it, so a stale copy would leave the reviewer and software
   * option lists cached past a change.
   */
  public function testExportedCacheMetadataIsCurrent(): void {
    $source = new FileStorage(DRUPAL_ROOT . '/sites/default/config/default');
    $stored = $source->read('views.view.my_appverse')['display']['page_admin']['cache_metadata'];
    $this->assertContains('user_list', $stored['tags']);
    $this->assertContains('node_list', $stored['tags']);
    $this->assertContains('user', $stored['contexts']);
  }

  /**
   * Runs page_admin as the user, at an address with the given query.
   *
   * @param \Drupal\user\UserInterface $user
   *   The viewer.
   * @param array<string, mixed> $query
   *   The address's query parameters.
   */
  private function visitPageAdmin(UserInterface $user, array $query = []): ViewExecutable {
    $this->container->get('current_user')->setAccount($user);
    $request = Request::create('/appverse/manage-repos', 'GET', $query);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $view = $this->getPageAdminView();
    $view->setRequest($request);
    $view->execute();
    return $view;
  }

  /**
   * A first visit lists the viewer's own repos when any need attention.
   */
  public function testFirstVisitDefaultsToAssignedToMe(): void {
    $mine = $this->createUser();
    $other = $this->createUser();
    $none = $this->createUser();
    $settled = $this->createUser();
    $repoMine = (int) $this->makeRepo('Mine', 'ready_for_review', ['field_repo_assigned_reviewer' => $mine->id()])->id();
    $repoOther = (int) $this->makeRepo('Other', 'ready_for_review', ['field_repo_assigned_reviewer' => $other->id()])->id();
    $repoFree = (int) $this->makeRepo('Free')->id();
    // Assigned, but nothing to do on it.
    $this->makeRepo('Settled', 'published', ['field_repo_assigned_reviewer' => $settled->id()]);
    $everyone = [$repoMine, $repoOther, $repoFree];

    // Each viewer in turn gets their own list.
    $this->assertSame([$repoMine], $this->resultNids($this->visitPageAdmin($mine)));
    $this->assertSame([$repoOther], $this->resultNids($this->visitPageAdmin($other)));
    $this->assertEqualsCanonicalizing($everyone, $this->resultNids($this->visitPageAdmin($none)));
    $this->assertEqualsCanonicalizing($everyone, $this->resultNids($this->visitPageAdmin($settled)));
    // The pager's own parameter is not a filter.
    $this->assertSame([$repoMine], $this->resultNids($this->visitPageAdmin($mine, ['items_per_page' => '10'])));
  }

  /**
   * Filters in the address, and a submitted form, are left as they are.
   */
  public function testChosenFiltersBeatTheAssignedDefault(): void {
    $mine = $this->createUser();
    $repoMine = (int) $this->makeRepo('Mine', 'ready_for_review', ['field_repo_assigned_reviewer' => $mine->id()])->id();
    $repoFree = (int) $this->makeRepo('Free')->id();
    $both = [$repoMine, $repoFree];

    foreach ([
      'Show all' => ['assigned' => 'All'],
      'a submitted form' => ['ms' => '1', 'title' => '', 'assigned' => 'All', 'moderation_state' => ['needs_attention' => 'needs_attention']],
      'an emailed link' => ['moderation_state' => 'All'],
      'In catalog alone' => ['moderation_state' => 'All', 'catalog' => 'not_live'],
      'a page of the full list' => ['page' => '0'],
    ] as $case => $query) {
      $this->assertEqualsCanonicalizing($both, $this->resultNids($this->visitPageAdmin($mine, $query)), $case);
    }
    $this->assertSame([$repoFree], $this->resultNids($this->visitPageAdmin($mine, ['title' => 'Free'])));
    $this->assertSame([$repoFree], $this->resultNids($this->visitPageAdmin($mine, ['assigned' => 'none'])));
  }

  /**
   * The page says when the default applied, and links to everyone's repos.
   */
  public function testAssignedDefaultIsAnnounced(): void {
    $mine = $this->createUser();
    $this->makeRepo('Mine', 'ready_for_review', ['field_repo_assigned_reviewer' => $mine->id()]);

    $notice = static function (ViewExecutable $view): string {
      $variables = ['view' => $view];
      ood_software_preprocess_views_view($variables);
      return (string) \Drupal::service('renderer')->renderInIsolation($variables['attachment_before']);
    };
    $view = $this->visitPageAdmin($mine);
    $html = $notice($view);
    $this->assertStringContainsString('assigned to you', $html);
    $this->assertStringContainsString('/appverse/manage-repos?assigned=All', $html);
    // The filter box shows what is applied, under its usual id.
    $this->assertSame('me', $view->getExposedInput()['assigned']);
    $this->assertSame('edit-assigned', $view->exposed_widgets['assigned']['#id']);

    $variables = ['view' => $this->visitPageAdmin($mine, ['assigned' => 'me'])];
    ood_software_preprocess_views_view($variables);
    $this->assertArrayNotHasKey('ood_software_assigned_default', $variables['attachment_before'], 'Choosing the filter needs no explanation.');
  }

  /**
   * In catalog on its own is a chosen filter, so the assigned default is off.
   */
  public function testCatalogAloneKeepsAFirstVisitsDefaultOff(): void {
    $mine = $this->createUser();
    $this->makeRepo('Mine', 'ready_for_review', ['field_repo_assigned_reviewer' => $mine->id()]);
    $view = $this->visitPageAdmin($mine, ['catalog' => 'live']);
    $this->assertArrayNotHasKey('assigned', $view->getExposedInput());
  }

  /**
   * Links saved or emailed before D8-3195 still open a list.
   *
   * @param string|array<int|string, string> $old
   *   The moderation_state in the address.
   * @param string|string[] $review
   *   The Review values it stands for now.
   * @param string|null $catalog
   *   The In catalog value, if any.
   *
   * @dataProvider oldStateLinks
   */
  public function testOldStateLinksStillOpenAList(string|array $old, string|array $review, ?string $catalog = NULL): void {
    $this->makeRepo('Any', 'draft');
    $view = $this->visitPageAdmin($this->createUser(), ['moderation_state' => $old]);
    $this->assertSame([], \Drupal::messenger()->messagesByType('error'));
    $this->assertEmpty($view->build_info['abort'] ?? FALSE, 'The filter form accepted the values.');
    $input = $view->getExposedInput();
    $this->assertSame($review, is_array($input['moderation_state']) ? array_values($input['moderation_state']) : $input['moderation_state']);
    $this->assertSame($catalog, $input['catalog'] ?? NULL);
  }

  /**
   * Old addresses and what they mean now.
   *
   * @return array<string, array<int, mixed>>
   *   The cases.
   */
  public static function oldStateLinks(): array {
    $e = 'appverse_editorial-';
    return [
      'draft' => [[$e . 'draft'], ['not_submitted']],
      'ready for review' => [[$e . 'ready_for_review'], ['in_review']],
      'needs adjustment' => [[$e . 'needs_adjustment'], ['changes_requested']],
      'declined' => [[$e . 'declined'], ['declined']],
      'the old emails\' two states' => [[$e . 'ready_for_review', $e . 'needs_adjustment'], ['in_review', 'changes_requested']],
      'a plain string' => [$e . 'draft', ['not_submitted']],
      'published' => [[$e . 'published'], 'All', 'live'],
      'archived' => [[$e . 'archived'], 'All', 'archived'],
      'published and archived' => [[$e . 'published', $e . 'archived'], 'All'],
      'published with draft' => [[$e . 'published', $e . 'draft'], ['not_submitted']],
      'published with needs attention' => [['needs_attention', $e . 'published'], ['needs_attention']],
      'a typo' => [['nonsense'], 'All'],
      'another workflow' => [['editorial-draft'], 'All'],
      'new values' => [['in_review', 'declined'], ['in_review', 'declined']],
      'needs attention, keyed' => [['needs_attention' => 'needs_attention'], ['needs_attention']],
      'All' => ['All', 'All'],
    ];
  }

  /**
   * Manage Repos explains the two states; My Appverse does not need to.
   */
  public function testExplanationIsOnManageReposOnly(): void {
    $render = static function (string $display): string {
      $view = Views::getView('my_appverse');
      $view->setDisplay($display);
      $variables = ['view' => $view];
      ood_software_preprocess_views_view($variables);
      $build = $variables['attachment_before'] ?? [];
      return (string) \Drupal::service('renderer')->renderInIsolation($build);
    };
    $html = $render('page_admin');
    $this->assertStringContainsString('What these mean', $html);
    $this->assertStringContainsString('appverse-hub-states-help', $html);
    $this->assertDoesNotMatchRegularExpression('/<details[^>]* open/', $html, 'Closed at first.');
    foreach ([AppverseStates::LIVE, AppverseStates::NOT_LIVE, AppverseStates::ARCHIVED] as $value) {
      $this->assertStringContainsString('<strong>' . AppverseStates::catalogLabel($value) . '</strong>', $html);
    }
    foreach (AppverseStates::REVIEW_VALUES as $value) {
      $this->assertStringContainsString('<strong>' . AppverseStates::reviewLabel($value) . '</strong>', $html);
    }
    $this->assertStringNotContainsString('What these mean', $render('page_user'));
  }

}
