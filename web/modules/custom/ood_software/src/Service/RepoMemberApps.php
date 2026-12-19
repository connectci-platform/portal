<?php

declare(strict_types=1);

namespace Drupal\ood_software\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Shared helpers for a Repo's member appverse_app nodes.
 *
 * Consolidates two patterns that were previously hand-copied across the hub
 * controller and forms (and had already diverged in ways that caused bugs):
 *   - querying the apps whose field_appverse_repo points at a given Repo, and
 *   - cascading a moderation-state change from a Repo to those member apps.
 *
 * Keeping the cascade in one place means the setValidationRequired(FALSE)
 * guard (required on non-form moderation saves in Drupal 10.2+, or save()
 * throws EntityStorageException) can never be dropped from just one copy.
 */
class RepoMemberApps {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs a RepoMemberApps service.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * IDs of the appverse_app nodes belonging to $repo.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The appverse_repo node.
   * @param bool $published_only
   *   When TRUE, restrict to currently-published (status = 1) apps.
   *
   * @return int[]
   *   Member app node IDs.
   */
  public function queryMemberAppIds(NodeInterface $repo, bool $published_only = FALSE): array {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'appverse_app')
      ->condition('field_appverse_repo', $repo->id());
    if ($published_only) {
      $query->condition('status', 1);
    }
    return array_map('intval', array_values($query->execute()));
  }

  /**
   * The repo's appverse_app node for a review's app id.
   *
   * "root" matches an app with an empty subpath (or the repo's only app);
   * anything else matches field_appverse_app_subpath.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The appverse_repo node.
   * @param string $app_id
   *   The review artifact's app_id.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The app, or NULL when none matches.
   */
  public function appFor(NodeInterface $repo, string $app_id): ?NodeInterface {
    /** @var \Drupal\node\NodeInterface[] $apps */
    $apps = $this->entityTypeManager->getStorage('node')->loadMultiple($this->queryMemberAppIds($repo));
    if ($apps === []) {
      return NULL;
    }
    if ($app_id === 'root' && count($apps) === 1) {
      return reset($apps);
    }
    foreach ($apps as $app) {
      $subpath = $app->hasField('field_appverse_app_subpath') ? ($app->get('field_appverse_app_subpath')->value ?? '') : '';
      if ($app_id === 'root' ? $subpath === '' : $subpath === $app_id) {
        return $app;
      }
    }
    return NULL;
  }

  /**
   * The state an app is effectively in: its pending revision's, else its own.
   *
   * A live app that was sent back keeps its published default revision and
   * carries needs_adjustment on a forward revision (D8-2882), so the default
   * revision's state alone says "published".
   */
  public function effectiveState(NodeInterface $app): ?string {
    if (!$app->hasField('moderation_state')) {
      return NULL;
    }
    return _ood_software_pending_state($app) ?? $app->get('moderation_state')->value;
  }

  /**
   * How many of a repo's apps were sent back and wait on changes.
   *
   * A live monorepo can have an app sent back while the others stay listed;
   * the contributor then re-submits the whole repo (appverse-planning#48).
   * A live app that was sent back counts too: its needs_adjustment is on a
   * forward revision (D8-2882).
   */
  public function sentBackCount(NodeInterface $repo): int {
    $count = 0;
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($this->queryMemberAppIds($repo)) as $app) {
      if ($this->effectiveState($app) === 'needs_adjustment') {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Cascade a moderation-state change from a Repo to its member apps.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The parent Repo node.
   * @param string $target_state
   *   The moderation state to set on qualifying member apps.
   * @param string[] $from_states
   *   Only apps currently in one of these moderation states are changed. An
   *   empty array means "any state" — but callers should still pass
   *   $published_only where they only want to touch live apps.
   * @param string $log_message
   *   Revision log message recorded on each changed app.
   * @param bool $published_only
   *   Restrict the member-app query to published apps (status = 1).
   * @param bool $suppress_notifications
   *   Mark each app so its save sends no moderation email. For repairs, not
   *   for a contributor or reviewer acting.
   * @param int[] $except_ids
   *   Node IDs of member apps to leave as they are.
   *
   * @return int
   *   The number of member apps changed.
   */
  public function cascadeModeration(NodeInterface $repo, string $target_state, array $from_states, string $log_message, bool $published_only = FALSE, bool $suppress_notifications = FALSE, array $except_ids = []): int {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = array_diff($this->queryMemberAppIds($repo, $published_only), $except_ids);

    $count = 0;
    foreach ($storage->loadMultiple($ids) as $app) {
      if (!$app->hasField('moderation_state')) {
        continue;
      }
      if ($from_states && !in_array($this->effectiveState($app), $from_states, TRUE)) {
        continue;
      }
      // Build on the newest revision, so a live app's pending edits carry
      // instead of being dropped for the live content (D8-2882).
      $latestId = $storage->getLatestRevisionId($app->id());
      $latest = $latestId ? $storage->loadRevision($latestId) : NULL;
      if ($latest instanceof NodeInterface) {
        $app = $latest;
      }
      $app->set('moderation_state', $target_state);
      $app->setNewRevision(TRUE);
      $app->setRevisionLogMessage($log_message);
      // Non-form moderation save: Drupal 10.2+ throws EntityStorageException
      // when validationRequired is TRUE without a recent validate() call.
      if (method_exists($app, 'setValidationRequired')) {
        $app->setValidationRequired(FALSE);
      }
      if ($suppress_notifications) {
        // A runtime flag the module's hooks read, not a field.
        // @phpstan-ignore-next-line
        $app->_ood_software_suppress_notifications = TRUE;
      }
      $app->save();
      $count++;
    }

    return $count;
  }

}
