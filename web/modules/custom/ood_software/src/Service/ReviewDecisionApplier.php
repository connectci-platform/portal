<?php

namespace Drupal\ood_software\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Carries out a review's decision on the review, its repo and its apps.
 *
 * The decision moves the repo and the review together (appverse-planning#29;
 * REVIEW-STATES.md), app by app (#30; ReviewDecision::plan()):
 * - An accepted app is published, with the repo and the review.
 * - An app accepted with suggestions waits: the review page offers "Publish
 *   app and review" (publish()).
 * - An app sent back goes to needs_adjustment, a declined one to declined.
 * - With no app accepted, the repo goes back to the contributor or, when every
 *   app is declined, is declined. A decision only affects what is under
 *   review (D8-2882): needs_adjustment and declined are not default-revision states, so a live
 *   repo or app stays published on its live revision and the sent-back update
 *   waits as a forward revision for the contributor to fix and re-submit.
 *   Pulling a live repo out of the catalog is the reviewer's explicit
 *   Unpublish, not a side effect of a decision. A new repo or app that was
 *   never live has no live revision, so it becomes needs_adjustment or
 *   declined outright.
 * Every decision records decision_sent_at / _by, which also opens the review
 * to the repo's owner. The repo's own transition emails are suppressed: the
 * owner gets one decision email for the whole repo (#32; DecisionEmail), and
 * a "now live" one when Publish puts something in the catalog.
 */
final class ReviewDecisionApplier {

  use StringTranslationTrait;

  /**
   * Seconds a send or update holds its lock: longer than the moves can take,
   * so a second click can't start while the first is still running. The
   * default 30 s was shorter than a large review's save (D8-3136).
   */
  const LOCK_TIMEOUT = 300.0;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected MessengerInterface $messenger,
    protected RepoMemberApps $repoMemberApps,
    protected ModerationInformationInterface $moderationInformation,
    protected RepoNotificationService $notifier,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected Connection $database,
    protected LockBackendInterface $lock,
    protected DateFormatterInterface $dateFormatter,
    protected ReviewSaver $reviewSaver,
  ) {}

  /**
   * What was sent to the contributor, or NULL before a decision is sent.
   *
   * Fixed at send time (field_arv_sent_decisions), so editing the page later
   * cannot change what Publish, the progress line or the page take the
   * decision to be (appverse-planning#51). A review sent before the field
   * existed falls back to its current conclusions and response.
   *
   * @return array{apps: array<string, string>, response: string, email: array<string, mixed>|null, was_live: bool|null, history: array<int, array<string, mixed>>}|null
   *   apps: verdict paragraph id => decision; email: the decision email as
   *   sent, rendered (subject and html, see renderSent()), NULL for a review
   *   sent before it was stored; was_live: whether the repo was live before the
   *   round's first decision; history: earlier decisions an update replaced,
   *   oldest first, each with apps, response, at and by.
   */
  public static function sent(NodeInterface $review): ?array {
    if (!$review->hasField('field_arv_decision_sent_at') || $review->get('field_arv_decision_sent_at')->isEmpty()) {
      return NULL;
    }
    $stored = $review->hasField('field_arv_sent_decisions')
      ? json_decode((string) ($review->get('field_arv_sent_decisions')->value ?? ''), TRUE) : NULL;
    if (is_array($stored) && is_array($stored['apps'] ?? NULL)) {
      return [
        'apps' => array_map('strval', $stored['apps']),
        'response' => (string) ($stored['response'] ?? ''),
        'email' => is_array($stored['email'] ?? NULL) ? $stored['email'] : NULL,
        'was_live' => isset($stored['was_live']) ? (bool) $stored['was_live'] : NULL,
        'history' => is_array($stored['history'] ?? NULL) ? $stored['history'] : [],
      ];
    }
    $apps = [];
    foreach ($review->hasField('field_arv_verdicts') ? $review->get('field_arv_verdicts')->referencedEntities() : [] as $verdict) {
      $apps[(string) $verdict->id()] = (string) $verdict->get('field_rvv_conclusion')->value;
    }
    $response = $review->hasField('field_arv_contributor_response') ? (string) ($review->get('field_arv_contributor_response')->value ?? '') : '';
    return ['apps' => $apps, 'response' => $response, 'email' => NULL, 'was_live' => NULL, 'history' => []];
  }

  /**
   * Why a decision cannot be sent on this review now, or NULL when it can.
   *
   * The review page offers Send decision only on a current, undecided review.
   * The confirm route and send() check again, since either can be reached by
   * URL or by a second submit (appverse-planning#50).
   */
  public function decisionBlocker(NodeInterface $review): ?TranslatableMarkup {
    if (!$review->get('field_arv_decision_sent_at')->isEmpty()) {
      return $this->t('The decision on this review has already been sent.');
    }
    if ($review->hasField('field_arv_withdrawn_at') && !$review->get('field_arv_withdrawn_at')->isEmpty()) {
      return $this->t('The contributor withdrew this submission; there is nothing to decide unless they re-submit.');
    }
    if ($review->hasField('moderation_state') && ($review->get('moderation_state')->value ?? '') === 'published') {
      return $this->t('This review is already published.');
    }
    if ($this->isSuperseded($review)) {
      return $this->t('A newer review of this repo exists, so this one is out of date. Send the decision on the newer review.');
    }
    return $this->repoBlocker($review);
  }

  /**
   * Whether a newer review of the same repo exists, as the review page reads it.
   */
  protected function isSuperseded(NodeInterface $review): bool {
    $repo = $review->get('field_arv_repo')->target_id;
    if (!$repo) {
      return FALSE;
    }
    return (bool) $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'appverse_review')
      ->condition('field_arv_repo', $repo)
      ->condition('created', $review->getCreatedTime(), '>')
      ->range(0, 1)
      ->count()
      ->execute();
  }

  /**
   * Why a decision cannot act on the review's repo now, or NULL when it can.
   *
   * A decision acts on what was submitted: a repo awaiting review, or a live
   * repo under re-review. A contributor can still move a submitted repo back
   * to draft from its edit form, and publishing it then would put edits made
   * after the review into the catalog (appverse-planning#41). Nothing is
   * applied until they re-submit.
   */
  public function repoBlocker(NodeInterface $review): ?TranslatableMarkup {
    $ref = $review->get('field_arv_repo')->target_id;
    $repo = $ref ? $this->entityTypeManager->getStorage('node')->loadUnchanged($ref) : NULL;
    if (!$repo instanceof NodeInterface) {
      return NULL;
    }
    // A live repo's default revision says "published" whatever its update is
    // doing: one sent back (needs_adjustment on a forward revision) has not
    // been re-submitted, so it is not awaiting review either (D8-2882).
    $state = (string) ($repo->get('moderation_state')->value ?? '');
    if ($repo->isPublished()) {
      $state = _ood_software_pending_state($repo) ?? 'published';
    }
    if (in_array($state, ['ready_for_review', 'published'], TRUE)) {
      return NULL;
    }
    return $this->t('%repo is @state, not awaiting review, so nothing was changed. The contributor needs to re-submit it first.', [
      '%repo' => $repo->label(),
      '@state' => self::stateWord($state),
    ]);
  }

  /**
   * Sends the decision: records it and moves the apps, the repo and the review.
   *
   * One send at a time per review, re-checked once the lock is held, so a
   * double submit sends one decision. The moves run in one transaction, so a
   * failure part way leaves the review undecided rather than decided with the
   * repo unmoved, and the email goes only once they are committed.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why nothing was sent, or NULL once the decision is sent.
   */
  public function send(NodeInterface $review, string $response): ?TranslatableMarkup {
    $lock = 'ood_software_review_decision:' . $review->id();
    if (!$this->lock->acquire($lock, self::LOCK_TIMEOUT)) {
      return $this->t('A decision on this review is already being sent. Reload the review to see it.');
    }
    $email = NULL;
    try {
      $fresh = $this->entityTypeManager->getStorage('node')->loadUnchanged($review->id());
      if (!$fresh instanceof NodeInterface) {
        return $this->t('The review no longer exists.');
      }
      if (($blocker = $this->decisionBlocker($fresh)) !== NULL) {
        return $blocker;
      }
      $transaction = $this->database->startTransaction();
      try {
        $email = $this->applyDecision($fresh, $response);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      // Commits.
      unset($transaction);
    }
    finally {
      $this->lock->release($lock);
    }
    if ($email !== NULL) {
      [$repo, $message] = $email;
      $this->email($fresh, $repo, 'review_decision', $message);
    }
    return NULL;
  }

  /**
   * Records the decision and makes its moves.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: array<string, mixed>}|null
   *   The repo and the decision email to send it, or NULL without a repo.
   */
  protected function applyDecision(NodeInterface $review, string $response): ?array {
    $decisions = $this->appDecisions($review);
    $overall = ReviewProgress::strictestDecision(array_values($decisions));
    $repo = $review->get('field_arv_repo')->entity;
    $wasLive = $repo instanceof NodeInterface && $repo->isPublished();
    $review->set('field_arv_decision_sent_at', $this->time->getCurrentTime());
    $review->set('field_arv_decision_sent_by', $this->currentUser->id());
    // The email is composed before anything moves, so what is stored is
    // exactly what is sent (appverse-planning#56).
    $email = $repo instanceof NodeInterface ? $this->composeDecision($review, $repo, $response, $wasLive) : NULL;
    // What was sent, fixed: later edits to the page do not change it, and the
    // decision-sent view shows the email from here (appverse-planning#51, #56).
    if ($review->hasField('field_arv_sent_decisions')) {
      $review->set('field_arv_sent_decisions', json_encode([
        'apps' => $decisions,
        'response' => $response,
        'email' => $repo instanceof NodeInterface ? $this->renderSent($email, $repo) : NULL,
        'was_live' => $wasLive,
      ]));
    }
    if (($review->get('moderation_state')->value ?? '') === 'draft') {
      $review->set('moderation_state', 'in_review');
    }
    $this->saveRevision($review, sprintf('Decision sent (%s) by %s', $overall, $this->currentUser->getDisplayName()));

    $plan = ReviewDecision::plan($decisions);
    $apps = $this->appNodes($review);
    // Apps first, so a repo leaving the catalog takes only the apps still
    // live with it.
    foreach ($plan['apps'] as $pid => $move) {
      $app = $apps[$pid] ?? NULL;
      if ($move === NULL || $app === NULL) {
        continue;
      }
      if ($move === 'publish') {
        $this->publishNode($app, 'Published: accepted on the review.');
      }
      else {
        $this->moveNode($app, $move, $move === 'declined' ? 'Declined on the review.' : 'Changes requested on the review.');
      }
    }

    if ($repo instanceof NodeInterface) {
      match ($plan['repo']) {
        'publish' => $this->publishNode($repo, $response !== '' ? $response : 'Published: accepted on the review.'),
        'needs_adjustment' => $this->moveRepo($repo, 'needs_adjustment', $response, 'Auto-unpublished: changes requested on the review.'),
        'declined' => $this->moveRepo($repo, 'declined', $response, 'Auto-unpublished: the review declined the repo.'),
        default => NULL,
      };
    }
    if ($plan['review'] === 'publish') {
      $this->publishReview($review);
    }

    return $repo instanceof NodeInterface ? [$repo, $email] : NULL;
  }

  /**
   * Why the sent decision cannot be updated now, or NULL when it can
   * (appverse-planning#56).
   *
   * An update replaces the decision of the round it was sent in, so only on
   * the repo's newest review, not after a withdrawal, and only until the
   * contributor re-submits: once a new run is dispatched, the decision
   * belongs to the new round.
   */
  public function updateBlocker(NodeInterface $review): ?TranslatableMarkup {
    if (self::sent($review) === NULL) {
      return $this->t('No decision has been sent on this review yet.');
    }
    if ($review->hasField('field_arv_withdrawn_at') && !$review->get('field_arv_withdrawn_at')->isEmpty()) {
      return $this->t('The contributor withdrew this submission.');
    }
    if ($this->isSuperseded($review)) {
      return $this->t('A newer review of this repo exists, so this decision belongs to an earlier round.');
    }
    $ref = $review->get('field_arv_repo')->target_id;
    $repo = $ref ? $this->entityTypeManager->getStorage('node')->loadUnchanged($ref) : NULL;
    if (!$repo instanceof NodeInterface) {
      return $this->t('The review has no repo to update.');
    }
    $dispatched = $repo->hasField('field_review_dispatched_at') ? (int) ($repo->get('field_review_dispatched_at')->value ?? 0) : 0;
    if ($dispatched > (int) $review->get('field_arv_decision_sent_at')->value) {
      return $this->t('%repo has been re-submitted since the decision, so it belongs to the new round.', ['%repo' => $repo->label()]);
    }
    $state = (string) ($repo->get('moderation_state')->value ?? '');
    if (!in_array($state, ['ready_for_review', 'needs_adjustment', 'declined', 'published'], TRUE)) {
      return $this->t('%repo is @state, so the decision cannot be updated.', ['%repo' => $repo->label(), '@state' => self::stateWord($state)]);
    }
    return NULL;
  }

  /**
   * The word a reviewer knows a repo that cannot be decided by (D8-3195).
   */
  private static function stateWord(string $state): string {
    return match ($state) {
      'archived' => AppverseStates::catalogLabel(AppverseStates::ARCHIVED),
      // Never submitted, or accepted once and pulled back: true of both.
      'draft' => (string) new TranslatableMarkup('back with the contributor'),
      default => AppverseStates::reviewLabel(AppverseStates::review($state, FALSE, NULL)),
    };
  }

  /**
   * Updates the sent decision: the contributor is told it replaces the
   * earlier one, and the repo, its apps and the review move to match
   * (appverse-planning#56). Locked and transactional, as send() is.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why nothing was updated, or NULL once the update is sent.
   */
  public function update(NodeInterface $review, string $response): ?TranslatableMarkup {
    $lock = 'ood_software_review_decision:' . $review->id();
    if (!$this->lock->acquire($lock, self::LOCK_TIMEOUT)) {
      return $this->t('A decision on this review is already being sent. Reload the review to see it.');
    }
    $email = NULL;
    try {
      $fresh = $this->entityTypeManager->getStorage('node')->loadUnchanged($review->id());
      if (!$fresh instanceof NodeInterface) {
        return $this->t('The review no longer exists.');
      }
      if (($blocker = $this->updateBlocker($fresh)) !== NULL) {
        return $blocker;
      }
      $transaction = $this->database->startTransaction();
      try {
        $email = $this->applyUpdate($fresh, $response);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      // Commits.
      unset($transaction);
    }
    finally {
      $this->lock->release($lock);
    }
    if ($email !== NULL) {
      [$repo, $message] = $email;
      $this->email($fresh, $repo, 'review_decision', $message);
    }
    return NULL;
  }

  /**
   * Records the updated decision, keeping the one it replaces, and moves the
   * repo, its apps and the review to where the new decision leaves them.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: array<string, mixed>}|null
   *   The repo and the email, or NULL without a repo.
   */
  protected function applyUpdate(NodeInterface $review, string $response): ?array {
    $old = self::sent($review);
    $decisions = $this->appDecisions($review);
    $overall = ReviewProgress::strictestDecision(array_values($decisions));
    $repo = $review->get('field_arv_repo')->entity;
    $wasLive = $old['was_live'] ?? ($repo instanceof NodeInterface && $repo->isPublished());
    $oldAt = (int) $review->get('field_arv_decision_sent_at')->value;
    $oldLabel = (string) (ReviewProgress::DECISION_LABELS[ReviewProgress::strictestDecision(array_values($old['apps']))] ?? '');

    $email = $repo instanceof NodeInterface ? $this->composeUpdate($review, $repo, $response, $wasLive) : NULL;

    $history = $old['history'];
    $history[] = [
      'apps' => $old['apps'],
      'response' => $old['response'],
      'at' => $oldAt,
      'by' => (int) $review->get('field_arv_decision_sent_by')->target_id,
    ];
    $review->set('field_arv_decision_sent_at', $this->time->getCurrentTime());
    $review->set('field_arv_decision_sent_by', $this->currentUser->id());
    $review->set('field_arv_sent_decisions', json_encode([
      'apps' => $decisions,
      'response' => $response,
      'email' => $repo instanceof NodeInterface ? $this->renderSent($email, $repo) : NULL,
      'was_live' => $wasLive,
      'history' => $history,
    ]));
    $this->saveRevision($review, sprintf('Decision updated from %s to %s by %s', $oldLabel, $overall, $this->currentUser->getDisplayName()));

    $apps = $this->appNodes($review);
    $live = array_map(static fn (NodeInterface $app): bool => $app->isPublished(), $apps);
    $targets = ReviewDecision::updateTargets($decisions, $live, $wasLive);
    // Apps first, as on send.
    // Taking back an Accept that put a new repo in the catalog takes it out
    // again: nothing of it was live before this round, so there is no live
    // revision to keep. For a repo that was already live, a sent-back update
    // is a forward revision and the repo stays up (D8-2882).
    $takeDown = static fn (string $target): bool => !$wasLive && in_array($target, ['needs_adjustment', 'declined'], TRUE);
    foreach ($targets['apps'] as $pid => $target) {
      if ($target !== NULL && isset($apps[$pid])) {
        $this->moveTo($apps[$pid], $target, 'Decision updated on the review.', $takeDown($target));
      }
    }
    if ($repo instanceof NodeInterface) {
      $this->moveTo($repo, $targets['repo'], $response !== '' ? $response : 'Decision updated on the review.', $takeDown($targets['repo']));
    }
    $this->moveTo($review, $targets['review'], sprintf('Review page: decision updated by %s', $this->currentUser->getDisplayName()));

    return $repo instanceof NodeInterface ? [$repo, $email] : NULL;
  }

  /**
   * Moves a node to a moderation state along the workflow's transitions,
   * through intermediate states where there is no direct one (needs
   * adjustment to declined goes by ready for review). With $takeDown a live
   * node is unpublished first (see below). Every save is silent:
   * the update email replaces the transitions' own, and a pass through
   * ready_for_review must not start an AI run.
   */
  protected function moveTo(NodeInterface $node, string $target, string $log, bool $takeDown = FALSE): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $fresh = $storage->loadUnchanged($node->id());
    $workflow = $fresh instanceof NodeInterface ? $this->moderationInformation->getWorkflowForEntity($fresh)?->getTypePlugin() : NULL;
    if (!$workflow || !$workflow->hasState($target)) {
      return;
    }
    // Start from the newest revision, not the default one: a live node whose
    // update was sent back is published by default with needs_adjustment on a
    // forward revision (D8-2882), and every step is built on that revision so
    // the contributor's edits are not dropped for the live content.
    $from = (string) ($this->latestRevision($node)?->get('moderation_state')->value ?? '');
    if ($from === $target || !$workflow->hasState($from)) {
      return;
    }
    // A live node must not pass through a default-revision state that is not
    // published (draft, archived): that save would take it out of the catalog.
    // Unless it is meant to come out ($takeDown) and the target is a forward
    // state, which would otherwise leave it live: then it is unpublished
    // first, on its newest revision so the contributor's edits are not lost,
    // and moved on from draft like any node that is not live.
    $live = $fresh->isPublished();
    $targetState = $workflow->getState($target);
    if ($takeDown && $live && $targetState instanceof ContentModerationState && !$targetState->isDefaultRevisionState()) {
      $down = $this->latestRevision($node);
      if (!$down instanceof NodeInterface || !$this->canMove($down, 'draft')) {
        return;
      }
      $down->set('moderation_state', 'draft');
      // @phpstan-ignore-next-line
      $down->_ood_software_suppress_notifications = TRUE;
      $this->saveRevision($down, $log);
      $from = 'draft';
      $live = FALSE;
    }
    // Breadth-first over the transitions, for the shortest path.
    $previous = [$from => NULL];
    $queue = [$from];
    while ($queue && !array_key_exists($target, $previous)) {
      $state = array_shift($queue);
      foreach ($workflow->getState($state)->getTransitions() as $transition) {
        $next = $transition->to()->id();
        $nextState = $transition->to();
        // Nor may a node that is not live pass through published on its way
        // to a state that is not: that would put it in the catalog.
        if ($next !== $target && $nextState instanceof ContentModerationState
          && (($live && $nextState->isDefaultRevisionState() && !$nextState->isPublishedState())
            || (!$live && $nextState->isPublishedState()))) {
          continue;
        }
        if (!array_key_exists($next, $previous)) {
          $previous[$next] = $state;
          $queue[] = $next;
        }
      }
    }
    if (!array_key_exists($target, $previous)) {
      $this->messenger->addWarning($this->t('@title could not be moved from @from to @to.', ['@title' => $fresh->label(), '@from' => $from, '@to' => $target]));
      return;
    }
    $path = [];
    for ($state = $target; $state !== $from; $state = $previous[$state]) {
      array_unshift($path, $state);
    }
    foreach ($path as $state) {
      $step = $this->latestRevision($node);
      if (!$step instanceof NodeInterface) {
        return;
      }
      $step->set('moderation_state', $state);
      // Read at runtime by hook_node_update() and by
      // ood_software_content_moderation_notification_mail_data_alter(); it is
      // not a field. So an app passing through ready_for_review here also
      // sends no contrib "New Appverse App submitted" email: the reviewer is
      // changing a decision, not a contributor submitting the app.
      // @phpstan-ignore-next-line
      $step->_ood_software_suppress_notifications = TRUE;
      $this->saveRevision($step, $log);
    }
    $this->messenger->addStatus($this->t('Moved @title to @state.', ['@title' => $fresh->label(), '@state' => str_replace('_', ' ', $target)]));
  }

  /**
   * The newest revision of a node, which is where its in-flight edits are.
   *
   * For a live node with an update waiting this is the forward revision; the
   * default revision is the live content (D8-2882).
   */
  protected function latestRevision(NodeInterface $node): ?NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');
    $latest = $storage->getLatestRevisionId($node->id());
    $revision = $latest ? $storage->loadRevision($latest) : $storage->loadUnchanged($node->id());
    return $revision instanceof NodeInterface ? $revision : NULL;
  }

  /**
   * "Publish app and review": publishes every accepted app not yet live, the
   * repo, and the review.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why nothing was published, or NULL once it is done.
   */
  public function publish(NodeInterface $review): ?TranslatableMarkup {
    if (($blocker = $this->repoBlocker($review)) !== NULL) {
      return $blocker;
    }
    // What was sent, not what the page says now (appverse-planning#51). Only
    // a sent Accept with suggestions waits for this step: Accept publishes on
    // send, and nothing else publishes at all.
    $decisions = self::sent($review)['apps'] ?? [];
    if (!in_array('accept_with_suggestions', $decisions, TRUE)) {
      return $this->t('Nothing was published: the decision sent on this review did not accept any app with suggestions.');
    }
    $published = [];
    foreach ($this->appNodes($review) as $pid => $app) {
      if (in_array($decisions[$pid] ?? NULL, ['accept', 'accept_with_suggestions'], TRUE) && !$app->isPublished()
        && $this->publishNode($app, 'Published from the review.')) {
        $published[] = $app->label();
      }
    }
    $repo = $review->get('field_arv_repo')->entity;
    // What actually went live, not what was attempted: the email says so.
    $repoWentLive = $repo instanceof NodeInterface && !$repo->isPublished()
      && $this->publishNode($repo, 'Published from the review.');
    $this->publishReview($review);

    // Only when something entered the catalog: publishing just the review of
    // a live repo is not news to the contributor.
    if ($repo instanceof NodeInterface && ($repoWentLive || $published !== [])) {
      $this->email($review, $repo, 'review_published', DecisionEmail::nowLive(
        $this->siteName(), (string) $repo->label(), $published, count($decisions) > 1, $this->people($review, $repo), $this->links($review, $repo),
      ));
    }
    return NULL;
  }

  /**
   * Verdict paragraph id => the app's name.
   *
   * @return array<string, string>
   */
  public function appNames(NodeInterface $review): array {
    $names = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $app = $verdict->get('field_rvv_app_ref')->entity;
      $names[(string) $verdict->id()] = $app instanceof NodeInterface ? (string) $app->label() : (string) ($verdict->get('field_rvv_app_id')->value ?? 'App');
    }
    return $names;
  }

  /**
   * Sends a review email to the repo's owner and records that it went.
   *
   * @param array<string, mixed> $email
   *   As DecisionEmail builds it, with at least a subject.
   */
  protected function email(NodeInterface $review, NodeInterface $repo, string $key, array $email): void {
    // A reply starts a conversation with the reviewer, not the site.
    $reviewer = $this->reviewer($review);
    $sent = $this->notifier->sendReviewEmail($repo, $key, $email, $reviewer?->getEmail() ?: NULL);
    $owner = $repo->getOwner();
    $this->loggerFactory->get('ood_software')->info('Review @rid: @key email "@subject" @result to the owner of repo @repo.', [
      '@rid' => $review->id(),
      '@key' => $key,
      '@subject' => (string) $email['subject'],
      '@result' => $sent ? 'sent' : 'NOT sent',
      '@repo' => $repo->id(),
    ]);
    if ($sent) {
      // A repo whose owner was deleted belongs to the anonymous user.
      $this->messenger->addStatus($this->t('Emailed @name.', ['@name' => $repo->getOwnerId() ? $owner->getDisplayName() : $this->t('the contributor')]));
    }
    else {
      $this->messenger->addWarning($this->t('The email to the contributor could not be sent; see the site log.'));
    }
  }

  /**
   * The decision email as it would go out now, for the confirm page.
   *
   * Built from the same parts as send(), or update() when $update, and
   * rendered as hook_mail() renders it, so the preview is what the
   * contributor gets (appverse-planning#52, #56).
   *
   * @return array{to: string, reply_to: string, subject: string, body: array<int, \Drupal\Component\Render\MarkupInterface|string>, contributor: string}|null
   *   NULL without a repo.
   */
  public function previewDecision(NodeInterface $review, bool $update = FALSE): ?array {
    $repo = $review->get('field_arv_repo')->entity;
    if (!$repo instanceof NodeInterface) {
      return NULL;
    }
    $response = (string) ($review->get('field_arv_contributor_response')->value ?? '');
    // An update keeps the round's first was-live, as applyUpdate() does.
    $wasLive = $update ? (self::sent($review)['was_live'] ?? $repo->isPublished()) : $repo->isPublished();
    $email = $update
      ? $this->composeUpdate($review, $repo, $response, $wasLive)
      : $this->composeDecision($review, $repo, $response, $wasLive);
    // A repo whose owner was deleted belongs to the anonymous user.
    $owner = $repo->getOwnerId() ? $repo->getOwner() : NULL;
    $rendered = DecisionEmail::render($email, $owner ? $owner->getPreferredLangcode() : 'en');
    return [
      'to' => $owner ? (string) $owner->getEmail() : '',
      // Without the reviewer's address, replies go to the site's.
      // Falls back to the Hub's address, not the active domain's (D8-2891).
      'reply_to' => (string) ($this->reviewer($review)?->getEmail() ?: (_ood_software_mail_sender()[1] ?? $this->configFactory->get('system.site')->get('mail'))),
      'subject' => $rendered['subject'],
      'body' => $rendered['body'],
      'contributor' => $this->people($review, $repo)['contributor'],
    ];
  }

  /**
   * The decision email for a review, before anything moves.
   *
   * @return array<string, mixed>
   *   As DecisionEmail::decision() builds it.
   */
  protected function composeDecision(NodeInterface $review, NodeInterface $repo, string $response, bool $wasLive): array {
    return DecisionEmail::decision(
      $this->siteName(), (string) $repo->label(), $this->appDecisions($review), $this->appNames($review), $response, $wasLive,
      $this->people($review, $repo), $this->links($review, $repo),
    );
  }

  /**
   * The updated decision's email: the decision email, said as an update so
   * the contributor is not left with two emails that seem to disagree
   * (appverse-planning#56).
   *
   * @return array<string, mixed>
   *   As DecisionEmail::decision() builds it.
   */
  protected function composeUpdate(NodeInterface $review, NodeInterface $repo, string $response, bool $wasLive): array {
    $email = $this->composeDecision($review, $repo, $response, $wasLive);
    $sent = self::sent($review);
    $oldAt = (int) $review->get('field_arv_decision_sent_at')->value;
    $email['subject'] = $this->t('Updated: @subject', ['@subject' => $email['subject']]);
    // After the greeting, before the decision.
    array_splice($email['blocks'], 1, 0, [['p', $this->t('This updates the decision sent on @date (@decision) and replaces it.', [
      '@date' => $this->dateFormatter->format($oldAt, 'custom', 'M j, Y'),
      '@decision' => ReviewProgress::DECISION_LABELS[ReviewProgress::strictestDecision(array_values($sent['apps'] ?? []))] ?? '',
    ])]]);
    return $email;
  }

  /**
   * The email as sent, rendered in the contributor's language, to store.
   *
   * Its blocks hold translatable markup, which does not survive json_encode,
   * so what is stored is the rendered subject and body (appverse-planning#56).
   *
   * @param array<string, mixed> $email
   *   As DecisionEmail::decision() builds it.
   *
   * @return array{subject: string, html: string}
   */
  protected function renderSent(array $email, NodeInterface $repo): array {
    // A repo whose owner was deleted belongs to the anonymous user.
    $owner = $repo->getOwnerId() ? $repo->getOwner() : NULL;
    $rendered = DecisionEmail::render($email, $owner ? $owner->getPreferredLangcode() : 'en');
    return ['subject' => $rendered['subject'], 'html' => implode('', array_map('strval', $rendered['body']))];
  }

  /**
   * The reviewer the email names and replies go to: whoever sent the
   * decision, or the current user before one is recorded.
   */
  protected function reviewer(NodeInterface $review): ?UserInterface {
    $sender = $review->hasField('field_arv_decision_sent_by') ? $review->get('field_arv_decision_sent_by')->entity : NULL;
    if ($sender instanceof UserInterface) {
      return $sender;
    }
    $current = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    return $current instanceof UserInterface && !$current->isAnonymous() ? $current : NULL;
  }

  /**
   * The names the email uses for the contributor and the reviewer.
   *
   * @return array{contributor: string, reviewer: string}
   */
  protected function people(NodeInterface $review, NodeInterface $repo): array {
    // A repo whose owner was deleted belongs to the anonymous user.
    return [
      'contributor' => $repo->getOwnerId() ? (string) $repo->getOwner()->getDisplayName() : '',
      'reviewer' => (string) ($this->reviewer($review)?->getDisplayName() ?? ''),
    ];
  }

  /**
   * The site name these emails are branded with (D8-2891).
   *
   * The Hub's own name, not the active domain's: under cron there is no
   * request to negotiate a domain from, so ambient system.site resolves to
   * the default domain and the subject and body read ACCESS Support.
   */
  protected function siteName(): string {
    [$name] = _ood_software_mail_sender();
    return $name;
  }

  /**
   * The links a review email carries.
   *
   * @return array<string, string>
   */
  protected function links(NodeInterface $review, NodeInterface $repo): array {
    return [
      'review' => _ood_software_mail_url(Url::fromRoute('ood_software.review_page', ['node' => $review->id()])->toString()),
      'hub' => _ood_software_mail_url('/user/' . $repo->getOwnerId() . '/my-appverse'),
      'catalog' => _ood_software_repo_catalog_url($repo),
    ];
  }

  /**
   * Verdict paragraph id => its duplicate-check outcome (DuplicateCheck), or
   * NULL where none is recorded.
   *
   * @return array<string, string|null>
   */
  public function appDuplicateChecks(NodeInterface $review): array {
    $outcomes = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $outcomes[(string) $verdict->id()] = $verdict->hasField('field_rvv_duplicate') ? $verdict->get('field_rvv_duplicate')->value : NULL;
    }
    return $outcomes;
  }

  /**
   * Verdict paragraph id => its decision.
   *
   * @return array<string, string|null>
   */
  public function appDecisions(NodeInterface $review): array {
    $decisions = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $decisions[(string) $verdict->id()] = $verdict->get('field_rvv_conclusion')->value;
    }
    return $decisions;
  }

  /**
   * Verdict paragraph id => the app it decides, where it names one.
   *
   * @return array<string, \Drupal\node\NodeInterface>
   */
  public function appNodes(NodeInterface $review): array {
    $apps = [];
    foreach ($review->hasField('field_arv_verdicts') ? $review->get('field_arv_verdicts')->referencedEntities() : [] as $verdict) {
      $app = $verdict->get('field_rvv_app_ref')->entity;
      if ($app instanceof NodeInterface) {
        $apps[(string) $verdict->id()] = $app;
      }
    }
    return $apps;
  }

  protected function publishReview(NodeInterface $review): void {
    $storage = $this->entityTypeManager->getStorage('node');
    foreach (['draft' => ['in_review', 'published'], 'in_review' => ['published']][$review->get('moderation_state')->value ?? ''] ?? [] as $state) {
      $fresh = $storage->loadUnchanged($review->id());
      $fresh->set('moderation_state', $state);
      $this->saveRevision($fresh, sprintf('Review page: moved to %s by %s', $state, $this->currentUser->getDisplayName()));
    }
  }

  /**
   * Publishes a repo or an app from its latest revision, as the hub's publish
   * does, so in-flight edits are what go live.
   */
  protected function publishNode(NodeInterface $node, string $log): bool {
    // Already live: nothing to move, and a published-to-published save of a
    // repo would send the publish email again. A live node with a review
    // pending on top is not done, though: its default revision is published
    // but the accepted content is the forward revision, which would stay
    // "Published, review pending" and queued for review (D8-2882). Any forward
    // revision counts, one sent back as well as one in review. The save
    // below carries the suppress flag, so no second publish email goes out.
    if ($node->isPublished() && _ood_software_pending_state($node) === NULL) {
      return FALSE;
    }
    $fresh = $this->latestRevision($node);
    if (!$fresh instanceof NodeInterface || !$this->canMove($fresh, 'published')) {
      return FALSE;
    }
    $fresh->set('moderation_state', 'published');
    // The decision email replaces the repo's "published" email. The flag is
    // read at runtime by hook_node_update(); it is not a field.
    // @phpstan-ignore-next-line
    $fresh->_ood_software_suppress_notifications = TRUE;
    $this->saveRevision($fresh, $log);
    $this->messenger->addStatus($this->t('Published @title.', ['@title' => $fresh->label()]));
    return TRUE;
  }

  /**
   * Moves an app to needs_adjustment or declined; one that cannot move from
   * where it is (a draft app is not live) stays.
   *
   * Built on the newest revision so the contributor's edits carry. A new app
   * becomes needs_adjustment or declined outright; a live one gets a forward
   * revision and stays in the catalog (D8-2882).
   */
  protected function moveNode(NodeInterface $node, string $state, string $log): void {
    $fresh = $this->latestRevision($node);
    if (!$fresh instanceof NodeInterface || !$this->canMove($fresh, $state)) {
      return;
    }
    $fresh->set('moderation_state', $state);
    $this->saveRevision($fresh, $log);
    $this->messenger->addStatus($state === 'declined'
      ? $this->t('Declined @title.', ['@title' => $fresh->label()])
      : $this->t('Sent @title back for changes.', ['@title' => $fresh->label()]));
  }

  /**
   * Moves the repo to needs_adjustment or declined.
   *
   * As the hub's request changes does: the response becomes the revision log
   * (the hub card's feedback). The decision email replaces the transition's
   * own.
   *
   * A decision only affects what is under review (D8-2882). The move is made
   * on the newest revision, so the contributor's pending edits go back to
   * them with the notes, and a live repo stays published on its live revision
   * because these states are not default revisions. The member apps follow
   * to draft only if the repo actually left the catalog, which a decision no
   * longer does; the path stays for safety.
   */
  protected function moveRepo(NodeInterface $repo, string $state, string $response, string $cascadeLog): void {
    $latest = $this->latestRevision($repo);
    // save() does not validate the transition, so check it here: a repo
    // already sent back (needs_adjustment) cannot move again until it is
    // re-submitted.
    if (!$latest instanceof NodeInterface || !$this->canMove($latest, $state)) {
      $this->messenger->addWarning($this->t('The decision was recorded, but @title stays @from: it cannot move to @to from there.', [
        '@title' => $repo->label(),
        '@from' => $latest?->get('moderation_state')->value ?? $repo->get('moderation_state')->value,
        '@to' => $state,
      ]));
      return;
    }
    $wasPublished = $repo->isPublished();
    $latest->set('moderation_state', $state);
    // A runtime flag hook_node_update() reads; not a field.
    // @phpstan-ignore-next-line
    $latest->_ood_software_suppress_notifications = TRUE;
    $this->saveRevision($latest, $response);
    if ($wasPublished) {
      $default = $this->entityTypeManager->getStorage('node')->loadUnchanged($repo->id());
      if ($default instanceof NodeInterface && !$default->isPublished()) {
        $count = $this->repoMemberApps->cascadeModeration($repo, 'draft', [], $cascadeLog, TRUE);
        if ($count > 0) {
          $this->messenger->addStatus($this->t('Also unpublished @count member apps under @title.', ['@count' => $count, '@title' => $repo->label()]));
        }
      }
    }
  }

  /**
   * Whether the node's workflow allows moving it to $state from where it is.
   */
  protected function canMove(NodeInterface $node, string $state): bool {
    $workflow = $this->moderationInformation->getWorkflowForEntity($node)?->getTypePlugin();
    $from = (string) ($node->get('moderation_state')->value ?? '');
    return $workflow && $workflow->hasState($from) && $workflow->hasState($state)
      && $workflow->getState($from)->canTransitionTo($state);
  }

  /**
   * Saves a node the decision moves: an app or a repo as a new revision with
   * a log message, the review in place (ReviewSaver).
   */
  protected function saveRevision(NodeInterface $node, string $message): void {
    if ($node->bundle() === 'appverse_review') {
      $this->reviewSaver->save($node, $message);
      return;
    }
    $node->setNewRevision(TRUE);
    $node->setRevisionUserId((int) $this->currentUser->id());
    $node->setRevisionCreationTime($this->time->getCurrentTime());
    $node->setRevisionLogMessage($message);
    $node->setValidationRequired(FALSE);
    $node->save();
  }

}
