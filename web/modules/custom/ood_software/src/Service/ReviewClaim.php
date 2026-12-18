<?php

declare(strict_types=1);

namespace Drupal\ood_software\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Who is editing a review right now (D8-3094).
 *
 * Two reviewers opened the same review, and the second save silently
 * overwrote the first. A claim is a soft lock: the first reviewer to open the
 * review holds it, and anyone else sees who that is instead of an editable
 * page. It is soft on purpose. A reviewer who closes the tab never releases
 * it, so a claim lapses after TIMEOUT seconds without activity, and a user
 * with the review permission may take a claim over when the holder is away
 * but the claim has not lapsed yet.
 *
 * There is one row per review. claim() decides who wins with single
 * conditional statements and their affected-row counts, not a read followed
 * by a write, so two requests at the same moment cannot both believe they hold
 * the review. That also works on SQLite, which has no SELECT ... FOR UPDATE.
 */
class ReviewClaim {

  /**
   * Seconds without activity after which a claim lapses.
   */
  const TIMEOUT = 1800;

  /**
   * The permission that may take a claim over.
   */
  const PERMISSION = ReviewAssignment::PERMISSION;

  const TABLE = 'ood_software_review_claim';

  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The user who holds the review, or NULL when nobody does.
   *
   * @return array{uid: int, claimed: int, seen: int, name: string}|null
   *   The holder, when the claim has not lapsed.
   */
  public function holder(int $nid): ?array {
    $row = $this->database->select(self::TABLE, 'c')
      ->fields('c', ['uid', 'claimed', 'seen'])
      ->condition('c.nid', $nid)
      ->condition('c.seen', $this->time->getCurrentTime() - self::TIMEOUT, '>=')
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $uid = (int) $row['uid'];
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return [
      'uid' => $uid,
      'claimed' => (int) $row['claimed'],
      'seen' => (int) $row['seen'],
      'name' => $user ? (string) $user->getDisplayName() : '',
    ];
  }

  /**
   * Takes the review for the account, or keeps it, when nobody else holds it.
   *
   * @return bool
   *   TRUE when the account now holds the review (it was free, lapsed, or
   *   already theirs); FALSE when someone else holds an unexpired claim.
   */
  public function claim(int $nid, AccountInterface $account): bool {
    $uid = (int) $account->id();
    if ($uid === 0) {
      return FALSE;
    }
    $now = $this->time->getCurrentTime();

    // Already theirs: refresh the activity time. The MySQL driver reports
    // matched rows, so this counts even when `seen` did not change.
    $mine = $this->database->update(self::TABLE)
      ->fields(['seen' => $now])
      ->condition('nid', $nid)
      ->condition('uid', $uid)
      ->execute();
    if ($mine > 0) {
      return TRUE;
    }

    // Someone else's claim that has lapsed: only one request can match it,
    // because the winner moves `seen` forward.
    $lapsed = $this->database->update(self::TABLE)
      ->fields(['uid' => $uid, 'claimed' => $now, 'seen' => $now])
      ->condition('nid', $nid)
      ->condition('seen', $now - self::TIMEOUT, '<')
      ->execute();
    if ($lapsed > 0) {
      return TRUE;
    }

    // No row yet. If another request inserts first, the primary key refuses
    // this one: either that request holds the review, or the row is a live
    // claim that was there all along.
    try {
      $this->database->insert(self::TABLE)
        ->fields(['nid' => $nid, 'uid' => $uid, 'claimed' => $now, 'seen' => $now])
        ->execute();
    }
    catch (IntegrityConstraintViolationException) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Gives the review up, when the account is the one holding it.
   */
  public function release(int $nid, AccountInterface $account): void {
    $this->database->delete(self::TABLE)
      ->condition('nid', $nid)
      ->condition('uid', (int) $account->id())
      ->execute();
  }

  /**
   * Makes the account the holder, whoever held the review before.
   *
   * @return bool
   *   TRUE when the account now holds the review; FALSE, with nothing
   *   changed, when it lacks the permission.
   */
  public function takeOver(int $nid, AccountInterface $account): bool {
    if (!$this->canTakeOver($account)) {
      return FALSE;
    }
    $now = $this->time->getCurrentTime();
    $this->database->merge(self::TABLE)
      ->keys(['nid' => $nid])
      ->fields(['uid' => (int) $account->id(), 'claimed' => $now, 'seen' => $now])
      ->execute();
    return TRUE;
  }

  /**
   * Whether the account may take a review over from its holder.
   */
  public function canTakeOver(AccountInterface $account): bool {
    return (int) $account->id() !== 0 && $account->hasPermission(self::PERMISSION);
  }

  /**
   * Drops the review's claim, for when the review is deleted.
   */
  public function deleteForNode(int $nid): void {
    $this->database->delete(self::TABLE)
      ->condition('nid', $nid)
      ->execute();
  }

}
