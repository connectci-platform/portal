<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ood_software\Service\ReviewClaim;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Only one reviewer at a time holds a review (D8-3094).
 *
 * @group ood_software
 */
class ReviewClaimTest extends KernelTestBase {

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
   * The clock the claim reads, which a test moves by hand.
   */
  public static int $now = 1800000000;

  /**
   * The service under test.
   */
  protected ReviewClaim $claims;

  /**
   * A user with the review permission.
   */
  protected User $alice;

  /**
   * A user without it.
   */
  protected User $bob;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('datetime.time', ReviewClaimTestTime::class)
      ->addArgument(static::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    static::$now = 1800000000;
    $this->installEntitySchema('user');
    $this->installSchema('ood_software', ['ood_software_review_claim']);
    Role::create(['id' => 'appverse_pm', 'label' => 'Appverse PM'])
      ->grantPermission(ReviewClaim::PERMISSION)
      ->save();
    // Uid 1 is skipped: it would carry every permission.
    User::create(['name' => 'admin'])->save();
    $this->alice = User::create(['name' => 'alice', 'status' => 1, 'roles' => ['appverse_pm']]);
    $this->alice->save();
    $this->bob = User::create(['name' => 'bob', 'status' => 1]);
    $this->bob->save();
    $this->claims = $this->container->get('ood_software.review_claim');
  }

  /**
   * The holder keeps it, anyone else is refused, and the time stays put.
   */
  public function testClaimBlocksOthersNotTheHolder(): void {
    $this->assertNull($this->claims->holder(5));
    $this->assertTrue($this->claims->claim(5, $this->alice));
    $first = $this->claims->holder(5);
    $this->assertSame($this->alice->id(), (string) $first['uid']);
    $this->assertSame('alice', $first['name']);

    $this->assertFalse($this->claims->claim(5, $this->bob));
    $this->assertSame((int) $this->alice->id(), $this->claims->holder(5)['uid']);

    static::$now += 60;
    $this->assertTrue($this->claims->claim(5, $this->alice));
    $again = $this->claims->holder(5);
    $this->assertSame($first['claimed'], $again['claimed']);
    $this->assertSame($first['seen'] + 60, $again['seen']);

    // Another review is its own claim.
    $this->assertTrue($this->claims->claim(6, $this->bob));
  }

  /**
   * An idle claim lapses, and the next claimant starts a new one.
   */
  public function testClaimLapses(): void {
    $this->claims->claim(5, $this->alice);
    static::$now += ReviewClaim::TIMEOUT - 1;
    $this->assertNotNull($this->claims->holder(5));
    $this->assertFalse($this->claims->claim(5, $this->bob));

    static::$now += 2;
    $this->assertNull($this->claims->holder(5));
    $this->assertTrue($this->claims->claim(5, $this->bob));
    $holder = $this->claims->holder(5);
    $this->assertSame((int) $this->bob->id(), $holder['uid']);
    $this->assertSame(static::$now, $holder['claimed']);
    $this->assertSame('bob', $holder['name']);
  }

  /**
   * Only the holder can release.
   */
  public function testRelease(): void {
    $this->claims->claim(5, $this->alice);
    $this->claims->release(5, $this->bob);
    $this->assertSame((int) $this->alice->id(), $this->claims->holder(5)['uid']);
    $this->claims->release(5, $this->alice);
    $this->assertNull($this->claims->holder(5));
    $this->assertTrue($this->claims->claim(5, $this->bob));
  }

  /**
   * Taking over needs the review permission.
   */
  public function testTakeOver(): void {
    $this->claims->claim(5, $this->bob);
    static::$now += 10;
    $this->assertTrue($this->claims->canTakeOver($this->alice));
    $this->assertFalse($this->claims->canTakeOver($this->bob));

    $this->assertTrue($this->claims->takeOver(5, $this->alice));
    $holder = $this->claims->holder(5);
    $this->assertSame((int) $this->alice->id(), $holder['uid']);
    $this->assertSame(static::$now, $holder['claimed']);
    $this->assertSame(static::$now, $holder['seen']);

    // Without the permission nothing changes.
    static::$now += 10;
    $this->assertFalse($this->claims->takeOver(5, $this->bob));
    $unchanged = $this->claims->holder(5);
    $this->assertSame((int) $this->alice->id(), $unchanged['uid']);
    $this->assertSame($holder['claimed'], $unchanged['claimed']);

    // A review nobody holds can be taken over too.
    $this->assertTrue($this->claims->takeOver(9, $this->alice));
    $this->assertSame((int) $this->alice->id(), $this->claims->holder(9)['uid']);
  }

  /**
   * Anonymous visitors never hold a review.
   */
  public function testAnonymousCannotClaim(): void {
    $anonymous = User::getAnonymousUser();
    $this->assertFalse($this->claims->claim(5, $anonymous));
    $this->assertFalse($this->claims->canTakeOver($anonymous));
    $this->assertFalse($this->claims->takeOver(5, $anonymous));
    $this->assertNull($this->claims->holder(5));
  }

  /**
   * Deleting a review's claim frees it.
   */
  public function testDeleteForNode(): void {
    $this->claims->claim(5, $this->alice);
    $this->claims->deleteForNode(5);
    $this->assertNull($this->claims->holder(5));
  }

}

/**
 * A clock that reads the test's hand-set time.
 */
class ReviewClaimTestTime implements TimeInterface {

  public function __construct(protected string $testClass) {}

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return ($this->testClass)::$now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return (float) ($this->testClass)::$now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return ($this->testClass)::$now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return (float) ($this->testClass)::$now;
  }

}
