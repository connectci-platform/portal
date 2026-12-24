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
   * Where the values every repo's card shows are cached.
   */
  const CACHE_ID = 'ood_software:repo_shown_values';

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
   * @return array{catalog: string, review: string, detail: string|null, shown: array{catalog: array<string, int>, review: array<string, int>}, round: int, ready_to_publish: bool, apps: array<int, array{catalog: string, review: string}>}
   *   - catalog, review: AppverseStates values.
   *   - detail: an AppverseStates::detailLabel() key, for reviewers only.
   *   - shown: the values the card shows, what needs work first, each with
   *     the number of apps that have it. A monorepo's card counts its apps. A
   *     value with 0 is not counted: the repo has at most one app, or none
   *     of its apps has the repo's own value.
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

    $catalog = AppverseStates::catalog((string) ($repo->get('moderation_state')->value ?? 'draft'), $published);
    $sentBack = $facts['sent_back_count'];
    return [
      'catalog' => $catalog,
      'review' => $review,
      'detail' => AppverseStates::detail($review, $facts['run_status'], $facts['review_started'], $facts['ready_to_publish'], $facts['new_report']),
      'shown' => [
        // A live repo can be found only through its live apps. Any other
        // repo is out of the catalog whatever its apps say.
        'catalog' => $catalog === AppverseStates::LIVE ? self::tally($catalog, array_column($apps, 'catalog'), TRUE) : [$catalog => 0],
        'review' => self::tally($review, array_column($apps, 'review')),
      ],
      // Each time it was sent back ended a round. Changes requested is the end
      // of the latest one; anything else is the round after.
      'round' => $review === AppverseStates::CHANGES_REQUESTED ? max(1, $sentBack) : $sentBack + 1,
      'ready_to_publish' => $facts['ready_to_publish'],
      'apps' => $apps,
    ];
  }

  /**
   * The states of a review's repo and the apps the review covers, as they are
   * now.
   *
   * @param \Drupal\node\NodeInterface $review
   *   The review.
   * @param \Drupal\node\NodeInterface[] $appNodes
   *   ReviewDecisionApplier::appNodes(): verdict id => app.
   * @param array<string, string> $names
   *   ReviewDecisionApplier::appNames(): verdict id => the app's name.
   * @param array<string, mixed>|null $states
   *   What forRepo() returned for the repo, when the caller has it.
   *
   * @return array{repo: array{catalog: string, review: string}, apps: array<string, array{name: string, catalog: string, review: string}>, public: bool}|null
   *   AppverseStates values, the apps by verdict id; public is whether anyone
   *   can read the review. NULL when the review has no repo. An app that no
   *   longer exists is left out.
   */
  public function forReview(NodeInterface $review, array $appNodes, array $names, ?array $states = NULL): ?array {
    $repo = $review->hasField('field_arv_repo') ? $review->get('field_arv_repo')->entity : NULL;
    if (!$repo instanceof NodeInterface) {
      return NULL;
    }
    $states ??= $this->forRepo($repo);
    $apps = [];
    foreach ($appNodes as $id => $app) {
      $own = $states['apps'][(int) $app->id()] ?? NULL;
      if ($own !== NULL) {
        $apps[(string) $id] = ['name' => $names[$id] ?? (string) $app->label()] + $own;
      }
    }
    return [
      'repo' => ['catalog' => $states['catalog'], 'review' => $states['review']],
      'apps' => $apps,
      // A published review is public only while its repo is live.
      'public' => $review->isPublished() && $states['catalog'] === AppverseStates::LIVE,
    ];
  }

  /**
   * Whether the repo's review has been decided, with no other one waiting.
   */
  public function isDecided(NodeInterface $repo): bool {
    $states = $this->forRepo($repo);
    // An accepted repo still owed its Publish has work waiting.
    return in_array($states['review'], [AppverseStates::ACCEPTED, AppverseStates::DECLINED], TRUE)
      && !$states['ready_to_publish'];
  }

  /**
   * Counts a monorepo's apps under each value.
   *
   * @param string $own
   *   The repo's own value.
   * @param string[] $values
   *   Its apps' values.
   * @param bool $appsDecide
   *   Whether the apps' values stand even when none of them is the repo's.
   *
   * @return array<string, int>
   *   Value => number of apps, in AppverseStates::CARD_ORDER.
   */
  protected static function tally(string $own, array $values, bool $appsDecide = FALSE): array {
    if ($appsDecide && count($values) === 1) {
      // One app is not counted, but it still decides.
      return [reset($values) => 0];
    }
    if (count($values) < 2 || (!$appsDecide && !in_array($own, $values, TRUE))) {
      return [$own => 0];
    }
    $counts = array_count_values($values);
    $order = array_flip(AppverseStates::CARD_ORDER);
    uksort($counts, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
    return $counts;
  }

  /**
   * The badges a card shows for In catalog or Review.
   *
   * @param array<string, mixed> $states
   *   What forRepo() returned.
   * @param string $kind
   *   'catalog' or 'review'.
   *
   * @return array<int, array{key: string, label: string, modifier: string}>
   *   One badge per value, counted for a monorepo.
   */
  public static function badges(array $states, string $kind): array {
    $badges = [];
    foreach ($states['shown'][$kind] as $value => $count) {
      $label = $kind === 'catalog' ? AppverseStates::catalogLabel($value) : AppverseStates::reviewLabel($value);
      $badges[] = [
        'key' => $value,
        'label' => AppverseStates::countedLabel($label, $count, count($states['apps'])),
        'modifier' => AppverseStates::modifier($value),
      ];
    }
    return $badges;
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
    return $this->idsShowing('review', $values);
  }

  /**
   * The repos whose card shows one of these In catalog values.
   *
   * @param string[] $values
   *   AppverseStates In catalog values.
   *
   * @return int[]
   *   The repo nids, ascending.
   */
  public function idsWithCatalog(array $values): array {
    return $this->idsShowing('catalog', $values);
  }

  /**
   * The repos that show one of these values.
   *
   * @param string $kind
   *   'catalog' or 'review'.
   * @param string[] $values
   *   The values.
   *
   * @return int[]
   *   The repo nids, ascending.
   */
  protected function idsShowing(string $kind, array $values): array {
    $ids = [];
    foreach ($this->shownValues() as $nid => $shown) {
      if (array_intersect($shown[$kind], $values) !== []) {
        $ids[] = $nid;
      }
    }
    return $ids;
  }

  /**
   * The values every repo shows, cached until a repo, app or review saves.
   *
   * @return array<int, array{catalog: string[], review: string[]}>
   *   Repo nid => values.
   */
  protected function shownValues(): array {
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
      $map[(int) $nid] = [
        'catalog' => array_keys($states['shown']['catalog']),
        'review' => array_values(array_unique([$states['review'], ...$rows])),
      ];
    }
    $this->cache->set(self::CACHE_ID, $map, CacheBackendInterface::CACHE_PERMANENT, [
      'node_list:appverse_repo',
      'node_list:appverse_app',
      'node_list:appverse_review',
    ]);
    return $map;
  }

}
