<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Database\Database;
use Drupal\flag\Entity\Flagging;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\ReviewerMatches;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;

/**
 * Whose skills match a repo's software tags, in the Assign list (D8-3196).
 *
 * @group ood_software
 */
class ReviewerMatchesTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias', 'file',
    'content_moderation', 'workflows', 'key', 'flag', 'ood_software', 'dblog',
  ];

  /**
   * The tags by name.
   *
   * @var array<string, \Drupal\taxonomy\TermInterface>
   */
  protected array $tags = [];

  /**
   * The OOD Appverse affinity group.
   */
  protected TermInterface $group;

  /**
   * The reviewer who is looking at the list.
   */
  protected UserInterface $me;

  /**
   * The repo's owner.
   */
  protected UserInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'content_moderation_state', 'path_alias', 'taxonomy_term', 'flagging'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('flag', ['flag_counts']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'content_moderation', 'workflows']);
    $this->importProdConfig([
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_software',
      'node.type.appverse_review',
      'field.storage.node.field_arv_repo',
      'field.field.node.appverse_review.field_arv_repo',
      'workflows.workflow.appverse_editorial',
      'taxonomy.vocabulary.tags',
      'taxonomy.vocabulary.affinity_groups',
      'field.storage.node.field_repo_assigned_reviewer',
      'field.field.node.appverse_repo.field_repo_assigned_reviewer',
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
      'field.storage.node.field_appverse_software_implemen',
      'field.field.node.appverse_app.field_appverse_software_implemen',
      'field.storage.node.field_tags',
      'field.field.node.appverse_software.field_tags',
      'flag.flag.skill',
      'flag.flag.interest',
      'flag.flag.affinity_group',
    ]);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    Role::create(['id' => 'appverse_pm', 'label' => 'Appverse PM'])
      ->grantPermission('administer appverse content')->grantPermission('access content')->save();
    foreach (['python', 'r', 'gpu', 'ai', 'matlab', 'unused'] as $name) {
      $term = Term::create(['vid' => 'tags', 'name' => $name]);
      $term->save();
      $this->tags[$name] = $term;
    }
    $this->group = Term::create(['vid' => 'affinity_groups', 'name' => 'OOD Appverse', 'uuid' => ReviewerMatches::GROUP_UUID]);
    $this->group->save();
    // User 1 bypasses access checks, so take that id first.
    $this->createUser([], 'admin');
    $this->me = $this->person('me', TRUE);
    $this->owner = $this->person('owner');
    $this->setCurrentUser($this->me);
  }

  /**
   * Creates a user with skills.
   *
   * @param string $name
   *   The name.
   * @param bool $pm
   *   Whether they are on the reviewer shortlist.
   * @param string[] $skills
   *   Tag names.
   * @param bool $member
   *   Whether they are in the OOD Appverse group.
   * @param bool $active
   *   Whether the account is active.
   */
  protected function person(string $name, bool $pm = FALSE, array $skills = [], bool $member = FALSE, bool $active = TRUE): UserInterface {
    $user = $this->createUser([], $name, FALSE, [
      'mail' => preg_replace('/\W/', '', $name) . '@example.com',
      'roles' => $pm ? ['appverse_pm'] : [],
      'status' => (int) $active,
    ]);
    foreach ($skills as $skill) {
      $this->flag($user, 'skill', $this->tags[$skill]);
    }
    if ($member) {
      $this->flag($user, 'affinity_group', $this->group);
    }
    return $user;
  }

  /**
   * Flags a term as a user.
   */
  protected function flag(UserInterface $user, string $flag, TermInterface $term): void {
    Flagging::create([
      'flag_id' => $flag,
      'uid' => $user->id(),
      'entity_type' => 'taxonomy_term',
      'entity_id' => $term->id(),
      'global' => 0,
    ])->save();
  }

  /**
   * Creates a repo with one app per list of software tags.
   *
   * @param array<int, string[]> $software
   *   The tag names of each app's software.
   * @param \Drupal\user\UserInterface|null $assignee
   *   Who is assigned.
   */
  protected function repo(array $software, ?UserInterface $assignee = NULL, bool $reviewed = TRUE): NodeInterface {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => 'example/repo',
      'uid' => $this->owner->id(),
      'moderation_state' => 'draft',
      'field_repo_assigned_reviewer' => $assignee?->id(),
    ]);
    $repo->save();
    // Group members are offered once there is a review to open.
    if ($reviewed) {
      Node::create(['type' => 'appverse_review', 'title' => 'Review', 'status' => 0, 'field_arv_repo' => $repo->id()])->save();
    }
    foreach ($software as $names) {
      $item = Node::create([
        'type' => 'appverse_software',
        'title' => 'Software',
        'field_tags' => array_map(fn (string $name) => $this->tags[$name]->id(), $names),
      ]);
      $item->save();
      Node::create([
        'type' => 'appverse_app',
        'title' => 'App',
        'field_appverse_repo' => $repo->id(),
        'field_appverse_software_implemen' => $item->id(),
        'moderation_state' => 'draft',
      ])->save();
    }
    return $repo;
  }

  /**
   * The service.
   */
  protected function service(): ReviewerMatches {
    return $this->container->get('ood_software.reviewer_matches');
  }

  /**
   * The picker's option labels, with the group's under a 'group' key.
   *
   * @return array<int|string, mixed>
   *   The labels in order.
   */
  protected function labels(NodeInterface $repo): array {
    $context = _ood_software_hub_assign_picker($repo)['#context'];
    $labels = array_column($context['options'], 'label');
    if ($context['members']) {
      $labels['group'] = array_column($context['members'], 'label');
    }
    return $labels;
  }

  /**
   * Me, then the matching reviewers, most matches first, then the rest.
   */
  public function testReviewersWhoMatchComeFirst(): void {
    $this->flag($this->me, 'skill', $this->tags['python']);
    $this->person('aaron', TRUE);
    $this->person('carla', TRUE, ['r']);
    $this->person('dana', TRUE, ['r', 'python']);
    $this->person('bea', TRUE, ['unused']);
    $this->person('abe', TRUE, ['r']);

    $this->assertSame([
      'Unassigned',
      'Me (matches: python)',
      'dana (matches: python, r)',
      'abe (matches: r)',
      'carla (matches: r)',
      'aaron',
      'bea',
    ], $this->labels($this->repo([['python'], ['r', 'python']])));
  }

  /**
   * An interest is not a skill.
   */
  public function testInterestsDoNotCount(): void {
    $bea = $this->person('bea', TRUE);
    $this->flag($bea, 'interest', $this->tags['python']);
    $this->assertSame(['Unassigned', 'Me', 'bea'], $this->labels($this->repo([['python']])));
  }

  /**
   * Only the repo's own software counts.
   */
  public function testEachRepoHasItsOwnMatches(): void {
    $this->person('bea', TRUE, ['python']);
    $python = $this->repo([['python']]);
    $r = $this->repo([['r']]);
    $bare = $this->repo([]);
    $this->assertSame(['Unassigned', 'Me', 'bea (matches: python)'], $this->labels($python));
    $this->assertSame(['Unassigned', 'Me', 'bea'], $this->labels($r));
    $this->assertSame(['Unassigned', 'Me', 'bea'], $this->labels($bare));
  }

  /**
   * More than three matching tags are shortened.
   */
  public function testLongMatchesAreShortened(): void {
    $this->person('bea', TRUE, ['python', 'r', 'gpu', 'ai', 'matlab']);
    $labels = $this->labels($this->repo([['python', 'r', 'gpu', 'ai', 'matlab']]));
    $this->assertSame('bea (matches: ai, gpu, matlab +2)', $labels[2]);
  }

  /**
   * Group members show only when they match, can be assigned, and are not
   * already on the shortlist.
   */
  public function testGroupMembersWhoMatch(): void {
    $this->person('bea', TRUE, ['python'], TRUE);
    $this->person('gil', FALSE, ['python'], TRUE);
    $this->person('fay', FALSE, ['python', 'r'], TRUE);
    $this->person('nomatch', FALSE, ['unused'], TRUE);
    $this->person('blocked', FALSE, ['python'], TRUE, FALSE);
    $this->person('outsider', FALSE, ['python']);
    $this->flag($this->owner, 'skill', $this->tags['python']);
    $this->flag($this->owner, 'affinity_group', $this->group);

    $this->assertSame([
      0 => 'Unassigned',
      1 => 'Me',
      2 => 'bea (matches: python)',
      'group' => ['fay (matches: python, r)', 'gil (matches: python)'],
    ], $this->labels($this->repo([['python', 'r']])));
  }

  /**
   * Before a repo has a review, the list offers nobody from the group.
   *
   * They cannot open Manage Repos, so there would be nothing for them to open.
   * One who is already assigned stays selected.
   */
  public function testGroupWaitsForAReview(): void {
    $fay = $this->person('fay', FALSE, ['python'], TRUE);
    $this->assertSame(['Unassigned', 'Me'], $this->labels($this->repo([['python']], NULL, FALSE)));
    $this->assertSame(['Unassigned', 'Me', 'fay'], $this->labels($this->repo([['python']], $fay, FALSE)));
  }

  /**
   * A reviewer who owns the repo is listed as before, without a match.
   */
  public function testOwnerIsNotShownAsAMatch(): void {
    $this->owner->addRole('appverse_pm')->save();
    $this->flag($this->owner, 'skill', $this->tags['python']);
    $this->assertSame(['Unassigned', 'Me', 'owner'], $this->labels($this->repo([['python']])));
  }

  /**
   * An assigned group member is selected once, matching or not.
   */
  public function testAssignedMemberIsSelectedOnce(): void {
    $fay = $this->person('fay', FALSE, ['python'], TRUE);
    foreach ([[['python']], [['r']]] as $software) {
      $context = _ood_software_hub_assign_picker($this->repo($software, $fay))['#context'];
      $selected = array_filter(array_merge($context['options'], $context['members']), fn (array $o): bool => $o['selected']);
      $this->assertSame([(string) $fay->id()], array_column($selected, 'value'));
    }
  }

  /**
   * The list's HTML names the group and says to ask first.
   */
  public function testPickerMarkup(): void {
    $fay = $this->person("fay o'dell", FALSE, ['python'], TRUE);
    $build = _ood_software_hub_assign_picker($this->repo([['python']]));
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('<optgroup label="OOD Appverse group, ask first">', $html);
    $this->assertStringContainsString('<option value="' . $fay->id() . '">fay o&#039;dell (matches: python)</option></optgroup>', $html);

    $build = _ood_software_hub_assign_picker($this->repo([['r']]));
    $this->assertStringNotContainsString('optgroup', (string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * The review page's lines, and none when nobody matches.
   */
  public function testSummary(): void {
    $this->person('bea', TRUE, ['python']);
    $this->person('fay', FALSE, ['python', 'r'], TRUE);
    // Made first: the lookup is done once per request.
    [$both, $r, $gpu] = [$this->repo([['python', 'r']]), $this->repo([['r']]), $this->repo([['gpu']])];
    $this->assertSame([
      'Matching skills: bea (python)',
      'In the OOD Appverse group, ask first: fay (python, r)',
    ], array_map('strval', $this->service()->summary($both)));
    $this->assertSame(['In the OOD Appverse group, ask first: fay (r)'], array_map('strval', $this->service()->summary($r)));
    $this->assertSame([], $this->service()->summary($gpu));
  }

  /**
   * A popular tag names five people and counts the rest.
   */
  public function testLongSummaryIsShortened(): void {
    foreach (['a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7'] as $name) {
      $this->person($name, TRUE, ['python']);
    }
    $this->assertSame(
      ['Matching skills: a1 (python), a2 (python), a3 (python), a4 (python), a5 (python) and 2 more'],
      array_map('strval', $this->service()->summary($this->repo([['python']])))
    );
  }

  /**
   * One lookup serves every card on the page.
   */
  public function testOneLookupForManyRepos(): void {
    $this->person('bea', TRUE, ['python']);
    $repos = [$this->repo([['python']]), $this->repo([['r']]), $this->repo([['python', 'r']])];
    $this->service()->forRepo($repos[0]);
    Database::startLog('matches');
    foreach ($repos as $repo) {
      $this->service()->forRepo($repo);
    }
    $this->assertSame([], Database::getLog('matches'));
  }

}
