<?php

declare(strict_types=1);

namespace Drupal\ood_software\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\NodeInterface;

/**
 * Whose skills match the tags on a repo's software (D8-3196).
 *
 * Skills are the tags people add to their profile (the skill flag), from the
 * same vocabulary as the software's tags. Looked for among the reviewer
 * shortlist and the OOD Appverse affinity group, whose members chose to take
 * part in Appverse; the site as a whole matches far too many people to be
 * worth listing. A match only suggests: it gives nobody access.
 */
final class ReviewerMatches {

  use StringTranslationTrait;

  /**
   * The OOD Appverse affinity group's term, by UUID so a rename keeps it.
   */
  const GROUP_UUID = 'b70c68d1-9318-4381-86bc-585d14ef36f7';

  /**
   * How many tags a label names before it counts the rest.
   */
  const MAX_TAGS = 3;

  /**
   * How many people a summary line names; the Assign list has them all.
   */
  const MAX_PEOPLE = 5;

  /**
   * The tables the lookup reads. A site missing one has no matches.
   */
  const TABLES = [
    'flagging',
    'taxonomy_term_field_data',
    'node__field_appverse_repo',
    'node__field_appverse_software_implemen',
    'node__field_tags',
  ];

  /**
   * Everything the matches need, looked up once per request.
   *
   * A hub page shows one list per card.
   *
   * @var array{members: array<int, string>, skills: array<int, array<int, string>>, tags: array<int, array<int, int>>}|null
   */
  protected ?array $data = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
    protected ReviewAssignment $reviewAssignment,
  ) {}

  /**
   * The people whose skills match a repo, most matching tags first.
   *
   * Never the repo's owner, who cannot be assigned to it.
   *
   * @return array{reviewers: array<int, array{name: string, tags: string[]}>, members: array<int, array{name: string, tags: string[]}>}
   *   By user id: the matching reviewers, and the matching group members who
   *   are not on the reviewer shortlist.
   */
  public function forRepo(NodeInterface $repo): array {
    $data = $this->data ??= $this->load();
    $wanted = $data['tags'][(int) $repo->id()] ?? [];
    $find = function (array $names) use ($data, $wanted, $repo): array {
      $found = [];
      // The names come sorted, and uasort() keeps that order within a count.
      foreach ($names as $uid => $name) {
        $tags = array_values(array_intersect_key($data['skills'][$uid] ?? [], $wanted));
        if ($tags !== [] && $uid !== (int) $repo->getOwnerId()) {
          $found[$uid] = ['name' => $name, 'tags' => $tags];
        }
      }
      uasort($found, fn (array $a, array $b): int => count($b['tags']) <=> count($a['tags']));
      return $found;
    };
    return [
      'reviewers' => $find($this->reviewAssignment->reviewers()),
      'members' => $find($data['members']),
    ];
  }

  /**
   * Matching tags as text: "python, r", or "ai, gpu, matlab +2".
   *
   * @param string[] $tags
   *   The tag names.
   */
  public static function tagList(array $tags): string {
    $more = count($tags) - self::MAX_TAGS;
    return implode(', ', array_slice($tags, 0, self::MAX_TAGS)) . ($more > 0 ? ' +' . $more : '');
  }

  /**
   * The review page's lines naming who matches; none when nobody does.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   One line for the reviewers and one for the group.
   */
  public function summary(NodeInterface $repo): array {
    $matches = $this->forRepo($repo);
    $lines = [];
    if ($matches['reviewers']) {
      $lines[] = $this->t('Matching skills: @people', ['@people' => $this->people($matches['reviewers'])]);
    }
    if ($matches['members']) {
      $lines[] = $this->t('In the OOD Appverse group, ask first: @people', ['@people' => $this->people($matches['members'])]);
    }
    return $lines;
  }

  /**
   * People with their matching tags as text, the first few by name.
   *
   * @param array<int, array{name: string, tags: string[]}> $found
   *   From forRepo().
   */
  protected function people(array $found): string {
    $names = array_map(fn (array $person): string => $person['name'] . ' (' . self::tagList($person['tags']) . ')', $found);
    $more = count($names) - self::MAX_PEOPLE;
    return implode(', ', array_slice($names, 0, self::MAX_PEOPLE)) . ($more > 0 ? ' ' . $this->t('and @count more', ['@count' => $more]) : '');
  }

  /**
   * Looks up the group's members, everyone's skills and every repo's tags.
   *
   * @return array{members: array<int, string>, skills: array<int, array<int, string>>, tags: array<int, array<int, int>>}
   *   Names by user id, tag names by user id and tag id, and tag ids by repo.
   */
  protected function load(): array {
    $data = ['members' => [], 'skills' => [], 'tags' => []];
    foreach (self::TABLES as $table) {
      if (!$this->database->schema()->tableExists($table)) {
        return $data;
      }
    }
    $reviewers = $this->reviewAssignment->reviewers();
    $data['members'] = array_diff_key($this->members(), $reviewers);

    $uids = array_keys($reviewers + $data['members']);
    if ($uids === []) {
      return $data;
    }
    $skills = $this->database->select('flagging', 'f');
    $skills->join('taxonomy_term_field_data', 't', 't.tid = f.entity_id AND t.default_langcode = 1');
    $skills->fields('f', ['uid'])->fields('t', ['tid', 'name'])
      ->condition('f.flag_id', 'skill')
      ->condition('f.entity_type', 'taxonomy_term')
      ->condition('f.uid', $uids, 'IN')
      ->orderBy('t.name');
    foreach ($skills->execute() as $row) {
      $data['skills'][(int) $row->uid][(int) $row->tid] = (string) $row->name;
    }

    $tags = $this->database->select('node__field_appverse_repo', 'a');
    $tags->join('node__field_appverse_software_implemen', 's', 's.entity_id = a.entity_id AND s.deleted = 0');
    $tags->join('node__field_tags', 't', 't.entity_id = s.field_appverse_software_implemen_target_id AND t.deleted = 0');
    $tags->addField('a', 'field_appverse_repo_target_id', 'repo');
    $tags->addField('t', 'field_tags_target_id', 'tid');
    $tags->condition('a.deleted', 0)->distinct();
    foreach ($tags->execute() as $row) {
      $data['tags'][(int) $row->repo][(int) $row->tid] = (int) $row->tid;
    }
    return $data;
  }

  /**
   * The OOD Appverse group's active members.
   *
   * @return array<int, string>
   *   Display names by user id, by name.
   */
  protected function members(): array {
    $group = $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties(['uuid' => self::GROUP_UUID]);
    if (!$group) {
      return [];
    }
    $uids = $this->database->select('flagging', 'f')
      ->fields('f', ['uid'])
      ->condition('flag_id', 'affinity_group')
      ->condition('entity_type', 'taxonomy_term')
      ->condition('entity_id', reset($group)->id())
      ->execute()
      ->fetchCol();
    $names = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($uids) as $user) {
      if ($user->isActive() && !$user->isAnonymous()) {
        $names[(int) $user->id()] = (string) $user->getDisplayName();
      }
    }
    return ReviewAssignment::listNames($names);
  }

}
