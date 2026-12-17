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
 * A row is a gate's when it was not checked and is one the gate is derived
 * from (ReviewPageData::GATE_RULES). The rows decide, not the gate's stored
 * criterion: that is the worst of its rows, with a warning or a failure ahead
 * of "not checked", so a warning on one file would hide another file nobody
 * has looked at. Other rows that were not checked are for information and
 * need no result. Nor do the "Not archived" and "Public" gates, which come
 * from the run's own metadata and have no row to settle them on.
 *
 * Pure. Rows have rule, result, defect_key and gate_result.
 */
final class GateCheck {

  const RESULTS = ['pass', 'fail'];

  /**
   * The rows that carry a gate's result, settled or not.
   *
   * @param array<int|string, array<string, mixed>> $rows
   *   Finding rows, by any key.
   *
   * @return array<int|string, string>
   *   Row key => gate.
   */
  public static function rows(array $rows): array {
    $found = [];
    foreach ($rows as $key => $row) {
      if (self::key($row['result'] ?? '') !== 'not_checked') {
        continue;
      }
      $rule = strtoupper(trim((string) ($row['rule'] ?? '')));
      $defect = (string) ($row['defect_key'] ?? '');
      $tag = explode(':', str_contains($defect, ':') ? explode(':', $defect, 2)[1] : $defect, 2)[0];
      foreach (ReviewPageData::GATE_RULES as $gate => [$rules, $tags]) {
        if (in_array($rule, $rules, TRUE) && ($tags === NULL || in_array($tag, $tags, TRUE))) {
          $found[$key] = $gate;
        }
      }
    }
    return $found;
  }

  /**
   * The rows still waiting for the reviewer's result.
   *
   * @param array<int|string, array<string, mixed>> $rows
   *   Finding rows, by any key.
   *
   * @return array<int|string, string>
   *   Row key => gate.
   */
  public static function pending(array $rows): array {
    return array_filter(
      self::rows($rows),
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
   * The worst wins, in the tool's own order: a failure, a warning, a row
   * still open, then a pass. A gate the criteria do not have is not added.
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
    foreach (self::rows($rows) as $key => $gate) {
      if (isset($criteria[$gate])) {
        $results[$gate][] = self::effectiveResult('not_checked', $rows[$key]['gate_result'] ?? NULL);
      }
    }
    foreach ($results as $gate => $values) {
      $tool = self::key($criteria[$gate]);
      $criteria[$gate] = match (TRUE) {
        $tool === 'fail' || in_array('fail', $values, TRUE) => 'fail',
        $tool === 'warn' => 'warn',
        in_array('not_checked', $values, TRUE) => 'not_checked',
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
