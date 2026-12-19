<?php

namespace Drupal\ood_software\Service;

/**
 * The two states Appverse shows for a repo or an app (D8-3195).
 *
 * "In catalog" says whether the public can find it. "Review" says where its
 * latest review stands. Every place that shows or filters by a state uses
 * these values and labels, so a word always means the same thing. Pure:
 * RepoStates gathers the facts.
 */
final class AppverseStates {

  const LIVE = 'live';
  const NOT_LIVE = 'not_live';
  const ARCHIVED = 'archived';

  const NOT_SUBMITTED = 'not_submitted';
  const IN_REVIEW = 'in_review';
  const CHANGES_REQUESTED = 'changes_requested';
  const ACCEPTED = 'accepted';
  const DECLINED = 'declined';
  const NOT_REVIEWED = 'not_reviewed';

  /**
   * The Review values, in the order the filter lists them.
   */
  const REVIEW_VALUES = [
    self::NOT_SUBMITTED,
    self::IN_REVIEW,
    self::CHANGES_REQUESTED,
    self::ACCEPTED,
    self::DECLINED,
    self::NOT_REVIEWED,
  ];

  /**
   * The order a monorepo's card counts its apps in: what needs work first.
   */
  const CARD_ORDER = [
    self::CHANGES_REQUESTED,
    self::DECLINED,
    self::IN_REVIEW,
    self::NOT_SUBMITTED,
    self::NOT_REVIEWED,
    self::ACCEPTED,
    self::NOT_LIVE,
    self::ARCHIVED,
    self::LIVE,
  ];

  /**
   * Whether the public can find it.
   *
   * @param string $state
   *   The default revision's moderation state. Never a pending one: a live
   *   repo whose update was sent back is still live.
   * @param bool $published
   *   Whether the default revision is published.
   * @param bool $repoPublished
   *   For an app, whether its repo is published; an app is listed only then.
   */
  public static function catalog(string $state, bool $published, bool $repoPublished = TRUE): string {
    if ($state === 'archived') {
      return self::ARCHIVED;
    }
    return $published && $repoPublished ? self::LIVE : self::NOT_LIVE;
  }

  /**
   * Where the review stands. The first rule that fits wins.
   *
   * @param string $effectiveState
   *   The pending revision's moderation state, else the default one's.
   * @param bool $inRound
   *   Whether something is waiting for a decision.
   * @param string|null $lastValue
   *   The Review value of the last decision sent, see fromDecision().
   */
  public static function review(string $effectiveState, bool $inRound, ?string $lastValue): string {
    return match (TRUE) {
      $effectiveState === 'needs_adjustment' => self::CHANGES_REQUESTED,
      $effectiveState === 'declined' => self::DECLINED,
      $effectiveState === 'draft' && $lastValue === NULL => self::NOT_SUBMITTED,
      $inRound => self::IN_REVIEW,
      default => $lastValue ?? self::NOT_REVIEWED,
    };
  }

  /**
   * The Review value a stored decision stands for, or NULL for none.
   */
  public static function fromDecision(?string $decision): ?string {
    return match ($decision) {
      'accept', 'accept_with_suggestions' => self::ACCEPTED,
      'request_changes' => self::CHANGES_REQUESTED,
      'reject' => self::DECLINED,
      default => NULL,
    };
  }

  /**
   * The one value for a repo whose apps were decided differently.
   *
   * Changes requested comes first because someone still has something to do,
   * unlike ReviewProgress::strictestDecision(), which ranks a decline above it.
   *
   * @param string[] $values
   *   The apps' Review values.
   */
  public static function overall(array $values): ?string {
    foreach ([self::CHANGES_REQUESTED, self::DECLINED, self::ACCEPTED] as $value) {
      if (in_array($value, $values, TRUE)) {
        return $value;
      }
    }
    return NULL;
  }

  /**
   * What a reviewer also needs to know. Never shown to contributors.
   *
   * @return string|null
   *   A key for detailLabel(), or NULL when the value says it all.
   */
  public static function detail(string $review, ?string $runStatus, bool $reviewStarted, bool $readyToPublish, bool $newReport): ?string {
    // During a round the new check is what matters, even while an app accepted
    // in the last one can still be published.
    if ($readyToPublish && $review !== self::IN_REVIEW) {
      return 'ready_to_publish';
    }
    if ($review === self::CHANGES_REQUESTED && $newReport) {
      return 'new_report';
    }
    if ($review !== self::IN_REVIEW) {
      return NULL;
    }
    return match ($runStatus) {
      'in_progress' => 'running',
      'error' => 'failed',
      'complete' => $reviewStarted ? 'reviewing' : 'waiting',
      'pending' => 'queued',
      // Nothing recorded: not sent yet, or sending it failed.
      default => 'not_started',
    };
  }

  /**
   * An In catalog value's label. Literal t() calls for the extractor.
   */
  public static function catalogLabel(string $value): string {
    return (string) match ($value) {
      self::LIVE => t('Live'),
      self::NOT_LIVE => t('Not live'),
      self::ARCHIVED => t('Archived'),
      default => '',
    };
  }

  /**
   * A Review value's label.
   */
  public static function reviewLabel(string $value): string {
    return (string) match ($value) {
      self::NOT_SUBMITTED => t('Not submitted'),
      self::IN_REVIEW => t('In review'),
      self::CHANGES_REQUESTED => t('Changes requested'),
      self::ACCEPTED => t('Accepted'),
      self::DECLINED => t('Declined'),
      self::NOT_REVIEWED => t('Not reviewed'),
      default => '',
    };
  }

  /**
   * A label with the number of a monorepo's apps it covers.
   *
   * @param string $label
   *   A catalogLabel() or reviewLabel().
   * @param int $count
   *   How many apps have it; 0 when it is about the repo itself.
   * @param int $total
   *   How many apps there are.
   */
  public static function countedLabel(string $label, int $count, int $total): string {
    if ($count === 0) {
      return $label;
    }
    $args = ['@count' => $count, '@label' => mb_strtolower($label)];
    return (string) ($count === $total ? t('All @count @label', $args) : t('@count @label', $args));
  }

  /**
   * A detail key's label.
   */
  public static function detailLabel(?string $key): string {
    return (string) match ($key) {
      'not_started' => t('automated check not started'),
      'queued' => t('automated check queued'),
      'running' => t('automated check running'),
      'failed' => t('automated check failed'),
      'waiting' => t('waiting for a reviewer'),
      'reviewing' => t('reviewer working'),
      'ready_to_publish' => t('ready to publish'),
      'new_report' => t('new report ready'),
      default => '',
    };
  }

  /**
   * The badge color for either kind of value.
   */
  public static function modifier(string $value): string {
    return match ($value) {
      self::LIVE, self::ACCEPTED => 'success',
      self::IN_REVIEW, self::CHANGES_REQUESTED => 'warning',
      self::DECLINED => 'error',
      default => 'muted',
    };
  }

}
