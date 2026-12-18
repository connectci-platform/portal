<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Who reviews a repo (appverse-planning#33).
 *
 * The assignee lives on the repo, not on each review, so a repo can be
 * assigned while it waits for its AI report and keeps its reviewer across
 * rounds; who decided each round is the review's decision_sent_by. Any active
 * user can be assigned, except the repo's own owner (D8-3095). reviewers() is
 * only the shortlist of appverse_pm users the hub picker and the Views filter
 * offer (appverse-planning#33, #55).
 *
 * A review is worked by anyone with the "administer appverse content"
 * permission, or by the repo's assigned reviewer (canReview()). Only users
 * with the permission can change the assignee (canAssign()), except that the
 * assignee can turn the review down (TurnDownReviewForm, D8-3196).
 */
final class ReviewAssignment {

  const FIELD = 'field_repo_assigned_reviewer';

  const ROLES = ['appverse_pm'];

  /**
   * The permission that reviews any repo and changes who reviews it.
   */
  const PERMISSION = 'administer appverse content';

  /**
   * The reviewers list, built once per request (a hub page renders one picker
   * per card).
   *
   * @var array<int, string>|null
   */
  protected ?array $reviewersCache = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected LoggerChannelFactoryInterface $loggerFactory,
    // Emails a reviewer assigned by someone else (#47); optional so callers
    // built without it (unit tests) still work.
    protected ?RepoNotificationService $notifier = NULL,
  ) {}

  /**
   * The repo's reviewer, or NULL.
   */
  public function assignee(NodeInterface $repo): ?AccountInterface {
    if (!$repo->hasField(self::FIELD)) {
      return NULL;
    }
    $user = $repo->get(self::FIELD)->entity;
    return $user instanceof AccountInterface ? $user : NULL;
  }

  /**
   * Whether the account can work the review of the given review or repo.
   *
   * The permission, or being the repo's assigned reviewer while not its owner
   * (D8-3095). The result varies by user and depends on the repo, so a
   * reassignment (a repo save) invalidates it.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account asking.
   * @param \Drupal\node\NodeInterface $node
   *   An appverse_review (its repo is resolved) or an appverse_repo.
   */
  public function canReview(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    $repo = $node;
    if ($node->bundle() === 'appverse_review') {
      $repo = $node->hasField('field_arv_repo') ? $node->get('field_arv_repo')->entity : NULL;
    }
    $repo = $repo instanceof NodeInterface && $repo->bundle() === 'appverse_repo' ? $repo : NULL;

    if ($account->hasPermission(self::PERMISSION)) {
      $result = AccessResult::allowed();
    }
    else {
      $assignee = $repo ? $this->assignee($repo) : NULL;
      if ($repo && $account->isAuthenticated() && $assignee
        && (int) $account->id() === (int) $assignee->id()
        && (int) $account->id() !== (int) $repo->getOwnerId()) {
        $result = AccessResult::allowed();
      }
      else {
        $result = AccessResult::forbidden('Only reviewers and the repo\'s assigned reviewer can work a review.');
      }
    }
    $result->cachePerPermissions()->cachePerUser()->addCacheableDependency($node);
    if ($repo) {
      $result->addCacheableDependency($repo);
    }
    return $result;
  }

  /**
   * Whether the account can change a repo's reviewer.
   */
  public function canAssign(AccountInterface $account): bool {
    return $account->hasPermission(self::PERMISSION);
  }

  /**
   * Whether a user can be the repo's reviewer: active, and not its owner.
   *
   * Someone without the permission cannot open Manage Repos, so they can be
   * assigned only once the repo has a review to open (D8-3196).
   */
  public function canBeAssigned(int $uid, NodeInterface $repo): bool {
    if ($uid <= 0 || $uid === (int) $repo->getOwnerId()) {
      return FALSE;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return $user instanceof UserInterface && $user->isActive() && !$user->isAnonymous()
      && ($user->hasPermission(self::PERMISSION) || $this->hasReview($repo));
  }

  /**
   * Whether the repo has a review, whoever may view it.
   *
   * A review exists once a run's results are imported.
   */
  public function hasReview(NodeInterface $repo): bool {
    // A site without the review type has no reviews to find.
    if ($this->entityTypeManager->getStorage('field_storage_config')->load('node.field_arv_repo') === NULL) {
      return FALSE;
    }
    return (bool) $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'appverse_review')
      ->condition('field_arv_repo', $repo->id())
      ->range(0, 1)
      ->execute();
  }

  /**
   * The shortlist the hub picker offers.
   *
   * Active users with a reviewer role, uid => display name, by name.
   *
   * @return array<int, string>
   *   Display names by user id.
   */
  public function reviewers(): array {
    if ($this->reviewersCache !== NULL) {
      return $this->reviewersCache;
    }
    $storage = $this->entityTypeManager->getStorage('user');
    $uids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('roles', self::ROLES, 'IN')
      ->execute();
    $names = [];
    foreach ($storage->loadMultiple($uids) as $user) {
      $names[(int) $user->id()] = $user->getDisplayName();
    }
    return $this->reviewersCache = self::listNames($names);
  }

  /**
   * Names for a list of people to pick from, sorted.
   *
   * Two people can share a display name; the user id tells them apart (the
   * account name can be an email address).
   *
   * @param array<int, string> $names
   *   Display names by user id.
   *
   * @return array<int, string>
   *   The names to show, by user id.
   */
  public static function listNames(array $names): array {
    $counts = array_count_values($names);
    foreach ($names as $uid => $name) {
      if ($counts[$name] > 1) {
        $names[$uid] = "$name (user $uid)";
      }
    }
    natcasesort($names);
    return $names;
  }

  /**
   * Assigns the repo to a reviewer, or unassigns it (NULL).
   *
   * Not an editorial change, so it is saved as one (setSyncing): no new
   * revision, no moderation move, and the default revision stays the default.
   * A pending draft revision gets it too, so publishing that draft keeps it.
   * The suppress flag keeps ood_software_node_update() from reading the save
   * as a ready_for_review self-transition, which would start a review run.
   *
   * @return bool
   *   FALSE when the user cannot be assigned or nothing changed.
   */
  public function assign(NodeInterface $repo, ?int $uid): bool {
    // Only a repo carries the field. Before D8-3095 the reviewer-role check
    // refused most callers before this mattered; now any active user passes.
    if (!$repo->hasField(self::FIELD)) {
      return FALSE;
    }
    if ($uid !== NULL && !$this->canBeAssigned($uid, $repo)) {
      return FALSE;
    }
    $current = $this->assignee($repo);
    if (($current ? (int) $current->id() : NULL) === $uid) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $revisions = [$storage->loadUnchanged($repo->id())];
    $latest = $storage->getLatestRevisionId($repo->id());
    if ($latest && (int) $latest !== (int) $revisions[0]->getRevisionId()) {
      $revisions[] = $storage->loadRevision($latest);
    }
    foreach (array_filter($revisions) as $revision) {
      $revision->set(self::FIELD, $uid);
      $revision->setSyncing(TRUE);
      $revision->setNewRevision(FALSE);
      // A runtime flag ood_software_node_update() reads, not a field.
      // @phpstan-ignore-next-line
      $revision->_ood_software_suppress_notifications = TRUE;
      $revision->save();
    }
    $this->loggerFactory->get('ood_software')->info('Repo @repo: reviewer @change by @by.', [
      '@repo' => $repo->id(),
      '@change' => $uid === NULL ? 'unassigned' : 'assigned to user ' . $uid,
      '@by' => $this->currentUser->getAccountName(),
    ]);
    // Not sent when you assign yourself.
    $assignee = $this->assignee($storage->loadUnchanged($repo->id()) ?? $repo);
    if ($uid !== NULL && $uid !== (int) $this->currentUser->id() && $assignee !== NULL) {
      $this->notifier?->notifyAssigned($repo, $assignee);
    }
    return TRUE;
  }

}
