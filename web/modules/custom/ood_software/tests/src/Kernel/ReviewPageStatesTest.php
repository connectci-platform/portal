<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Form\ReviewPageForm;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\ood_software\Kernel\Traits\AppverseModerationTestTrait;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The review page shows the repo's two states and what a button changes.
 *
 * D8-3195: a reviewer could not tell from the review page whether the repo
 * was live or where its review stood, nor what sending a decision would move.
 *
 * @group ood_software
 */
class ReviewPageStatesTest extends KernelTestBase {

  use AppverseModerationTestTrait;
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
   * The repo's owner, the contributor.
   */
  protected UserInterface $owner;

  /**
   * A reviewer.
   */
  protected UserInterface $reviewer;

  /**
   * How many reviews have been made, for their created times.
   */
  protected int $reviewCount = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('ood_software', ['ood_software_review_claim', 'ood_software_review_save_log']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'content_moderation', 'workflows']);
    $names = [
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_review',
      'workflows.workflow.appverse_editorial',
      'workflows.workflow.appverse_review_workflow',
      'paragraphs.paragraphs_type.review_verdict',
      'paragraphs.paragraphs_type.review_finding',
      'paragraphs.paragraphs_type.review_note',
      'field.storage.node.field_appverse_repo',
      'field.field.node.appverse_app.field_appverse_repo',
      'field.storage.node.field_appverse_app_subpath',
      'field.field.node.appverse_app.field_appverse_app_subpath',
    ];
    $dir = DRUPAL_ROOT . '/sites/default/config/default';
    $patterns = [
      'storage.node.field_arv_',
      'field.node.appverse_review.',
      'storage.node.field_review_',
      'field.node.appverse_repo.field_review_',
      'storage.node.field_repo_url',
      'field.node.appverse_repo.field_repo_url',
      'storage.paragraph.field_rv',
      'field.paragraph.review_',
    ];
    foreach ($patterns as $pattern) {
      foreach (glob($dir . '/field.' . $pattern . '*.yml') as $file) {
        $names[] = basename($file, '.yml');
      }
    }
    $this->importProdConfig(array_values(array_unique($names)));
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('name', 'Appverse')->set('mail', 'site@example.org')->save();
    // User 1 bypasses access checks, so take that id first.
    $this->createUser([], 'admin');
    $this->owner = $this->createUser(['access content'], 'owner');
    $this->reviewer = $this->createUser(['access content', 'administer appverse content'], 'reviewer');
    $this->setCurrentUser($this->reviewer);
  }

  /**
   * A repo of the owner's with one app per given state, titled Alpha, Beta.
   *
   * @param string $state
   *   The repo's moderation state.
   * @param string[] $appStates
   *   The apps' moderation states.
   * @param array<string, mixed> $values
   *   Extra repo values.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: \Drupal\node\NodeInterface[]}
   *   The repo and its apps.
   */
  protected function repo(string $state, array $appStates, array $values = []): array {
    $repo = Node::create($values + [
      'type' => 'appverse_repo',
      'title' => 'example/app',
      'uid' => $this->owner->id(),
      'field_repo_url' => 'https://github.com/example/app',
      'moderation_state' => $state,
    ]);
    $repo->save();
    $apps = [];
    foreach ($appStates as $i => $appState) {
      $app = Node::create([
        'type' => 'appverse_app',
        'title' => ['Alpha', 'Beta', 'Gamma'][$i],
        'uid' => $this->owner->id(),
        'field_appverse_repo' => $repo->id(),
        'field_appverse_app_subpath' => 'apps/' . $i,
        'moderation_state' => $appState,
      ]);
      // Creating a member app must not send its repo for review here.
      $app->setSyncing(TRUE);
      $app->save();
      $apps[] = $app;
    }
    return [$repo, $apps];
  }

  /**
   * A review of the repo, each one a day newer than the last.
   *
   * @param \Drupal\node\NodeInterface|null $repo
   *   The repo, or NULL for a review that has none.
   * @param \Drupal\node\NodeInterface[] $apps
   *   The apps it covers.
   * @param string[]|null $sent
   *   The decision sent for each app, or NULL when none is.
   * @param string[] $saved
   *   The decision saved for each app and not sent.
   * @param string $state
   *   The review's own moderation state.
   */
  protected function review(?NodeInterface $repo, array $apps, ?array $sent = NULL, array $saved = [], string $state = 'draft'): NodeInterface {
    $verdicts = [];
    $stored = [];
    foreach ($apps as $i => $app) {
      $verdict = Paragraph::create([
        'type' => 'review_verdict',
        'field_rvv_app_ref' => $app->id(),
        'field_rvv_app_id' => 'apps/' . $i,
        'field_rvv_conclusion' => $sent[$i] ?? $saved[$i] ?? NULL,
      ]);
      $verdict->save();
      $verdicts[] = $verdict;
      if ($sent !== NULL) {
        $stored[(string) $verdict->id()] = $sent[$i];
      }
    }
    $created = 1760000000 + 86400 * $this->reviewCount++;
    $review = Node::create([
      'type' => 'appverse_review',
      'title' => 'Review: example/app',
      'uid' => $this->reviewer->id(),
      'created' => $created,
      'moderation_state' => $state,
      'field_arv_repo' => $repo?->id(),
      'field_arv_verdicts' => $verdicts,
      'field_arv_reviewed_at' => $created,
      'field_arv_contributor_response' => ['value' => 'A response.', 'format' => 'plain_text'],
    ]);
    if ($sent !== NULL) {
      $review->set('field_arv_decision_sent_at', $created + 3600);
      $review->set('field_arv_decision_sent_by', $this->reviewer->id());
      $review->set('field_arv_sent_decisions', json_encode(['apps' => $stored, 'response' => 'Sent.']));
    }
    $review->save();
    return $review;
  }

  /**
   * Builds and renders the review page as a user.
   *
   * @return array{0: array<string, mixed>, 1: string}
   *   The form, and the page's text with the markup taken out.
   */
  protected function page(AccountInterface $user, NodeInterface $review, string $query = ''): array {
    $this->setCurrentUser($user);
    $request = Request::create('/appverse/review/' . $review->id() . $query);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $renderer = $this->container->get('renderer');
    $context = new RenderContext();
    $form = $renderer->executeInRenderContext($context, fn () => $this->container->get('form_builder')->getForm(ReviewPageForm::class, Node::load($review->id())));
    if (!$context->isEmpty()) {
      $context->pop()->merge(BubbleableMetadata::createFromRenderArray($form))->applyTo($form);
    }
    $html = (string) $renderer->renderRoot($form);
    $this->container->get('request_stack')->pop();
    return [$form, (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('/<(script|style)\b.*?<\/\1>/s', '', $html))))];
  }

  /**
   * The labels of a list of badges.
   *
   * @param array<int, array{label: string}> $badges
   *   The badges.
   *
   * @return string[]
   *   Their labels.
   */
  protected static function labels(array $badges): array {
    return array_column($badges, 'label');
  }

  /**
   * A reviewer sees whether the repo is live and where its review stands.
   */
  public function testReviewerSeesBothStates(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, NULL, [], 'in_review');
    [$form, $text] = $this->page($this->reviewer, $review);
    $states = $form['#page']['states'];
    $this->assertSame(['Not live'], self::labels($states['catalog']));
    $this->assertSame(['In review'], self::labels($states['review']));
    $this->assertSame('reviewer working', $states['detail']);
    $this->assertFalse($states['public']);
    $this->assertMatchesRegularExpression('/In catalog:? Not live/', $text);
    $this->assertMatchesRegularExpression('/Review:? In review,? reviewer working/', $text);
    $this->assertStringContainsString('This review is shown to the public: No', $text);
  }

  /**
   * A repo with several apps lists each app's two values.
   */
  public function testMonorepoListsItsApps(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'ready_for_review']);
    $review = $this->review($repo, $apps);
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertSame([
      ['name' => 'Alpha', 'catalog' => 'Live', 'review' => 'In review'],
      ['name' => 'Beta', 'catalog' => 'Not live', 'review' => 'In review'],
    ], $form['#page']['states']['apps']);
    $this->assertStringContainsString('App In catalog Review Alpha Live In review Beta Not live In review', $text);
  }

  /**
   * One app's values are the repo's, so it gets no table of its own.
   */
  public function testOneAppHasNoTable(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review']);
    [$form, $text] = $this->page($this->reviewer, $this->review($repo, $apps));
    $this->assertSame([], $form['#page']['states']['apps']);
    $this->assertStringNotContainsString('App In catalog Review', $text);
  }

  /**
   * An older review shows the repo as it is now, and no Review value.
   *
   * The Review value belongs to the newer review.
   */
  public function testSupersededReviewHasNoReviewValue(): void {
    [$repo, $apps] = $this->repo('published', ['published', 'published']);
    $old = $this->review($repo, $apps, ['accept', 'accept'], [], 'published');
    $this->review($repo, $apps);
    [$form, $text] = $this->page($this->reviewer, $old);
    $states = $form['#page']['states'];
    $this->assertNull($states['review']);
    $this->assertSame(['All 2 live'], self::labels($states['catalog']));
    $this->assertSame([
      ['name' => 'Alpha', 'catalog' => 'Live', 'review' => NULL],
      ['name' => 'Beta', 'catalog' => 'Live', 'review' => NULL],
    ], $states['apps']);
    $this->assertStringContainsString('App In catalog Alpha Live Beta Live', $text);
    $this->assertStringNotContainsString('In review', $text);
  }

  /**
   * A published review of a live repo is what the public can read.
   */
  public function testPublishedReviewOfALiveRepoIsPublic(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $review = $this->review($repo, $apps, ['accept'], [], 'published');
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertTrue($form['#page']['states']['public']);
    $this->assertStringContainsString('This review is shown to the public: Yes', $text);
    $this->assertSame(['Accepted'], self::labels($form['#page']['states']['review']));
  }

  /**
   * A published review is not public once its repo is out of the catalog.
   */
  public function testPublishedReviewOfARepoTakenDownIsNotPublic(): void {
    [$repo, $apps] = $this->repo('published', ['published']);
    $review = $this->review($repo, $apps, ['accept'], [], 'published');
    $repo->set('moderation_state', 'archived')->save();
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertFalse($form['#page']['states']['public']);
    $this->assertStringContainsString('This review is shown to the public: No', $text);
    $this->assertSame(['Archived'], self::labels($form['#page']['states']['catalog']));
  }

  /**
   * The contributor's page carries no states block and no reviewer detail.
   */
  public function testContributorGetsNoStates(): void {
    [$repo, $apps] = $this->repo('ready_for_review', ['ready_for_review'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, NULL, [], 'in_review');
    [$form, $text] = $this->page($this->owner, $review);
    $this->assertArrayNotHasKey('states', $form['#page']);
    $this->assertStringNotContainsString('reviewer working', $text);
    $this->assertStringNotContainsString('shown to the public', $text);
  }

  /**
   * Neither does the public summary, for a reviewer previewing or a visitor.
   */
  public function testPublicViewGetsNoStates(): void {
    [$repo, $apps] = $this->repo('published', ['published'], ['field_review_status' => 'complete']);
    $review = $this->review($repo, $apps, ['accept'], [], 'published');
    foreach ([[$this->reviewer, '?view=public'], [new AnonymousUserSession(), '']] as [$user, $query]) {
      [$form, $text] = $this->page($user, $review, $query);
      $this->assertArrayNotHasKey('states', $form['#page']);
      $this->assertStringNotContainsString('shown to the public', $text);
      $this->assertStringNotContainsString('In catalog', $text);
    }
  }

  /**
   * A review whose repo is gone still opens, with no states.
   */
  public function testReviewWithoutARepo(): void {
    $review = $this->review(NULL, []);
    [$form, $text] = $this->page($this->reviewer, $review);
    $this->assertArrayNotHasKey('states', $form['#page']);
    $this->assertStringNotContainsString('In catalog', $text);
  }

}
