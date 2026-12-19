<?php

namespace Drupal\Tests\ood_software\Unit\Service;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\ood_software\Service\SendChecklist;

/**
 * What is left to do before a review's decision can be sent (D8-3193).
 *
 * @group ood_software
 *
 * @coversDefaultClass \Drupal\ood_software\Service\SendChecklist
 */
class SendChecklistTest extends UnitTestCase {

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
   * @covers ::missing
   *
   * @dataProvider cases
   *
   * @param array<string, array<string, mixed>> $apps
   *   App key => what differs from an accepted app with its check recorded.
   * @param string $response
   *   The email to the contributor.
   * @param array<int, array{string, string}> $expected
   *   The target and the text of each item.
   */
  public function testMissing(array $apps, string $response, array $expected): void {
    $apps = array_map(static fn (array $app): array => $app + [
      'name' => 'Jupyter',
      'decision' => 'accept',
      'outcome' => 'none',
      'note' => '',
      'backed' => TRUE,
      'kept' => FALSE,
    ], $apps);
    $this->assertSame($expected, array_map(
      static fn (array $item): array => [$item['target'], (string) $item['text']],
      SendChecklist::missing($apps, $response),
    ));
  }

  /**
   * @return array<string, array{array<string, array<string, mixed>>, string, array<int, array{string, string}>}>
   */
  public static function cases(): array {
    return [
      'ready' => [['1' => []], '', []],
      'no apps' => [[], '', [['', 'The review has no apps to decide.']]],
      'nothing done lists every app' => [
        ['1' => ['decision' => NULL, 'outcome' => NULL], '2' => ['name' => 'RStudio', 'decision' => '', 'outcome' => NULL]],
        '',
        [['decision-1', 'Choose a decision for Jupyter.'], ['decision-2', 'Choose a decision for RStudio.']],
      ],
      'everything at once' => [
        ['1' => ['decision' => 'accept_with_suggestions', 'outcome' => NULL, 'backed' => FALSE]],
        ' ',
        [['arv-response', 'Write the email to the contributor.'], ['duplicate-1', 'Record the duplicate check for Jupyter, with a rationale.']],
      ],
      'no rationale asked when the catalog backs it' => [
        ['1' => ['outcome' => NULL]], '', [['duplicate-1', 'Record the duplicate check for Jupyter.']],
      ],
      'an outcome without its rationale' => [
        ['1' => ['outcome' => 'distinct']], '', [['duplicate-1', 'Write the rationale for the duplicate check on Jupyter.']],
      ],
      'the rationale is needed whatever the decision' => [
        ['1' => ['decision' => 'reject', 'outcome' => 'duplicate']], 'Sorry.', [['duplicate-1', 'Write the rationale for the duplicate check on Jupyter.']],
      ],
      'no duplicate check needed to send it back' => [['1' => ['decision' => 'request_changes', 'outcome' => NULL]], 'Fix it.', []],
      'an older No other app stands' => [['1' => ['backed' => FALSE, 'kept' => TRUE]], '', []],
      'an unbacked No other app needs one' => [
        ['1' => ['backed' => FALSE]], '', [['duplicate-1', 'Write the rationale for the duplicate check on Jupyter.']],
      ],
    ];
  }

  /**
   * A required check not run waits only for an app being accepted (D8-2998).
   */
  public function testUncheckedGates(): void {
    $app = ['name' => 'One', 'decision' => 'accept', 'outcome' => 'none', 'note' => '', 'backed' => TRUE, 'kept' => TRUE];
    $gates = [['target' => 'finding-9', 'name' => 'License', 'apps' => [1, 2]]];
    $items = SendChecklist::missing([1 => ['decision' => 'request_changes'] + $app, 2 => $app], 'Text.', $gates);
    $this->assertSame(['finding-9'], array_column($items, 'target'), 'Once, though it is for both apps.');
    $this->assertSame([], SendChecklist::missing([1 => ['decision' => 'reject'] + $app], 'Text.', $gates));
    $this->assertSame([], SendChecklist::missing([3 => $app], 'Text.', $gates), 'Another app is not held up.');
  }

}
