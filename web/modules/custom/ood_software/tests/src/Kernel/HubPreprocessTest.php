<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;

/**
 * Unit-level guard for the maintenance-hub card data builder.
 *
 * Exercises _ood_software_build_hub_row() — the function that turns an
 * appverse_repo node (plus its member apps) into the structured `hub` array
 * the appverse-hub.html.twig template renders.
 *
 * @group ood_software
 */
class HubPreprocessTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * When the review's decision was sent, in the report-landed tests.
   */
  protected const SENT_AT = 1760000000;

  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias',
    'content_moderation', 'workflows', 'key', 'flag', 'file',
    'entity_reference_revisions', 'paragraphs', 'ood_software',
  ];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('flag', ['flag_counts']);
    $this->installConfig([
      'system', 'filter', 'user', 'node', 'taxonomy',
      'content_moderation', 'workflows',
    ]);
    $this->importProdConfig([
      // Hub cards and the catalog cache look up each repo's newest review
      // by field_arv_repo, so the review type and that field must exist.
      'node.type.appverse_review',
      'node.type.appverse_repo',
      // The report-landed tests build reviews with a sent decision.
      'paragraphs.paragraphs_type.review_verdict',
      'field.storage.paragraph.field_rvv_conclusion',
      'field.field.paragraph.review_verdict.field_rvv_conclusion',
      'field.storage.node.field_arv_sha',
      'field.field.node.appverse_review.field_arv_sha',
      'field.storage.node.field_arv_reviewed_at',
      'field.field.node.appverse_review.field_arv_reviewed_at',
      'field.storage.node.field_arv_decision_sent_at',
      'field.field.node.appverse_review.field_arv_decision_sent_at',
      'field.storage.node.field_arv_verdicts',
      'field.field.node.appverse_review.field_arv_verdicts',
      'field.storage.node.field_arv_recommendation',
      'field.field.node.appverse_review.field_arv_recommendation',
      'field.storage.node.field_arv_withdrawn_at',
      'field.field.node.appverse_review.field_arv_withdrawn_at',
      'field.storage.node.field_review_status',
      'field.field.node.appverse_repo.field_review_status',
      'field.storage.node.field_review_dispatched_at',
      'field.field.node.appverse_repo.field_review_dispatched_at',
      'field.storage.node.field_repo_assigned_reviewer',
      'field.field.node.appverse_repo.field_repo_assigned_reviewer',
      'field.storage.node.field_arv_repo',
      'field.field.node.appverse_review.field_arv_repo',
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'workflows.workflow.appverse_editorial',
      'field.storage.node.field_repo_url',
      'field.field.node.appverse_repo.field_repo_url',
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
      'field.storage.node.field_repo_validation_st',
      'field.field.node.appverse_repo.field_repo_validation_st',
      'field.storage.node.field_repo_last_synced',
      'field.field.node.appverse_repo.field_repo_last_synced',
      'field.storage.node.field_appverse_software_implemen',
      'field.field.node.appverse_app.field_appverse_software_implemen',
      'field.storage.node.field_appverse_app_subpath',
      'field.field.node.appverse_app.field_appverse_app_subpath',
      // Implementation tags (resolved + unresolved).
      'field.storage.node.field_add_implementation_tags',
      'field.field.node.appverse_app.field_add_implementation_tags',
      // Discovery tags (repo-level, resolved).
      'field.storage.node.field_repo_tags',
      'field.field.node.appverse_repo.field_repo_tags',
    ]);
    // field_repo_shape and field_appverse_unresolved_tags live in module config/install.
    $moduleSource = new FileStorage(
      DRUPAL_ROOT . '/modules/custom/ood_software/config/install'
    );
    $configManager = \Drupal::service('config.manager');
    $etm = \Drupal::entityTypeManager();
    foreach ([
      'field.storage.node.field_repo_shape',
      'field.field.node.appverse_repo.field_repo_shape',
      'field.storage.node.field_appverse_unresolved_tags',
      'field.field.node.appverse_app.field_appverse_unresolved_tags',
    ] as $name) {
      $data = $moduleSource->read($name);
      if ($data === FALSE) {
        throw new \RuntimeException("Missing ood_software install config: $name");
      }
      $storage = $etm->getStorage($configManager->getEntityTypeIdByName($name));
      $idKey = $storage->getEntityType()->getKey('id');
      if (!empty($data[$idKey]) && $storage->load($data[$idKey])) {
        continue;
      }
      assert($storage instanceof ConfigEntityStorageInterface);
      $storage->createFromStorageRecord($data)->save();
    }
    // Vocabularies required by the tag fields.
    Vocabulary::create(['vid' => 'appverse_implementation_tags', 'name' => 'Implementation Tags'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();

    \Drupal::moduleHandler()->loadInclude('ood_software', 'module');

    // Burn uid 1. Drupal's uid-1 superuser bypasses every permission check, so
    // any admin user created in a test would falsely satisfy
    // hasPermission('administer appverse content') regardless of the gate.
    // Reserving uid 1 here makes the permission gate genuinely exercised in
    // every test that creates an "admin" user.
    $this->createUser();
  }

  /**
   * Helper: create a published appverse_repo with the given shape.
   *
   * @param array<string, mixed> $values
   */
  private function makeRepo(array $values = []): NodeInterface {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => $values['title'] ?? 'Example Repo',
      'field_repo_shape' => $values['shape'] ?? 'inferred',
      'field_repo_url' => ['uri' => $values['url'] ?? 'https://github.com/example/repo'],
      'field_repo_last_synced' => $values['last_synced'] ?? 1717000000,
      'field_repo_validation_st' => $values['validation_st'] ?? 'valid',
      'moderation_state' => $values['moderation_state'] ?? 'published',
    ]);
    $repo->save();
    return $repo;
  }

  /**
   * Helper: create a member appverse_app under a repo.
   *
   * @param array<string, mixed> $values
   */
  private function makeApp(NodeInterface $repo, array $values = []): NodeInterface {
    $app = Node::create([
      'type' => 'appverse_app',
      'title' => $values['title'] ?? 'Example App',
      'field_appverse_repo' => $repo->id(),
      'field_appverse_app_subpath' => $values['subpath'] ?? 'sub',
      'moderation_state' => $values['moderation_state'] ?? 'published',
    ]);
    $app->save();
    return $app;
  }

  public function testCoreRepoFields(): void {
    $repo = $this->makeRepo([
      'title' => 'RStudio Server',
      'shape' => 'inferred',
      'url' => 'https://github.com/osc/bc_rstudio',
    ]);
    $hub = _ood_software_build_hub_row($repo);

    $this->assertSame('RStudio Server', $hub['title']);
    $this->assertSame('Repo', (string) $hub['label']);
    $this->assertFalse($hub['is_monorepo']);
    $this->assertTrue($hub['is_inferred']);
    $this->assertSame('https://github.com/osc/bc_rstudio', $hub['github_url']);
    // No alias yet, so the share route cannot resolve it: hash catalog URL.
    $this->assertSame('/appverse#/repo/' . $repo->id(), $hub['catalog_url']);
    $this->assertSame('published', $hub['moderation_state']);
    $this->assertSame('success', $hub['catalog'][0]['modifier']);
    $this->assertSame('Live', $hub['catalog'][0]['label']);
  }

  /**
   * Drops the alias caches so aliases created mid-test are seen.
   */
  private function flushAliasCaches(): void {
    // Kernel tests have no router rebuild, so seed the roots the prefix list
    // uses to decide which paths may have aliases.
    \Drupal::state()->set('router.path_roots', ['node']);
    \Drupal::service('path_alias.prefix_list')->clear();
    \Drupal::service('path_alias.manager')->cacheClear();
  }

  /**
   * An aliased repo links to the shareable /appverse/repo/<slug> route.
   */
  public function testCatalogUrlUsesShareRouteWhenAliased(): void {
    $repo = $this->makeRepo(['title' => 'Aliased Repo']);
    PathAlias::create(['path' => '/node/' . $repo->id(), 'alias' => '/repo/aliased-repo'])->save();
    $app = $this->makeApp($repo, ['title' => 'My App']);
    PathAlias::create(['path' => '/node/' . $app->id(), 'alias' => '/my-app'])->save();
    $this->flushAliasCaches();

    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame('/appverse/repo/aliased-repo', $hub['catalog_url']);
    $states = ['catalog' => 'live', 'review' => 'accepted'];
    $row = _ood_software_build_hub_app($app, FALSE, TRUE, $states, 'aliased-repo', TRUE);
    $this->assertSame('/appverse/repo/aliased-repo?app=my-app', $row['catalog_url']);
    $row = _ood_software_build_hub_app($app, FALSE, TRUE, $states, (string) $repo->id(), FALSE);
    $this->assertSame('/appverse#/repo/' . $repo->id() . '?app=my-app', $row['catalog_url']);
  }

  /**
   * The card shows the day the repo, or the oldest of its apps, was added.
   *
   * Apps listed before repos existed kept their own dates when their repos
   * were made for them.
   */
  public function testAddedDateIsTheOldestOfTheRepoAndItsApps(): void {
    $format = static fn (int $time): string => \Drupal::service('date.formatter')->format($time, 'custom', 'M j, Y');
    $repo = $this->makeRepo(['title' => 'Old']);
    $repo->setCreatedTime(1700000000)->save();
    $this->assertSame($format(1700000000), _ood_software_build_hub_row($repo)['added']);

    $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a']);
    // The apps are remembered for the length of a request.
    drupal_static_reset('_ood_software_hub_member_apps');
    $this->assertSame($format(1700000000), _ood_software_build_hub_row($repo)['added'], 'A newer app changes nothing.');
    $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b'])->setCreatedTime(1600000000)->setSyncing(TRUE)->save();
    drupal_static_reset('_ood_software_hub_member_apps');
    $this->assertSame($format(1600000000), _ood_software_build_hub_row($repo)['added']);
    $this->assertStringContainsString('Added ' . $format(1600000000), $this->renderCard($repo));
  }

  /**
   * Each stored state, as the card shows it (D8-3195).
   */
  public function testStatesForEveryStoredState(): void {
    $expected = [
      'published' => [['live', 'Live', 'success'], ['not_reviewed', 'Not reviewed', 'muted']],
      'ready_for_review' => [['not_live', 'Not live', 'muted'], ['in_review', 'In review', 'warning']],
      'needs_adjustment' => [['not_live', 'Not live', 'muted'], ['changes_requested', 'Changes requested', 'warning']],
      'draft' => [['not_live', 'Not live', 'muted'], ['not_submitted', 'Not submitted', 'muted']],
      'declined' => [['not_live', 'Not live', 'muted'], ['declined', 'Declined', 'error']],
      'archived' => [['archived', 'Archived', 'muted'], ['not_reviewed', 'Not reviewed', 'muted']],
    ];
    foreach ($expected as $state => [$catalog, $review]) {
      $hub = _ood_software_build_hub_row($this->makeRepo(['title' => $state, 'moderation_state' => $state]));
      $this->assertSame($catalog, array_values($hub['catalog'][0]), "In catalog for $state");
      $this->assertSame($review, array_values($hub['review_state'][0]), "Review for $state");
    }
  }

  /**
   * Logs in as a contributor and gives them a repo.
   *
   * @param array<string, mixed> $values
   *   Values for makeRepo().
   */
  private function ownRepo(array $values = []): NodeInterface {
    $owner = $this->createUser(['access content'], $this->randomMachineName());
    \Drupal::currentUser()->setAccount($owner);
    $repo = $this->makeRepo($values);
    $repo->setOwnerId($owner->id())->setSyncing(TRUE)->save();
    return $repo;
  }

  /**
   * Logs in as a reviewer.
   */
  private function beReviewer(): void {
    \Drupal::currentUser()->setAccount($this->createUser(['access content', 'administer appverse content'], $this->randomMachineName()));
  }

  /**
   * The card as HTML.
   */
  private function renderCard(NodeInterface $repo): string {
    $build = ['#theme' => 'appverse_hub', '#hub' => _ood_software_build_hub_row($repo)];
    return (string) \Drupal::service('renderer')->renderInIsolation($build);
  }

  /**
   * Two badges side by side read as a list, not as one run of words.
   */
  public function testBadgesAreSeparatedForScreenReaders(): void {
    $repo = $this->ownRepo(['title' => 'Mine', 'moderation_state' => 'published']);
    $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a', 'moderation_state' => 'published']);
    $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b', 'moderation_state' => 'draft']);
    $text = (string) preg_replace('/\s+/', ' ', strip_tags($this->renderCard($repo)));
    $this->assertMatchesRegularExpression('/1 not live, 1 live/', $text);
  }

  /**
   * The sentence under the badges does not say Live when the badge does not.
   */
  public function testSentenceAgreesWithTheCatalogBadge(): void {
    $repo = $this->ownRepo(['title' => 'Mine', 'moderation_state' => 'published']);
    $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a', 'moderation_state' => 'draft']);
    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame('Not live', $hub['catalog'][0]['label']);
    $this->assertStringNotContainsString('Live in the Appverse catalog', $this->renderCard($repo));

    // A live repo with a live app still says so.
    $live = $this->ownRepo(['title' => 'Other', 'moderation_state' => 'published']);
    $this->makeApp($live, ['title' => 'b', 'subpath' => 'b', 'moderation_state' => 'published']);
    $this->assertStringContainsString('Live in the Appverse catalog', $this->renderCard($live));
  }

  /**
   * A contributor never learns anything about the automated check.
   */
  public function testContributorCardNeverMentionsTheCheck(): void {
    foreach (['pending', 'in_progress', 'error'] as $status) {
      $repo = $this->ownRepo(['title' => 'Mine', 'moderation_state' => 'ready_for_review']);
      foreach (['a', 'b'] as $subpath) {
        $this->makeApp($repo, ['title' => $subpath, 'subpath' => $subpath, 'moderation_state' => 'ready_for_review']);
      }
      $repo->set('field_review_status', $status);
      $repo->set('field_review_dispatched_at', \Drupal::time()->getCurrentTime());
      $repo->setSyncing(TRUE)->save();

      $hub = _ood_software_build_hub_row($repo);
      $this->assertSame('All 2 in review', $hub['review_state'][0]['label']);
      $this->assertSame('', $hub['review_detail']);
      $html = $this->renderCard($repo);
      $this->assertStringContainsString('All 2 in review', $html);
      foreach (['queued', 'running', 'failed', 'waiting for a reviewer', 'data-review-step', 'data-review-value'] as $leak) {
        $this->assertStringNotContainsString($leak, $html, "$leak with a $status check");
      }

      // The same card for a reviewer does say where the check is.
      $this->beReviewer();
      $this->assertStringContainsString([
        'pending' => 'automated check queued',
        'in_progress' => 'automated check running',
        'error' => 'automated check failed',
      ][$status], $this->renderCard($repo));
    }
  }

  /**
   * An admin's recheck that failed changes nothing for the contributor.
   */
  public function testFailedRecheckLeavesALiveCardAlone(): void {
    $repo = $this->ownRepo();
    $this->makeApp($repo);
    Node::create([
      'type' => 'appverse_review',
      'title' => 'Review',
      'status' => 1,
      'field_arv_repo' => $repo->id(),
    ])->save();
    $repo->set('field_review_status', 'error');
    $repo->set('field_review_dispatched_at', \Drupal::time()->getCurrentTime());
    $repo->setSyncing(TRUE)->save();

    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame('Accepted', $hub['review_state'][0]['label']);
    $this->assertSame('Live in the Appverse catalog.', $hub['progress_sentence']);
  }

  /**
   * A reviewer sees a recheck running on a live, accepted repo.
   */
  public function testRunningRecheckShowsToAReviewer(): void {
    $this->beReviewer();
    $repo = $this->makeRepo();
    $repo->set('field_review_status', 'in_progress');
    $repo->set('field_review_dispatched_at', \Drupal::time()->getCurrentTime());
    $repo->setSyncing(TRUE)->save();
    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame('Not reviewed', $hub['review_state'][0]['label']);
    $this->assertSame('automated check running', $hub['review_detail']);
  }

  /**
   * A mixed card counts its apps under each value, what needs work first.
   */
  public function testCardCountsItsApps(): void {
    $repo = $this->makeRepo();
    $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a']);
    $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b', 'moderation_state' => 'needs_adjustment']);
    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame(['1 changes requested', '1 not reviewed'], array_column($hub['review_state'], 'label'));
    $this->assertSame(['1 not live', '1 live'], array_column($hub['catalog'], 'label'));
    $this->assertSame(['b', 'a'], array_column($hub['apps'], 'title'));
    $html = $this->renderCard($repo);
    $this->assertStringContainsString('1 changes requested', $html);
    $this->assertStringContainsString('1 not live', $html);
  }

  /**
   * A reviewer writes to the contributor from the Actions menu.
   */
  public function testOwnerEmailIsInTheMenu(): void {
    $owner = $this->createUser(['access content'], 'owner');
    $this->beReviewer();
    $repo = $this->makeRepo();
    $repo->setOwnerId($owner->id())->setSyncing(TRUE)->save();
    $html = $this->renderCard($repo);
    $this->assertMatchesRegularExpression('#class="dropdown-item" href="mailto:' . preg_quote((string) $owner->getEmail(), '#') . '"#', $html);
    $this->assertSame(1, substr_count($html, 'mailto:'));
  }

  /**
   * An app row says what happened to the app, not only that it is hidden.
   */
  public function testAppRowSaysWhatHappenedToTheApp(): void {
    $repo = $this->makeRepo();
    $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a']);
    $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b', 'moderation_state' => 'declined']);
    $row = array_column(_ood_software_build_hub_row($repo)['apps'], NULL, 'title')['b'];
    $this->assertSame('Not live', $row['catalog']['label']);
    $this->assertSame('Declined', $row['review_state']['label']);
    $this->assertSame('', (string) $row['catalog_hint']);
  }

  /**
   * The row still offers the app's edit link and its unpublish action.
   */
  public function testAppRowKeepsItsActions(): void {
    $this->createUser();
    \Drupal::currentUser()->setAccount($this->createUser(['access content', 'administer appverse content', 'bypass node access'], 'admin2'));
    $repo = $this->makeRepo();
    $a = $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a']);
    $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b']);
    $html = $this->renderCard($repo);
    $this->assertStringContainsString('/node/' . $a->id() . '/edit', $html);
    $this->assertStringContainsString('appverse/app/' . $a->id() . '/unpublish/confirm', $html);
  }

  /**
   * A repo unpublished after it was live says who can put it back.
   */
  public function testUnpublishedRepoSaysHowToGetItBack(): void {
    $repo = $this->ownRepo();
    $this->assertSame('', (string) _ood_software_build_hub_row($repo)['catalog_hint']);
    // Unpublished without a moderation change, as bulk operations do.
    \Drupal::database()->update('node_field_data')->fields(['status' => 0])->condition('nid', $repo->id())->execute();
    \Drupal::entityTypeManager()->getStorage('node')->resetCache();
    $repo = Node::load($repo->id());
    $this->assertInstanceOf(NodeInterface::class, $repo);
    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame('Not live', $hub['catalog'][0]['label']);
    $this->assertSame('It was live and has been unpublished. Only an admin can publish it again.', (string) $hub['catalog_hint']);
    $this->assertStringContainsString('Only an admin can publish it again.', $this->renderCard($repo));
  }

  public function testMonorepoAppsArray(): void {
    $repo = $this->makeRepo(['title' => 'Mono', 'shape' => 'declared']);
    $this->makeApp($repo, ['title' => 'bc_jupyter', 'subpath' => 'jupyter_example']);
    $this->makeApp($repo, ['title' => 'bc_rstudio', 'subpath' => 'rstudio_example']);

    $hub = _ood_software_build_hub_row($repo);

    $this->assertTrue($hub['is_monorepo']);
    $this->assertSame('Monorepo', (string) $hub['label']);
    $this->assertCount(2, $hub['apps']);
    // Sorted by title: bc_jupyter first.
    $this->assertSame('bc_jupyter', $hub['apps'][0]['title']);
    $this->assertSame('jupyter_example', $hub['apps'][0]['subpath']);
    // No software ref set → null (template renders em-dash).
    $this->assertNull($hub['apps'][0]['software']);
    // Declared repo → no per-app edit link even if can_edit.
    $this->assertNull($hub['apps'][0]['edit_url']);
  }

  public function testSingleAppRepoHasNoAppsTable(): void {
    $repo = $this->makeRepo(['title' => 'Solo', 'shape' => 'inferred']);
    $this->makeApp($repo, ['title' => 'solo_app']);

    $hub = _ood_software_build_hub_row($repo);

    // One member app, but inferred single-app repos render header-only.
    $this->assertFalse($hub['is_monorepo']);
    $this->assertSame([], $hub['apps']);
  }

  public function testSingleAppRepoExposesItsImplementationTags(): void {
    // A single-app repo has no apps table, so its one app's implementation
    // tags surface on the card via single_app_tags (monorepos use the table).
    $term = Term::create(['vid' => 'appverse_implementation_tags', 'name' => 'gpu-enabled']);
    $term->save();

    $repo = $this->makeRepo(['title' => 'Solo', 'shape' => 'inferred']);
    // makeApp() ignores extra fields, so build the app directly to attach the
    // tag (same pattern as testAppRowExposesResolvedAndUnresolvedTags).
    $app = Node::create([
      'type' => 'appverse_app',
      'title' => 'solo_app',
      'field_appverse_repo' => $repo->id(),
      'field_appverse_app_subpath' => '',
      'field_add_implementation_tags' => [['target_id' => $term->id()]],
      'moderation_state' => 'published',
    ]);
    $app->save();

    $hub = _ood_software_build_hub_row($repo);

    $this->assertSame([], $hub['apps'], 'Single-app repo still has no apps table.');
    $this->assertNotNull($hub['single_app_tags']);
    $this->assertSame(['gpu-enabled'], $hub['single_app_tags']['resolved']);
  }

  public function testMonorepoHasNoSingleAppTags(): void {
    // single_app_tags is only for single-app repos; a monorepo leaves it null
    // (its per-app tags live in the apps table instead).
    $repo = $this->makeRepo(['title' => 'Multi', 'shape' => 'declared']);
    $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a']);
    $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b']);

    $hub = _ood_software_build_hub_row($repo);

    $this->assertTrue($hub['is_monorepo']);
    $this->assertNull($hub['single_app_tags']);
  }

  public function testInferredRepoHeaderEditLink(): void {
    // Admin reviewing ANOTHER user's repo (the real owner-block scenario).
    $contributor = $this->createUser([], 'repo_contributor');
    $admin = $this->createUser(['administer appverse content', 'bypass node access']);
    \Drupal::currentUser()->setAccount($admin);

    $repo = $this->makeRepo(['shape' => 'inferred']);
    $repo->setOwnerId($contributor->id())->save();
    $hub = _ood_software_build_hub_row($repo);
    $this->assertSame('/node/' . $repo->id() . '/edit', $hub['edit_url']);
    $this->assertTrue($hub['is_admin']);
    $this->assertNotNull($hub['owner']);
    $this->assertStringStartsWith('/community-persona/', $hub['owner']['persona_url']);
  }

  public function testOwnerBlockSuppressedOnOwnRepoEvenForAdmin(): void {
    // The owner block is owner-gated, NOT permission-gated: when the viewer
    // owns the repo, the owner is the viewer, so the block is redundant and
    // suppressed — even for an admin viewing their own repo. (Admins still see
    // the owner of OTHER users' repos; see testInferredRepoHeaderEditLink.)
    $admin = $this->createUser(['administer appverse content', 'bypass node access']);
    \Drupal::currentUser()->setAccount($admin);

    $repo = $this->makeRepo(['shape' => 'inferred']);
    $repo->setOwnerId($admin->id())->save();
    $hub = _ood_software_build_hub_row($repo);
    $this->assertTrue($hub['is_admin']);
    $this->assertNull($hub['owner'], 'Owner block must be suppressed on a repo the viewer owns.');
  }

  public function testDeclaredRepoHasNoHeaderEditLink(): void {
    $admin = $this->createUser(['administer appverse content', 'bypass node access']);
    \Drupal::currentUser()->setAccount($admin);

    $repo = $this->makeRepo(['shape' => 'declared']);
    $hub = _ood_software_build_hub_row($repo);
    $this->assertNull($hub['edit_url']);
  }

  public function testNonAdminHasNoOwnerBlock(): void {
    // Default kernel user is anonymous/non-admin.
    $repo = $this->makeRepo();
    $hub = _ood_software_build_hub_row($repo);
    $this->assertFalse($hub['is_admin']);
    $this->assertNull($hub['owner']);
  }

  public function testValidationIssuesSurfaced(): void {
    $repo = $this->makeRepo(['validation_st' => 'degraded']);
    $hub = _ood_software_build_hub_row($repo);
    $this->assertTrue($hub['has_validation_issues']);

    $ok = $this->makeRepo(['validation_st' => 'valid']);
    $this->assertFalse(_ood_software_build_hub_row($ok)['has_validation_issues']);
  }

  public function testContributorActionSetDraft(): void {
    // Non-admin owner of a draft repo: sees resync + send_for_review, not publish.
    // (uid 1 is burned in setUp(), so this user is genuinely non-admin.)
    $owner = $this->createUser([], 'contributor');
    \Drupal::currentUser()->setAccount($owner);

    $repo = $this->makeRepo(['moderation_state' => 'draft']);
    $repo->setOwnerId($owner->id())->save();

    $hub = _ood_software_build_hub_row($repo);
    $this->assertNotNull($hub['actions']['send_for_review']);
    $this->assertNull($hub['actions']['publish']);
    $this->assertNull($hub['actions']['request_changes']);
    $this->assertNotNull($hub['actions']['resync']);
  }






  public function testDraftAppDoesNotClaimItWasSubmitted(): void {
    // D8-2881: hook_node_insert() announced "Thanks for your submission! The
    // Appverse team reviews new apps on Fridays" on every appverse_app
    // creation. Registering a repo also creates its app, so contributors saw
    // that alongside AddRepoForm's accurate "in your hub as a draft — send it
    // for review when you are ready", believed the first, and never submitted.
    \Drupal::messenger()->deleteAll();
    $repo = $this->makeRepo(['moderation_state' => 'draft']);
    $this->makeApp($repo, ['moderation_state' => 'draft']);

    $this->assertStringNotContainsString(
      'Thanks for your submission',
      $this->queuedMessages(),
      'A draft app must not tell its author it was submitted for review.'
    );
  }

  public function testAppCreatedInReviewSaysItWasSubmitted(): void {
    \Drupal::messenger()->deleteAll();
    $repo = $this->makeRepo(['moderation_state' => 'draft']);
    $this->makeApp($repo, ['moderation_state' => 'ready_for_review']);

    $this->assertStringContainsString(
      'Thanks for your submission',
      $this->queuedMessages()
    );
  }

  /**
   * Helper: every status message currently queued, as one string.
   */
  private function queuedMessages(): string {
    $out = '';
    foreach (\Drupal::messenger()->all() as $messages) {
      foreach ($messages as $message) {
        $out .= (string) $message . "\n";
      }
    }
    return $out;
  }

  public function testAppSentForReviewCarriesItsRepo(): void {
    // D8-2881: an inferred single-app repo has no appverse.yml, so the author
    // edits the app's own node form. Moving only the app left the repo in
    // draft, and the review queue filters repos on their own state, so the
    // submission was invisible to reviewers while the author saw it as sent.
    $repo = $this->makeRepo(['moderation_state' => 'draft']);
    $app = $this->makeApp($repo, ['moderation_state' => 'draft']);

    $app->set('moderation_state', 'ready_for_review');
    $app->setNewRevision(TRUE);
    $app->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertSame(
      'ready_for_review',
      $storage->loadUnchanged($repo->id())->get('moderation_state')->value,
      'Sending an app for review must carry its parent repo into the queue.'
    );
  }

  public function testRepoSentForReviewCarriesItsMemberApps(): void {
    // The other direction: the hub's repo action must take member apps with
    // it, so a reviewer never opens a queued repo whose apps still read draft.
    $repo = $this->makeRepo(['moderation_state' => 'draft']);
    $draftApp = $this->makeApp($repo, ['title' => 'a', 'subpath' => 'a', 'moderation_state' => 'draft']);
    $liveApp = $this->makeApp($repo, ['title' => 'b', 'subpath' => 'b', 'moderation_state' => 'published']);

    $controller = \Drupal::classResolver(\Drupal\ood_software\Controller\AppverseHubController::class);
    $controller->sendForReview($repo);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertSame(
      'ready_for_review',
      $storage->loadUnchanged($draftApp->id())->get('moderation_state')->value,
      'A draft member app must travel with its repo into review.'
    );
    $this->assertSame(
      'published',
      $storage->loadUnchanged($liveApp->id())->get('moderation_state')->value,
      'An already-published member app must not be pulled back out of the catalog.'
    );
  }

  public function testAppSentForReviewUnderPublishedRepoStaysLive(): void {
    // D8-2882 replaced the old "not queued" pin: the repo gets a pending
    // ready_for_review revision, and the default stays published and in the
    // catalog. Queue visibility is covered in PendingReviewTest.
    $repo = $this->makeRepo(['moderation_state' => 'published']);
    $app = $this->makeApp($repo, ['moderation_state' => 'draft']);

    $app->set('moderation_state', 'ready_for_review');
    $app->setNewRevision(TRUE);
    $app->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $fresh = $storage->loadUnchanged($repo->id());
    $this->assertSame('published', $fresh->get('moderation_state')->value);
    $this->assertTrue($fresh->isPublished(), 'The repo must stay live in the catalog while its app is under review.');
    $this->assertTrue(
      $this->container->get('content_moderation.moderation_information')->hasPendingRevision($fresh),
      'The submission waits as a pending ready_for_review revision.'
    );
    $latest = $storage->loadRevision($storage->getLatestRevisionId($repo->id()));
    $this->assertSame('ready_for_review', $latest->get('moderation_state')->value);
  }

  public function testNonAdminGetsNoAdminActions(): void {
    // An authenticated non-admin (no 'administer appverse content') must NOT
    // get the admin lifecycle actions on a ready_for_review repo. This proves
    // the gate isn't too broad (e.g. granted to any authenticated user).
    $user = $this->createUser([], 'plain_user');
    \Drupal::currentUser()->setAccount($user);

    $repo = $this->makeRepo(['moderation_state' => 'ready_for_review']);
    $hub = _ood_software_build_hub_row($repo);

    $this->assertFalse($hub['is_admin']);
    $this->assertNull($hub['actions']['publish']);
    $this->assertNull($hub['actions']['request_changes']);
    $this->assertNull($hub['actions']['delete']);
  }

  public function testAdminActionSetReadyForReview(): void {
    $admin = $this->createUser(['administer appverse content', 'bypass node access']);
    \Drupal::currentUser()->setAccount($admin);

    $repo = $this->makeRepo(['moderation_state' => 'ready_for_review']);
    $hub = _ood_software_build_hub_row($repo);

    $this->assertNotNull($hub['actions']['publish']);
    $this->assertNotNull($hub['actions']['request_changes']);
    $this->assertNotNull($hub['actions']['delete']);
    $this->assertNull($hub['actions']['send_for_review']);
  }

  public function testPublishedRepoOffersUnpublish(): void {
    $admin = $this->createUser(['administer appverse content', 'bypass node access']);
    \Drupal::currentUser()->setAccount($admin);
    $repo = $this->makeRepo(['moderation_state' => 'published']);
    $hub = _ood_software_build_hub_row($repo);
    $this->assertNotNull($hub['actions']['unpublish']);
    $this->assertNull($hub['actions']['publish']);
  }

  public function testCacheMetadata(): void {
    $owner = $this->createUser([], 'repo_owner');
    $repo = $this->makeRepo(['shape' => 'declared']);
    $repo->setOwnerId($owner->id())->save();
    $app = $this->makeApp($repo, ['title' => 'a']);
    $this->makeApp($repo, ['title' => 'b']);

    $meta = _ood_software_hub_cache_meta($repo);
    $this->assertContains('node:' . $repo->id(), $meta['tags']);
    $this->assertContains('node:' . $app->id(), $meta['tags']);
    // The admin owner block renders the owner USER entity, so its tag must be
    // a dependency or a renamed/re-emailed owner won't invalidate the card.
    $this->assertContains('user:' . $owner->id(), $meta['tags']);
    $this->assertContains('user.permissions', $meta['contexts']);
    $this->assertContains('user', $meta['contexts']);
  }

  // -------------------------------------------------------------------------
  // Tag-rendering tests (A2/A2b)
  // -------------------------------------------------------------------------

  /**
   * App row exposes resolved + unresolved implementation tags.
   */
  public function testAppRowExposesResolvedAndUnresolvedTags(): void {
    // The create link is admin-gated, so view as an admin to get a create_url.
    $admin = $this->createUser(['administer appverse content', 'bypass node access']);
    \Drupal::currentUser()->setAccount($admin);

    // Create a resolved term.
    $term = Term::create(['vid' => 'appverse_implementation_tags', 'name' => 'gpu-enabled']);
    $term->save();

    $repo = $this->makeRepo(['shape' => 'declared']);
    // Need two apps to get a monorepo so the apps array is populated.
    $app1 = Node::create([
      'type' => 'appverse_app',
      'title' => 'App Alpha',
      'field_appverse_repo' => $repo->id(),
      'field_appverse_app_subpath' => 'alpha',
      'field_add_implementation_tags' => [['target_id' => $term->id()]],
      'field_appverse_unresolved_tags' => [['value' => 'bogus']],
      'moderation_state' => 'published',
    ]);
    $app1->save();
    $this->makeApp($repo, ['title' => 'App Beta', 'subpath' => 'beta']);

    $hub = _ood_software_build_hub_row($repo);
    // App Alpha sorts first (alpha < beta).
    $appRow = $hub['apps'][0];
    $this->assertArrayHasKey('tags', $appRow, 'App row must have a tags key');

    // Resolved tags.
    $this->assertSame(['gpu-enabled'], $appRow['tags']['resolved']);
    $this->assertSame(['gpu-enabled'], $appRow['tags']['resolved_shown']);
    $this->assertFalse($appRow['tags']['truncated']);
    $this->assertSame(0, $appRow['tags']['remaining']);

    // Unresolved tags.
    $this->assertCount(1, $appRow['tags']['unresolved']);
    $this->assertSame('bogus', $appRow['tags']['unresolved'][0]['declared']);

    // create_url: admin + the A3 route exists, so it must not be NULL.
    $createUrl = $appRow['tags']['unresolved'][0]['create_url'];
    $this->assertNotNull($createUrl, 'create_url must not be NULL for an admin when the A3 route exists');
    $this->assertStringContainsString('/create-implementation-tag', $createUrl);

    // Non-admin contributor: same unresolved tag, but NO create link (the
    // create action is admin-gated; a non-admin fix is editing appverse.yml).
    $contributor = $this->createUser([]);
    \Drupal::currentUser()->setAccount($contributor);
    $hubAsContributor = _ood_software_build_hub_row($repo);
    $this->assertNull(
      $hubAsContributor['apps'][0]['tags']['unresolved'][0]['create_url'],
      'create_url must be NULL for a non-admin viewer.',
    );
  }

  /**
   * Resolved tags beyond the limit are truncated; unresolved tags never are.
   */
  public function testResolvedTagsTruncateAndUnresolvedNever(): void {
    // Create 10 resolved implementation-tag terms.
    $termIds = [];
    for ($i = 1; $i <= 10; $i++) {
      $term = Term::create(['vid' => 'appverse_implementation_tags', 'name' => "tag-$i"]);
      $term->save();
      $termIds[] = ['target_id' => $term->id()];
    }

    $repo = $this->makeRepo(['shape' => 'declared']);
    $app1 = Node::create([
      'type' => 'appverse_app',
      'title' => 'Heavy App',
      'field_appverse_repo' => $repo->id(),
      'field_appverse_app_subpath' => 'heavy',
      'field_add_implementation_tags' => $termIds,
      'field_appverse_unresolved_tags' => [['value' => 'flag-a'], ['value' => 'flag-b']],
      'moderation_state' => 'published',
    ]);
    $app1->save();
    $this->makeApp($repo, ['title' => 'Filler App', 'subpath' => 'filler']);

    // Heavy App sorts first (h < f? No — 'Filler' < 'Heavy' alphabetically).
    // makeApp creates 'Filler App' which sorts before 'Heavy App'.
    $hub = _ood_software_build_hub_row($repo);
    // Find the heavy app row by subpath.
    $heavyRow = NULL;
    foreach ($hub['apps'] as $row) {
      if ($row['subpath'] === 'heavy') {
        $heavyRow = $row;
        break;
      }
    }
    $this->assertNotNull($heavyRow, 'Could not find Heavy App row');

    $this->assertCount(10, $heavyRow['tags']['resolved']);
    $this->assertTrue($heavyRow['tags']['truncated']);
    $this->assertCount(5, $heavyRow['tags']['resolved_shown']);
    $this->assertSame(5, $heavyRow['tags']['remaining']);

    // All unresolved are shown (never truncated).
    $this->assertCount(2, $heavyRow['tags']['unresolved']);
  }

  /**
   * Repo row exposes discovery_tags (resolved from field_repo_tags).
   */
  public function testRepoRowExposesDiscoveryTags(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'hpc']);
    $term->save();

    $repo = $this->makeRepo(['shape' => 'inferred']);
    $repo->set('field_repo_tags', [['target_id' => $term->id()]]);
    $repo->save();

    $hub = _ood_software_build_hub_row($repo);

    $this->assertArrayHasKey('discovery_tags', $hub, 'Repo row must have a discovery_tags key');
    $this->assertSame(['hpc'], $hub['discovery_tags']['resolved']);
    // field_repo_unresolved_tags doesn't exist yet (B2 adds it); guard returns [].
    $this->assertSame([], $hub['discovery_tags']['unresolved']);
  }

  /**
   * App row with no tags at all has a safe empty tags structure.
   */
  public function testAppRowEmptyTagsStructure(): void {
    $repo = $this->makeRepo(['shape' => 'declared']);
    $this->makeApp($repo, ['title' => 'App A', 'subpath' => 'a']);
    $this->makeApp($repo, ['title' => 'App B', 'subpath' => 'b']);

    $hub = _ood_software_build_hub_row($repo);
    $appRow = $hub['apps'][0];

    $this->assertSame([], $appRow['tags']['resolved']);
    $this->assertSame([], $appRow['tags']['resolved_shown']);
    $this->assertFalse($appRow['tags']['truncated']);
    $this->assertSame(0, $appRow['tags']['remaining']);
    $this->assertSame([], $appRow['tags']['unresolved']);
  }

  /**
   * Builds a repo in the given state with one review, as the contributor.
   */
  private function cardSentence(string $repoState, ?int $sentAt): string {
    $owner = $this->createUser(['access content'], 'contributor');
    \Drupal::currentUser()->setAccount($owner);
    $repo = $this->makeRepo(['moderation_state' => $repoState]);
    $repo->setOwnerId($owner->id());
    if ($sentAt !== NULL) {
      // The contributor re-submitted: a run was dispatched after the decision.
      $repo->set('field_review_dispatched_at', $sentAt + 3600);
    }
    $repo->save();
    $values = [
      'type' => 'appverse_review',
      'title' => 'Review of Example repo',
      'moderation_state' => 'published',
      'field_arv_repo' => $repo->id(),
      'field_arv_sha' => 'abc1234',
      'field_arv_reviewed_at' => self::SENT_AT - 3600,
    ];
    if ($sentAt !== NULL) {
      $verdict = \Drupal::entityTypeManager()->getStorage('paragraph')->create([
        'type' => 'review_verdict',
        'field_rvv_conclusion' => 'request_changes',
      ]);
      $verdict->save();
      $values['field_arv_decision_sent_at'] = $sentAt;
      $values['field_arv_verdicts'] = [$verdict];
    }
    Node::create($values)->save();
    return (string) _ood_software_build_hub_row($repo)['progress_sentence'];
  }

  /**
   * A landed report with no decision sent yet is ready to read.
   */
  public function testLandedReportWithoutSentDecisionIsReady(): void {
    $this->assertSame(
      'In review. The automated check is ready to read, and a reviewer will respond by email.',
      $this->cardSentence('ready_for_review', NULL)
    );
  }

  /**
   * Back in review after a sent request_changes: the new check is not here.
   */
  public function testResubmittedRoundDoesNotAnnounceTheOldCheck(): void {
    $this->assertSame(
      'In review. A reviewer will respond by email.',
      $this->cardSentence('ready_for_review', self::SENT_AT)
    );
  }

}
