<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Form\ReviewPublishConfirmForm;

/**
 * A repo's progress line: gathers the stored facts ReviewProgress maps.
 *
 * Shared by the hub card and the review page header (appverse-planning#31),
 * so both always show the same step. Reads every review of the repo without
 * an access check: the facts are about the repo, and what each viewer sees of
 * them is ReviewProgress's reviewer / contributor split.
 */
final class RepoProgress {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RepoMemberApps $repoMemberApps,
  ) {}

  /**
   * The repo's steps, as ReviewProgress::steps() returns them.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   The reviewer and contributor steps.
   */
  public function steps(NodeInterface $repo): array {
    return ReviewProgress::steps($this->facts($repo));
  }

  /**
   * The facts ReviewProgress::steps() takes, for one repo.
   *
   * The newest review is the current round's unless the contributor has
   * re-submitted since its decision was sent, in which case it belongs to the
   * previous round. Re-submitting means a run dispatched after the decision
   * AND the repo having moved off the state that decision left it in: an
   * admin re-running the AI report dispatches too but moves nothing. The
   * round is one more than the reviews of earlier rounds that requested
   * changes. A review the contributor withdrew is never the current one.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The repo.
   * @param \Drupal\node\NodeInterface[]|null $reviews
   *   Its reviews, newest first, when the caller has loaded them.
   *
   * @return array<string, mixed>
   *   The facts, with those of stateFacts().
   */
  public function facts(NodeInterface $repo, ?array $reviews = NULL): array {
    if ($reviews === NULL) {
      $storage = $this->entityTypeManager->getStorage('node');
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'appverse_review')
        ->condition('field_arv_repo', $repo->id())
        ->sort('created', 'DESC')
        ->sort('nid', 'DESC')
        ->execute();
      $reviews = array_values($storage->loadMultiple($ids));
    }

    $dispatchedAt = $repo->hasField('field_review_dispatched_at') ? (int) ($repo->get('field_review_dispatched_at')->value ?? 0) : 0;
    $newest = $reviews[0] ?? NULL;
    $newestSentAt = $newest ? (int) ($newest->get('field_arv_decision_sent_at')->value ?? 0) : 0;
    // A review the contributor withdrew (appverse-planning#34) is set aside.
    $withdrawn = $newest && $newest->hasField('field_arv_withdrawn_at') && !$newest->get('field_arv_withdrawn_at')->isEmpty();
    // A run dispatched after the decision was sent only starts a new round if
    // the contributor re-submitted. Sending for review moves the repo to
    // ready_for_review (or, for a live repo, leaves it published with its
    // sent-back apps moved); an admin's Run AI report moves nothing, so a
    // rerun on a repo still sitting in needs_adjustment or declined used to
    // read as "Resubmitted · round 2" and told the contributor their repo was
    // in review while the Re-submit button was still in front of them
    // (appverse-planning#49).
    $repoState = (string) ($repo->get('moderation_state')->value ?? 'draft');
    // A live repo that was sent back stays published and carries
    // needs_adjustment or declined on a forward revision (D8-2882), so that
    // state is read too: the default revision's alone says "published".
    $resubmitted = $newestSentAt
      && $dispatchedAt > $newestSentAt
      && !in_array($repoState, ['needs_adjustment', 'declined'], TRUE)
      && !in_array(_ood_software_pending_state($repo), ['needs_adjustment', 'declined'], TRUE);
    $current = $newest && !$withdrawn && !$resubmitted ? $newest : NULL;

    $changesRequested = 0;
    foreach ($reviews as $review) {
      if ($review !== $current && !$review->get('field_arv_decision_sent_at')->isEmpty()
        && $this->decision($review) === 'request_changes') {
        $changesRequested++;
      }
    }

    $sent = $current && !$current->get('field_arv_decision_sent_at')->isEmpty();
    return [
      // Per-app decisions, for a monorepo whose apps did not all go the same
      // way: the single collapsed decision shows the strictest one, so a
      // mixed repo said "Changes requested" with no word on which apps went
      // live (appverse-planning#49). Empty for a single-app repo, where the
      // one decision already says it.
      'app_decisions' => $sent ? $this->appDecisions($current) : [],
      'repo_state' => $repoState,
      'run_status' => $repo->hasField('field_review_status') ? ($repo->get('field_review_status')->value ?: NULL) : NULL,
      'review_state' => $current?->get('moderation_state')->value,
      'decision_sent' => $sent,
      'decision' => $sent ? $this->decision($current) : NULL,
      'suggestion' => $current?->get('field_arv_recommendation')->value,
      'round' => 1 + $changesRequested,
    ] + $this->stateFacts($repo, $reviews) + [
      'review_started' => $current?->get('moderation_state')->value === 'in_review',
    ];
  }

  /**
   * The facts behind In catalog and Review (D8-3195).
   *
   * Whether something is waiting for a decision comes from the stored states,
   * never from the automated check: a check that failed, went stale or was a
   * dry run leaves its status and dates set for good, so a live repo would
   * read as in review with nothing to review. Re-submitting moves the repo or
   * its sent-back apps to ready_for_review, which is enough.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The repo.
   * @param \Drupal\node\NodeInterface[] $reviews
   *   Its reviews, newest first.
   *
   * @return array{effective_state: string, app_states: array<int, string>, in_round: bool, last_values: array<int, string>, last_value: string|null, sent_back_count: int, ready_to_publish: bool, new_report: bool}
   *   - effective_state, app_states: the pending state, else the default one;
   *     app_states is keyed by app nid.
   *   - in_round: something is waiting for a decision.
   *   - last_values, last_value: what the last decision says, per app nid and
   *     for the repo, as Review values.
   *   - sent_back_count: how many reviews ended in changes requested.
   *   - ready_to_publish: "Publish app and review" is on offer.
   *   - new_report: the newest review is undecided.
   */
  protected function stateFacts(NodeInterface $repo, array $reviews): array {
    $state = (string) ($this->repoMemberApps->effectiveState($repo) ?? 'draft');
    /** @var \Drupal\node\NodeInterface[] $apps */
    $apps = $this->entityTypeManager->getStorage('node')->loadMultiple($this->repoMemberApps->queryMemberAppIds($repo));
    $appStates = array_map(fn (NodeInterface $app): string => (string) ($this->repoMemberApps->effectiveState($app) ?? 'draft'), $apps);

    $newest = $reviews[0] ?? NULL;
    $newReport = $newest !== NULL && !ReleaseWatcher::isDecided($newest);
    $readyToPublish = $newest !== NULL && ReviewPublishConfirmForm::canPublish($newest);

    // The last decision, from the newest review that has one. A published
    // review with none recorded is from before they were, and was an accept.
    $decisions = [];
    $lastValue = NULL;
    $sentBack = 0;
    $found = FALSE;
    foreach ($reviews as $review) {
      $sent = ReviewDecisionApplier::sent($review);
      if ($sent !== NULL) {
        $value = AppverseStates::overall(array_map(AppverseStates::fromDecision(...), $sent['apps']));
        $sentBack += $value === AppverseStates::CHANGES_REQUESTED ? 1 : 0;
        if (!$found) {
          $decisions = $this->decisionsByApp($repo, $review, $sent['apps']);
          $lastValue = $value;
          $found = TRUE;
        }
      }
      elseif (!$found && $review->isPublished()) {
        $decisions = array_fill_keys(array_keys($apps), 'accept');
        $lastValue = AppverseStates::ACCEPTED;
        $found = TRUE;
      }
    }

    // An app accepted with suggestions stays in ready_for_review until a
    // reviewer publishes it, so it is waiting for that, not for a decision.
    $appWaiting = FALSE;
    foreach ($appStates as $nid => $appState) {
      $appWaiting = $appWaiting || ($appState === 'ready_for_review'
        && !($readyToPublish && ($decisions[$nid] ?? NULL) === 'accept_with_suggestions'));
    }
    $inRound = in_array($state, ['ready_for_review', 'published'], TRUE)
      && ($newReport || $appWaiting || ($state === 'ready_for_review' && !$readyToPublish));

    return [
      'effective_state' => $state,
      'app_states' => $appStates,
      'in_round' => $inRound,
      'last_values' => array_filter(array_map(AppverseStates::fromDecision(...), $decisions)),
      'last_value' => $lastValue,
      'sent_back_count' => $sentBack,
      'ready_to_publish' => $readyToPublish,
      'new_report' => $newReport,
    ];
  }

  /**
   * A review's sent decisions by app nid, leaving out apps that are gone.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The repo.
   * @param \Drupal\node\NodeInterface $review
   *   The review.
   * @param array<string, string> $sent
   *   Verdict id => decision.
   *
   * @return array<int, string>
   *   App nid => decision.
   */
  protected function decisionsByApp(NodeInterface $repo, NodeInterface $review, array $sent): array {
    $decisions = [];
    foreach ($review->hasField('field_arv_verdicts') ? $review->get('field_arv_verdicts')->referencedEntities() : [] as $verdict) {
      $decision = $sent[(string) $verdict->id()] ?? '';
      if ($decision === '') {
        continue;
      }
      $app = $verdict->hasField('field_rvv_app_ref') ? $verdict->get('field_rvv_app_ref')->entity : NULL;
      $appId = $verdict->hasField('field_rvv_app_id') ? (string) ($verdict->get('field_rvv_app_id')->value ?? '') : '';
      if (!$app instanceof NodeInterface && $appId !== '') {
        $app = $this->repoMemberApps->appFor($repo, $appId);
      }
      if ($app instanceof NodeInterface) {
        $decisions[(int) $app->id()] = $decision;
      }
    }
    return $decisions;
  }

  /**
   * Each app's own sent decision, as name => decision.
   *
   * Only for a repo with more than one app: with one app the repo's decision
   * and the app's are the same thing said twice.
   *
   * @return array<string, string>
   */
  protected function appDecisions(NodeInterface $review): array {
    $sent = ReviewDecisionApplier::sent($review);
    if ($sent === NULL || count($sent['apps']) < 2) {
      return [];
    }
    $names = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $app = $verdict->get('field_rvv_app_ref')->entity;
      $names[(string) $verdict->id()] = $app instanceof NodeInterface
        ? (string) $app->label()
        : (string) ($verdict->get('field_rvv_app_id')->value ?? 'App');
    }
    $decisions = [];
    foreach ($sent['apps'] as $verdictId => $decision) {
      $name = $names[(string) $verdictId] ?? NULL;
      if ($name !== NULL && $decision !== '') {
        $decisions[$name] = (string) $decision;
      }
    }
    return $decisions;
  }

  /**
   * A review's overall decision: its strictest per-app one.
   */
  protected function decision(NodeInterface $review): ?string {
    // What was sent, not what the page holds now (appverse-planning#51).
    $sent = ReviewDecisionApplier::sent($review);
    if ($sent !== NULL) {
      return ReviewProgress::strictestDecision(array_values($sent['apps']));
    }
    $decisions = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $decisions[] = $verdict->get('field_rvv_conclusion')->value;
    }
    return ReviewProgress::strictestDecision($decisions);
  }

}
