<?php

namespace Drupal\ood_software\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\UrlHelper;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Drupal\ood_software\Service\AppverseReviewService;
use Drupal\ood_software\Service\AppverseStates;
use Drupal\ood_software\Service\RepoSyncService;
use Drupal\ood_software\Service\RepoMemberApps;
use Drupal\ood_software\Service\RepoNotificationService;
use Drupal\ood_software\Service\RepoProgress;
use Drupal\ood_software\Service\RepoStates;
use Drupal\ood_software\Service\ReviewAssignment;
use Drupal\ood_software\Plugin\GitHubService;

/**
 * Controller for the Appverse Maintenance Hub action routes.
 *
 * Handles Re-sync, publish/unpublish toggles, moderation transitions
 * (send-for-review and admin publish), and legacy-path redirects.
 */
final class AppverseHubController extends ControllerBase {

  public function __construct(
    protected RepoSyncService $repoSync,
    protected GitHubService $github,
    protected TimeInterface $time,
    protected ModerationInformationInterface $moderationInformation,
    protected RequestStack $requestStack,
    protected RepoMemberApps $repoMemberApps,
    protected AppverseReviewService $reviewService,
    protected ReviewAssignment $reviewAssignment,
    protected RepoNotificationService $notifier,
    protected RepoProgress $repoProgress,
    protected RepoStates $repoStates,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('ood_software.repo_sync'),
      $container->get('ood_software.gh'),
      $container->get('datetime.time'),
      $container->get('content_moderation.moderation_information'),
      $container->get('request_stack'),
      $container->get('ood_software.repo_member_apps'),
      $container->get('ood_software.review_dispatcher'),
      $container->get('ood_software.review_assignment'),
      $container->get('ood_software.repo_notifier'),
      $container->get('ood_software.repo_progress'),
      $container->get('ood_software.repo_states'),
    );
  }

  /**
   * Access callback: owner of the node, or admin.
   *
   * Used by routes that contributors can act on for their own content.
   */
  public function ownerOrAdminAccess(AccountInterface $account, NodeInterface $node): AccessResult {
    if ($account->hasPermission('administer appverse content')) {
      return AccessResult::allowed()->cachePerUser()->addCacheableDependency($node);
    }
    if ($account->id() == $node->getOwnerId()) {
      return AccessResult::allowed()->cachePerUser()->addCacheableDependency($node);
    }
    return AccessResult::forbidden('Only the owner or an admin may act on this node.')
      ->cachePerUser()
      ->addCacheableDependency($node);
  }

  /**
   * Re-sync a Repo from GitHub.
   *
   * Route: POST /appverse/repo/{node}/resync
   *
   * Behavior contract (matches spec):
   *  - On success: refreshed Repo saved by the service; status
   *    message reports apps-refreshed + apps-removed counts.
   *  - On failure: field_repo_validation_st='stale_invalid'; error
   *    appended to field_repo_validation_er (capped at last 10);
   *    field_repo_last_synced still updated.
   */
  public function resync(NodeInterface $node): Response {
    if ($node->bundle() !== 'appverse_repo') {
      throw new \InvalidArgumentException('Resync requires an appverse_repo node.');
    }

    $repoUrl = $node->get('field_repo_url')->first()?->getValue()['uri'] ?? NULL;
    if (empty($repoUrl)) {
      $this->messenger()->addError($this->t('Cannot re-sync: this Repo has no repo URL.'));
      return $this->redirectToHub();
    }

    // Snapshot existing member-app count before sync for the
    // "N apps refreshed, M removed" message.
    $beforeAppIds = $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'appverse_app')
      ->condition('field_appverse_repo', $node->id())
      ->execute();
    $appsBefore = count($beforeAppIds);

    try {
      if (!$this->github->parseUrl($repoUrl)) {
        throw new \RuntimeException('Repo URL is invalid.');
      }
      // parseUrl() already calls fetchRepoData() internally.

      $repoMetadata = [
        'stars' => $this->github->getStars(),
        'lastCommittedDate' => $this->github->getLastComittedDate(),
        'organization' => $this->github->getOrganization(),
        'description' => $this->github->getDescription(),
        'readme' => $this->github->getReadme(),
        'license' => $this->github->getLicense(),
        'licenseLink' => $this->github->getLicenseLink(),
        'isArchived' => $this->github->getIsArchived(),
      ];

      $appverseYml = $this->github->getAppverseYmlText();

      // Detect a shape-change before sync: if the existing Repo is
      // declared (had appverse.yml) but the repo no longer has it, the
      // Repo morphs to inferred shape. Warn the user — this isn't
      // an error but it's a significant state change worth highlighting.
      $existingShape = $node->get('field_repo_shape')->value ?? NULL;
      if ($existingShape === 'declared' && empty($appverseYml)) {
        $this->messenger()->addWarning($this->t(
          '@title is morphing from a Declared Repo to an Inferred (single-app) Repo — the repo no longer has appverse.yml. If this is unintentional, revert the appverse.yml change in your repo and re-sync.',
          ['@title' => $node->label()]
        ));
      }

      $parsedRootYml = $appverseYml !== NULL ? (\Drupal\Component\Serialization\Yaml::decode($appverseYml) ?: []) : [];
      $parsedRootYml = is_array($parsedRootYml) ? $parsedRootYml : [];

      // Always call resolveRepo first so repo-level fields
      // (field_repo_validation_st, field_repo_last_synced,
      // field_repo_unresolved_tags, field_repo_tags, etc.) are written
      // before any per-app batch ops run. This mirrors
      // AddRepoForm::submitDeclared, which calls resolveRepo inline BEFORE
      // calling the helper. The helper's own no-apps fallback also calls
      // resolveRepo, so only delegate to it for the multi-app (apps[]) case
      // where the batch progress bar is needed — single-app and inferred
      // repos are handled entirely by resolveRepo here.
      $this->repoSync->resolveRepo($repoUrl, $appverseYml, $repoMetadata);

      // Reload — resolveRepo saved repo-level fields; in-memory $node is stale.
      $fresh = $this->entityTypeManager()->getStorage('node')->load($node->id());
      $title = $fresh ? $fresh->label() : $node->label();
      $freshValidationSt = $fresh ? ($fresh->get('field_repo_validation_st')->value ?? NULL) : NULL;

      if ($freshValidationSt === 'stale_invalid') {
        // applyDeclared hit an early-return validation branch (parse error,
        // non-mapping yaml, bad min_version). No apps will be synced.
        $this->messenger()->addError($this->t(
          'Re-sync of @title failed validation. See the Repo node for details.',
          ['@title' => $title]
        ));
        return $this->redirectToHub();
      }

      $hasApps = !empty($parsedRootYml['apps']) && is_array($parsedRootYml['apps']);
      if ($hasApps) {
        // Declared multi-app repo: sync the member apps via Batch API. We must
        // RETURN batch_process() so the batch actually runs — batch_set() alone
        // registers a batch that a plain controller redirect would silently
        // drop (the apps would never sync, even though resolveRepo already
        // refreshed the repo-level fields). batch_process() runs the queued
        // per-app ops (with a progress bar for large monorepos) and redirects
        // to the given URL when finished; _ood_software_batch_repo_synced
        // reports the "synced N apps" message.
        _ood_software_resync_repo_batch((int) $node->id(), $repoUrl, $appverseYml, $repoMetadata, $parsedRootYml);
        return batch_process($this->hubRedirectUrl());
      }

      // Declared single-app repo. resolveRepo()/applyDeclared() wrote only
      // repo-level fields; the member app's declared metadata is applied ONLY
      // by applyDeclaredSingleApp(). Mirrors AddRepoForm::submitDeclared().
      if ($appverseYml !== NULL && $this->rootDeclaresSingleApp($parsedRootYml)) {
        $fresh = $fresh ?? $node;
        $this->repoSync->applyDeclaredSingleApp(
          $fresh,
          $parsedRootYml,
          [
            'manifestYml' => NULL,
            'appverseYml' => NULL,
            'readme' => $this->github->getReadme() ?? '',
          ],
          $repoUrl,
          $repoMetadata,
        );
        $this->messenger()->addStatus($this->t('Re-synced @title.', ['@title' => $title]));
        return $this->redirectToHub();
      }

      // Inferred repo: resolveRepo already synced the one app (applyInferred).
      $this->messenger()->addStatus($this->t('Re-synced @title.', ['@title' => $title]));
    }
    catch (\Throwable $e) {
      $now = $this->time->getCurrentTime();

      // Read existing error strings (string_long multi-value field).
      $existingErrors = [];
      if ($node->hasField('field_repo_validation_er')) {
        foreach ($node->get('field_repo_validation_er') as $item) {
          $value = $item->value ?? NULL;
          if (is_string($value) && $value !== '') {
            $existingErrors[] = $value;
          }
        }
      }
      $existingErrors[] = sprintf('[%s] %s', date('Y-m-d H:i:s', $now), $e->getMessage());
      // Cap to last 10 so the field doesn't grow without bound.
      $existingErrors = array_slice($existingErrors, -10);

      $node->set('field_repo_validation_st', 'stale_invalid');
      // string_long multi-value: each entry needs the {value: '...'}
      // wrapper, matching the format used elsewhere in the sync service.
      $node->set('field_repo_validation_er', array_map(
        fn($msg) => ['value' => $msg],
        $existingErrors
      ));
      $node->set('field_repo_last_synced', $now);
      $node->save();

      $this->messenger()->addError($this->t('Re-sync failed: @msg', ['@msg' => $e->getMessage()]));
    }

    return $this->redirectToHub();
  }

  /**
   * Toggle a Repo's publish state.
   *
   * Route: POST /appverse/repo/{node}/unpublish
   *
   * Contributors can unpublish; only admins can republish.
   */
  public function toggleRepoPublish(NodeInterface $node): RedirectResponse {
    if ($node->bundle() !== 'appverse_repo') {
      throw new \InvalidArgumentException('Expected an appverse_repo node.');
    }

    $currentlyPublished = (bool) $node->isPublished();
    $isAdmin = $this->currentUser()->hasPermission('administer appverse content');

    if ($currentlyPublished) {
      // Unpublish: allowed for owner or admin.
      // appverse_repo uses content_moderation. setUnpublished()
      // alone won't stick because the workflow forces status from
      // moderation_state on save. Drive via the moderation field instead.
      $response = $this->applyTransition(
        $node,
        'draft',
        $this->t('Unpublished @title.', ['@title' => $node->label()])
      );
      // After successful unpublish, cascade-drop member apps to draft so
      // they don't outlive their parent in the catalog. Symmetric with
      // cascadePublishToMemberApps on first publish.
      $verify = $this->entityTypeManager()->getStorage('node')->loadUnchanged($node->id());
      if ($verify && $verify->get('moderation_state')->value === 'draft') {
        $this->cascadeUnpublishMemberApps($verify);
      }
      return $response;
    }
    else {
      // Republish: admin only.
      // NOTE: this route's access callback (ownerOrAdminAccess) allows
      // owner-or-admin to invoke it. The asymmetric admin-only republish
      // rule is enforced HERE in the controller body, not at the route
      // level, because contributors CAN call this endpoint to unpublish
      // their own Repos (just not republish them).
      if (!$isAdmin) {
        $this->messenger()->addError($this->t('Only an admin can republish a Repo.'));
        return $this->redirectToHub();
      }
      return $this->applyTransition(
        $node,
        'published',
        $this->t('Published @title.', ['@title' => $node->label()])
      );
    }
  }

  /**
   * Toggle an App's publish state.
   *
   * Route: POST /appverse/app/{node}/unpublish
   *
   * Contributors can toggle App-level state both ways within a published
   * Repo. When the parent Repo is unpublished, the App-level
   * toggle still works but the cache cascade hides the App until the
   * Repo is republished.
   */
  public function toggleAppPublish(NodeInterface $node): RedirectResponse {
    if ($node->bundle() !== 'appverse_app') {
      throw new \InvalidArgumentException('Expected an appverse_app node.');
    }

    // App-level toggle when parent Repo is unpublished — no
    // visible effect because the cache cascade hides the App
    // regardless. Allow the toggle (it's the user's data) but warn.
    $parent = $node->get('field_appverse_repo')->entity ?? NULL;
    if ($parent instanceof NodeInterface && !$parent->isPublished()) {
      $this->messenger()->addWarning($this->t(
        '@title is in an unpublished Repo — App-level status has no effect on visibility until the Repo is republished.',
        ['@title' => $node->label()]
      ));
    }

    // Publishing is the review's call: an unpublished app may be one it sent
    // back or declined. A contributor may only take their app down
    // (appverse-planning#61 lets them put back what the review accepted).
    $wasPublished = $node->isPublished();
    if (!$wasPublished && !$this->currentUser()->hasPermission('administer appverse content')) {
      $this->messenger()->addError($this->t('Only a reviewer can publish @title.', ['@title' => $node->label()]));
      return $this->redirectToHub();
    }

    // appverse_app uses content_moderation. setPublished() alone won't
    // stick because the workflow forces status from moderation_state on
    // save. Drive the toggle via the moderation field instead: publish
    // → 'published', unpublish → 'draft'.
    $newState = $wasPublished ? 'draft' : 'published';
    $message = $wasPublished
      ? $this->t('Unpublished @title.', ['@title' => $node->label()])
      : $this->t('Published @title.', ['@title' => $node->label()]);
    return $this->applyTransition($node, $newState, $message);
  }

  /**
   * Trigger a content_moderation transition on a Repo or App.
   *
   * Centralizes the workflow API call so all four transition routes
   * share one implementation. The transition's role permissions are
   * enforced by Drupal's content_moderation module — this method does
   * the access check (owner-or-admin) on the node itself, then lets
   * content_moderation refuse if the role lacks the transition.
   *
   * Implementation note: this uses the direct field-set approach
   * (set('moderation_state', $newState) + save()). That works because
   * content_moderation's pre-save hooks intercept the save and validate
   * the transition. If smoke-testing reveals that transition guards
   * aren't firing, fall back to the explicit transition API via the
   * Workflow entity's type plugin.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The Repo or App to transition.
   * @param string $newState
   *   Target moderation state.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $statusMessage
   *   User-facing message on success. Pre-translated at the call site so
   *   potx string extraction sees a literal.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   */
  protected function applyTransition(NodeInterface $node, string $newState, \Drupal\Core\StringTranslation\TranslatableMarkup $statusMessage): RedirectResponse {
    if (!$node->hasField('moderation_state')) {
      $this->messenger()->addError($this->t('This content type has no moderation workflow.'));
      return $this->redirectToHub();
    }

    try {
      // Pick the right source revision so content_moderation routes the
      // transition correctly:
      //  - When the target state is non-published (draft / archived /
      //    needs_adjustment / ready_for_review): transition the DEFAULT
      //    revision. Saving from a forward-draft revision produces
      //    another forward draft and never demotes the published default.
      //  - When the target state is published: transition the LATEST
      //    revision so any in-flight draft edits are what get published.
      //    $node is the default revision (route upcasting), so for a live
      //    node with a ready_for_review revision pending this is the step
      //    that makes the pending content the live content; saving the
      //    default would discard the review (D8-2882).
      $storage = $this->entityTypeManager()->getStorage('node');
      $workflow = $this->moderationInformation->getWorkflowForEntity($node);
      $targetState = $workflow ? $workflow->getTypePlugin()->getState($newState) : NULL;
      $isPublishedTarget = $targetState instanceof ContentModerationState && $targetState->isPublishedState();

      // A live node whose update was sent back or declined keeps that update
      // on a forward revision; moving it on (to ready_for_review) must carry
      // the contributor's edits, so that too starts from the latest revision
      // (D8-2882). The explicit Unpublish still starts from the default one.
      $fromLatest = $isPublishedTarget
        || (!($targetState instanceof ContentModerationState && $targetState->isDefaultRevisionState())
          && in_array(_ood_software_pending_state($node), ['needs_adjustment', 'declined'], TRUE));

      if ($fromLatest) {
        $latestVid = $storage->getLatestRevisionId($node->id());
        $fresh = $latestVid
          ? $storage->loadRevision($latestVid)
          : $storage->loadUnchanged($node->id());
      }
      else {
        $fresh = $storage->loadUnchanged($node->id());
      }
      assert($fresh instanceof NodeInterface);
      $fresh->set('moderation_state', $newState);
      $fresh->setNewRevision(TRUE);
      // Clear the validation-required flag that content_moderation can set on
      // a moderation_state transition. We aren't going through a form here, so
      // there's no #validate chain that would call $fresh->validate() — and
      // Drupal 10.2+ throws EntityStorageException when save() runs with
      // validationRequired=TRUE but no recent validate(). The transition is
      // gated upstream (workflow permission check + custom_access route
      // requirement); skipping the implicit re-validate is safe here.
      $fresh->setValidationRequired(FALSE);
      $fresh->save();

      // Verify against the default revision: the canonical row is what
      // determines whether the node is published in queries and the catalog.
      $verify = $storage->loadUnchanged($node->id());
      $actualState = $verify->get('moderation_state')->value;
      // A forward revision's state is not the default revision's, so check
      // the newest one when the target is not a default-revision state.
      if ($fromLatest && !$isPublishedTarget) {
        $actualState = _ood_software_pending_state($verify) ?? $actualState;
      }
      if ($actualState !== $newState) {
        $this->messenger()->addError($this->t(
          'Transition refused: @title is still in @actual state. The workflow may not permit this move from @from to @to.',
          [
            '@title' => $verify->label(),
            '@actual' => $actualState,
            '@from' => $node->get('moderation_state')->value,
            '@to' => $newState,
          ]
        ));
      }
      else {
        $this->messenger()->addStatus($statusMessage);
      }
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Transition failed: @msg', ['@msg' => $e->getMessage()]));
    }

    return $this->redirectToHub();
  }

  /**
   * Contributor action: send for review.
   *
   * Routes: POST /appverse/repo/{node}/send-for-review
   *         POST /appverse/app/{node}/send-for-review
   *
   * The existing `send_for_review` workflow transition covers BOTH:
   * - draft → ready_for_review (initial submission)
   * - needs_adjustment → ready_for_review (resubmit after admin feedback)
   *
   * Allowed for owner or admin.
   */
  public function sendForReview(NodeInterface $node): RedirectResponse {
    // A live repo with apps sent back is re-submitted whole and stays live
    // (appverse-planning#48); it does not go through the transition below.
    // So does one awaiting the reviewer's Publish for its other apps, which
    // cannot move to ready_for_review again.
    if ($node->bundle() === 'appverse_repo' && ($node->isPublished()
      || (($node->get('moderation_state')->value ?? '') === 'ready_for_review' && $this->repoMemberApps->sentBackCount($node) > 0))) {
      return $this->resubmitLive($node);
    }
    $response = $this->applyTransition(
      $node,
      'ready_for_review',
      $this->t('Sent @title for review.', ['@title' => $node->label()])
    );

    // A review is a review of a Repo, so its member apps have to travel with
    // it. Without this the repo sat in ready_for_review while its apps stayed
    // in draft, and a reviewer opening the queue saw a repo whose apps claimed
    // not to be submitted (D8-2881). Mirrors the cascades adminPublish(),
    // requestChanges() and unpublish() already perform.
    if ($node->bundle() === 'appverse_repo') {
      $verify = $this->entityTypeManager()->getStorage('node')->loadUnchanged($node->id());
      if ($verify && $verify->get('moderation_state')->value === 'ready_for_review') {
        $this->cascadeSendMemberAppsForReview($verify);
      }
    }

    return $response;
  }

  /**
   * Cascade a Repo's send-for-review to its member apps.
   *
   * Only apps still in draft or needs_adjustment move; an app already in
   * ready_for_review or published is left alone, so a resubmission does not
   * drag a published app back out of the catalog.
   */
  protected function cascadeSendMemberAppsForReview(NodeInterface $repo): void {
    $count = $this->repoMemberApps->cascadeModeration(
      $repo, 'ready_for_review',
      ['draft', 'needs_adjustment'],
      'Auto-sent for review via parent Repo.'
    );
    if ($count > 0) {
      $this->messenger()->addStatus($this->t(
        'Also sent @count member apps under @title for review.',
        ['@count' => $count, '@title' => $repo->label()]
      ));
    }
  }

  /**
   * Re-submits a live repo whose apps were sent back (appverse-planning#48).
   *
   * One commit gives one automated check, so the whole repo is reviewed
   * again. The repo and its accepted apps stay live; the apps sent back
   * return to Ready for review. The run starts first, so a failed dispatch
   * moves nothing.
   */
  protected function resubmitLive(NodeInterface $repo): RedirectResponse {
    // A live repo whose own update was sent back or declined waits on a
    // forward revision (D8-2882); its default revision still says published.
    $ownHeldBack = in_array(_ood_software_pending_state($repo), ['needs_adjustment', 'declined'], TRUE);
    if (!$ownHeldBack && $this->repoMemberApps->sentBackCount($repo) === 0) {
      $this->messenger()->addError($this->t('No app in @title is waiting on changes, so there is nothing to re-submit.', ['@title' => $repo->label()]));
      return $this->redirectToHub();
    }
    $status = $repo->hasField('field_review_status') ? (string) ($repo->get('field_review_status')->value ?? '') : '';
    if (in_array($status, ['pending', 'in_progress'], TRUE)) {
      $this->messenger()->addWarning($this->t('A review of @title is already running.', ['@title' => $repo->label()]));
      return $this->redirectToHub();
    }
    if (!$this->reviewService->dispatchForNode($repo)) {
      $this->messenger()->addError($this->t('Could not start the review for @title. Please try again later.', ['@title' => $repo->label()]));
      return $this->redirectToHub();
    }
    // The sent-back apps moving to ready_for_review must not also queue the
    // live repo as a pending review: this method has already started the run
    // and is about to tell the reviewers (D8-2882).
    _ood_software_repo_review_sync_suspended(TRUE);
    try {
      if ($ownHeldBack) {
        $this->resubmitHeldBackRevision($repo);
      }
      $this->repoMemberApps->cascadeModeration($repo, 'ready_for_review', ['needs_adjustment'], 'Re-submitted with the repo.');
    }
    finally {
      _ood_software_repo_review_sync_suspended(FALSE);
    }
    $this->notifier->notifyResubmitted($repo);
    $this->messenger()->addStatus($repo->isPublished()
      ? $this->t('Re-submitted @title. A new review has started, and the apps already accepted stay live.', ['@title' => $repo->label()])
      : $this->t('Re-submitted @title. A new review of the whole repo has started.', ['@title' => $repo->label()]));
    return $this->redirectToHub();
  }

  /**
   * Moves a live repo's sent-back or declined update to ready_for_review.
   *
   * Built on the newest revision, so the contributor's edits go back into
   * review; ready_for_review is not a default-revision state, so the repo
   * stays live on its live revision. resubmitLive() has already started the
   * run and tells the reviewers, so this save is silent: the flag stops the
   * transition's own email and AI run in hook_node_update() (D8-2882).
   */
  protected function resubmitHeldBackRevision(NodeInterface $repo): void {
    $storage = $this->entityTypeManager()->getStorage('node');
    $latestId = $storage->getLatestRevisionId($repo->id());
    $latest = $latestId ? $storage->loadRevision($latestId) : NULL;
    if (!$latest instanceof NodeInterface) {
      return;
    }
    $latest->set('moderation_state', 'ready_for_review');
    $latest->setNewRevision(TRUE);
    $latest->setRevisionUserId((int) $this->currentUser()->id());
    $latest->setRevisionLogMessage('Re-submitted by ' . $this->currentUser()->getDisplayName());
    $latest->setValidationRequired(FALSE);
    // A runtime flag hook_node_update() reads; not a field.
    // @phpstan-ignore-next-line
    $latest->_ood_software_suppress_notifications = TRUE;
    $latest->save();
  }

  /**
   * Admin action: Recheck, run the automated check again.
   *
   * Route: POST /appverse/repo/{node}/re-review
   */
  public function reReview(NodeInterface $node): RedirectResponse {
    // Kept for existing links; the action itself no longer moves the app's
    // moderation state (from a published repo that used to demote it).
    return $this->runReview($node);
  }

  /**
   * Admin action: start an AI review of a repo, whatever its editorial state.
   *
   * Running the tool and moving the app to Ready for review are different
   * intents; this does only the first. The result is polled for by cron and
   * lands as an appverse_review node linked from the hub card.
   */
  /**
   * The hub card's "Assign to me": assigns the repo to the current reviewer,
   * taking it over from anyone else, or unassigns it when it is already
   * theirs (appverse-planning#33).
   */
  public function assignMe(NodeInterface $node): RedirectResponse {
    if ($node->bundle() !== 'appverse_repo') {
      $this->messenger()->addError($this->t('Only Repos can be assigned.'));
      return $this->redirectToHub();
    }
    $current = $this->reviewAssignment->assignee($node);
    $mine = $current && (int) $current->id() === (int) $this->currentUser()->id();
    if ($mine) {
      $this->reviewAssignment->assign($node, NULL);
      $this->messenger()->addStatus($this->t('You are no longer assigned to @title.', ['@title' => $node->label()]));
    }
    elseif ($this->reviewAssignment->assign($node, (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($current
        ? $this->t('You are now assigned to @title, taking over from @name.', ['@title' => $node->label(), '@name' => $current->getDisplayName()])
        : $this->t('You are now assigned to @title.', ['@title' => $node->label()]));
    }
    else {
      $this->messenger()->addError($this->t('You cannot be assigned: you must be an active user who does not own this repo.'));
    }
    return $this->redirectToHub();
  }

  /**
   * The hub card's reviewer picker: assigns any reviewer, or none.
   *
   * Classified before ReviewAssignment::assign() is called, since that
   * returns FALSE both for a refused uid and for no change. Answers JSON to
   * the card's in-place script (Accept: application/json) and redirects back
   * to the hub otherwise.
   */
  public function assignReviewer(NodeInterface $node, Request $request): Response {
    $raw = $request->request->get('uid', '');
    $raw = is_scalar($raw) ? trim((string) $raw) : '';
    $uid = $raw === '' ? NULL : (ctype_digit($raw) ? (int) $raw : -1);
    $current = $this->reviewAssignment->assignee($node);
    $currentUid = $current ? (int) $current->id() : NULL;

    if ($uid !== NULL && !$this->reviewAssignment->canBeAssigned($uid, $node)) {
      $result = 'refused';
      $message = (string) $this->t('That person cannot be assigned: they must be an active user who does not own this repo.');
    }
    elseif ($uid === $currentUid) {
      $result = 'unchanged';
      $message = (string) $this->t('Nothing changed.');
    }
    elseif ($this->reviewAssignment->assign($node, $uid)) {
      $result = 'assigned';
      // From here $current is the saved assignee, which is what the card
      // should now show.
      $current = $this->reviewAssignment->assignee($this->entityTypeManager()->getStorage('node')->loadUnchanged($node->id()) ?? $node);
      $message = (string) ($current
        ? $this->t('@name is now assigned to @title.', [
          '@name' => $current->getDisplayName(),
          '@title' => $node->label(),
        ])
        : $this->t('@title is now unassigned.', ['@title' => $node->label()]));
    }
    else {
      $result = 'refused';
      $message = (string) $this->t('That person cannot be assigned: they must be an active user who does not own this repo.');
    }

    if (in_array('application/json', $request->getAcceptableContentTypes(), TRUE)) {
      $response = new JsonResponse([
        'result' => $result,
        'assignee' => $current ? ['uid' => (int) $current->id(), 'name' => $current->getDisplayName()] : NULL,
        'message' => $message,
      ], $result === 'refused' ? 422 : 200);
      $response->headers->set('Cache-Control', 'no-store');
      return $response;
    }

    if ($result === 'refused') {
      $this->messenger()->addError($message);
    }
    else {
      $this->messenger()->addStatus($message);
    }
    return $this->redirectToHub();
  }

  /**
   * Whether the repo's latest revision has an automated check run in flight.
   *
   * @phpstan-impure
   */
  protected function runInFlight(NodeInterface $node): bool {
    return $this->reviewService->isRunInFlight($this->reviewService->latestRevision($node));
  }

  public function runReview(NodeInterface $node): RedirectResponse {
    if ($node->bundle() !== 'appverse_repo') {
      $this->messenger()->addError($this->t('Reviews are only available for Repos.'));
      return $this->redirectToHub();
    }
    $running = $this->t('An automated check for @title is already running.', ['@title' => $node->label()]);
    if ($this->runInFlight($node)) {
      $this->messenger()->addWarning($running);
      return $this->redirectToHub();
    }
    if ($this->reviewService->dispatchForNode($node)) {
      $this->messenger()->addStatus($this->t('Automated check started for @title. The result appears on this card when the run completes (a few minutes; up to fifteen for a full check).', ['@title' => $node->label()]));
    }
    elseif ($this->runInFlight($node)) {
      // Another request started a run between the check and the dispatch.
      $this->messenger()->addWarning($running);
    }
    else {
      $this->messenger()->addError($this->t('Could not start the automated check for @title. See the site log; a missing GitHub token is the usual cause.', ['@title' => $node->label()]));
    }
    return $this->redirectToHub();
  }

  /**
   * Admin action: publish a Repo or App.
   *
   * Routes: POST /appverse/repo/{node}/publish
   *         POST /appverse/app/{node}/publish
   *
   * Allowed only for users with 'administer appverse content' permission
   * (gated by adminOnlyAccess on the route).
   *
   * Cascade rule: on a Repo's FIRST publish (no prior revision in
   * the published state), this method also publishes every member App
   * still in draft / ready_for_review / needs_adjustment. Subsequent
   * republishes of a Repo that was previously published do NOT
   * cascade — apps are managed individually by then.
   */
  public function adminPublish(NodeInterface $node): RedirectResponse {
    // Detect first-publish BEFORE the transition runs.
    $isFirstPublish = $node->bundle() === 'appverse_repo'
      && $this->isFirstPublishOfRepo($node);

    $response = $this->applyTransition(
      $node,
      'published',
      $this->t('Published @title.', ['@title' => $node->label()])
    );

    // Only cascade on a successful first publish.
    if ($isFirstPublish) {
      $verify = $this->entityTypeManager()->getStorage('node')->loadUnchanged($node->id());
      if ($verify && $verify->get('moderation_state')->value === 'published') {
        $this->cascadePublishToMemberApps($verify);
      }
    }

    return $response;
  }

  /**
   * Check whether this Repo has never been in the 'published' state.
   *
   * Walks the revision log; returns TRUE if no prior revision had
   * moderation_state='published'. The current revision's state isn't
   * checked (we're called before applyTransition runs).
   */
  protected function isFirstPublishOfRepo(NodeInterface $repo): bool {
    $storage = $this->entityTypeManager()->getStorage('node');
    $vids = $storage->getQuery()
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition('nid', $repo->id())
      ->sort('vid')
      ->execute();
    foreach (array_keys($vids) as $vid) {
      $rev = $storage->loadRevision($vid);
      if ($rev instanceof NodeInterface && $rev->hasField('moderation_state') && $rev->get('moderation_state')->value === 'published') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Cascade-publish every member App in a non-published moderation state.
   *
   * Only used on a Repo's first publish, per the cascade rule
   * documented on adminPublish().
   */
  protected function cascadePublishToMemberApps(NodeInterface $repo): void {
    $count = $this->repoMemberApps->cascadeModeration(
      $repo, 'published',
      ['draft', 'ready_for_review', 'needs_adjustment'],
      'Auto-published via parent Repo first-publish.'
    );

    if ($count > 0) {
      $this->messenger()->addStatus($this->t(
        'Also published @count member apps under @title.',
        ['@count' => $count, '@title' => $repo->label()]
      ));
    }
  }

  /**
   * Cascade-drop all currently-published member apps to draft.
   *
   * Mirror of cascadePublishToMemberApps. Triggered when a Repo
   * transitions out of 'published' so member apps don't outlive their
   * parent in the catalog (the catalog filters by status; an orphan
   * "published" app would still appear).
   */
  protected function cascadeUnpublishMemberApps(NodeInterface $repo): void {
    $count = $this->repoMemberApps->cascadeModeration(
      $repo, 'draft', [], 'Auto-unpublished via parent Repo.', TRUE
    );
    if ($count > 0) {
      $this->messenger()->addStatus($this->t(
        'Also unpublished @count member apps under @title.',
        ['@count' => $count, '@title' => $repo->label()]
      ));
    }
  }

  /**
   * Access to the hub's repo Publish and Request changes routes.
   *
   * Admin only, and only for a repo without a review: one with a review is
   * decided on its review page, where the decision moves the repo and the
   * review together. The hub hides these actions then, and the routes refuse
   * too, since they can be opened by URL (appverse-planning#50).
   */
  public function adminWithoutReviewAccess(AccountInterface $account, NodeInterface $node): AccessResult {
    // A review can appear at any time, so the result is not cached.
    if (_ood_software_repo_has_review($node)) {
      return AccessResult::forbidden('This repo is decided on its review page.')->setCacheMaxAge(0);
    }
    return $this->adminOnlyAccess($account, $node)->setCacheMaxAge(0);
  }

  /**
   * Admin-only access callback for publish + request_adjustment routes.
   */
  public function adminOnlyAccess(AccountInterface $account, NodeInterface $node): AccessResult {
    return AccessResult::allowedIfHasPermission($account, 'administer appverse content')
      ->cachePerUser()
      ->addCacheableDependency($node);
  }

  /**
   * Access to a review's decision, publish and recheck routes.
   *
   * Reviewers and the repo's assigned reviewer (D8-3095).
   */
  public function reviewAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    if ($node->bundle() !== 'appverse_review') {
      return AccessResult::forbidden('Not a review.')->addCacheableDependency($node);
    }
    return $this->reviewAssignment->canReview($account, $node);
  }

  /**
   * Access callback for the review-status and run-review endpoints.
   *
   * Reviewers and the repo's assigned reviewer, repos only (D8-3095).
   */
  public function reviewerRepoAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    if ($node->bundle() !== 'appverse_repo') {
      return AccessResult::forbidden('Not a repo.')->addCacheableDependency($node);
    }
    return $this->reviewAssignment->canReview($account, $node);
  }

  /**
   * Access callback for changing a repo's reviewer: admins, repos only.
   */
  public function assignerRepoAccess(AccountInterface $account, NodeInterface $node): AccessResult {
    if ($node->bundle() !== 'appverse_repo') {
      return AccessResult::forbidden('Not a repo.')->addCacheableDependency($node);
    }
    return $this->adminOnlyAccess($account, $node);
  }

  /**
   * Access callback for turning a review down: the repo's assignee alone.
   */
  public function assigneeRepoAccess(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    $assignee = $node->bundle() === 'appverse_repo' ? $this->reviewAssignment->assignee($node) : NULL;
    return AccessResult::allowedIf($account->isAuthenticated() && $assignee !== NULL && (int) $assignee->id() === (int) $account->id())
      ->cachePerUser()
      ->addCacheableDependency($node);
  }

  /**
   * Where a repo's automated check run stands, as JSON for the page's poller.
   *
   * Reviewers only. With ?check=github the run is first checked against
   * GitHub (throttled and locked in the service), so a page that is open
   * learns of a finished run without waiting for cron.
   */
  public function reviewStatus(NodeInterface $node, Request $request): JsonResponse {
    if ($request->query->get('check') === 'github') {
      $this->reviewService->pollRepo($node);
    }
    $latest = $this->reviewService->latestRevision($node);
    $reviewId = $this->reviewService->latestReviewId($node);
    $reviewUrl = $reviewId !== NULL
      ? Url::fromRoute('ood_software.review_page', ['node' => $reviewId])->toString()
      : NULL;

    $status = $latest->hasField('field_review_status') && !$latest->get('field_review_status')->isEmpty()
      ? (string) $latest->get('field_review_status')->value
      : NULL;
    $inFlight = $this->reviewService->isRunInFlight($latest);
    $states = $this->repoStates->forRepo($latest);
    $response = new JsonResponse([
      'in_flight' => $inFlight,
      'status' => $status,
      'latest_review' => $reviewId,
      'latest_review_url' => $reviewUrl,
      'detail_label' => RepoStates::detailLabel($states, $status, $inFlight),
      'review_label' => AppverseStates::reviewLabel($states['review']),
      'review_modifier' => AppverseStates::modifier($states['review']),
      'review_url' => $reviewUrl,
    ]);
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

  /**
   * Redirect /user/{user}/my-apps → /user/{user}/my-appverse.
   */
  public function redirectFromLegacy(UserInterface $user): RedirectResponse {
    return new RedirectResponse('/user/' . $user->id() . '/my-appverse', 301);
  }

  /**
   * Redirect /appverse/manage-apps → /appverse/manage-repos.
   */
  public function redirectFromLegacyManageApps(): RedirectResponse {
    return new RedirectResponse('/appverse/manage-repos', 301);
  }

  /**
   * Redirect back to whichever hub display the action came from.
   *
   * Honors Drupal's standard `destination` query param so an admin
   * acting on /appverse/manage-repos returns there, while a
   * contributor acting on their own hub returns to their own URL.
   * Falls back to the user's own hub if no destination is present.
   *
   * Defense against open-redirect:
   *  - Reject any externally-resolving URL (UrlHelper::isExternal).
   *  - Reject paths containing `..` (relative-path escapes).
   *  - Use strict prefix matching with a terminating char so
   *    `/appverse/manage-repos-evil` doesn't pass.
   */
  protected function redirectToHub(): RedirectResponse {
    return new RedirectResponse($this->hubRedirectUrl());
  }

  /**
   * Whether a parsed root appverse.yml (with no apps[]) describes one app.
   *
   * SHAPE 1 single-app repos declare top-level app metadata instead of an
   * apps[] list. Any of software / app_type / title / description at the root
   * is the signal that the contributor meant to register one app here.
   * Mirrors AddRepoForm::rootDeclaresSingleApp() so resync and submit agree on
   * what a single-app declared repo looks like.
   *
   * @param array<string, mixed> $parsedRootYml
   *   The decoded root appverse.yml mapping.
   */
  private function rootDeclaresSingleApp(array $parsedRootYml): bool {
    foreach (['software', 'app_type', 'title', 'description'] as $key) {
      if (isset($parsedRootYml[$key]) && $parsedRootYml[$key] !== '' && $parsedRootYml[$key] !== []) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The hub URL to return to after an action, as a string.
   *
   * Honors a validated `?destination=` (so an action triggered from
   * manage-repos returns there, my-appverse returns there), falling back to
   * the current user's own my-appverse page. Used both for plain redirects
   * and as the batch_process() finish URL.
   */
  protected function hubRedirectUrl(): string {
    $request = $this->requestStack->getCurrentRequest();
    $destination = $request->query->get('destination');

    if (is_string($destination) && $destination !== '') {
      // Reject if Drupal classifies as external (covers protocol-relative
      // URLs, absolute http(s) URLs, etc.).
      if (!UrlHelper::isExternal($destination)) {
        // Reject any path containing `..` to block relative-path escapes.
        if (!str_contains($destination, '..')) {
          // Strict prefix matching: the allowed prefix must be followed by
          // `/`, `?`, `#`, or end-of-string.
          $allowedPrefixes = [
            '/user/',
            '/appverse/manage-repos',
            '/appverse/review',
          ];
          foreach ($allowedPrefixes as $prefix) {
            if ($destination === $prefix || str_starts_with($destination, $prefix . '/') || str_starts_with($destination, $prefix . '?') || str_starts_with($destination, $prefix . '#')) {
              return $destination;
            }
            // Special case: the /user/ prefix is itself the terminator
            // (e.g. /user/123/my-appverse).
            if ($prefix === '/user/' && str_starts_with($destination, $prefix)) {
              return $destination;
            }
          }
        }
      }
    }

    return '/user/' . $this->currentUser()->id() . '/my-appverse';
  }

}
