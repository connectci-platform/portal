<?php

namespace Drupal\ood_software\Plugin\views\filter;

use Drupal\ood_software\Service\AppverseStates;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;

/**
 * The hub's "In catalog" filter: can the public find the repo (D8-3195)?
 *
 * The same rule as AppverseStates::catalog(), on the default revision, so a
 * live repo whose update was sent back is still Live.
 *
 * @ingroup views_filter_handlers
 */
#[ViewsFilter('ood_software_catalog_state')]
class CatalogState extends InOperator {

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The options.
   */
  public function getValueOptions() {
    $this->valueOptions = [];
    foreach ([AppverseStates::LIVE, AppverseStates::NOT_LIVE, AppverseStates::ARCHIVED] as $value) {
      $this->valueOptions[$value] = AppverseStates::catalogLabel($value);
    }
    return $this->valueOptions;
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    $selected = array_intersect(array_keys($this->getValueOptions()), (array) $this->value);
    if ($selected === []) {
      return;
    }
    $this->ensureMyTable();
    /** @var \Drupal\views\Plugin\views\query\Sql $query */
    $query = $this->query;
    $connection = $query->getConnection();
    $base = $this->tableAlias;

    $archived = $connection->select('content_moderation_state_field_revision', 'ood_cat_state');
    $archived->addExpression('1');
    $archived->where("ood_cat_state.content_entity_id = $base.nid AND ood_cat_state.content_entity_revision_id = $base.vid")
      ->condition('ood_cat_state.content_entity_type_id', 'node')
      ->condition('ood_cat_state.moderation_state', 'archived');

    $any = $connection->condition('OR');
    foreach ($selected as $value) {
      match ($value) {
        AppverseStates::ARCHIVED => $any->exists(clone $archived),
        default => $any->condition($connection->condition('AND')
          ->condition("$base.status", $value === AppverseStates::LIVE ? 1 : 0)
          ->notExists(clone $archived)),
      };
    }
    $query->addWhere($this->options['group'], $any);
  }

}
