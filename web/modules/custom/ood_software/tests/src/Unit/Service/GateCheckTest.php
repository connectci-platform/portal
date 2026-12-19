<?php

namespace Drupal\Tests\ood_software\Unit\Service;

use Drupal\ood_software\Service\GateCheck;
use Drupal\Tests\UnitTestCase;

/**
 * Required checks the automated review could not run, and the reviewer's
 * result for them (D8-2998).
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\GateCheck
 */
class GateCheckTest extends UnitTestCase {

  /**
   * A finding row as the review stores it.
   *
   * @return array<string, mixed>
   *   The row.
   */
  protected static function row(string $rule, string $result, string $key = '', ?string $reviewer = NULL): array {
    return ['rule' => $rule, 'result' => $result, 'defect_key' => $key, 'gate_result' => $reviewer];
  }

  /**
   * Every row of a gate that was not checked, and no other row.
   *
   * @covers ::pending
   */
  public function testPending(): void {
    $rows = [
      1 => self::row('STR-01', 'not_checked', 'README.md:readme-not-substantive'),
      2 => self::row('STR-01', 'not_checked', 'LICENSE:missing-license'),
      3 => self::row('STR-08', 'not_checked', 'requirements.txt:dependency-manifest-inconsistent'),
      4 => self::row('QUA-06', 'NOT CHECKED', 'icon.png:icon-mismatch'),
      5 => self::row('STR-02', 'pass'),
      6 => self::row('STR-06', 'NOT CHECKED', 'template/script.sh:bash-syntax-error'),
      7 => self::row('STR-01', 'not_checked', 'README.md:other:tone'),
    ];
    $this->assertSame([1 => 'readme_substantive', 2 => 'license', 6 => 'template_syntax'], GateCheck::pending($rows));
  }

  /**
   * A warning or a failure on one file does not settle another file's check.
   *
   * The tool stores a gate's worst result, and ranks both above "not
   * checked", so the stored value alone hides the row nobody has looked at.
   *
   * @covers ::pending
   * @dataProvider providerOtherResults
   */
  public function testAnotherRowDoesNotHideAnUncheckedOne(string $other): void {
    $rows = [
      1 => self::row('STR-06', $other, 'template/before.sh:bash-syntax-error'),
      2 => self::row('STR-06', 'not_checked', 'template/script.sh:bash-syntax-error'),
    ];
    $this->assertSame([2 => 'template_syntax'], GateCheck::pending($rows));
  }

  /**
   * @return array<string, array{0: string}>
   *   The other row's result.
   */
  public static function providerOtherResults(): array {
    return ['warned' => ['warn'], 'failed, and maybe dismissed' => ['fail'], 'passed' => ['pass']];
  }

  /**
   * A settled row stays the gate's, so its controls stay until it is sent.
   *
   * @covers ::rows
   * @covers ::pending
   */
  public function testSettledRowsAreNotPending(): void {
    $rows = [7 => self::row('STR-02', 'not_checked', 'manifest.yml:missing-field', 'pass')];
    $this->assertSame([7 => 'metadata'], GateCheck::rows($rows));
    $this->assertSame([], GateCheck::pending($rows));
  }

  /**
   * The reviewer's result stands in only where the tool had none.
   *
   * @covers ::effectiveResult
   */
  public function testEffectiveResult(): void {
    $this->assertSame('pass', GateCheck::effectiveResult('not_checked', 'pass'));
    $this->assertSame('fail', GateCheck::effectiveResult('NOT CHECKED', 'fail'));
    $this->assertSame('not_checked', GateCheck::effectiveResult('not_checked', NULL));
    $this->assertSame('not_checked', GateCheck::effectiveResult('not_checked', 'bogus'));
    $this->assertSame('fail', GateCheck::effectiveResult('fail', 'pass'), "The tool's own result is never replaced.");
    $this->assertSame('', GateCheck::effectiveResult('', 'pass'), 'A row seeded before results were stored.');
  }

  /**
   * The gate reads as its rows do, the worst winning, as the tool derives it.
   *
   * @covers ::effectiveCriteria
   */
  public function testEffectiveCriteria(): void {
    $criteria = ['template_syntax' => 'not_checked', 'license' => 'pass'];
    $five = static fn (?string $r): array => self::row('STR-05', 'not_checked', 'a', $r);
    $six = static fn (?string $r): array => self::row('STR-06', 'not_checked', 'b', $r);
    $this->assertSame($criteria, GateCheck::effectiveCriteria($criteria, [$five('pass'), $six(NULL)]), 'One row is still open.');
    $this->assertSame('pass', GateCheck::effectiveCriteria($criteria, [$five('pass'), $six('pass')])['template_syntax']);
    $this->assertSame('fail', GateCheck::effectiveCriteria($criteria, [$five('fail'), $six(NULL)])['template_syntax']);
    $this->assertSame($criteria, GateCheck::effectiveCriteria($criteria, []));
    $this->assertSame('warn', GateCheck::effectiveCriteria(['template_syntax' => 'warn'], [$six('pass')])['template_syntax'], 'The warning is still there.');
    $this->assertSame('fail', GateCheck::effectiveCriteria(['template_syntax' => 'warn'], [$six('fail')])['template_syntax']);
    $this->assertSame('fail', GateCheck::effectiveCriteria(['template_syntax' => 'fail'], [$six('pass')])['template_syntax'], "The tool's failure is not replaced.");
    $this->assertSame(['license' => 'pass'], GateCheck::effectiveCriteria(['license' => 'pass'], [$six('pass')]), 'No gate is added.');
  }

  /**
   * Both results need a note.
   *
   * @covers ::needsNote
   */
  public function testBothResultsNeedANote(): void {
    $this->assertTrue(GateCheck::needsNote('pass', '  '));
    $this->assertTrue(GateCheck::needsNote('fail', ''));
    $this->assertFalse(GateCheck::needsNote('pass', 'Covers install and configuration.'));
    $this->assertFalse(GateCheck::needsNote('', ''), 'Nothing chosen.');
  }

}
