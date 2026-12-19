<?php

namespace Drupal\ood_software\Service;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\node\NodeInterface;

/**
 * The mildest decision each app may get, from the review's findings.
 *
 * The portal's copy of appverse-review's check-decisions.py, so the decision
 * panel never offers a choice the review's own checks would fail
 * (review-rubric.md, "Repo shapes" and "Decision rubric"; appverse-planning#30):
 *
 * - A security FAIL (aspect "security", or an OODT rule) at High or Critical
 *   sets the floor for every app, wherever in the repo it was found:
 *   installing any one app clones the whole repo.
 * - A structure gate FAIL (an STR rule, whichever aspect filed it) sets
 *   Request changes at any severity: every Structure row is a gate, a
 *   missing gate criterion is Request changes, and a gate failure can always
 *   be fixed, so it is never Reject. An STR note tagged "other" is not a gate
 *   row and floors only at High or Critical. Both apply to their own app, or
 *   to every app when the finding is repo-level.
 * - Inactivity (MNT-01) sets no floor: it is the Inactive upkeep level, and
 *   whether an inactive repo is abandoned (a Reject) is the reviewer's call.
 * - A failed not_archived or public repo gate sets Request changes for every
 *   app.
 *
 * High is at least Request changes and Critical is Reject. Documentation,
 * portability and code-quality findings never set a floor. A finding with no
 * stored result (seeded before results were) counts as a FAIL, as it does on
 * the review page, but only at High or Critical: most such rows are passes
 * at Info, so a gate needs a stored FAIL to set its any-severity floor.
 *
 * findingFloor() is the per-finding view the review page sorts by.
 */
final class ReviewFloors {

  const SEVERITY_FLOOR = ['high' => 'request_changes', 'critical' => 'reject'];

  const REPO_GATES = ['not_archived', 'public'];

  /**
   * Each app's floor.
   *
   * @param array<int, array<string, mixed>> $repoFindings
   *   Repo-level findings, each with rule, aspect, severity, result, evidence.
   * @param array<string, array<int, array<string, mixed>>> $appFindings
   *   App key => that app's findings, in the same shape.
   * @param array<string, string> $repoCriteria
   *   The repo gates, gate => pass / fail.
   *
   * @return array<string, array{decision: string, reason: string}>
   *   App key => its floor and why. An app with no floor is absent.
   */
  public static function floors(array $repoFindings, array $appFindings, array $repoCriteria): array {
    $everyApp = NULL;
    $own = [];
    $multi = count($appFindings) > 1;
    $raise = static function (?array &$current, string $decision, string $reason): void {
      if ($current === NULL || self::rank($decision) > self::rank($current['decision'])) {
        $current = ['decision' => $decision, 'reason' => $reason];
      }
    };

    $sources = [[NULL, $repoFindings]];
    foreach ($appFindings as $app => $findings) {
      $sources[] = [$app, $findings];
    }
    foreach ($sources as [$app, $findings]) {
      foreach ($findings as $f) {
        $floor = self::findingFloor($f, $app === NULL, $multi);
        if ($floor === NULL) {
          continue;
        }
        $reason = $floor['reason'];
        if ($floor['every_app']) {
          $raise($everyApp, $floor['decision'], $reason);
        }
        else {
          $own[$app] ??= NULL;
          $raise($own[$app], $floor['decision'], $reason);
        }
      }
    }
    foreach (self::repoGateFloors($repoCriteria) as $gateFloor) {
      $raise($everyApp, $gateFloor['decision'], $gateFloor['reason']);
    }

    $floors = [];
    foreach (array_keys($appFindings) as $app) {
      $floor = NULL;
      foreach ([$everyApp, $own[$app] ?? NULL] as $candidate) {
        if ($candidate !== NULL) {
          $raise($floor, $candidate['decision'], $candidate['reason']);
        }
      }
      if ($floor !== NULL) {
        $floors[$app] = $floor;
      }
    }
    return $floors;
  }

  /**
   * The floor one finding sets by itself.
   *
   * @param array<string, mixed> $finding
   *   Rule, aspect, severity, result (as stored, empty when none was),
   *   evidence, defect_key and dismissed.
   * @param bool $repoLevel
   *   Whether the finding is a repo-level one.
   * @param bool $multi
   *   Whether the review has more than one app.
   *
   * @return array{decision: string, reason: string, every_app: bool}|null
   *   NULL when the finding sets no floor.
   */
  public static function findingFloor(array $finding, bool $repoLevel, bool $multi): ?array {
    $f = $finding;
    $result = strtoupper(trim((string) ($f['effective_result'] ?? $f['result'] ?? '')));
    // A finding the reviewer dismissed sets no floor (A1).
    if (($result !== '' && $result !== 'FAIL') || !empty($f['dismissed'])) {
      return NULL;
    }
    $severity = strtolower(trim((string) ($f['severity'] ?? '')));
    $decision = self::SEVERITY_FLOOR[$severity] ?? NULL;
    $rule = strtoupper(trim((string) ($f['rule'] ?? '')));
    $gate = self::isGate($f);
    // A gate row the security aspect filed (a shellcheck code that maps to
    // STR-04, say) is still a gate, so its floor matches its pill.
    $security = !$gate && (strtolower(trim((string) ($f['aspect'] ?? ''))) === 'security' || str_starts_with($rule, 'OODT'));
    if (!$security && !str_starts_with($rule, 'STR')) {
      return NULL;
    }
    // A gate: Request changes when it failed (a row seeded before results
    // were stored still needs High to count), never Reject.
    if ($gate) {
      $decision = $decision !== NULL || $result === 'FAIL' ? 'request_changes' : NULL;
    }
    if ($decision === NULL) {
      return NULL;
    }
    $repoWide = $security || $repoLevel;
    // Evidence is markdown (backticked values); the reason is plain text.
    $evidence = str_replace('`', '', (string) ($f['evidence'] ?? ''));
    $reason = sprintf('%s %s FAIL at %s%s',
      $f['rule'] ?? '?', ucfirst($severity), $evidence !== '' ? $evidence : 'the repo',
      $repoWide && $multi ? ' (applies to every app)' : '');
    return ['decision' => $decision, 'reason' => $reason, 'every_app' => $repoWide];
  }

  /**
   * The floor each failed repo gate sets for every app.
   *
   * @param array<string, string> $repoCriteria
   *   The repo gates, gate => pass / fail.
   *
   * @return array<int, array{gate: string, decision: string, reason: string}>
   *   One entry per failed gate.
   */
  public static function repoGateFloors(array $repoCriteria): array {
    $floors = [];
    foreach (self::REPO_GATES as $gate) {
      if (strtolower((string) ($repoCriteria[$gate] ?? '')) === 'fail') {
        $floors[] = [
          'gate' => $gate,
          'decision' => 'request_changes',
          'reason' => sprintf('the %s repo gate failed', str_replace('_', ' ', $gate)),
        ];
      }
    }
    return $floors;
  }

  /**
   * The decisions at or above a floor, mildest first.
   *
   * @return array<int, string>
   */
  public static function choices(?string $floor): array {
    $rank = $floor === NULL ? 0 : max(0, self::rank($floor));
    return array_slice(ReviewProgress::DECISIONS, $rank);
  }

  /**
   * One message per app whose decision is milder than its floor.
   *
   * @param array<string, string|null> $appDecisions
   *   App key => its decision; an undecided app is skipped (it is reported as
   *   undecided elsewhere).
   * @param array<string, array{decision: string, reason: string}> $floors
   *   From floors().
   * @param array<string, string> $names
   *   App key => the name to show; the key is shown when absent.
   *
   * @return array<int, string>
   */
  public static function problems(array $appDecisions, array $floors, array $names = []): array {
    $problems = [];
    foreach ($appDecisions as $app => $decision) {
      if (!isset($floors[$app]) || !in_array($decision, ReviewProgress::DECISIONS, TRUE)) {
        continue;
      }
      if (self::rank($decision) < self::rank($floors[$app]['decision'])) {
        $problems[] = sprintf('%s cannot be %s: %s needs at least %s.',
          $names[$app] ?? $app,
          ReviewProgress::decisionLabel($decision),
          $floors[$app]['reason'],
          ReviewProgress::decisionLabel($floors[$app]['decision']));
      }
    }
    return $problems;
  }

  /**
   * The floors of a stored review, keyed by verdict paragraph id.
   *
   * @return array<string, array{decision: string, reason: string}>
   */
  public static function forReview(NodeInterface $review): array {
    $apps = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $apps[(string) $verdict->id()] = self::read($verdict->get('field_rvv_findings')->referencedEntities());
    }
    return self::floors(
      self::read($review->get('field_arv_repo_findings')->referencedEntities()),
      $apps,
      json_decode((string) ($review->get('field_arv_repo_criteria')->value ?? ''), TRUE) ?: [],
    );
  }

  /**
   * The required checks the tool could not run, each on its finding row.
   *
   * Scoped as a failure of the same row is (findingFloor()): a repo-level row
   * holds up every app, an app's row its own app. Empty until the site has the
   * field a result is stored in.
   *
   * @return array<int, array{pid: string, gate: string, target: string, name: string, apps: array<int, string>, result: ?string}>
   *   One entry per row: the finding's id, the gate, the row's element id on
   *   the review page, the name to show, the verdicts it holds up and the
   *   reviewer's result (NULL while it waits for one).
   */
  public static function gates(NodeInterface $review): array {
    $found = [];
    $add = static function (array $findings, array $apps, string $suffix = '') use (&$found): void {
      $findings = array_filter($findings, static fn (FieldableEntityInterface $f): bool => $f->hasField('field_rvf_gate_result'));
      $rows = self::read($findings);
      $gates = GateCheck::rows($rows);
      $count = array_count_values($gates);
      foreach ($gates as $pid => $gate) {
        // One check can have a row per file, so those name the file.
        $file = $count[$gate] > 1 ? explode(':', $rows[$pid]['defect_key'], 2)[0] : '';
        $found[] = [
          'pid' => (string) $pid,
          'gate' => $gate,
          'target' => 'finding-' . $pid,
          'name' => (ReviewPageData::GATE_LABELS[$gate] ?? $gate) . ($file !== '' ? ' for ' . $file : '') . $suffix,
          'apps' => array_map('strval', $apps),
          'result' => in_array($rows[$pid]['gate_result'], GateCheck::RESULTS, TRUE) ? $rows[$pid]['gate_result'] : NULL,
        ];
      }
    };
    $verdicts = [];
    foreach ($review->get('field_arv_verdicts')->referencedEntities() as $verdict) {
      $verdicts[(string) $verdict->id()] = $verdict;
    }
    foreach ($verdicts as $id => $verdict) {
      $app = $verdict->get('field_rvv_app_ref')->entity;
      $name = $app ? $app->label() : ($verdict->get('field_rvv_app_id')->value ?? '');
      $add($verdict->get('field_rvv_findings')->referencedEntities(), [$id], count($verdicts) > 1 ? ' (' . $name . ')' : '');
    }
    $add($review->get('field_arv_repo_findings')->referencedEntities(), array_keys($verdicts));
    return $found;
  }

  /**
   * The gates of $gates that wait for the reviewer's result.
   *
   * @param array<int, array{pid: string, gate: string, target: string, name: string, apps: array<int, string>, result: ?string}> $gates
   *   From gates().
   *
   * @return array<int, array{pid: string, gate: string, target: string, name: string, apps: array<int, string>, result: ?string}>
   */
  public static function pendingGates(array $gates): array {
    return array_values(array_filter($gates, static fn (array $gate): bool => $gate['result'] === NULL));
  }

  /**
   * Finding paragraphs as the rows floors() reads, keyed by id.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface[] $paragraphs
   *   The findings.
   *
   * @return array<int|string, array<string, mixed>>
   */
  private static function read(array $paragraphs): array {
    $rows = [];
    foreach ($paragraphs as $p) {
      $value = static fn (string $field): ?string => $p->hasField($field) ? $p->get($field)->value : NULL;
      $tool = (string) $value('field_rvf_result');
      $result = GateCheck::effectiveResult($tool, $value('field_rvf_gate_result'));
      $rows[$p->id()] = [
        'rule' => (string) $value('field_rvf_rule'),
        'aspect' => (string) $value('field_rvf_aspect'),
        // The reviewer's severity when they changed it (FindingOverride). A
        // check they failed had none of its own, and reads High, as on the
        // review page.
        'severity' => $result === 'fail' && $result !== GateCheck::effectiveResult($tool, NULL) ? 'high' : FindingOverride::effectiveSeverity($value('field_rvf_severity'), $value('field_rvf_override_severity')),
        'dismissed' => (bool) $value('field_rvf_dismissed'),
        // gates() needs the tool's own result, floors() the effective one,
        // and the two differ only on a settled gate.
        'result' => $tool,
        'effective_result' => $result,
        'gate_result' => $value('field_rvf_gate_result'),
        'evidence' => (string) $value('field_rvf_evidence'),
        'defect_key' => (string) $value('field_rvf_defect_key'),
      ];
    }
    return $rows;
  }

  /**
   * Whether a finding is a Structure gate row, as appverse-review's
   * report_parse.is_gate_finding() decides it: an STR rule, whichever aspect
   * filed it, unless its defect_key tag is "other", the structure skill's
   * note for anything else worth a look.
   *
   * @param array<string, mixed> $finding
   */
  public static function isGate(array $finding): bool {
    $rule = strtoupper(trim((string) ($finding['rule'] ?? '')));
    $key = (string) ($finding['defect_key'] ?? '');
    $tag = str_contains($key, ':') ? explode(':', $key, 2)[1] : $key;
    return str_starts_with($rule, 'STR') && explode(':', $tag, 2)[0] !== 'other';
  }

  protected static function rank(string $decision): int {
    $rank = array_search($decision, ReviewProgress::DECISIONS, TRUE);
    return $rank === FALSE ? -1 : $rank;
  }

}
