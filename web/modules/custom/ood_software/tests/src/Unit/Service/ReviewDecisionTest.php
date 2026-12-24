<?php

namespace Drupal\Tests\ood_software\Unit\Service;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\ood_software\Service\ReviewDecision;

/**
 * Sending a review's decision: when it may be sent, and what it says.
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\ReviewDecision
 */
class ReviewDecisionTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Every app needs a decision; the response is required unless the overall
   * (strictest) decision is Accept.
   *
   * @covers ::problems
   * @dataProvider problemCases
   *
   * @param array<string, string|null> $apps
   *   App name => its decision.
   */
  public function testProblems(array $apps, string $response, int $expected): void {
    $this->assertCount($expected, ReviewDecision::problems($apps, $response));
  }

  /**
   * Decisions and a response, with how many problems they raise.
   *
   * @return array<string, array<int, mixed>>
   */
  public static function problemCases(): array {
    return [
      'accept, no response' => [['App' => 'accept'], '', 0],
      'suggestions need a response' => [['App' => 'accept_with_suggestions'], ' ', 1],
      'suggestions with a response' => [['App' => 'accept_with_suggestions'], 'Please add a LICENSE.', 0],
      'request changes need a response' => [['App' => 'request_changes'], '', 1],
      'reject needs a response' => [['App' => 'reject'], '', 1],
      'an undecided app' => [['One' => 'accept', 'Two' => NULL], '', 1],
      // The strictest app decides whether a response is required.
      'monorepo, one app sent back' => [['One' => 'accept', 'Two' => 'request_changes'], '', 1],
      'no apps' => [[], 'text', 1],
    ];
  }

  /**
   * Each app goes its own way, and the repo is published when any app is.
   *
   * @covers ::plan
   * @dataProvider planCases
   *
   * @param array<string, string> $apps
   *   App key => its decision.
   * @param array<string, string|null> $appMoves
   *   App key => its expected move.
   */
  public function testPlan(array $apps, ?string $repo, array $appMoves, ?string $review): void {
    $this->assertSame(['repo' => $repo, 'apps' => $appMoves, 'review' => $review], ReviewDecision::plan($apps));
  }

  /**
   * App decisions, with the repo, app and review moves they plan.
   *
   * @return array<string, array<int, mixed>>
   */
  public static function planCases(): array {
    return [
      'single accept' => [['a' => 'accept'], 'publish', ['a' => 'publish'], 'publish'],
      'single suggestions waits for Publish' => [['a' => 'accept_with_suggestions'], NULL, ['a' => NULL], NULL],
      // An app moves itself even when it goes where the repo goes (#50).
      'single request changes' => [['a' => 'request_changes'], 'needs_adjustment', ['a' => 'needs_adjustment'], NULL],
      'single reject' => [['a' => 'reject'], 'declined', ['a' => 'declined'], NULL],
      'one accepted, one sent back' => [['a' => 'accept', 'b' => 'request_changes'], 'publish', ['a' => 'publish', 'b' => 'needs_adjustment'], 'publish'],
      'one accepted, one declined' => [['a' => 'accept', 'b' => 'reject'], 'publish', ['a' => 'publish', 'b' => 'declined'], 'publish'],
      'suggestions and sent back: the repo waits' => [['a' => 'accept_with_suggestions', 'b' => 'request_changes'], NULL, ['a' => NULL, 'b' => 'needs_adjustment'], NULL],
      'accept and suggestions' => [['a' => 'accept', 'b' => 'accept_with_suggestions'], 'publish', ['a' => 'publish', 'b' => NULL], 'publish'],
      // Declined only when every app is; a fixable app sends the repo back.
      'sent back and declined' => [['a' => 'request_changes', 'b' => 'reject'], 'needs_adjustment', ['a' => 'needs_adjustment', 'b' => 'declined'], NULL],
      'all declined' => [['a' => 'reject', 'b' => 'reject'], 'declined', ['a' => 'declined', 'b' => 'declined'], NULL],
    ];
  }

  /**
   * The confirm page's button names the decision and who it goes to.
   *
   * @covers ::confirmLabel
   */
  public function testConfirmLabel(): void {
    $this->assertSame('Accept with suggestions and send to Dana', (string) ReviewDecision::confirmLabel(['a' => 'accept_with_suggestions'], 'Dana'));
    $this->assertSame('Accept, publish and send to Dana', (string) ReviewDecision::confirmLabel(['a' => 'accept', 'b' => 'accept'], 'Dana'));
    $this->assertSame('Request changes and send to Dana', (string) ReviewDecision::confirmLabel(['a' => 'request_changes'], 'Dana'));
    $this->assertSame('Decline and send to Dana', (string) ReviewDecision::confirmLabel(['a' => 'reject'], 'Dana'));
    $this->assertSame('Decline and send to the contributor', (string) ReviewDecision::confirmLabel(['a' => 'reject'], ''));
    $this->assertSame('Send to Dana', (string) ReviewDecision::confirmLabel(['a' => NULL], 'Dana'));
    $this->assertSame('Send decisions (1 accepted, 2 changes requested) to Dana', (string) ReviewDecision::confirmLabel(['a' => 'request_changes', 'b' => 'accept', 'c' => 'request_changes'], 'Dana'));
  }

  /**
   * The confirm page's heading says the decision whole.
   *
   * @covers ::headline
   */
  public function testHeadline(): void {
    $this->assertSame('Request changes on example', (string) ReviewDecision::headline(['a' => 'request_changes'], 'example'));
    $this->assertSame('Accept example with suggestions', (string) ReviewDecision::headline(['a' => 'accept_with_suggestions'], 'example'));
    $this->assertSame('Send the decisions on example', (string) ReviewDecision::headline(['a' => 'accept', 'b' => 'reject'], 'example'));
  }

  /**
   * What sending causes, the public side stated plainly.
   *
   * @covers ::consequences
   */
  public function testConsequences(): void {
    $say = fn (array $d, bool $live): string => implode(' ', array_map('strval', ReviewDecision::consequences($d, $live, 'Ada')));
    $accept = $say(['a' => 'accept'], FALSE);
    $this->assertStringContainsString('The repo and its apps go live in the catalog.', $accept, 'Accept publishes.');
    $this->assertStringContainsString('The review becomes public, so anyone can read it.', $accept);

    $withSuggestions = $say(['a' => 'accept_with_suggestions'], FALSE);
    $this->assertStringContainsString('Nothing goes live yet', $withSuggestions, 'Accept with suggestions publishes nothing.');
    $this->assertStringContainsString('The review is not public yet. Publish it from the review when you are ready.', $withSuggestions, 'and says what is left to do.');

    $this->assertStringContainsString('stays live as it is', $say(['a' => 'request_changes'], TRUE), 'A live repo stays in the catalog.');
    $this->assertStringNotContainsString('stays live', $say(['a' => 'request_changes'], FALSE), 'One that was never live has nothing to keep.');
    // The whole text for the common case, as a reviewer reads it.
    $this->assertSame([
      'The repo does not go live. It goes back to the contributor for changes.',
      'The public cannot see the review.',
      'Ada can read the review, make the changes and re-submit the repo for another review.',
    ], array_map('strval', ReviewDecision::consequences(['a' => 'request_changes'], FALSE, 'Ada')));
    $this->assertStringContainsString('The public cannot see the review.', $say(['a' => 'reject'], FALSE));
    // A review is public or not; published is a word for the catalog.
    foreach (['accept', 'accept_with_suggestions', 'request_changes', 'reject'] as $decision) {
      $this->assertStringNotContainsString('review is published', $say(['a' => $decision], FALSE));
      $this->assertStringNotContainsString('review is not published', $say(['a' => $decision], FALSE));
    }

    $mixed = $say(['a' => 'accept', 'b' => 'reject'], FALSE);
    $this->assertStringContainsString('goes live with the accepted apps', $mixed);
    // Each outcome stands on its own, without a "Catalog:" or "Review:" label.
    foreach (['accept', 'accept_with_suggestions', 'request_changes', 'reject'] as $decision) {
      foreach ([TRUE, FALSE] as $live) {
        $this->assertDoesNotMatchRegularExpression('/(Catalog|Review):/', $say(['a' => $decision], $live) . $say(['a' => $decision, 'b' => 'reject'], $live));
      }
    }
    // A declined app that is live stays live, so nothing here says otherwise.
    $this->assertStringNotContainsString('stay out of the catalog', $say(['a' => 'accept', 'b' => 'reject'], TRUE));
    $this->assertStringNotContainsString('stay out of the catalog', $mixed);
  }

  /**
   * The decision-sent view says who the repo waits on.
   *
   * @covers ::waitingOn
   */
  public function testWaitingOn(): void {
    $this->assertStringStartsWith('Waiting on Matt to re-submit', ReviewDecision::waitingOn(['a' => 'request_changes'], FALSE, 'Matt'));
    // A monorepo with one app live and one sent back still waits on them.
    $this->assertStringStartsWith('Waiting on Matt to re-submit', ReviewDecision::waitingOn(['a' => 'accept', 'b' => 'request_changes'], FALSE, 'Matt'));
    $this->assertStringStartsWith('Waiting on a reviewer to publish', ReviewDecision::waitingOn(['a' => 'accept_with_suggestions'], TRUE, 'Matt'));
    $this->assertSame('Nothing to wait on: it is in the AppVerse catalog.', ReviewDecision::waitingOn(['a' => 'accept_with_suggestions'], FALSE, 'Matt'));
    $this->assertSame('Nothing to wait on: it is in the AppVerse catalog.', ReviewDecision::waitingOn(['a' => 'accept'], FALSE, 'Matt'));
    $this->assertSame('Nothing to wait on: it was declined.', ReviewDecision::waitingOn(['a' => 'reject'], FALSE, 'Matt'));
  }

  /**
   * An updated decision names the state each part ends in.
   *
   * @covers ::updateTargets
   * @dataProvider updateCases
   *
   * @param array<string, string> $apps
   *   Verdict id => decision.
   * @param array<string, bool> $live
   *   Verdict id => whether the app is live.
   * @param array<string, mixed> $expected
   *   The targets.
   */
  public function testUpdateTargets(array $apps, array $live, bool $wasLive, array $expected): void {
    $this->assertSame($expected, ReviewDecision::updateTargets($apps, $live, $wasLive));
  }

  /**
   * Decisions, live apps and the targets an update moves them to.
   *
   * @return array<string, array<int, mixed>>
   */
  public static function updateCases(): array {
    return [
      'changes requested, now accepted' => [['a' => 'accept'], ['a' => FALSE], FALSE,
        ['repo' => 'published', 'apps' => ['a' => 'published'], 'review' => 'published']],
      'changes requested, now suggestions' => [['a' => 'accept_with_suggestions'], ['a' => FALSE], FALSE,
        ['repo' => 'ready_for_review', 'apps' => ['a' => 'ready_for_review'], 'review' => 'in_review']],
      // A live repo under re-review stays live; so does a live app.
      'live repo, now suggestions' => [['a' => 'accept_with_suggestions'], ['a' => TRUE], TRUE,
        ['repo' => 'published', 'apps' => ['a' => NULL], 'review' => 'in_review']],
      'accepted, now changes requested' => [['a' => 'request_changes'], ['a' => TRUE], FALSE,
        ['repo' => 'needs_adjustment', 'apps' => ['a' => 'needs_adjustment'], 'review' => 'in_review']],
      'now declined' => [['a' => 'reject', 'b' => 'reject'], [], FALSE,
        ['repo' => 'declined', 'apps' => ['a' => 'declined', 'b' => 'declined'], 'review' => 'in_review']],
      // Declined only when every app is; one fixable app sends it back.
      'mixed: one sent back, one declined' => [['a' => 'request_changes', 'b' => 'reject'], [], FALSE,
        ['repo' => 'needs_adjustment', 'apps' => ['a' => 'needs_adjustment', 'b' => 'declined'], 'review' => 'in_review']],
      'mixed: one accepted, one sent back' => [['a' => 'accept', 'b' => 'request_changes'], [], FALSE,
        ['repo' => 'published', 'apps' => ['a' => 'published', 'b' => 'needs_adjustment'], 'review' => 'published']],
    ];
  }

}
