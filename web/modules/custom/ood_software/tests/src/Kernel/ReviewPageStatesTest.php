<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Session\AnonymousUserSession;

/**
 * The review page shows the repo's two states and what a button changes.
 *
 * D8-3195: a reviewer could not tell from the review page whether the repo
 * was live or where its review stood, nor what sending a decision would move.
 *
 * @group ood_software
 */
class ReviewPageStatesTest extends ReviewStatesTestBase {

  /**
   * The labels of a list of badges.
   *
   * @param array<int, array{label: string}> $badges
   *   The badges.
   *
   * @return string[]
   *   Their labels.
   */
  protected static function labels(array $badges): array {
    return array_column($badges, 'label');
  }

  /**
   * A reviewer sees whether the repo is live and where its review stands.
   */
  public function testReviewerSeesBothStates(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, NULL, [], 'in_review');
    [$form, $text] = $this->page($this->reviewer, $review);
    $states = $form['#page']['states'];
    $this->assertSame(['Not live'], self::labels($states['catalog']));
    $this->assertSame(['In review'], self::labels($states['review']));
    $this->assertSame('reviewer working', $states['detail']);
    $this->assertFalse($states['public']);
    $this->assertMatchesRegularExpression('/In catalog:? Not live/', $text);
    $this->assertMatchesRegularExpression('/Review:? In review,? reviewer working/', $text);
    $this->assertStringContainsString('This review is shown to the public: No', $text);
  }

  /**
   * A repo with several apps lists each app's two values.
   */
  public function testMonorepoListsItsApps(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'ready_for_review']);
    $review = $this->review($repo, $apps);
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertSame([
      ['name' => 'Alpha', 'catalog' => 'Live', 'review' => 'In review'],
      ['name' => 'Beta', 'catalog' => 'Not live', 'review' => 'In review'],
    ], $form['#page']['states']['apps']);
    $this->assertStringContainsString('App In catalog Review Alpha Live In review Beta Not live In review', $text);
  }

  /**
   * One app's values are the repo's, so it gets no table of its own.
   */
  public function testOneAppHasNoTable(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    [$form, $text] = $this->page($this->reviewer, $this->review($repo, $apps));
    $this->assertSame([], $form['#page']['states']['apps']);
    $this->assertStringNotContainsString('App In catalog Review', $text);
  }

  /**
   * An older review shows the repo as it is now, and no Review value.
   *
   * The Review value belongs to the newer review.
   */
  public function testSupersededReviewHasNoReviewValue(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'published']);
    $old = $this->review($repo, $apps, ['accept', 'accept'], [], 'published');
    $this->review($repo, $apps);
    [$form, $text] = $this->page($this->reviewer, $old);
    $states = $form['#page']['states'];
    $this->assertNull($states['review']);
    $this->assertSame(['All 2 live'], self::labels($states['catalog']));
    $this->assertSame([
      ['name' => 'Alpha', 'catalog' => 'Live', 'review' => NULL],
      ['name' => 'Beta', 'catalog' => 'Live', 'review' => NULL],
    ], $states['apps']);
    $this->assertStringContainsString('App In catalog Alpha Live Beta Live', $text);
    $this->assertStringNotContainsString('In review', $text);
  }

  /**
   * A published review of a live repo is what the public can read.
   */
  public function testPublishedReviewOfALiveRepoIsPublic(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $review = $this->review($repo, $apps, ['accept'], [], 'published');
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertTrue($form['#page']['states']['public']);
    $this->assertStringContainsString('This review is shown to the public: Yes', $text);
    $this->assertSame(['Accepted'], self::labels($form['#page']['states']['review']));
  }

  /**
   * A published review is not public once its repo is out of the catalog.
   */
  public function testPublishedReviewOfARepoTakenDownIsNotPublic(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $review = $this->review($repo, $apps, ['accept'], [], 'published');
    $repo->set('moderation_state', 'archived')->save();
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertFalse($form['#page']['states']['public']);
    $this->assertStringContainsString('This review is shown to the public: No', $text);
    $this->assertSame(['Archived'], self::labels($form['#page']['states']['catalog']));
  }

  /**
   * The contributor's page carries no states block and no reviewer detail.
   */
  public function testContributorGetsNoStates(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, NULL, [], 'in_review');
    [$form, $text] = $this->page($this->owner, $review);
    $this->assertArrayNotHasKey('states', $form['#page']);
    $this->assertStringNotContainsString('reviewer working', $text);
    $this->assertStringNotContainsString('shown to the public', $text);
  }

  /**
   * Neither does the public summary, for a reviewer previewing or a visitor.
   */
  public function testPublicViewGetsNoStates(): void {
    [$repo, $apps] = $this->repo('published', ['published'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, ['accept'], [], 'published');
    foreach ([[$this->reviewer, '?view=public'], [new AnonymousUserSession(), '']] as [$user, $query]) {
      [$form, $text] = $this->page($user, $review, $query);
      $this->assertArrayNotHasKey('states', $form['#page']);
      $this->assertStringNotContainsString('shown to the public', $text);
      $this->assertStringNotContainsString('In catalog', $text);
    }
  }

  /**
   * A review whose repo is gone still opens, with no states.
   */
  public function testReviewWithoutARepo(): void {
    $review = $this->review(NULL, []);
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertArrayNotHasKey('states', $form['#page']);
    $this->assertStringNotContainsString('In catalog', $text);
  }

}
