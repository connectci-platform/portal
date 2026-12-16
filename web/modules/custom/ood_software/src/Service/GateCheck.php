<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Required checks the automated review could not run (D8-2998).
 *
 * The rubric does not count a gate that was not checked as passed: the
 * reviewer checks it by hand. Their result, pass or fail, is stored beside
 * the tool's on the gate's own finding row, with the row's note as the
 * reason, and everything that reads the row or the gate uses it in place of
 * "not checked". The tool's own pass, fail or warning is never replaced.
 *
 * A row is a gate's when the criteria say the gate was not checked and the
 * row is one the gate is derived from (ReviewPageData::GATE_RULES). Other
 * rows that were not checked are for information and need no result.
 *
 * Pure. Rows have rule, result, defect_key and gate_result.
 */
final class GateCheck {

  const RESULTS = ['pass', 'fail'];

  /**
   * The rows that carry a gate's result, settled or not.
   *
   * @param array<string, mixed> $criteria
   *   Gate => the tool's value.
   * @param array<int|string, array<string, mixed>> $rows
   *   Finding rows, by any key.
   *
   * @return array<int|string, string>
   *   Row key => gate. A gate with no such row is absent: there is nothing
   *   to settle it on, so it must not hold up a decision.
   */
  public static function rows(array $criteria, array $rows): array {
    $found = [];
    foreach ($criteria as $gate => $value) {
      if (self::key($value) !== 'not_checked') {
        continue;
      }
      [$rules, $tags] = ReviewPageData::GATE_RULES[$gate] ?? [[], NULL];
      foreach ($rows as $key => $row) {
        $defect = (string) ($row['defect_key'] ?? '');
        $tag = explode(':', str_contains($defect, ':') ? explode(':', $defect, 2)[1] : $defect, 2)[0];
        if (self::key($row['result'] ?? '') === 'not_checked'
          && in_array(strtoupper(trim((string) ($row['rule'] ?? ''))), $rules, TRUE)
          && ($tags === NULL || in_array($tag, $tags, TRUE))) {
          $found[$key] = (string) $gate;
        }
      }
    }
    return $found;
  }

  /**
   * The rows still waiting for the reviewer's result.
   *
   * @param array<string, mixed> $criteria
   *   Gate => the tool's value.
   * @param array<int|string, array<string, mixed>> $rows
   *   Finding rows, by any key.
   *
   * @return array<int|string, string>
   *   Row key => gate.
   */
  public static function pending(array $criteria, array $rows): array {
    return array_filter(
      self::rows($criteria, $rows),
      static fn ($key): bool => !in_array($rows[$key]['gate_result'] ?? NULL, self::RESULTS, TRUE),
      ARRAY_FILTER_USE_KEY,
    );
  }

  /**
   * The result everything else reads, as a stored key ('' when none was).
   */
  public static function effectiveResult(?string $tool, ?string $reviewer): string {
    $tool = self::key($tool);
    return $tool === 'not_checked' && in_array($reviewer, self::RESULTS, TRUE) ? $reviewer : $tool;
  }

  /**
   * The criteria with the reviewer's results in place.
   *
   * The worst of a gate's rows wins, as when the tool derives it: one failed
   * row fails the gate, and it passes only when every row has.
   *
   * @param array<string, mixed> $criteria
   *   Gate => the tool's value.
   * @param array<int|string, array<string, mixed>> $rows
   *   Finding rows, by any key.
   *
   * @return array<string, mixed>
   *   Gate => value.
   */
  public static function effectiveCriteria(array $criteria, array $rows): array {
    $results = [];
    foreach (self::rows($criteria, $rows) as $key => $gate) {
      $results[$gate][] = self::effectiveResult('not_checked', $rows[$key]['gate_result'] ?? NULL);
    }
    foreach ($results as $gate => $values) {
      $criteria[$gate] = match (TRUE) {
        in_array('fail', $values, TRUE) => 'fail',
        in_array('not_checked', $values, TRUE) => $criteria[$gate],
        default => 'pass',
      };
    }
    return $criteria;
  }

  /**
   * Whether a chosen result still needs its note.
   */
  public static function needsNote(?string $result, string $note): bool {
    return in_array($result, self::RESULTS, TRUE) && trim($note) === '';
  }

  /**
   * What to tell the reviewer about a check that waits for them.
   *
   * @param string $name
   *   The gate's name, with its app's when the review has several.
   */
  public static function text(string $name): TranslatableMarkup {
    return new TranslatableMarkup('Check @app yourself and record the result. The automated review could not run it.', ['@app' => $name]);
  }

  /**
   * The checks holding up a decision: those for an app being accepted.
   *
   * @param array<int|string, string|null> $appDecisions
   *   Verdict id => its decision.
   * @param array<int, array{target: string, name: string, apps: array<int, int|string>}> $pending
   *   The pending gates, as ReviewFloors::gates() lists them.
   *
   * @return array<int, array{target: string, name: string, apps: array<int, int|string>}>
   *   The ones that block.
   */
  public static function blocking(array $appDecisions, array $pending): array {
    $accepting = array_keys(array_filter($appDecisions, static fn (?string $d): bool => in_array($d, DuplicateCheck::ACCEPTING, TRUE)));
    return array_values(array_filter($pending, static fn (array $gate): bool => array_intersect($gate['apps'], $accepting) !== []));
  }

  /**
   * A result as its stored key: "NOT CHECKED" and not_checked are the same.
   */
  private static function key(mixed $value): string {
    return str_replace(' ', '_', strtolower(trim((string) $value)));
  }

}
