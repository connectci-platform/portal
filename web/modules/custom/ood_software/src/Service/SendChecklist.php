<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * What is left to do before a review's decision can be sent (D8-3193).
 *
 * The review page lists it under the send button. js/appverse-review.js keeps
 * that list current as the reviewer types, from the same texts (texts()), but
 * has its own copy of the rules: change both.
 *
 * The review page lists it under the send button. js/appverse-review.js keeps
 * that list current as the reviewer types, from the same texts (texts()), but
 * has its own copy of the rules: change both.
 *
 * This is guidance. ReviewDecision, ReviewFloors, GateCheck and
 * DuplicateCheck::problems() are what refuse a send, and the email preview
 * lists what they say.
 *
 * Pure.
 */
final class SendChecklist {

  /**
   * The items still missing, each with the page element to go to.
   *
   * @param array<int|string, array{name: string, decision: ?string, outcome: ?string, note: string, backed: bool, kept: bool}> $apps
   *   Verdict id => the app's name, decision and duplicate check. backed is
   *   as DuplicateCheck::needsNote() takes it. kept is whether the outcome is
   *   a saved "No other app" from before that needed a rationale.
   * @param string $response
   *   The email to the contributor.
   * @param array<int, array{target: string, name: string, apps: array<int, int|string>}> $gates
   *   Required checks waiting for the reviewer's result (GateCheck).
   *
   * @return array<int, array{target: string, text: \Drupal\Core\StringTranslation\TranslatableMarkup}>
   *   The items. target is an element id on the review page, or ''.
   */
  public static function missing(array $apps, string $response, array $gates = []): array {
    if ($apps === []) {
      return [['target' => '', 'text' => new TranslatableMarkup('The review has no apps to decide.')]];
    }
    $decided = static fn (?string $d): bool => in_array($d, ReviewProgress::DECISIONS, TRUE);
    $items = [];
    foreach ($apps as $pid => $app) {
      if (!$decided($app['decision'])) {
        $items[] = ['target' => 'decision-' . $pid, 'text' => self::text('decision', $app['name'])];
      }
    }
    $overall = ReviewProgress::strictestDecision(array_column($apps, 'decision'));
    if ($overall !== NULL && $overall !== 'accept' && trim($response) === '') {
      $items[] = ['target' => 'arv-response', 'text' => self::text('response')];
    }
    foreach (GateCheck::blocking(array_map(static fn (array $app): ?string => $app['decision'], $apps), $gates) as $gate) {
      $items[] = ['target' => $gate['target'], 'text' => self::text('gate', $gate['name'])];
    }
    foreach ($apps as $pid => $app) {
      $recorded = isset(DuplicateCheck::OUTCOMES[$app['outcome'] ?? '']);
      $key = NULL;
      if ($recorded) {
        // A save is refused without it, so it is listed for any decision.
        $key = !$app['kept'] && DuplicateCheck::needsNote($app['outcome'], $app['note'], $app['backed']) ? 'rationale' : NULL;
      }
      elseif (in_array($app['decision'], DuplicateCheck::ACCEPTING, TRUE)) {
        $key = $app['backed'] ? 'duplicate' : 'duplicate_rationale';
      }
      if ($key !== NULL) {
        $items[] = ['target' => 'duplicate-' . $pid, 'text' => self::text($key, $app['name'])];
      }
    }
    return $items;
  }

  /**
   * The texts for the page's script, with @app left for it to fill in.
   *
   * @return array<string, string>
   *   Text key => text.
   */
  public static function texts(): array {
    $texts = [];
    foreach (['decision', 'response', 'gate', 'duplicate', 'duplicate_rationale', 'rationale'] as $key) {
      $texts[$key] = strtr((string) self::text($key, '[app]'), ['[app]' => '@app']);
    }
    return $texts;
  }

  /**
   * One item's text.
   */
  private static function text(string $key, string $app = ''): TranslatableMarkup {
    $args = ['@app' => $app];
    return match ($key) {
      'decision' => new TranslatableMarkup('Choose a decision for @app.', $args),
      'response' => new TranslatableMarkup('Write the email to the contributor.'),
      'gate' => GateCheck::text($app),
      'duplicate' => new TranslatableMarkup('Record the duplicate check for @app.', $args),
      'duplicate_rationale' => new TranslatableMarkup('Record the duplicate check for @app, with a rationale.', $args),
      default => new TranslatableMarkup('Write the rationale for the duplicate check on @app.', $args),
    };
  }

}
