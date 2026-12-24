<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\ood_software\Form\ReviewDecisionConfirmForm;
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
 * A repo, its apps and reviews of them, and the review page as a user sees it.
 *
 * For the tests of the states the review page shows (D8-3195).
 */
abstract class ReviewStatesTestBase extends KernelTestBase {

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
   * Builds and renders the page that shows, and can send, the decision email.
   *
   * @return array{0: array<string, mixed>, 1: string}|null
   *   The form, and the page's text with the markup taken out, each cell and
   *   line apart. NULL when the page turns the reviewer away.
   */
  protected function confirm(NodeInterface $review, string $query = ''): ?array {
    $this->setCurrentUser($this->reviewer);
    $request = Request::create('/appverse/review/' . $review->id() . '/decision' . $query);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $renderer = $this->container->get('renderer');
    try {
      $context = new RenderContext();
      $form = $renderer->executeInRenderContext($context, fn () => $this->container->get('form_builder')->getForm(ReviewDecisionConfirmForm::class, Node::load($review->id())));
      $html = (string) $renderer->renderRoot($form);
    }
    catch (EnforcedResponseException) {
      return NULL;
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
    $html = (string) preg_replace('/<(script|style)\b.*?<\/\1>/s', '', $html);
    return [$form, trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('/</', ' <', $html)))))];
  }

}
