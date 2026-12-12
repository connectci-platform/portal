<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A review can record the commit id of a SHA-256 git repository.
 *
 * Such a repo names its commits with 64 hex characters. field_arv_sha held
 * 40, so the import of its review failed on the insert.
 *
 * @group ood_software
 */
class ReviewShaLengthTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias', 'file',
    'content_moderation', 'workflows', 'key', 'flag',
    'entity_reference_revisions', 'paragraphs', 'ood_software',
  ];

  /**
   * A SHA-1 commit id.
   */
  protected const SHA1 = '670c4e12b10409675552d0be662d32b945a1d512';

  /**
   * A SHA-256 commit id.
   */
  protected const SHA256 = '0a908f923d3be1e4b9d86159f8a0404d2047e5dc65a18927ce0a8d4da0b60dbe';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'field']);
    NodeType::create(['type' => 'appverse_review', 'name' => 'Review'])->save();
    $this->createUser();
  }

  /**
   * The field as shipped holds a SHA-256 commit id.
   */
  public function testShippedFieldHoldsLongCommitId(): void {
    $this->importProdConfig([
      'field.storage.node.field_arv_sha',
      'field.field.node.appverse_review.field_arv_sha',
    ]);

    $this->assertSame(self::SHA256, $this->savedSha(self::SHA256));
  }

  /**
   * The update widens a field installed at 40 and keeps what it holds.
   */
  public function testUpdateWidensAnInstalledField(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_arv_sha',
      'entity_type' => 'node',
      'type' => 'string',
      'settings' => ['max_length' => 40, 'case_sensitive' => TRUE, 'is_ascii' => TRUE],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_arv_sha',
      'entity_type' => 'node',
      'bundle' => 'appverse_review',
      'label' => 'SHA',
    ])->save();
    $existing = Node::create(['type' => 'appverse_review', 'title' => 'Earlier review', 'field_arv_sha' => self::SHA1]);
    $existing->save();

    \Drupal::moduleHandler()->loadInclude('ood_software', 'install');
    ood_software_update_10511();

    $this->assertSame(self::SHA256, $this->savedSha(self::SHA256));
    $this->assertSame(self::SHA1, $this->reloadedSha((int) $existing->id()), 'The earlier review keeps its commit id.');
    $this->assertSame(64, (int) FieldStorageConfig::loadByName('node', 'field_arv_sha')->getSetting('max_length'));
    $this->assertArrayNotHasKey('node', \Drupal::entityDefinitionUpdateManager()->getChangeList(), 'No schema update is left pending.');
    $this->assertSame('field_arv_sha already holds 64 characters.', (string) ood_software_update_10511(), 'Running it again changes nothing.');
  }

  /**
   * Saves a review with $sha and returns the commit id read back.
   */
  protected function savedSha(string $sha): string {
    $review = Node::create(['type' => 'appverse_review', 'title' => 'Review', 'field_arv_sha' => $sha]);
    $review->save();
    return $this->reloadedSha((int) $review->id());
  }

  /**
   * The commit id stored on review $nid.
   */
  protected function reloadedSha(int $nid): string {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$nid]);
    return (string) $storage->load($nid)->get('field_arv_sha')->value;
  }

}
