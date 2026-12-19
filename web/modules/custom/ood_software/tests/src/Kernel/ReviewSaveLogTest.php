<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Every review save leaves a durable row of what it was for (D8-3094).
 *
 * @group ood_software
 */
class ReviewSaveLogTest extends KernelTestBase {

  use Traits\ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias',
    'content_moderation', 'workflows', 'key', 'flag', 'file', 'ood_software',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('flagging');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('ood_software', ['ood_software_review_claim', 'ood_software_review_save_log']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'content_moderation', 'workflows']);
    $this->importProdConfig([
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_review',
      'workflows.workflow.appverse_editorial',
      'workflows.workflow.appverse_review_workflow',
      'field.storage.node.field_arv_contributor_response',
      'field.field.node.appverse_review.field_arv_contributor_response',
      'field.storage.node.field_arv_assessment',
      'field.field.node.appverse_review.field_arv_assessment',
    ]);
    Role::create(['id' => 'appverse_pm', 'label' => 'Appverse PM'])
      ->grantPermission('administer appverse content')
      ->save();
    User::create(['name' => 'admin'])->save();
    $reviewer = User::create(['name' => 'reviewer', 'status' => 1, 'roles' => ['appverse_pm']]);
    $reviewer->save();
    $this->setCurrentUser($reviewer);
  }

  /**
   * The log rows of a review, oldest first.
   *
   * @return array<int, array<string, mixed>>
   *   The rows.
   */
  protected function rows(int $nid): array {
    return array_map(
      fn($row) => (array) $row,
      $this->container->get('database')->select('ood_software_review_save_log', 'l')
        ->fields('l')
        ->condition('nid', $nid)
        ->orderBy('id')
        ->execute()
        ->fetchAll()
    );
  }

  /**
   * A changed text is stored with its before and after; an unchanged one not.
   */
  public function testSaveIsLogged(): void {
    $review = Node::create([
      'type' => 'appverse_review',
      'title' => 'Review',
      'moderation_state' => 'in_review',
      'field_arv_contributor_response' => ['value' => 'First', 'format' => 'plain_text'],
      'field_arv_assessment' => ['value' => 'Fine', 'format' => 'plain_text'],
    ]);
    $review->save();
    $nid = (int) $review->id();
    $saver = $this->container->get('ood_software.review_saver');
    $time = $this->container->get('datetime.time')->getCurrentTime();

    $review->set('field_arv_contributor_response', ['value' => 'Second', 'format' => 'plain_text']);
    $saver->save($review, 'Edited the response');

    $rows = $this->rows($nid);
    $this->assertCount(1, $rows);
    $this->assertSame((int) \Drupal::currentUser()->id(), (int) $rows[0]['uid']);
    $this->assertEqualsWithDelta($time, (int) $rows[0]['created'], 5);
    $this->assertSame('Edited the response', $rows[0]['message']);
    $this->assertSame(
      ['field_arv_contributor_response' => ['before' => 'First', 'after' => 'Second']],
      json_decode($rows[0]['changes'], TRUE)
    );

    // Same text, no message: still a row, with no changes.
    $saver->save($review, '');
    $rows = $this->rows($nid);
    $this->assertCount(2, $rows);
    $this->assertSame('', $rows[1]['message']);
    $this->assertNull($rows[1]['changes']);
  }

  /**
   * Deleting a review removes its history.
   */
  public function testDeleteRemovesRowsAndClaim(): void {
    $review = Node::create(['type' => 'appverse_review', 'title' => 'Review', 'moderation_state' => 'in_review']);
    $review->save();
    $nid = (int) $review->id();
    $this->container->get('ood_software.review_saver')->save($review, 'Saved');
    $this->container->get('ood_software.review_claim')->claim($nid, \Drupal::currentUser());
    $this->assertCount(1, $this->rows($nid));
    $review->delete();
    $this->assertSame([], $this->rows($nid));
    $this->assertNull($this->container->get('ood_software.review_claim')->holder($nid));
  }

}
