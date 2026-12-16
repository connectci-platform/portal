<?php

namespace Drupal\ood_software\Plugin\views\filter;

use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\ood_software\Service\AppverseStates;
use Drupal\ood_software\Service\RepoStates;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The hub's "Review" filter: where a repo's latest review stands (D8-3195).
 *
 * The options are the Review values a card shows, plus "Needs attention",
 * which is a to-do list rather than a state (D8-2931). A repo is listed under
 * a value when its card or one of its app rows shows it; RepoStates answers
 * that for both, so the filter and the cards cannot disagree.
 *
 * A repo needs attention when: its newest revision is ready_for_review; or a
 * member app's newest revision is ready_for_review (a live repo or app sent
 * for review stays published, with the review on a forward revision,
 * D8-2882); or its default revision is published or needs_adjustment and its
 * newest review (created DESC, nid DESC) is undecided by
 * ReleaseWatcher::isDecided()'s rule. Draft and archived repos are left out
 * of the review branch: nothing would ever decide an admin run.
 *
 * Needs attention is plain SQL. The values need every repo's states, which
 * RepoStates caches, so they are only worked out when one is picked.
 *
 * @ingroup views_filter_handlers
 */
#[ViewsFilter('ood_software_review_state')]
class ReviewState extends InOperator {

  /**
   * The value key of the Needs attention option.
   */
  const NEEDS_ATTENTION = 'needs_attention';

  /**
   * The workflow Needs attention reads.
   */
  const WORKFLOW = 'appverse_editorial';

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * Works out the Review value each repo shows.
   */
  protected RepoStates $repoStates;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityFieldManager = $container->get('entity_field.manager');
    $instance->repoStates = $container->get('ood_software.repo_states');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup|string>
   *   The options.
   */
  public function getValueOptions() {
    $this->valueOptions = [self::NEEDS_ATTENTION => $this->t('Needs attention (any state)')];
    foreach (AppverseStates::REVIEW_VALUES as $value) {
      $this->valueOptions[$value] = AppverseStates::reviewLabel($value);
    }
    return $this->valueOptions;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    $value = (array) $this->value;
    $states = array_values(array_intersect(AppverseStates::REVIEW_VALUES, $value));
    $wants = in_array(self::NEEDS_ATTENTION, $value, TRUE);
    // Every repo shows one of the values, so all of them narrow nothing.
    if ((!$wants && $states === []) || $states === AppverseStates::REVIEW_VALUES) {
      return;
    }
    $this->ensureMyTable();
    /** @var \Drupal\views\Plugin\views\query\Sql $query */
    $query = $this->query;
    $any = $query->getConnection()->condition('OR');
    if ($wants) {
      $any->condition("$this->tableAlias.nid", $this->needsAttentionSubquery(), 'IN');
    }
    if ($states !== []) {
      $ids = $this->repoStates->idsWithReview($states);
      // An empty IN () is an error, and no condition would list everything.
      $ids === [] ? $any->where('1 = 0') : $any->condition("$this->tableAlias.nid", $ids, 'IN');
    }
    $query->addWhere($this->options['group'], $any);
  }

  /**
   * The nids of the appverse_repo nodes that need attention.
   */
  protected function needsAttentionSubquery(): SelectInterface {
    /** @var \Drupal\views\Plugin\views\query\Sql $query */
    $query = $this->query;
    $connection = $query->getConnection();
    $fields = $this->entityFieldManager->getFieldStorageDefinitions('node');

    $repos = $connection->select('node_field_data', 'ood_na_repo')->fields('ood_na_repo', ['nid']);
    $this->joinModerationState($repos, 'ood_na_repo', 'ood_na_repo_state');
    $this->joinModerationState($repos, 'ood_na_repo', 'ood_na_repo_latest', TRUE);
    $repos->condition('ood_na_repo.type', 'appverse_repo');

    $any = $connection->condition('OR')
      ->condition('ood_na_repo_latest.moderation_state', 'ready_for_review');

    // A member app awaiting review.
    if (isset($fields['field_appverse_repo'])) {
      $apps = $connection->select('node__field_appverse_repo', 'ood_na_app_repo');
      $apps->addExpression('1');
      $apps->innerJoin('node_field_data', 'ood_na_app', 'ood_na_app.nid = ood_na_app_repo.entity_id AND ood_na_app.vid = ood_na_app_repo.revision_id');
      $this->joinModerationState($apps, 'ood_na_app', 'ood_na_app_state', TRUE);
      $apps->where('ood_na_app_repo.field_appverse_repo_target_id = ood_na_repo.nid')
        ->condition('ood_na_app_repo.deleted', 0)
        ->condition('ood_na_app_state.moderation_state', 'ready_for_review');
      $any->exists($apps);
    }

    // A live or sent-back repo whose newest review is undecided.
    if (isset($fields['field_arv_repo'])) {
      $reviews = $connection->select('node__field_arv_repo', 'ood_na_rv_repo');
      $reviews->addExpression('1');
      $reviews->innerJoin('node_field_data', 'ood_na_rv', 'ood_na_rv.nid = ood_na_rv_repo.entity_id AND ood_na_rv.default_langcode = 1');
      $reviews->where('ood_na_rv_repo.field_arv_repo_target_id = ood_na_repo.nid')
        ->condition('ood_na_rv_repo.deleted', 0)
        ->condition('ood_na_rv.status', 0);
      foreach (['field_arv_decision_sent_at', 'field_arv_withdrawn_at'] as $i => $field) {
        if (isset($fields[$field])) {
          $alias = "ood_na_rv_ts$i";
          $reviews->leftJoin("node__$field", $alias, "$alias.entity_id = ood_na_rv.nid AND $alias.deleted = 0");
          $reviews->isNull("$alias.entity_id");
        }
      }
      $newer = $connection->select('node__field_arv_repo', 'ood_na_rv2_repo');
      $newer->addExpression('1');
      $newer->innerJoin('node_field_data', 'ood_na_rv2', 'ood_na_rv2.nid = ood_na_rv2_repo.entity_id AND ood_na_rv2.default_langcode = 1');
      $newer->where('ood_na_rv2_repo.field_arv_repo_target_id = ood_na_repo.nid')
        ->condition('ood_na_rv2_repo.deleted', 0)
        ->where('ood_na_rv2.created > ood_na_rv.created OR (ood_na_rv2.created = ood_na_rv.created AND ood_na_rv2.nid > ood_na_rv.nid)');
      $reviews->notExists($newer);

      $any->condition($connection->condition('AND')
        ->condition('ood_na_repo_state.moderation_state', ['published', 'needs_adjustment'], 'IN')
        ->exists($reviews));
    }

    $repos->condition($any);
    return $repos;
  }

  /**
   * Joins a node's Appverse moderation state.
   *
   * The default revision's, as core does, or with $latest the newest
   * revision's, where a live node's pending review or send-back is.
   */
  protected function joinModerationState(SelectInterface $select, string $node, string $alias, bool $latest = FALSE): void {
    $revision = $latest ? '(' . $this->latestVidSql("$node.nid") . ')' : "$node.vid";
    $select->innerJoin('content_moderation_state_field_revision', $alias, "$alias.content_entity_id = $node.nid AND $alias.content_entity_revision_id = $revision AND $alias.langcode = $node.langcode");
    $select->condition("$alias.content_entity_type_id", 'node')
      ->condition("$alias.workflow", self::WORKFLOW);
  }

  /**
   * SQL for the newest revision id of the node in $nid, for a correlated use.
   *
   * @param string $nid
   *   A column expression holding the node id, an alias owned by this class
   *   or the view, never user input.
   */
  protected function latestVidSql(string $nid): string {
    return "SELECT MAX(ood_latest_nr.vid) FROM {node_revision} ood_latest_nr WHERE ood_latest_nr.nid = $nid";
  }

}
