<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Where a decision leaves a repo, its apps and the review (D8-3195).
 *
 * Pure. The review page says what a button changes before it is pressed, and
 * the confirm page shows it as before and after. Both ask here, and this asks
 * ReviewDecision::plan() and updateTargets(), which are what
 * ReviewDecisionApplier carries out, so the page cannot promise one thing and
 * do another. DecisionOutcomeMatchesTest holds this to what the applier does.
 */
final class DecisionOutcome {

  /**
   * Each state before and after the decision is sent.
   *
   * @param array{repo: array{catalog: string, review: string}, apps: array<string, array{name: string, catalog: string, review: string}>, public: bool} $before
   *   Where things stand now: RepoStates::forReview().
   * @param array<string, string> $appDecisions
   *   Verdict id => its decision.
   * @param bool $update
   *   Whether this replaces a decision already sent.
   * @param bool $repoWasLive
   *   For an update, whether the repo was live before this round's first
   *   decision.
   *
   * @return array{repo: array{catalog: array{0: string, 1: string}, review: array{0: string, 1: string}}, apps: array<string, array{name: string, catalog: array{0: string, 1: string}, review: array{0: string, 1: string}}>, public: array{0: bool, 1: bool}}
   *   AppverseStates values as [before, after].
   */
  public static function moves(array $before, array $appDecisions, bool $update = FALSE, bool $repoWasLive = FALSE): array {
    $live = static fn (string $catalog): bool => $catalog === AppverseStates::LIVE;
    $repoNow = $before['repo']['catalog'];
    if ($update) {
      $targets = ReviewDecision::updateTargets(
        $appDecisions,
        array_map(static fn (array $app): bool => $live($app['catalog']), $before['apps']),
        $repoWasLive,
      );
      $repoAfter = self::afterUpdate($repoNow, $targets['repo'], $repoWasLive);
      $public = $targets['review'] === 'published';
    }
    else {
      $plan = ReviewDecision::plan($appDecisions);
      $repoAfter = $plan['repo'] === 'publish' ? AppverseStates::LIVE : $repoNow;
      $public = $plan['review'] === 'publish';
    }

    $apps = [];
    $reviews = [];
    foreach ($before['apps'] as $id => $app) {
      $decision = $appDecisions[$id] ?? NULL;
      if ($update) {
        $after = self::afterUpdate($app['catalog'], $targets['apps'][$id] ?? NULL, $repoWasLive);
      }
      else {
        $after = ($plan['apps'][$id] ?? NULL) === 'publish' ? AppverseStates::LIVE : $app['catalog'];
      }
      // An app is listed only while its repo is.
      if ($live($after) && !$live($repoAfter)) {
        $after = AppverseStates::NOT_LIVE;
      }
      $review = AppverseStates::fromDecision($decision) ?? $app['review'];
      $reviews[] = $review;
      $apps[$id] = [
        'name' => $app['name'],
        'catalog' => [$app['catalog'], $after],
        'review' => [$app['review'], $review],
      ];
    }
    // A verdict can have no app node. Its decision still moves the repo, as
    // the applier plans from every decision, but the repo's Review value is
    // read from its apps afterwards (RepoStates::forRepo()), so that decision
    // speaks for the repo only when no app does.
    $unlisted = array_filter(array_map(
      AppverseStates::fromDecision(...),
      array_diff_key($appDecisions, $before['apps']),
    ));
    $repoReview = AppverseStates::overall($reviews) ?? AppverseStates::overall($unlisted) ?? $before['repo']['review'];
    return [
      'repo' => [
        'catalog' => [$repoNow, $repoAfter],
        'review' => [$before['repo']['review'], $repoReview],
      ],
      'apps' => $apps,
      'public' => [$before['public'], $public && $live($repoAfter)],
    ];
  }

  /**
   * The In catalog value an update leaves a repo or an app with.
   *
   * @param string $now
   *   Its In catalog value now.
   * @param string|null $target
   *   The moderation state ReviewDecision::updateTargets() names, or NULL to
   *   stay as it is.
   * @param bool $repoWasLive
   *   Whether the repo was live before this round's first decision.
   */
  private static function afterUpdate(string $now, ?string $target, bool $repoWasLive): string {
    return match (TRUE) {
      $target === 'published' => AppverseStates::LIVE,
      // Taking back the Accept that put a new repo in the catalog takes it
      // out again. One that was live before the round keeps its live version.
      in_array($target, ['needs_adjustment', 'declined'], TRUE) && !$repoWasLive && $now === AppverseStates::LIVE => AppverseStates::NOT_LIVE,
      default => $now,
    };
  }

  /**
   * The moves as a table's rows: the repo, each app of several, the review.
   *
   * @param array<string, mixed> $moves
   *   What moves() returned.
   *
   * @return array<int, array{0: string, 1: string, 2: string}>
   *   Name, In catalog, Review. The last row says whether the review is shown
   *   to the public, and has no Review cell.
   */
  public static function rows(array $moves): array {
    $cell = static fn (array $pair, callable $label): string => $pair[0] === $pair[1]
      ? (string) new TranslatableMarkup('@from (no change)', ['@from' => $label($pair[0])])
      : (string) new TranslatableMarkup('@from → @to', ['@from' => $label($pair[0]), '@to' => $label($pair[1])]);
    $row = static fn (string $name, array $states): array => [
      $name,
      $cell($states['catalog'], AppverseStates::catalogLabel(...)),
      $cell($states['review'], AppverseStates::reviewLabel(...)),
    ];
    $rows = [$row((string) new TranslatableMarkup('Repo'), $moves['repo'])];
    // One app's row would repeat the repo's.
    if (count($moves['apps']) > 1) {
      foreach ($moves['apps'] as $app) {
        $rows[] = $row($app['name'], $app);
      }
    }
    $yesNo = static fn (bool $public): string => (string) ($public ? new TranslatableMarkup('Yes') : new TranslatableMarkup('No'));
    $rows[] = [(string) new TranslatableMarkup('Shown to the public'), $cell($moves['public'], $yesNo), ''];
    return $rows;
  }

  /**
   * What a first decision does to one app, to follow the app's name.
   *
   * @param string $decision
   *   The app's decision.
   * @param bool $live
   *   Whether the app is live now.
   */
  public static function appSentence(string $decision, bool $live): TranslatableMarkup {
    return match ($decision) {
      'accept' => $live
        ? new TranslatableMarkup('stays live.')
        : new TranslatableMarkup('goes live.'),
      'accept_with_suggestions' => $live
        ? new TranslatableMarkup('stays live.')
        : new TranslatableMarkup('does not go live until you publish.'),
      'request_changes' => $live
        ? new TranslatableMarkup('stays live as it is; the update goes back.')
        : new TranslatableMarkup('does not go live; changes requested.'),
      default => $live
        ? new TranslatableMarkup('stays live as it is; the update is declined.')
        : new TranslatableMarkup('does not go live; declined.'),
    };
  }

  /**
   * What sending an updated decision causes, the catalog first.
   *
   * @param array<string, mixed> $moves
   *   What moves() returned for the update.
   *
   * @return array<int, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Whole sentences.
   */
  public static function updateSentences(array $moves): array {
    [$from, $to] = $moves['repo']['catalog'];
    $live = AppverseStates::LIVE;
    $out = [match (TRUE) {
      $from === $live && $to !== $live => new TranslatableMarkup('The repo and its apps come out of the catalog.'),
      $from !== $live && $to === $live => new TranslatableMarkup('The repo and the accepted apps go live in the catalog.'),
      $to === $live => new TranslatableMarkup('The repo stays live in the catalog.'),
      default => new TranslatableMarkup('Nothing goes live.'),
    },
    ];
    [$wasPublic, $public] = $moves['public'];
    if ($public && !$wasPublic) {
      $out[] = new TranslatableMarkup('The review becomes public.');
    }
    elseif ($wasPublic && !$public) {
      $out[] = new TranslatableMarkup('The review stops being public.');
    }
    $out[] = new TranslatableMarkup('The contributor is emailed that this replaces the earlier decision.');
    return $out;
  }

}
