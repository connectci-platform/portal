<?php

namespace Drupal\ood_software\Plugin\views\filter;

use Drupal\ood_software\Service\AppverseStates;
use Drupal\ood_software\Service\RepoStates;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The hub's "In catalog" filter: can the public find the repo (D8-3195)?
 *
 * A repo is listed under each value its card shows, so a monorepo with one app
 * out of the catalog is under both Live and Not live. RepoStates answers for
 * the card and the filter, on the default revision: a live repo whose update
 * was sent back is still Live.
 *
 * @ingroup views_filter_handlers
 */
#[ViewsFilter('ood_software_catalog_state')]
class CatalogState extends InOperator {

  /**
   * Works out the In catalog values each repo shows.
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
    $instance->repoStates = $container->get('ood_software.repo_states');
    return $instance;
  }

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
    $any = $query->getConnection()->condition('OR');
    $ids = $this->repoStates->idsWithCatalog($selected);
    // An empty IN () is an error, and no condition would list everything.
    $ids === [] ? $any->where('1 = 0') : $any->condition("$this->tableAlias.nid", $ids, 'IN');
    $query->addWhere($this->options['group'], $any);
  }

}
