<?php

namespace Drupal\Tests\ood_software\Unit\Service;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\ood_software\Service\AppverseStates as S;
use Drupal\ood_software\Service\DecisionOutcome;
use Drupal\Tests\UnitTestCase;

/**
 * Where a decision leaves a repo, its apps and the review (D8-3195).
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\DecisionOutcome
 */
class DecisionOutcomeTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The labels go through t(), and casting those needs the container.
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Where things stand, as RepoStates::forReview() gives it.
   *
   * @param string $catalog
   *   The repo's In catalog value.
   * @param string $review
   *   The repo's Review value.
   * @param array<string, array{0: string, 1: string}> $apps
   *   Verdict id => the app's In catalog and Review values.
   * @param bool $public
   *   Whether the review is public.
   *
   * @return array<string, mixed>
   *   The states.
   */
  private static function before(string $catalog, string $review, array $apps, bool $public = FALSE): array {
    $out = ['repo' => ['catalog' => $catalog, 'review' => $review], 'apps' => [], 'public' => $public];
    foreach ($apps as $id => [$appCatalog, $appReview]) {
      $out['apps'][$id] = ['name' => strtoupper($id), 'catalog' => $appCatalog, 'review' => $appReview];
    }
    return $out;
  }

  /**
   * @covers ::moves
   * @dataProvider firstSends
   */
  public function testFirstSend(string $decision, bool $live, string $catalog, string $review, bool $public): void {
    $now = $live ? S::LIVE : S::NOT_LIVE;
    $moves = DecisionOutcome::moves(self::before($now, S::IN_REVIEW, ['a' => [$now, S::IN_REVIEW]]), ['a' => $decision]);
    $this->assertSame([$now, $catalog], $moves['repo']['catalog']);
    $this->assertSame([S::IN_REVIEW, $review], $moves['repo']['review']);
    $this->assertSame([$now, $catalog], $moves['apps']['a']['catalog']);
    $this->assertSame([S::IN_REVIEW, $review], $moves['apps']['a']['review']);
    $this->assertSame('A', $moves['apps']['a']['name']);
    $this->assertSame([FALSE, $public], $moves['public']);
  }

  /**
   * Decision, repo live now, then In catalog, Review and public afterwards.
   *
   * @return array<string, array{string, bool, string, string, bool}>
   *   The cases.
   */
  public static function firstSends(): array {
    return [
      'accept, new' => ['accept', FALSE, S::LIVE, S::ACCEPTED, TRUE],
      'accept, live' => ['accept', TRUE, S::LIVE, S::ACCEPTED, TRUE],
      'suggestions, new' => ['accept_with_suggestions', FALSE, S::NOT_LIVE, S::ACCEPTED, FALSE],
      'suggestions, live' => ['accept_with_suggestions', TRUE, S::LIVE, S::ACCEPTED, FALSE],
      'changes, new' => ['request_changes', FALSE, S::NOT_LIVE, S::CHANGES_REQUESTED, FALSE],
      'changes, live' => ['request_changes', TRUE, S::LIVE, S::CHANGES_REQUESTED, FALSE],
      'decline, new' => ['reject', FALSE, S::NOT_LIVE, S::DECLINED, FALSE],
      'decline, live' => ['reject', TRUE, S::LIVE, S::DECLINED, FALSE],
    ];
  }

  /**
   * In a monorepo each app goes its own way, and a live app stays live.
   *
   * @covers ::moves
   * @covers ::rows
   */
  public function testMixedDecisions(): void {
    $before = self::before(S::LIVE, S::IN_REVIEW, ['a' => [S::NOT_LIVE, S::IN_REVIEW], 'b' => [S::LIVE, S::IN_REVIEW]]);
    $moves = DecisionOutcome::moves($before, ['a' => 'accept', 'b' => 'reject']);
    $this->assertSame([S::NOT_LIVE, S::LIVE], $moves['apps']['a']['catalog']);
    $this->assertSame([S::LIVE, S::LIVE], $moves['apps']['b']['catalog'], 'A declined app that is live stays live.');
    $this->assertSame([S::IN_REVIEW, S::DECLINED], $moves['apps']['b']['review']);
    $this->assertSame([S::IN_REVIEW, S::DECLINED], $moves['repo']['review']);
    $this->assertSame([FALSE, TRUE], $moves['public']);
    $this->assertSame([
      ['Repo', 'Live (no change)', 'In review → Declined'],
      ['A', 'Not live → Live', 'In review → Accepted'],
      ['B', 'Live (no change)', 'In review → Declined'],
      ['Shown to the public', 'No → Yes', ''],
    ], DecisionOutcome::rows($moves));

    // With nothing accepted, a new repo goes back for the app that can be fixed.
    $before = self::before(S::NOT_LIVE, S::IN_REVIEW, ['a' => [S::NOT_LIVE, S::IN_REVIEW], 'b' => [S::NOT_LIVE, S::IN_REVIEW]]);
    $moves = DecisionOutcome::moves($before, ['a' => 'request_changes', 'b' => 'reject']);
    $this->assertSame([S::NOT_LIVE, S::NOT_LIVE], $moves['repo']['catalog']);
    $this->assertSame([S::IN_REVIEW, S::CHANGES_REQUESTED], $moves['repo']['review']);
    $this->assertSame([FALSE, FALSE], $moves['public']);
  }

  /**
   * One app's row would repeat the repo's, so it has none.
   *
   * @covers ::rows
   */
  public function testRowsForOneApp(): void {
    $moves = DecisionOutcome::moves(self::before(S::NOT_LIVE, S::IN_REVIEW, ['a' => [S::NOT_LIVE, S::IN_REVIEW]]), ['a' => 'accept']);
    $this->assertSame([
      ['Repo', 'Not live → Live', 'In review → Accepted'],
      ['Shown to the public', 'No → Yes', ''],
    ], DecisionOutcome::rows($moves));
    $moves = DecisionOutcome::moves(self::before(S::ARCHIVED, S::IN_REVIEW, ['a' => [S::ARCHIVED, S::IN_REVIEW]]), ['a' => 'reject']);
    $this->assertSame(['Repo', 'Archived (no change)', 'In review → Declined'], DecisionOutcome::rows($moves)[0]);
    $this->assertSame(['Shown to the public', 'No (no change)', ''], DecisionOutcome::rows($moves)[1]);
  }

  /**
   * An updated decision moves things to where the new decision puts them.
   *
   * @covers ::moves
   * @covers ::updateSentences
   * @dataProvider updates
   *
   * @param array{0: string, 1: string, 2: bool} $now
   *   In catalog, Review and public before the update.
   * @param array{0: string, 1: string, 2: bool} $after
   *   The same afterwards.
   * @param string[] $sentences
   *   What the page says.
   */
  public function testUpdate(array $now, string $decision, bool $wasLive, array $after, array $sentences): void {
    $moves = DecisionOutcome::moves(self::before($now[0], $now[1], ['a' => [$now[0], $now[1]]], $now[2]), ['a' => $decision], TRUE, $wasLive);
    $this->assertSame([$now[0], $after[0]], $moves['repo']['catalog']);
    $this->assertSame([$now[0], $after[0]], $moves['apps']['a']['catalog']);
    $this->assertSame([$now[1], $after[1]], $moves['repo']['review']);
    $this->assertSame([$now[2], $after[2]], $moves['public']);
    $this->assertSame($sentences, array_map('strval', DecisionOutcome::updateSentences($moves)));
  }

  /**
   * Now, the new decision, whether the repo was live before the round, after.
   *
   * @return array<string, array<int, mixed>>
   *   The cases.
   */
  public static function updates(): array {
    $emailed = 'The contributor is emailed that this replaces the earlier decision.';
    return [
      // This review's Accept put the repo in the catalog; taking it back
      // takes the repo out again.
      'accept to changes, new repo' => [
        [S::LIVE, S::ACCEPTED, TRUE], 'request_changes', FALSE, [S::NOT_LIVE, S::CHANGES_REQUESTED, FALSE],
        ['The repo and its apps come out of the catalog.', 'The review stops being public.', $emailed],
      ],
      'accept to decline, new repo' => [
        [S::LIVE, S::ACCEPTED, TRUE], 'reject', FALSE, [S::NOT_LIVE, S::DECLINED, FALSE],
        ['The repo and its apps come out of the catalog.', 'The review stops being public.', $emailed],
      ],
      // A repo that was live before the round keeps its live version.
      'accept to changes, live repo' => [
        [S::LIVE, S::ACCEPTED, TRUE], 'request_changes', TRUE, [S::LIVE, S::CHANGES_REQUESTED, FALSE],
        ['The repo stays live in the catalog.', 'The review stops being public.', $emailed],
      ],
      'changes to accept' => [
        [S::NOT_LIVE, S::CHANGES_REQUESTED, FALSE], 'accept', FALSE, [S::LIVE, S::ACCEPTED, TRUE],
        ['The repo and the accepted apps go live in the catalog.', 'The review becomes public.', $emailed],
      ],
      'decline to accept' => [
        [S::NOT_LIVE, S::DECLINED, FALSE], 'accept', FALSE, [S::LIVE, S::ACCEPTED, TRUE],
        ['The repo and the accepted apps go live in the catalog.', 'The review becomes public.', $emailed],
      ],
      'changes to suggestions' => [
        [S::NOT_LIVE, S::CHANGES_REQUESTED, FALSE], 'accept_with_suggestions', FALSE, [S::NOT_LIVE, S::ACCEPTED, FALSE],
        ['Nothing goes live.', $emailed],
      ],
      'changes to decline' => [
        [S::NOT_LIVE, S::CHANGES_REQUESTED, FALSE], 'reject', FALSE, [S::NOT_LIVE, S::DECLINED, FALSE],
        ['Nothing goes live.', $emailed],
      ],
    ];
  }

  /**
   * What happens to one app, for the line that lists apps decided differently.
   *
   * @covers ::appSentence
   */
  public function testAppSentence(): void {
    $expected = [
      'accept' => ['goes live.', 'stays live.'],
      'accept_with_suggestions' => ['does not go live until you publish.', 'stays live.'],
      'request_changes' => ['does not go live; changes requested.', 'stays live as it is; the update goes back.'],
      'reject' => ['does not go live; declined.', 'stays live as it is; the update is declined.'],
    ];
    foreach ($expected as $decision => [$new, $live]) {
      $this->assertSame($new, (string) DecisionOutcome::appSentence($decision, FALSE));
      $this->assertSame($live, (string) DecisionOutcome::appSentence($decision, TRUE));
    }
  }

  /**
   * A decision for an app that is not listed still moves the repo.
   *
   * A verdict can have no app node; the applier plans from its decision all
   * the same.
   */
  public function testDecisionForAnAppThatIsNotListed(): void {
    $moves = DecisionOutcome::moves(self::before(S::NOT_LIVE, S::IN_REVIEW, []), ['9' => 'accept']);
    $this->assertSame([S::NOT_LIVE, S::LIVE], $moves['repo']['catalog']);
    $this->assertSame([S::IN_REVIEW, S::ACCEPTED], $moves['repo']['review']);
    $this->assertSame([FALSE, TRUE], $moves['public']);
    $this->assertSame([], $moves['apps']);
  }

  /**
   * @covers ::moves
   *
   * Once sent, the repo's Review value comes from its apps. A decision with
   * no app node counts only when none of them has a value.
   */
  public function testDecisionWithNoAppYieldsToTheAppsThatExist(): void {
    $before = self::before(S::NOT_LIVE, S::IN_REVIEW, ['a' => [S::NOT_LIVE, S::IN_REVIEW]]);
    $moves = DecisionOutcome::moves($before, ['a' => 'accept', '9' => 'reject']);
    $this->assertSame([S::NOT_LIVE, S::LIVE], $moves['repo']['catalog']);
    $this->assertSame([S::IN_REVIEW, S::ACCEPTED], $moves['repo']['review']);
  }

}
