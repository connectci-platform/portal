<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\RepoStates;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * What In catalog and Review say for a repo and its apps (D8-3195).
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\RepoStates
 */
class RepoStatesTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias', 'file',
    'content_moderation', 'workflows', 'key', 'flag',
    'entity_reference_revisions', 'paragraphs', 'ood_software',
  ];

  /**
   * When the first review was created; each later one is a day after.
   */
  private const START = 1760000000;

  /**
   * How many reviews have been made, for their created times.
   */
  private int $reviewCount = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'paragraph', 'content_moderation_state', 'path_alias', 'flagging'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('flag', ['flag_counts']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'field', 'content_moderation', 'workflows']);
    $config = [
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_review',
      'workflows.workflow.appverse_editorial',
      'workflows.workflow.appverse_review_workflow',
      'paragraphs.paragraphs_type.review_verdict',
    ];
    $fields = [
      'node.appverse_app' => ['field_appverse_repo', 'field_appverse_app_subpath'],
      'node.appverse_repo' => ['field_review_status', 'field_review_dispatched_at'],
      'paragraph.review_verdict' => ['field_rvv_app_ref', 'field_rvv_app_id', 'field_rvv_conclusion'],
      'node.appverse_review' => [
        'field_arv_repo', 'field_arv_decision_sent_at', 'field_arv_sent_decisions',
        'field_arv_verdicts', 'field_arv_withdrawn_at', 'field_arv_recommendation',
      ],
    ];
    foreach ($fields as $bundle => $names) {
      foreach ($names as $name) {
        $config[] = 'field.storage.' . strstr($bundle, '.', TRUE) . '.' . $name;
        $config[] = "field.field.$bundle.$name";
      }
    }
    $this->importProdConfig($config);
    $this->createUser();
  }

  /**
   * A repo with one app per given state, titled a, b, c.
   *
   * @param string $state
   *   The repo's moderation state.
   * @param string[] $appStates
   *   The apps' moderation states.
   * @param array<string, mixed> $values
   *   Extra repo values.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: \Drupal\node\NodeInterface[]}
   *   The repo and its apps.
   */
  private function repo(string $state, array $appStates = [], array $values = []): array {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => 'Example',
      'moderation_state' => $state,
    ] + $values);
    $repo->save();
    $apps = [];
    foreach ($appStates as $i => $appState) {
      $app = Node::create([
        'type' => 'appverse_app',
        'title' => chr(97 + $i),
        'field_appverse_repo' => $repo->id(),
        'field_appverse_app_subpath' => 'apps/' . chr(97 + $i),
        'moderation_state' => $appState,
      ]);
      // Creating a member app must not send its repo for review here.
      $app->setSyncing(TRUE);
      $app->save();
      $apps[] = $app;
    }
    return [$repo, $apps];
  }

  /**
   * A review of the repo.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The repo.
   * @param \Drupal\node\NodeInterface[] $apps
   *   The apps it covers.
   * @param string[]|null $sent
   *   The decision sent for each app, or NULL when none is.
   * @param array<string, mixed> $values
   *   Extra review values.
   */
  private function review(NodeInterface $repo, array $apps, ?array $sent, array $values = []): NodeInterface {
    $verdicts = [];
    $stored = [];
    foreach ($apps as $i => $app) {
      $verdict = Paragraph::create([
        'type' => 'review_verdict',
        'field_rvv_app_ref' => $app->id(),
        'field_rvv_app_id' => 'apps/' . $app->label(),
      ]);
      $verdict->save();
      $verdicts[] = $verdict;
      if ($sent !== NULL) {
        $stored[$verdict->id()] = $sent[$i];
      }
    }
    $created = self::START + 86400 * $this->reviewCount++;
    $review = Node::create($values + [
      'type' => 'appverse_review',
      'title' => 'Review',
      'created' => $created,
      'moderation_state' => 'draft',
      'field_arv_repo' => $repo->id(),
      'field_arv_verdicts' => $verdicts,
    ]);
    if ($sent !== NULL) {
      $review->set('field_arv_decision_sent_at', $created + 3600);
      $review->set('field_arv_sent_decisions', json_encode(['apps' => $stored]));
    }
    $review->save();
    return $review;
  }

  /**
   * Saves a new revision in $state on top of the newest one.
   */
  private function move(NodeInterface $node, string $state): void {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertInstanceOf(NodeInterface::class, $latest);
    $latest->set('moderation_state', $state);
    $latest->setNewRevision(TRUE);
    // As RepoMemberApps::cascadeModeration() saves, with the app's move kept
    // from sending its repo for review. Not a syncing save: that skips the
    // hook that keeps a live node live under a pending revision.
    if (method_exists($latest, 'setValidationRequired')) {
      $latest->setValidationRequired(FALSE);
    }
    _ood_software_repo_review_sync_suspended(TRUE);
    $latest->save();
    _ood_software_repo_review_sync_suspended(FALSE);
  }

  /**
   * The service.
   */
  private function service(): RepoStates {
    $service = \Drupal::service('ood_software.repo_states');
    $this->assertInstanceOf(RepoStates::class, $service);
    return $service;
  }

  /**
   * The repo's states, read fresh.
   *
   * @return array<string, mixed>
   *   What forRepo() returns.
   */
  private function states(NodeInterface $repo): array {
    // As a new request would: nothing kept from before the last save.
    foreach (['node', 'paragraph'] as $type) {
      \Drupal::entityTypeManager()->getStorage($type)->resetCache();
    }
    $fresh = \Drupal::entityTypeManager()->getStorage('node')->load($repo->id());
    $this->assertInstanceOf(NodeInterface::class, $fresh);
    return $this->service()->forRepo($fresh);
  }

  /**
   * The words on the card's badges.
   *
   * @return string[]
   *   The labels, in order.
   */
  private function badges(NodeInterface $repo, string $kind): array {
    return array_column(RepoStates::badges($this->states($repo), $kind), 'label');
  }

  /**
   * Asserts the repo's main values in one go.
   */
  private function assertStates(string $catalog, string $review, ?string $detail, NodeInterface $repo): void {
    $states = $this->states($repo);
    $this->assertSame([$catalog, $review, $detail], [$states['catalog'], $states['review'], $states['detail']]);
  }

  /**
   * A first submission.
   */
  public function testSubmittedRepoIsInReview(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $this->assertStates('not_live', 'in_review', 'not_started', $repo);
    $this->assertSame(['catalog' => 'not_live', 'review' => 'in_review'], $this->states($repo)['apps'][$apps[0]->id()]);
    $this->assertSame(1, $this->states($repo)['round']);
  }

  /**
   * A live repo whose update was sent back is live, with changes requested.
   */
  public function testUpdateSentBackIsStillLive(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $this->move($repo, 'needs_adjustment');
    $this->move($apps[0], 'needs_adjustment');
    $this->assertStates('live', 'changes_requested', NULL, $repo);
    $this->assertSame(['catalog' => 'live', 'review' => 'changes_requested'], $this->states($repo)['apps'][$apps[0]->id()]);
  }

  /**
   * The newest revision handed in by a caller does not make a repo not live.
   */
  public function testPendingRevisionGivesTheSameStates(): void {
    [$repo] = $this->repo('published', ['published']);
    $this->move($repo, 'needs_adjustment');
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($repo->id()));
    $this->assertInstanceOf(NodeInterface::class, $latest);
    $this->assertSame($this->states($repo), $this->service()->forRepo($latest));
  }

  /**
   * Two apps, two decisions.
   */
  public function testMixedDecisionsCountEach(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'needs_adjustment']);
    $this->review($repo, $apps, ['accept', 'request_changes'], ['moderation_state' => 'published']);
    $this->assertStates('live', 'changes_requested', NULL, $repo);
    $states = $this->states($repo);
    $this->assertSame(['1 not live', '1 live'], $this->badges($repo, 'catalog'));
    $this->assertSame(['1 changes requested', '1 accepted'], $this->badges($repo, 'review'));
    $this->assertSame([
      ['catalog' => 'live', 'review' => 'accepted'],
      ['catalog' => 'not_live', 'review' => 'changes_requested'],
    ], array_values($states['apps']));
  }

  /**
   * Changes requested beats a decline: someone still has something to do.
   */
  public function testThreeWayMixSaysChangesRequested(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'needs_adjustment', 'declined']);
    $this->review($repo, $apps, ['accept', 'request_changes', 'reject'], ['moderation_state' => 'published']);
    $this->assertStates('live', 'changes_requested', NULL, $repo);
    $this->assertSame(['1 changes requested', '1 declined', '1 accepted'], $this->badges($repo, 'review'));
  }

  /**
   * Apps that all went the same way are counted together.
   */
  public function testSameDecisionsAreCountedTogether(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'published']);
    $this->review($repo, $apps, ['accept', 'accept'], ['moderation_state' => 'published']);
    $this->assertSame(['All 2 live'], $this->badges($repo, 'catalog'));
    $this->assertSame(['All 2 accepted'], $this->badges($repo, 'review'));
  }

  /**
   * A repo of one app, or none, has nothing to count.
   */
  public function testOneAppIsNotCounted(): void {
    foreach ([[], ['published']] as $apps) {
      [$repo] = $this->repo('published', $apps);
      $this->assertSame(['Live'], $this->badges($repo, 'catalog'));
      $this->assertSame(['Not reviewed'], $this->badges($repo, 'review'));
    }
  }

  /**
   * A value only the repo has is not hidden behind its apps' own.
   */
  public function testValueNoAppHasIsStillShown(): void {
    [$repo] = $this->repo('published', ['published', 'published']);
    $this->move($repo, 'needs_adjustment');
    $this->assertSame(['Changes requested'], $this->badges($repo, 'review'));
    $this->assertSame(['All 2 live'], $this->badges($repo, 'catalog'));

    [$archived] = $this->repo('archived', ['published', 'published']);
    $this->assertSame(['Archived'], $this->badges($archived, 'catalog'));
  }

  /**
   * A live repo none of whose apps is live does not say Live.
   */
  public function testLiveRepoWithNoLiveApps(): void {
    [$repo] = $this->repo('published', ['draft', 'draft']);
    $this->assertSame(['All 2 not live'], $this->badges($repo, 'catalog'));
    $this->assertSame([(int) $repo->id()], $this->service()->idsWithCatalog(['not_live']));
    $this->assertSame([], $this->service()->idsWithCatalog(['live']));
  }

  /**
   * The same holds when the live repo has a single app.
   */
  public function testLiveRepoWhoseOnlyAppIsNotLive(): void {
    [$repo] = $this->repo('published', ['draft']);
    $this->assertSame(['Not live'], $this->badges($repo, 'catalog'));
    $this->assertSame([(int) $repo->id()], $this->service()->idsWithCatalog(['not_live']));
    $this->assertSame([], $this->service()->idsWithCatalog(['live']));
  }

  /**
   * A repo that is not live says so itself, whatever its apps are.
   */
  public function testRepoThatIsNotLiveIsNotCountedByItsApps(): void {
    [$archived] = $this->repo('archived', ['archived', 'draft']);
    [$draft] = $this->repo('draft', ['draft', 'archived']);
    $this->assertSame(['Archived'], $this->badges($archived, 'catalog'));
    $this->assertSame(['Not live'], $this->badges($draft, 'catalog'));
    $this->assertSame([(int) $archived->id()], $this->service()->idsWithCatalog(['archived']));
    $this->assertSame([(int) $draft->id()], $this->service()->idsWithCatalog(['not_live']));
  }

  /**
   * Publish is on offer for one app while the other was sent back.
   */
  public function testNewRepoWithOneAppReadyToPublish(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review', 'needs_adjustment']);
    $this->review($repo, $apps, ['accept_with_suggestions', 'request_changes'], ['moderation_state' => 'in_review']);
    $this->assertStates('not_live', 'changes_requested', 'ready_to_publish', $repo);
    $this->assertSame(['accepted', 'changes_requested'], array_column($this->states($repo)['apps'], 'review'));
  }

  /**
   * An accepted repo still waiting for its Publish is not finished.
   */
  public function testAcceptedButNotPublishedIsNotDecided(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $this->review($repo, $apps, ['accept_with_suggestions'], ['moderation_state' => 'in_review']);
    $this->assertSame('accepted', $this->states($repo)['review']);
    $this->assertTrue($this->states($repo)['ready_to_publish']);
    $this->assertFalse($this->service()->isDecided($repo));

    // An accepted repo that is published is finished.
    [$live, $apps] = $this->repo('published', ['published']);
    $this->review($live, $apps, ['accept'], ['moderation_state' => 'published']);
    $this->assertSame('accepted', $this->states($live)['review']);
    $this->assertTrue($this->service()->isDecided($live));
  }

  /**
   * The same repo once the contributor re-submits the sent-back app.
   */
  public function testResubmittingBesideAnAppReadyToPublish(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review', 'needs_adjustment']);
    $this->review($repo, $apps, ['accept_with_suggestions', 'request_changes'], ['moderation_state' => 'in_review']);
    $this->move($apps[1], 'ready_for_review');
    $this->assertSame('in_review', $this->states($repo)['review']);
  }

  /**
   * A recheck that fails, is a dry run or never finishes changes nothing.
   */
  public function testFailedRecheckOnALiveRepoChangesNothing(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $this->review($repo, $apps, ['accept'], ['moderation_state' => 'published']);
    foreach (['error', 'complete', 'pending'] as $status) {
      $repo->set('field_review_status', $status);
      $repo->set('field_review_dispatched_at', self::START + 864000);
      $repo->setSyncing(TRUE);
      $repo->save();
      $this->assertStates('live', 'accepted', NULL, $repo);
    }
  }

  /**
   * A finished recheck puts a live repo in review.
   */
  public function testNewReportOnALiveRepoIsInReview(): void {
    [$repo, $apps] = $this->repo('published', ['published'], ['field_review_status' => 'complete']);
    $this->review($repo, $apps, ['accept'], ['moderation_state' => 'published']);
    $new = $this->review($repo, $apps, NULL);
    $this->assertStates('live', 'in_review', 'waiting', $repo);
    $new->set('moderation_state', 'in_review')->save();
    $this->assertStates('live', 'in_review', 'reviewing', $repo);
  }

  /**
   * A live repo is in review as soon as it is re-submitted.
   */
  public function testLiveRepoResubmitted(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'published']);
    $this->review($repo, $apps, ['accept', 'request_changes'], ['moderation_state' => 'published']);
    $this->move($apps[1], 'needs_adjustment');
    $this->assertStates('live', 'changes_requested', NULL, $repo);
    $this->move($apps[1], 'ready_for_review');
    $this->assertStates('live', 'in_review', 'not_started', $repo);
    $this->assertSame(2, $this->states($repo)['round']);
  }

  /**
   * An update to an app that went live with suggestions is a new submission.
   */
  public function testUpdateAfterPublishWithSuggestionsIsInReview(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $this->review($repo, $apps, ['accept_with_suggestions'], ['moderation_state' => 'published']);
    $this->assertStates('live', 'accepted', NULL, $repo);
    $this->move($apps[0], 'ready_for_review');
    $this->assertSame('in_review', $this->states($repo)['review']);
  }

  /**
   * Verdicts with no app link are matched by path.
   */
  public function testVerdictWithoutAnAppLinkUsesItsPath(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'published']);
    $apps[0]->set('field_appverse_app_subpath', '')->setSyncing(TRUE)->save();
    $review = $this->review($repo, $apps, ['reject', 'accept'], ['moderation_state' => 'published']);
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $i => $verdict) {
      $verdict->set('field_rvv_app_ref', NULL);
      $verdict->set('field_rvv_app_id', $i === 0 ? 'root' : 'apps/b');
      $verdict->save();
    }
    $this->assertSame(['declined', 'accepted'], array_column($this->states($repo)['apps'], 'review'));
  }

  /**
   * The whole repo is reviewed again, a declined app included.
   */
  public function testNewRoundPutsEveryAppInReview(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'declined']);
    $this->review($repo, $apps, ['accept', 'reject'], ['moderation_state' => 'published']);
    $this->review($repo, $apps, NULL);
    $this->assertSame(['in_review', 'in_review'], array_column($this->states($repo)['apps'], 'review'));
  }

  /**
   * Re-submitted, with nothing yet recorded about its check.
   */
  public function testResubmittedBeforeItsCheckIsRecorded(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $this->review($repo, $apps, ['request_changes']);
    $this->assertStates('not_live', 'in_review', 'not_started', $repo);
    $this->assertSame(2, $this->states($repo)['round']);
  }

  /**
   * The round stays the one the decision was made in.
   */
  public function testRoundOfAFinalDecision(): void {
    foreach (['accept' => 'accepted', 'reject' => 'declined'] as $decision => $value) {
      [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review'], ['field_review_status' => 'complete']);
      $this->review($repo, $apps, ['request_changes']);
      $this->review($repo, $apps, [$decision]);
      $state = $decision === 'accept' ? 'published' : 'declined';
      $this->move($apps[0], $state);
      $this->move($repo, $state);
      $states = $this->states($repo);
      $this->assertSame([$value, 2], [$states['review'], $states['round']]);
    }
  }

  /**
   * Only the contributor starts a new round.
   */
  public function testAdminRecheckDoesNotRaiseTheRound(): void {
    [$repo, $apps] = $this->repo('needs_adjustment', ['needs_adjustment'], ['field_review_status' => 'complete']);
    $this->review($repo, $apps, ['request_changes']);
    $this->review($repo, $apps, NULL);
    $this->assertStates('not_live', 'changes_requested', 'new_report', $repo);
    $this->assertSame(1, $this->states($repo)['round']);
  }

  /**
   * Withdrawn after it was sent back.
   */
  public function testWithdrawnAfterSentBack(): void {
    [$repo, $apps] = $this->repo('draft', ['draft']);
    $this->review($repo, $apps, ['request_changes']);
    $this->review($repo, $apps, NULL, ['field_arv_withdrawn_at' => self::START + 90000]);
    $this->assertStates('not_live', 'changes_requested', NULL, $repo);
  }

  /**
   * Accepted, then taken out of the catalog.
   */
  public function testTakenDownAfterAccept(): void {
    [$repo, $apps] = $this->repo('draft', ['draft']);
    $this->review($repo, $apps, ['accept'], ['moderation_state' => 'published']);
    $this->assertStates('not_live', 'accepted', NULL, $repo);
  }

  /**
   * Reviews published before decisions were recorded were acceptances.
   */
  public function testOldPublishedReviewCountsAsAccepted(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $this->review($repo, $apps, NULL, ['moderation_state' => 'published']);
    $this->assertStates('live', 'accepted', NULL, $repo);
    $this->assertSame('accepted', $this->states($repo)['apps'][$apps[0]->id()]['review']);
  }

  /**
   * Listed before reviews existed.
   */
  public function testLiveRepoNeverReviewed(): void {
    [$repo] = $this->repo('published', ['published']);
    $this->assertStates('live', 'not_reviewed', NULL, $repo);
  }

  /**
   * An app sent back on its own shows on its repo's card too.
   */
  public function testAppSentBackFromTheHubShowsOnItsRepo(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'published']);
    $this->review($repo, $apps, ['accept', 'accept'], ['moderation_state' => 'published']);
    $this->move($apps[0], 'needs_adjustment');
    $this->assertStates('live', 'changes_requested', NULL, $repo);
    $this->assertSame(['1 changes requested', '1 accepted'], $this->badges($repo, 'review'));
  }

  /**
   * No apps at all.
   */
  public function testRepoWithNoApps(): void {
    [$repo] = $this->repo('draft');
    $this->assertStates('not_live', 'not_submitted', NULL, $repo);
    $this->assertSame([], $this->states($repo)['apps']);
  }

  /**
   * A reviewed app that was since deleted.
   */
  public function testDeletedAppIsLeftOut(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'declined']);
    $this->review($repo, $apps, ['accept', 'reject'], ['moderation_state' => 'published']);
    $apps[1]->delete();
    $this->assertStates('live', 'accepted', NULL, $repo);
    $this->assertCount(1, $this->states($repo)['apps']);
  }

  /**
   * Every value lists its repos, and a mixed repo is under each it shows.
   */
  public function testIdsWithReviewListsTheRightRepos(): void {
    [$draft] = $this->repo('draft', ['draft']);
    [$submitted] = $this->repo('ready_for_review', ['ready_for_review']);
    [$sentBack] = $this->repo('needs_adjustment', ['needs_adjustment']);
    [$declined] = $this->repo('declined', ['declined']);
    [$unreviewed] = $this->repo('published', ['published']);
    [$accepted, $apps] = $this->repo('published', ['published']);
    $this->review($accepted, $apps, ['accept'], ['moderation_state' => 'published']);
    [$mixed, $apps] = $this->repo('published', ['published', 'needs_adjustment', 'declined']);
    $this->review($mixed, $apps, ['accept', 'request_changes', 'reject'], ['moderation_state' => 'published']);

    [$updateSentBack] = $this->repo('published', ['published']);
    $this->move($updateSentBack, 'needs_adjustment');
    drupal_static_reset('_ood_software_pending_state');

    $expected = [
      'not_submitted' => [$draft],
      'in_review' => [$submitted],
      'changes_requested' => [$sentBack, $mixed, $updateSentBack],
      'accepted' => [$accepted, $mixed],
      'declined' => [$declined, $mixed],
      'not_reviewed' => [$unreviewed],
    ];
    foreach ($expected as $value => $repos) {
      $ids = array_map(static fn (NodeInterface $repo): int => (int) $repo->id(), $repos);
      $this->assertSame($ids, $this->service()->idsWithReview([$value]), $value);
    }
    $this->assertSame([(int) $draft->id(), (int) $submitted->id()], $this->service()->idsWithReview(['in_review', 'not_submitted']));
    $this->assertSame([], $this->service()->idsWithReview([]));
  }

  /**
   * The cached list follows a decision.
   */
  public function testIdsWithReviewAfterADecisionIsSent(): void {
    [$repo, $apps] = $this->repo('published', ['published'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, NULL);
    $this->assertSame([(int) $repo->id()], $this->service()->idsWithReview(['in_review']));
    $this->assertNotFalse(\Drupal::cache()->get('ood_software:repo_shown_values'));

    $verdict = $review->get('field_arv_verdicts')->referencedEntities()[0];
    $review->set('field_arv_decision_sent_at', self::START + 60);
    $review->set('field_arv_sent_decisions', json_encode(['apps' => [$verdict->id() => 'accept']]));
    $review->save();
    $this->assertSame([], $this->service()->idsWithReview(['in_review']));
    $this->assertSame([(int) $repo->id()], $this->service()->idsWithReview(['accepted']));
  }

  /**
   * The list is about the repos, not about who is asking.
   */
  public function testIdsWithReviewIgnoresUnpublishedAccess(): void {
    [$repo] = $this->repo('draft', ['draft']);
    $this->assertTrue(\Drupal::currentUser()->isAnonymous());
    $this->assertSame([(int) $repo->id()], $this->service()->idsWithReview(['not_submitted']));
  }

}
