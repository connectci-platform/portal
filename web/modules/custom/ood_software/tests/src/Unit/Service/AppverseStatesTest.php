<?php

namespace Drupal\Tests\ood_software\Unit\Service;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\ood_software\Service\AppverseStates as S;
use Drupal\Tests\UnitTestCase;

/**
 * The rules for the two states Appverse shows (D8-3195).
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\AppverseStates
 */
class AppverseStatesTest extends UnitTestCase {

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
   * @covers ::review
   * @dataProvider reviews
   */
  public function testReview(string $state, bool $inRound, ?string $last, string $expected): void {
    $this->assertSame($expected, S::review($state, $inRound, $last));
  }

  /**
   * Effective state, in a round, value of the last decision, expected.
   *
   * @return array<string, array{string, bool, ?string, string}>
   *   The cases.
   */
  public static function reviews(): array {
    return [
      'sent back' => ['needs_adjustment', FALSE, 'changes_requested', 'changes_requested'],
      'sent back from the hub, no review' => ['needs_adjustment', FALSE, NULL, 'changes_requested'],
      'sent back, then rechecked' => ['needs_adjustment', TRUE, 'changes_requested', 'changes_requested'],
      'declined' => ['declined', FALSE, 'declined', 'declined'],
      'added' => ['draft', FALSE, NULL, 'not_submitted'],
      'draft an admin ran a check on' => ['draft', TRUE, NULL, 'not_submitted'],
      'submitted' => ['ready_for_review', TRUE, NULL, 'in_review'],
      're-submitted' => ['ready_for_review', TRUE, 'changes_requested', 'in_review'],
      'live, new report' => ['published', TRUE, 'accepted', 'in_review'],
      'waiting for Publish' => ['ready_for_review', FALSE, 'accepted', 'accepted'],
      'live' => ['published', FALSE, 'accepted', 'accepted'],
      'taken down' => ['draft', FALSE, 'accepted', 'accepted'],
      'sent back, then withdrawn' => ['draft', FALSE, 'changes_requested', 'changes_requested'],
      'listed before reviews' => ['published', FALSE, NULL, 'not_reviewed'],
      'archived, no review' => ['archived', FALSE, NULL, 'not_reviewed'],
    ];
  }

  /**
   * @covers ::catalog
   */
  public function testCatalog(): void {
    $this->assertSame('live', S::catalog('published', TRUE));
    $this->assertSame('not_live', S::catalog('published', TRUE, FALSE));
    $this->assertSame('not_live', S::catalog('published', FALSE));
    $this->assertSame('not_live', S::catalog('ready_for_review', FALSE));
    $this->assertSame('archived', S::catalog('archived', FALSE));
  }

  /**
   * A card names the one decision that leaves someone with something to do.
   *
   * @covers ::overall
   */
  public function testOverall(): void {
    $this->assertSame('changes_requested', S::overall(['accepted', 'declined', 'changes_requested']));
    $this->assertSame('declined', S::overall(['accepted', 'declined']));
    $this->assertSame('accepted', S::overall(['accepted']));
    $this->assertNull(S::overall([]));
  }

  /**
   * @covers ::fromDecision
   */
  public function testFromDecision(): void {
    $this->assertSame('accepted', S::fromDecision('accept'));
    $this->assertSame('accepted', S::fromDecision('accept_with_suggestions'));
    $this->assertSame('changes_requested', S::fromDecision('request_changes'));
    $this->assertSame('declined', S::fromDecision('reject'));
    $this->assertNull(S::fromDecision(NULL));
    $this->assertNull(S::fromDecision('nonsense'));
  }

  /**
   * No stored combination is left without a value or a label.
   *
   * @covers ::review
   * @covers ::reviewLabel
   */
  public function testEveryCombinationHasOneValue(): void {
    foreach (['draft', 'ready_for_review', 'needs_adjustment', 'published', 'declined', 'archived'] as $state) {
      foreach ([TRUE, FALSE] as $inRound) {
        foreach ([NULL, 'accepted', 'changes_requested', 'declined'] as $last) {
          $value = S::review($state, $inRound, $last);
          $this->assertContains($value, S::REVIEW_VALUES);
          $this->assertNotSame('', S::reviewLabel($value));
        }
      }
    }
  }

  /**
   * @covers ::catalogLabel
   * @covers ::reviewLabel
   * @covers ::modifier
   */
  public function testLabelsAndColors(): void {
    $catalog = ['live' => ['Live', 'success'], 'not_live' => ['Not live', 'muted'], 'archived' => ['Archived', 'muted']];
    foreach ($catalog as $value => [$label, $modifier]) {
      $this->assertSame($label, S::catalogLabel($value));
      $this->assertSame($modifier, S::modifier($value));
    }
    $review = [
      'not_submitted' => ['Not submitted', 'muted'],
      'in_review' => ['In review', 'warning'],
      'changes_requested' => ['Changes requested', 'warning'],
      'accepted' => ['Accepted', 'success'],
      'declined' => ['Declined', 'error'],
      'not_reviewed' => ['Not reviewed', 'muted'],
    ];
    $this->assertSame(array_keys($review), S::REVIEW_VALUES);
    foreach ($review as $value => [$label, $modifier]) {
      $this->assertSame($label, S::reviewLabel($value));
      $this->assertSame($modifier, S::modifier($value));
    }
  }

  /**
   * @covers ::detail
   * @covers ::detailLabel
   * @dataProvider details
   */
  public function testDetail(string $review, ?string $run, bool $started, bool $ready, bool $newReport, string $label): void {
    $this->assertSame($label, S::detailLabel(S::detail($review, $run, $started, $ready, $newReport)));
  }

  /**
   * Review, run status, started, ready to publish, new report, label.
   *
   * @return array<int, array{string, ?string, bool, bool, bool, string}>
   *   The cases.
   */
  public static function details(): array {
    return [
      ['in_review', NULL, FALSE, FALSE, FALSE, 'automated check not started'],
      ['in_review', 'pending', FALSE, FALSE, FALSE, 'automated check queued'],
      ['in_review', 'in_progress', FALSE, FALSE, FALSE, 'automated check running'],
      ['in_review', 'error', FALSE, FALSE, FALSE, 'automated check failed'],
      ['in_review', 'complete', FALSE, FALSE, FALSE, 'waiting for a reviewer'],
      ['in_review', 'complete', TRUE, FALSE, FALSE, 'reviewer working'],
      // An app accepted last round can still be published, but what the
      // reviewer needs to know is how this round's check went.
      ['in_review', 'error', TRUE, TRUE, FALSE, 'automated check failed'],
      ['accepted', 'complete', TRUE, TRUE, FALSE, 'ready to publish'],
      ['changes_requested', 'complete', TRUE, TRUE, FALSE, 'ready to publish'],
      ['changes_requested', 'complete', FALSE, FALSE, TRUE, 'new report ready'],
      ['accepted', 'complete', TRUE, FALSE, FALSE, ''],
      ['accepted', 'error', FALSE, FALSE, FALSE, ''],
    ];
  }

}
