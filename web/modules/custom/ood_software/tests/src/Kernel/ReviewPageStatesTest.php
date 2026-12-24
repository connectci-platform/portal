<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\ReviewDecision;
use Drupal\paragraphs\Entity\Paragraph;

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
    // Nor does the note by the Public Summary say it is.
    $this->assertStringNotContainsString('Shown to the public.', $text);
    $this->assertStringContainsString('The public cannot see this review while the repo is out of the catalog.', $text);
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

  /**
   * The lines of the "When you send this" list by a button.
   *
   * @param array<string, mixed> $effect
   *   The element.
   *
   * @return string[]
   *   Its lines.
   */
  protected static function effectLines(array $effect): array {
    return array_map('strval', $effect['list']['#items']);
  }

  /**
   * What the script draws the line from.
   *
   * @param array<string, mixed> $effect
   *   The element.
   *
   * @return array<string, mixed>
   *   The decoded data.
   */
  protected static function effectData(array $effect): array {
    return json_decode((string) $effect['#attributes']['data-effects'], TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * The line by the send button says what the saved decision would change.
   */
  public function testEffectLineMatchesTheSavedDecision(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    [$form, $text] = $this->page($this->reviewer, $this->review($repo, $apps, NULL, ['request_changes']));
    $expected = array_map('strval', ReviewDecision::consequences(['request_changes'], FALSE, 'owner'));
    $this->assertSame($expected, self::effectLines($form['actions']['send_decision']['effect']));
    // The list's items come out of the markup with nothing between them.
    $this->assertStringContainsString('When you send this' . implode('', $expected), $text);
    // The button is described by what is left and by what sending changes.
    $this->assertSame('arv-send-reason arv-send-effect', $form['actions']['send_decision']['button']['#attributes']['aria-describedby']);
  }

  /**
   * With an app undecided the line promises nothing.
   */
  public function testEffectLineBeforeAnyDecision(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review', 'ready_for_review']);
    [$form] = $this->page($this->reviewer, $this->review($repo, $apps, NULL, ['accept']));
    $this->assertSame(['Choose a decision for every app to see what sending does.'], self::effectLines($form['actions']['send_decision']['effect']));
  }

  /**
   * Apps decided differently each get a line, and a live app stays live.
   */
  public function testEffectLineForAMixedDecision(): void {
    [$repo, $apps] = $this->repo('published', ['ready_for_review', 'published']);
    [$form] = $this->page($this->reviewer, $this->review($repo, $apps, NULL, ['accept', 'reject']));
    $lines = self::effectLines($form['actions']['send_decision']['effect']);
    $this->assertSame('The repo stays live and the accepted apps go live.', $lines[0]);
    $this->assertContains('Alpha: goes live.', $lines);
    $this->assertContains('Beta: stays live as it is; the update is declined.', $lines);
    $this->assertStringNotContainsString('stay out of the catalog', implode(' ', $lines));
  }

  /**
   * The script has the words for every set of decisions that can be picked.
   */
  public function testEffectDataHasEverySet(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review', 'ready_for_review']);
    [$form] = $this->page($this->reviewer, $this->review($repo, $apps));
    $data = self::effectData($form['actions']['send_decision']['effect']);
    $this->assertCount(15, $data['sets']);
    $this->assertSame(array_map('strval', ReviewDecision::consequences(['accept', 'reject'], FALSE, 'owner')), $data['sets']['accept+reject']);
    $this->assertArrayHasKey('accept+accept_with_suggestions+request_changes+reject', $data['sets']);
    $this->assertSame('Choose a decision for every app to see what sending does.', $data['undecided']);
    $this->assertSame(['Alpha', 'Beta'], array_column($data['apps'], 'name'));
    $this->assertSame('Alpha: does not go live; changes requested.', reset($data['apps'])['request_changes']);
  }

  /**
   * While updating a sent decision, the line says what the update moves.
   *
   * Taking back the Accept that put a new repo in the catalog takes it out.
   */
  public function testEffectLineWhileUpdating(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $review = $this->review($repo, $apps, NULL, ['accept']);
    $applier = $this->container->get('ood_software.review_decision_applier');
    $this->assertNull($applier->send($review, 'Accepted.'));
    drupal_static_reset();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();

    [$form, $text] = $this->page($this->reviewer, $review, '?update=1');
    $emailed = 'The contributor is emailed that this replaces the earlier decision.';
    $this->assertSame(['The repo stays live in the catalog.', $emailed], self::effectLines($form['actions']['send_effect']));
    $data = self::effectData($form['actions']['send_effect']);
    $this->assertSame(['The repo and its apps come out of the catalog.', 'The review stops being public.', $emailed], $data['sets']['request_changes']);
    $this->assertSame(['The repo and its apps come out of the catalog.', 'The review stops being public.', $emailed], $data['sets']['reject']);
    $this->assertStringContainsString('When you send thisThe repo stays live in the catalog.', $text);
    // Save is not offered while updating, so nothing is said about saving.
    $this->assertStringNotContainsString('Saving changes the Public Summary and notes only.', $text);
  }

  /**
   * The other buttons say what they change in words on the page.
   */
  public function testButtonNotes(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    [, $text] = $this->page($this->reviewer, $this->review($repo, $apps));
    $this->assertStringContainsString('Saving changes nothing for the repo and tells nobody.', $text);

    // Sent back: the reviewer can start the next round for the contributor.
    [$repo, $apps] = $this->repo('needs_adjustment', ['needs_adjustment']);
    [$form, $text] = $this->page($this->reviewer, $this->review($repo, $apps, ['request_changes'], [], 'in_review'));
    $this->assertArrayHasKey('next_round', $form['actions']);
    $this->assertStringContainsString('Starts a new review of the latest commit. Review goes back to In review, the catalog does not change, and the contributor is not told.', $text);
    $this->assertStringContainsString('Saving changes the Public Summary and notes only.', $text);
    $this->assertArrayNotHasKey('title', $form['actions']['next_round']['#attributes']);
  }

  /**
   * Sets one app's decision, and the duplicate check an Accept needs.
   */
  protected function decide(NodeInterface $review, int $app, string $decision): void {
    $verdict = Paragraph::load($review->get('field_arv_verdicts')->getValue()[$app]['target_id']);
    $verdict->set('field_rvv_conclusion', $decision)->set('field_rvv_duplicate', 'none')->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    drupal_static_reset();
  }

  /**
   * The confirm page shows where a first decision leaves the repo.
   */
  public function testConfirmShowsBeforeAndAfterOnAFirstSend(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    [$form, $text] = $this->confirm($review);
    $this->assertArrayHasKey('submit', $form['actions']);
    $this->assertSame(['', 'In catalog', 'Review'], array_map('strval', $form['outcome']['#header']));
    $this->assertSame([
      ['Repo', 'Not live → Live', 'In review → Accepted'],
      ['Shown to the public', 'No → Yes', ''],
    ], $form['outcome']['#rows']);
    $this->assertStringContainsString('When you send this', $text);
    $this->assertStringContainsString('The review becomes public, so anyone can read it.', $text);
    $this->assertStringContainsString('Repo Not live → Live In review → Accepted', $text);
    $this->assertStringContainsString('Shown to the public No → Yes', $text);
  }

  /**
   * A repo with several apps gets a row for each.
   */
  public function testConfirmListsEachAppOfSeveral(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    $this->decide($review, 1, 'reject');
    [$form] = $this->confirm($review);
    // The repo's one Review value is AppverseStates::overall() of its apps'.
    $this->assertSame([
      ['Repo', 'Live (no change)', 'In review → Declined'],
      ['Alpha', 'Live (no change)', 'In review → Accepted'],
      ['Beta', 'Not live (no change)', 'In review → Declined'],
      ['Shown to the public', 'No → Yes', ''],
    ], $form['outcome']['#rows']);
  }

  /**
   * An update shows where it moves things from where they are now.
   *
   * In the new words: no stored state name reaches the page.
   */
  public function testConfirmShowsBeforeAndAfterOnAnUpdate(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    $this->assertNull($this->container->get('ood_software.review_decision_applier')->send(Node::load($review->id()), 'Accepted.'));
    $this->decide($review, 0, 'request_changes');

    [$form, $text] = $this->confirm($review, '?update=1');
    $this->assertSame([
      ['Repo', 'Live → Not live', 'Accepted → Changes requested'],
      ['Shown to the public', 'Yes → No', ''],
    ], $form['outcome']['#rows']);
    $this->assertSame([
      'The repo and its apps come out of the catalog.',
      'The review stops being public.',
      'The contributor is emailed that this replaces the earlier decision.',
    ], array_map('strval', $form['moves']['#items']));
    foreach (['needs adjustment', 'needs_adjustment', 'ready for review', 'ready_for_review', 'published'] as $raw) {
      $this->assertStringNotContainsStringIgnoringCase($raw, $text);
    }
  }

  /**
   * The email preview, with something still to do, shows the same table.
   */
  public function testPreviewShowsTheSameTable(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    // An Accept waits on the duplicate check.
    Paragraph::load($review->get('field_arv_verdicts')->getValue()[0]['target_id'])->set('field_rvv_duplicate', NULL)->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    [$form, $text] = $this->confirm($review, '?preview=1');
    $this->assertArrayNotHasKey('submit', $form['actions']);
    $this->assertStringContainsString('Before you can send:', $text);
    $this->assertSame([
      ['Repo', 'Not live → Live', 'In review → Accepted'],
      ['Shown to the public', 'No → Yes', ''],
    ], $form['outcome']['#rows']);
  }

  /**
   * A decision that cannot be sent says where the repo stands in the new words.
   */
  public function testBlockedMessagesUseTheNewWords(): void {
    $applier = $this->container->get('ood_software.review_decision_applier');
    [$repo, $apps] = $this->repo('needs_adjustment', ['needs_adjustment']);
    $message = (string) $applier->repoBlocker($this->review($repo, $apps, NULL, ['accept']));
    $this->assertStringContainsString('is Changes requested, not awaiting review', strip_tags($message));
    $this->assertStringNotContainsString('needs adjustment', $message);

    [$repo, $apps] = $this->repo('declined', ['declined']);
    $this->assertStringContainsString('is Declined, not awaiting review', strip_tags((string) $applier->repoBlocker($this->review($repo, $apps, NULL, ['accept']))));

    [$repo, $apps] = $this->repo('draft', ['draft']);
    // Draft is where a repo sits before it is submitted and after it is pulled
    // back, so the word has to be true of both.
    $this->assertStringContainsString('is back with the contributor, not awaiting review', strip_tags((string) $applier->repoBlocker($this->review($repo, $apps, NULL, ['accept']))));

    [$repo, $apps] = $this->repo('archived', ['archived']);
    $message = strip_tags((string) $applier->updateBlocker($this->review($repo, $apps, ['accept'])));
    $this->assertStringContainsString('is Archived, so the decision cannot be updated.', $message);
  }

  /**
   * Names reach the line as they were typed, not as HTML entities.
   */
  public function testEffectLineKeepsNamesAsTyped(): void {
    $this->owner->setUsername("Mary O'Brien")->save();
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review', 'ready_for_review']);
    $apps[0]->setTitle('R & Python')->setSyncing(TRUE)->save();
    [$form] = $this->page($this->reviewer, $this->review($repo, $apps, NULL, ['accept', 'reject']));
    $effect = $form['actions']['send_decision']['effect'];
    $lines = implode(' | ', self::effectLines($effect));
    $this->assertStringContainsString("Mary O'Brien", $lines);
    $this->assertStringContainsString('R & Python: goes live.', $lines);
    $drawn = json_encode(self::effectData($effect), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $this->assertStringNotContainsString('&#039;', $drawn);
    $this->assertStringNotContainsString('&amp;', $drawn);
  }

  /**
   * A decision on a verdict with no app still counts on the confirm page.
   *
   * The applier plans from every decision, whether or not the app has a node.
   */
  public function testConfirmCountsADecisionWithNoApp(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    Paragraph::load($review->get('field_arv_verdicts')->getValue()[0]['target_id'])->set('field_rvv_app_ref', NULL)->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    [$form] = $this->confirm($review);
    $this->assertSame([
      ['Repo', 'Not live → Live', 'In review → Accepted'],
      ['Shown to the public', 'No → Yes', ''],
    ], $form['outcome']['#rows']);
  }

  /**
   * A reviewer kept out by another's claim gets no words for absent buttons.
   */
  public function testAnotherReviewersClaimHidesTheLineAndTheNote(): void {
    $second = $this->createUser(['access content', 'administer appverse content'], 'second');
    $claims = $this->container->get('ood_software.review_claim');
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    $review = $this->review($repo, $apps, NULL, ['accept']);
    $this->assertTrue($claims->claim((int) $review->id(), $second));
    [, $text] = $this->page($this->reviewer, $review);
    $this->assertStringNotContainsString('When you send this', $text);
    $this->assertStringNotContainsString('Choose a decision for every app', $text);

    [$repo, $apps] = $this->repo('needs_adjustment', ['needs_adjustment']);
    $review = $this->review($repo, $apps, ['request_changes'], [], 'in_review');
    $this->assertTrue($claims->claim((int) $review->id(), $second));
    [, $text] = $this->page($this->reviewer, $review);
    $this->assertStringNotContainsString('Starts a new review of the latest commit', $text);
  }

  /**
   * While updating, an app that leaves the catalog on its own is named.
   *
   * The repo stays live on the other app, so the repo's sentence does not
   * cover it.
   */
  public function testEffectLineWhileUpdatingNamesAnAppThatComesOut(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review', 'ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    $this->decide($review, 1, 'accept');
    $this->assertNull($this->container->get('ood_software.review_decision_applier')->send(Node::load($review->id()), 'Accepted.'));
    drupal_static_reset();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();

    [$form] = $this->page($this->reviewer, $review, '?update=1');
    $data = self::effectData($form['actions']['send_effect']);
    $beta = array_values($data['apps'])[1];
    $this->assertSame('Beta: comes out of the catalog.', $beta['reject']);
    $this->assertSame('Beta: comes out of the catalog.', $beta['request_changes']);
    // Staying live is not news.
    $this->assertArrayNotHasKey('accept', $beta);
    $pids = array_keys($data['apps']);
    $lines = \Drupal\ood_software\Form\ReviewPageForm::effectLines($data, [$pids[0] => 'accept', $pids[1] => 'reject']);
    $this->assertContains('The repo stays live in the catalog.', $lines);
    $this->assertContains('Beta: comes out of the catalog.', $lines);
    // When the repo itself comes out, its sentence covers every app.
    $lines = \Drupal\ood_software\Form\ReviewPageForm::effectLines($data, [$pids[0] => 'reject', $pids[1] => 'reject']);
    $this->assertSame([], array_filter($lines, static fn (string $line): bool => str_contains($line, 'Beta:')));
  }

  /**
   * While updating, an app that goes live for the first time is named.
   *
   * Even when every app gets the same decision: the repo was live already, so
   * its sentence says only that it stays live.
   */
  public function testEffectLineWhileUpdatingNamesAnAppThatGoesLive(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'ready_for_review']);
    $review = $this->review($repo, $apps);
    $this->decide($review, 0, 'accept');
    $this->decide($review, 1, 'request_changes');
    $this->assertNull($this->container->get('ood_software.review_decision_applier')->send(Node::load($review->id()), 'One to fix.'));
    drupal_static_reset();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();

    [$form] = $this->page($this->reviewer, $review, '?update=1');
    $data = self::effectData($form['actions']['send_effect']);
    $pids = array_keys($data['apps']);
    $lines = \Drupal\ood_software\Form\ReviewPageForm::effectLines($data, [$pids[0] => 'accept', $pids[1] => 'accept']);
    $this->assertContains('The repo stays live in the catalog.', $lines);
    $this->assertContains('Beta: goes live.', $lines);
    $this->assertSame([], array_filter($lines, static fn (string $line): bool => str_contains($line, 'Alpha:')));
  }

}
