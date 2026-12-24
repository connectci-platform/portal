<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\DecisionOutcome;
use Drupal\ood_software\Service\ReviewDecisionApplier;

/**
 * What the page says a decision will change is what sending it changes.
 *
 * D8-3195: the review page and the confirm page say where a decision leaves
 * the repo, its apps and the review. Each case here works that out, sends the
 * decision for real, and reads the states again.
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\DecisionOutcome
 */
class DecisionOutcomeMatchesTest extends ReviewStatesTestBase {

  /**
   * The decision applier.
   */
  protected function applier(): ReviewDecisionApplier {
    $applier = \Drupal::service('ood_software.review_decision_applier');
    assert($applier instanceof ReviewDecisionApplier);
    return $applier;
  }

  /**
   * The review's repo and apps as they are now, read fresh.
   *
   * @return array<string, mixed>
   *   What RepoStates::forReview() returns.
   */
  protected function now(NodeInterface $review): array {
    drupal_static_reset();
    foreach (['node', 'paragraph'] as $type) {
      \Drupal::entityTypeManager()->getStorage($type)->resetCache();
    }
    $review = Node::load($review->id());
    $this->assertInstanceOf(NodeInterface::class, $review);
    $states = \Drupal::service('ood_software.repo_states')->forReview($review, $this->applier()->appNodes($review), $this->applier()->appNames($review));
    $this->assertIsArray($states);
    return $states;
  }

  /**
   * Asserts the states now are the "after" of every move.
   *
   * @param array<string, mixed> $moves
   *   What DecisionOutcome::moves() said.
   */
  protected function assertLandedOn(array $moves, NodeInterface $review, string $case): void {
    $now = $this->now($review);
    $this->assertSame($moves['repo']['catalog'][1], $now['repo']['catalog'], "$case: repo, In catalog");
    $this->assertSame($moves['repo']['review'][1], $now['repo']['review'], "$case: repo, Review");
    $this->assertSame($moves['public'][1], $now['public'], "$case: shown to the public");
    $this->assertSame(array_keys($moves['apps']), array_keys($now['apps']), $case);
    foreach ($moves['apps'] as $id => $app) {
      $this->assertSame($app['catalog'][1], $now['apps'][$id]['catalog'], "$case: {$app['name']}, In catalog");
      $this->assertSame($app['review'][1], $now['apps'][$id]['review'], "$case: {$app['name']}, Review");
    }
  }

  /**
   * A repo with its apps: new, or live with an update waiting for review.
   *
   * @param bool[] $appsLive
   *   For each app, whether it is live with an update waiting.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: \Drupal\node\NodeInterface[]}
   *   The repo and its apps.
   */
  protected function submitted(bool $repoLive, array $appsLive): array {
    [$repo, $apps] = $this->repo($repoLive ? 'published' : 'ready_for_review', array_map(static fn (bool $live): string => $live ? 'published' : 'ready_for_review', $appsLive));
    _ood_software_repo_review_sync_suspended(TRUE);
    foreach ([$repo, ...$apps] as $node) {
      if ($node->isPublished()) {
        $this->addForwardRevision($node, 'ready_for_review');
      }
    }
    _ood_software_repo_review_sync_suspended(FALSE);
    return [$repo, $apps];
  }

  /**
   * Sends the decisions saved on the review, and checks where things land.
   *
   * @return array<string, mixed>
   *   The moves.
   */
  protected function sendAndCheck(NodeInterface $review, string $case): array {
    $before = $this->now($review);
    $moves = DecisionOutcome::moves($before, $this->applier()->appDecisions($review));
    $this->assertNull($this->applier()->send($review, 'A response.'), $case);
    $this->assertLandedOn($moves, $review, $case);
    return $moves;
  }

  /**
   * A first decision on a repo with one app.
   *
   * @covers ::moves
   * @dataProvider firstSends
   */
  public function testFirstSendMatches(string $decision, bool $live): void {
    [$repo, $apps] = $this->submitted($live, [$live]);
    $review = $this->review($repo, $apps, NULL, [$decision]);
    $this->sendAndCheck($review, $decision . ($live ? ' on a live repo' : ' on a new repo'));
  }

  /**
   * Each decision, on a new repo and on a live one with an update waiting.
   *
   * @return array<string, array{string, bool}>
   *   The cases.
   */
  public static function firstSends(): array {
    $cases = [];
    foreach (['accept', 'accept_with_suggestions', 'request_changes', 'reject'] as $decision) {
      $cases["$decision, new"] = [$decision, FALSE];
      $cases["$decision, live"] = [$decision, TRUE];
    }
    return $cases;
  }

  /**
   * Apps decided differently in one repo.
   *
   * @covers ::moves
   * @dataProvider mixedSends
   *
   * @param bool[] $appsLive
   *   Whether each app is live.
   * @param string[] $decisions
   *   Each app's decision.
   */
  public function testMixedMonorepoMatches(bool $repoLive, array $appsLive, array $decisions): void {
    [$repo, $apps] = $this->submitted($repoLive, $appsLive);
    $review = $this->review($repo, $apps, NULL, $decisions);
    $moves = $this->sendAndCheck($review, implode(' + ', $decisions));
    foreach (array_values($moves['apps']) as $i => $app) {
      if ($appsLive[$i]) {
        $this->assertSame('live', $app['catalog'][1], 'A live app stays live whatever its decision.');
      }
    }
  }

  /**
   * Whether the repo is live, whether each app is, and each app's decision.
   *
   * @return array<string, array{bool, bool[], string[]}>
   *   The cases.
   */
  public static function mixedSends(): array {
    return [
      'new app accepted, live app declined' => [TRUE, [FALSE, TRUE], ['accept', 'reject']],
      'new app sent back, live app declined' => [TRUE, [FALSE, TRUE], ['request_changes', 'reject']],
      'new repo, one accepted, one declined' => [FALSE, [FALSE, FALSE], ['accept', 'reject']],
      'new repo, one sent back, one declined' => [FALSE, [FALSE, FALSE], ['request_changes', 'reject']],
      'new repo, one accepted, one with suggestions' => [FALSE, [FALSE, FALSE], ['accept', 'accept_with_suggestions']],
    ];
  }

  /**
   * A decision replaced by another.
   *
   * @covers ::moves
   * @dataProvider updates
   */
  public function testUpdateMatches(string $first, string $second, bool $live): void {
    [$repo, $apps] = $this->submitted($live, [$live]);
    $review = $this->review($repo, $apps, NULL, [$first]);
    $this->assertNull($this->applier()->send($review, 'First response.'));

    $review = Node::load($review->id());
    $this->assertInstanceOf(NodeInterface::class, $review);
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $verdict->set('field_rvv_conclusion', $second)->save();
    }
    $before = $this->now($review);
    $review = Node::load($review->id());
    $this->assertInstanceOf(NodeInterface::class, $review);
    $sent = ReviewDecisionApplier::sent($review);
    $this->assertIsArray($sent);
    $this->assertSame($live, $sent['was_live']);
    $moves = DecisionOutcome::moves($before, $this->applier()->appDecisions($review), TRUE, (bool) $sent['was_live']);
    $this->assertNull($this->applier()->update($review, 'Updated response.'));
    $this->assertLandedOn($moves, $review, "$first to $second" . ($live ? ' on a live repo' : ' on a new repo'));
  }

  /**
   * The first decision, the one that replaces it, whether the repo was live.
   *
   * @return array<string, array{string, string, bool}>
   *   The cases.
   */
  public static function updates(): array {
    return [
      'accept to changes, new repo' => ['accept', 'request_changes', FALSE],
      'accept to changes, live repo' => ['accept', 'request_changes', TRUE],
      'accept to decline, new repo' => ['accept', 'reject', FALSE],
      'changes to accept' => ['request_changes', 'accept', FALSE],
      'decline to accept' => ['reject', 'accept', FALSE],
      'changes to suggestions' => ['request_changes', 'accept_with_suggestions', FALSE],
      'accept to suggestions, new repo' => ['accept', 'accept_with_suggestions', FALSE],
      'changes to accept, live repo' => ['request_changes', 'accept', TRUE],
    ];
  }

}
