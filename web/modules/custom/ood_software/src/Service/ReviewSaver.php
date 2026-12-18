<?php

namespace Drupal\ood_software\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Saves an Appverse review on the revision it has.
 *
 * A review's verdicts and findings are composite paragraphs, so a new
 * revision of the review makes entity_reference_revisions copy every one of
 * them: minutes on a large monorepo review, longer than a web request may run
 * (D8-3136). Its paragraphs are already saved in place, so its revisions held
 * no history of them anyway.
 *
 * The save syncs, because content moderation otherwise forces a new revision
 * on every save of a moderated entity; a syncing save still moves the
 * moderation state and the published status. Syncing also leaves `changed`
 * alone, so it is set here, strictly increasing, for the review page's
 * stale-page check. What the save was for no longer goes in a revision log
 * message. It goes to the watchdog log, which rotates, and to the
 * ood_software_review_save_log table, which keeps it (D8-3094): one row per
 * save with who saved, when, why, and the before and after of the tracked
 * text fields that the save changed. Reviewers' text is no longer in a
 * revision, so this is the only history of it.
 */
class ReviewSaver {

  const LOG_TABLE = 'ood_software_review_save_log';

  /**
   * Text fields whose before and after a save records, when it changes them.
   */
  const TRACKED_FIELDS = ['field_arv_contributor_response', 'field_arv_assessment'];

  public function __construct(
    protected TimeInterface $time,
    protected AccountInterface $currentUser,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Saves the review in place.
   *
   * @param \Drupal\node\NodeInterface $review
   *   The review, with its changes set.
   * @param string $message
   *   What the save was for, for the log.
   */
  public function save(NodeInterface $review, string $message): void {
    $stored = NULL;
    if (!$review->isNew()) {
      // The copy in the database, before this save replaces it.
      $stored = $this->entityTypeManager->getStorage('node')->loadUnchanged($review->id());
    }
    $review->setNewRevision(FALSE);
    $review->setChangedTime(max($this->time->getCurrentTime(), (int) $review->getChangedTime() + 1));
    if (method_exists($review, 'setValidationRequired')) {
      $review->setValidationRequired(FALSE);
    }
    $review->setSyncing(TRUE);
    try {
      $review->save();
    }
    finally {
      $review->setSyncing(FALSE);
    }
    $changes = $this->changes($stored, $review);
    $this->database->insert(self::LOG_TABLE)
      ->fields([
        'nid' => (int) $review->id(),
        'uid' => (int) $this->currentUser->id(),
        'created' => $this->time->getCurrentTime(),
        'message' => $message,
        'changes' => $changes === [] ? NULL : json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      ])
      ->execute();
    if ($message !== '') {
      $this->loggerFactory->get('ood_software')->info('Review @nid: @message (user @uid).', [
        '@nid' => $review->id(),
        '@message' => $message,
        '@uid' => $this->currentUser->id(),
      ]);
    }
  }

  /**
   * The tracked fields this save changed.
   *
   * @param \Drupal\node\NodeInterface|null $stored
   *   The review as stored before the save, NULL for a new review.
   * @param \Drupal\node\NodeInterface $review
   *   The review as saved.
   *
   * @return array<string, array{before: string, after: string}>
   *   Field name => the text before and after.
   */
  protected function changes(?NodeInterface $stored, NodeInterface $review): array {
    if (!$stored instanceof NodeInterface) {
      return [];
    }
    $changes = [];
    foreach (self::TRACKED_FIELDS as $field) {
      if (!$review->hasField($field) || !$stored->hasField($field)) {
        continue;
      }
      $before = (string) ($stored->get($field)->value ?? '');
      $after = (string) ($review->get($field)->value ?? '');
      if ($before !== $after) {
        $changes[$field] = ['before' => $before, 'after' => $after];
      }
    }
    return $changes;
  }

}
