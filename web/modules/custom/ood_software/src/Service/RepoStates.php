<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * What In catalog and Review say for a repo and its apps (D8-3195).
 *
 * The cards, the app rows, the status poller and the Review filter all ask
 * here, so a repo is always listed under what its card shows. AppverseStates
 * holds the rules; RepoProgress gathers the facts.
 */
final class RepoStates {

  /**
   * Where the Review values of every repo are cached.
   */
  const CACHE_ID = 'ood_software:repo_review_values';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RepoProgress $repoProgress,
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * The states of one repo and its apps.
   *
   * @param \Drupal\node\NodeInterface $repo
   *   The repo, in any revision.
   * @param \Drupal\node\NodeInterface[]|null $reviews
   *   Its reviews, newest first, when the caller has loaded them.
   *
   * @return array{catalog: string, review: string, detail: string|null, count: int, total: int, round: int, ready_to_publish: bool, apps: array<int, array{catalog: string, review: string}>}
   *   - catalog, review: AppverseStates values.
   *   - detail: an AppverseStates::detailLabel() key, for reviewers only.
   *   - count, total: how many of the apps the review value covers, when they
   *     were decided differently; else both 0.
   *   - round: 1 for a first submission.
   *   - ready_to_publish: an accepted app is waiting for a reviewer's Publish.
   *   - apps: the apps' own values, by nid.
   */
  public function forRepo(NodeInterface $repo, ?array $reviews = NULL): array {
    $storage = $this->entityTypeManager->getStorage('node');
    // In catalog is about what the public sees, which is the default revision.
    if (!$repo->isDefaultRevision()) {
      $default = $storage->load($repo->id());
      $repo = $default instanceof NodeInterface ? $default : $repo;
    }
    $facts = $this->repoProgress->facts($repo, $reviews);
    $published = $repo->isPublished();

    $own = [];
    foreach ($facts['app_states'] as $nid => $state) {
      $own[$nid] = AppverseStates::review($state, FALSE, $facts['last_values'][$nid] ?? NULL);
    }
    // The apps as they stand now say more than the last review does: one can
    // be sent back on its own from the hub.
    $review = AppverseStates::review(
      $facts['effective_state'],
      $facts['in_round'],
      AppverseStates::overall($own) ?? $facts['last_value'],
    );

    $apps = [];
    foreach ($storage->loadMultiple(array_keys($own)) as $nid => $app) {
      $apps[$nid] = [
        'catalog' => AppverseStates::catalog((string) ($app->get('moderation_state')->value ?? 'draft'), $app->isPublished(), $published),
        // The whole repo is reviewed, so every app is in review with it, but
        // one sent back waits on the contributor until they re-submit.
        'review' => $review === AppverseStates::IN_REVIEW && $own[$nid] !== AppverseStates::CHANGES_REQUESTED ? $review : $own[$nid],
      ];
    }

    $values = array_column($apps, 'review');
    $count = count(array_unique($values)) > 1 ? count(array_keys($values, $review, TRUE)) : 0;
    $sentBack = $facts['sent_back_count'];
    return [
      'catalog' => AppverseStates::catalog((string) ($repo->get('moderation_state')->value ?? 'draft'), $published),
      'review' => $review,
      'detail' => AppverseStates::detail($review, $facts['run_status'], $facts['review_started'], $facts['ready_to_publish'], $facts['new_report']),
      'count' => $count,
      'total' => $count ? count($values) : 0,
      // Each time it was sent back ended a round. Changes requested is the end
      // of the latest one; anything else is the round after.
      'round' => $review === AppverseStates::CHANGES_REQUESTED ? max(1, $sentBack) : $sentBack + 1,
      'ready_to_publish' => $facts['ready_to_publish'],
      'apps' => $apps,
    ];
  }

  /**
   * Whether the repo's review has been decided, with no other one waiting.
   */
  public function isDecided(NodeInterface $repo): bool {
    return in_array($this->forRepo($repo)['review'], [AppverseStates::ACCEPTED, AppverseStates::DECLINED], TRUE);
  }

  /**
   * The words a reviewer sees after the Review value.
   *
   * A check that is really running is named whatever the value is, so an
   * admin's recheck of an accepted repo shows that it started.
   *
   * @param array<string, mixed> $states
   *   What forRepo() returned.
   * @param string|null $runStatus
   *   The automated check's stored status.
   * @param bool $inFlight
   *   Whether it is running now, see AppverseReviewService::isRunInFlight().
   */
  public static function detailLabel(array $states, ?string $runStatus, bool $inFlight): string {
    $key = $inFlight ? ($runStatus === 'in_progress' ? 'running' : 'queued') : $states['detail'];
    return AppverseStates::detailLabel($key);
  }

  /**
   * The repos whose card or app rows show one of these Review values.
   *
   * @param string[] $values
   *   AppverseStates Review values.
   *
   * @return int[]
   *   The repo nids, ascending.
   */
  public function idsWithReview(array $values): array {
    $ids = [];
    foreach ($this->reviewValues() as $nid => $shown) {
      if (array_intersect($shown, $values) !== []) {
        $ids[] = $nid;
      }
    }
    return $ids;
  }

  /**
   * Every repo's shown Review values, cached until a repo, app or review saves.
   *
   * @return array<int, string[]>
   *   Repo nid => values.
   */
  protected function reviewValues(): array {
    $cached = $this->cache->get(self::CACHE_ID);
    if ($cached !== FALSE && is_array($cached->data)) {
      return $cached->data;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    // The list is the same for everyone; the view checks access itself.
    $load = static fn (string $type, string $sort, string $direction): array => $storage->loadMultiple(
      $storage->getQuery()->accessCheck(FALSE)->condition('type', $type)->sort($sort, $direction)->sort('nid', $direction)->execute()
    );
    $reviews = [];
    foreach ($load('appverse_review', 'created', 'DESC') as $review) {
      $reviews[(int) $review->get('field_arv_repo')->target_id][] = $review;
    }
    // Looked up together so forRepo() finds them already in memory.
    $apps = $load('appverse_app', 'nid', 'ASC');
    $repos = $load('appverse_repo', 'nid', 'ASC');
    _ood_software_pending_state_prime([...array_keys($repos), ...array_keys($apps)]);

    $map = [];
    foreach ($repos as $nid => $repo) {
      $states = $this->forRepo($repo, $reviews[$nid] ?? []);
      // A single app has no row of its own; its card speaks for both.
      $rows = count($states['apps']) > 1 ? array_column($states['apps'], 'review') : [];
      $map[(int) $nid] = array_values(array_unique([$states['review'], ...$rows]));
    }
    $this->cache->set(self::CACHE_ID, $map, CacheBackendInterface::CACHE_PERMANENT, [
      'node_list:appverse_repo',
      'node_list:appverse_app',
      'node_list:appverse_review',
    ]);
    return $map;
  }

}
