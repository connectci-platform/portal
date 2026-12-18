<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Form\FormAjaxException;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Controller\ReviewClaimController;
use Drupal\ood_software\Form\ReviewClaimTakeOverForm;
use Drupal\ood_software\Form\ReviewDecisionConfirmForm;
use Drupal\ood_software\Form\ReviewPageForm;
use Drupal\ood_software\Service\ReviewClaim;
use Drupal\Tests\ood_software\Kernel\Traits\AppverseModerationTestTrait;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Two reviewers on one review page: the first to open it holds the claim.
 *
 * D8-3094: one reviewer's save silently replaced the other's contributor
 * text, because both pages were editable. The page claims the review for
 * whoever opens it to edit, shows everyone else a read-only page, refuses a
 * save from a reviewer who does not hold the claim, and lets a user with the
 * permission take a claim over.
 *
 * @group ood_software
 */
class ReviewClaimPageTest extends KernelTestBase {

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
   * The repo's owner.
   */
  protected UserInterface $owner;

  /**
   * The first reviewer.
   */
  protected UserInterface $alice;

  /**
   * The second reviewer.
   */
  protected UserInterface $bob;

  /**
   * The claim service.
   */
  protected ReviewClaim $claims;

  /**
   * The test's browser session.
   */
  protected ?Session $session = NULL;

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
      'node.type.appverse_software',
      'field.storage.node.field_appverse_software_implemen',
      'field.field.node.appverse_app.field_appverse_software_implemen',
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
    $this->alice = $this->createUser(['access content', 'administer appverse content'], 'alice');
    $this->bob = $this->createUser(['access content', 'administer appverse content'], 'bob');
    $this->claims = $this->container->get('ood_software.review_claim');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * An undecided review of one app, with a contributor response saved.
   */
  protected function makeReview(bool $sent = FALSE): NodeInterface {
    $repo = $this->makeRepo($sent ? 'needs_adjustment' : 'ready_for_review');
    $review = Node::create([
      'type' => 'appverse_review',
      'title' => 'Review: example/app',
      'uid' => $this->alice->id(),
      'status' => 0,
      'field_arv_repo' => $repo->id(),
      'field_arv_reviewed_at' => 1700000000,
      'field_arv_contributor_response' => ['value' => 'Original response.', 'format' => 'plain_text'],
    ]);
    if ($sent) {
      $review->set('field_arv_decision_sent_at', 1700000100);
      $review->set('field_arv_decision_sent_by', $this->alice->id());
      $review->set('field_arv_sent_decisions', json_encode(['apps' => [], 'response' => 'Sent.']));
    }
    $review->save();
    return $review;
  }

  /**
   * The review's contributor response as stored now.
   */
  protected function response(NodeInterface $review): string {
    $fresh = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($review->id());
    return (string) $fresh->get('field_arv_contributor_response')->value;
  }

  /**
   * One browser session across the test's requests, so a form's token holds.
   */
  protected function session(): Session {
    if ($this->session === NULL) {
      $this->session = new Session(new MockArraySessionStorage('MOCKSESSID', $this->container->get('session_manager.metadata_bag')));
      $this->session->start();
    }
    return $this->session;
  }

  /**
   * Pushes a request for the review page.
   *
   * @param array<string, mixed> $input
   *   What a POST carries.
   */
  protected function pushRequest(NodeInterface $review, string $method = 'GET', array $input = []): void {
    $request = Request::create('/appverse/review/' . $review->id(), $method, $input);
    $request->setSession($this->session());
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Builds the review page as a user, as opening it does.
   *
   * @return array<string, mixed>
   *   The form.
   */
  protected function open(AccountInterface $user, NodeInterface $review): array {
    $this->setCurrentUser($user);
    $this->pushRequest($review);
    $form = $this->container->get('form_builder')->getForm(ReviewPageForm::class, Node::load($review->id()));
    $this->container->get('request_stack')->pop();
    return $form;
  }

  /**
   * What a browser posts back from a page the user opened.
   *
   * @return array<string, string>
   *   The form's id, build id, token and revision.
   */
  protected function keys(UserInterface $user, NodeInterface $review): array {
    $form = $this->open($user, $review);
    return [
      'form_id' => 'appverse_review_page_form',
      'form_build_id' => (string) $form['#build_id'],
      'form_token' => $this->container->get('csrf_token')->get((string) $form['#token']),
      'arv_revision' => (string) $form['arv_revision']['#value'],
    ];
  }

  /**
   * Posts the review page as a user, pressing a button.
   *
   * @param array<string, mixed> $input
   *   The posted values.
   *
   * @return \Drupal\Core\Form\FormState
   *   The form state.
   */
  protected function post(UserInterface $user, NodeInterface $review, array $input, string $label): FormState {
    $this->setCurrentUser($user);
    $input['op'] = $label;
    $this->pushRequest($review, 'POST', $input);
    $form_state = new FormState();
    $form_state->clearErrors();
    $form_state->addBuildInfo('args', [Node::load($review->id())]);
    try {
      $this->container->get('form_builder')->buildForm(ReviewPageForm::class, $form_state);
    }
    catch (FormAjaxException $e) {
      $form_state = $e->getFormState();
    }
    catch (EnforcedResponseException) {
      // A redirect: the save went through.
    }
    $this->container->get('request_stack')->pop();
    return $form_state;
  }

  /**
   * The review page's form object and the form it built, for a user.
   *
   * For a handler called on a page that was built earlier, as a cached form
   * is: its buttons are there, though the claim has moved since.
   *
   * @return array{0: \Drupal\ood_software\Form\ReviewPageForm, 1: array<string, mixed>}
   *   The form object and its form.
   */
  protected function builtPage(UserInterface $user, NodeInterface $review): array {
    $this->setCurrentUser($user);
    $this->pushRequest($review);
    $object = ReviewPageForm::create($this->container);
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [Node::load($review->id())]);
    $form = $this->container->get('form_builder')->buildForm($object, $form_state);
    $this->container->get('request_stack')->pop();
    return [$object, $form];
  }

  /**
   * The first reviewer to open the page holds it; the second reads it.
   */
  public function testFirstToOpenClaimsAndTheOtherReadsOnly(): void {
    $review = $this->makeReview();
    $nid = (int) $review->id();

    $first = $this->open($this->alice, $review);
    $this->assertSame((int) $this->alice->id(), $this->claims->holder($nid)['uid']);
    $this->assertNull($first['#claim']);
    $this->assertTrue($first['#can_edit']);
    $this->assertNotFalse($first['actions']['save']['#access'] ?? TRUE);
    $this->assertArrayNotHasKey('#disabled', $first['new_note']);
    // The page pings with URLs that carry a real CSRF token, not a placeholder.
    $settings = $first['#attached']['drupalSettings']['oodReviewClaim'];
    $this->assertSame(60, $settings['interval']);
    $this->assertMatchesRegularExpression('#^/appverse/review/' . $nid . '/claim/heartbeat\?token=[A-Za-z0-9_-]{20,}$#', $settings['heartbeatUrl']);
    $this->assertMatchesRegularExpression('#^/appverse/review/' . $nid . '/claim/release\?token=[A-Za-z0-9_-]{20,}$#', $settings['releaseUrl']);
    $this->assertSame(0, $first['#cache']['max-age']);
    // And each token is the one the route's access check validates.
    foreach (['heartbeat' => $settings['heartbeatUrl'], 'release' => $settings['releaseUrl']] as $name => $url) {
      parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
      $this->assertTrue($this->container->get('csrf_token')->validate($query['token'], 'appverse/review/' . $nid . '/claim/' . $name), $name);
    }

    $second = $this->open($this->bob, $review);
    $this->assertSame('alice', $second['#claim']['name']);
    $this->assertNotSame('', $second['#claim']['since']);
    $this->assertSame(30, $second['#claim']['minutes']);
    $this->assertSame('/appverse/review/' . $nid . '/take-over', $second['#claim']['take_over_url']);
    $this->assertFalse($second['#can_edit']);
    $this->assertFalse($second['#can_decide']);
    // The buttons stay in the built form, so a post from a page opened
    // before the take-over is still recognized and refused with a message;
    // they are removed when the page is rendered (asserted below).
    $this->assertContains([ReviewPageForm::class, 'hideButtons'], $second['#pre_render']);
    $this->assertTrue($second['new_note']['#disabled']);
    $this->assertArrayNotHasKey('oodReviewClaim', $second['#attached']['drupalSettings'] ?? []);
    // Reading does not take it over.
    $this->assertSame((int) $this->alice->id(), $this->claims->holder($nid)['uid']);

    // The banner names the holder, with the way to take over.
    $this->pushRequest($review);
    $renderer = $this->container->get('renderer');
    $html = (string) $renderer->renderRoot($second);
    $this->container->get('request_stack')->pop();
    $this->assertStringContainsString('alice is editing this review (since', $html);
    $this->assertStringContainsString('role="status"', $html);
    $this->assertStringContainsString('step away for 30 minutes', $html);
    $this->assertStringContainsString('href="/appverse/review/' . $nid . '/take-over"', $html);
    $this->assertStringNotContainsString('value="Save draft"', $html);
    $this->assertDoesNotMatchRegularExpression('/<input[^>]+type="submit"/', $html);
  }

  /**
   * Contributors and visitors never claim, and a reviewer's preview does not.
   */
  public function testOnlyTheReviewerEditViewClaims(): void {
    $review = $this->makeReview();
    $nid = (int) $review->id();
    $this->open($this->owner, $review);
    $this->assertNull($this->claims->holder($nid), 'The repo owner');
    $this->open(new AnonymousUserSession(), $review);
    $this->assertNull($this->claims->holder($nid), 'A visitor');

    $this->setCurrentUser($this->alice);
    $request = Request::create('/appverse/review/' . $nid, 'GET', ['view' => 'public']);
    $request->setSession($this->session());
    $this->container->get('request_stack')->push($request);
    $this->container->get('form_builder')->getForm(ReviewPageForm::class, Node::load($nid));
    $this->container->get('request_stack')->pop();
    $this->assertNull($this->claims->holder($nid), 'The public view');
  }

  /**
   * A save from someone who does not hold the claim changes nothing.
   */
  public function testSaveByNonHolderIsRefused(): void {
    $review = $this->makeReview();
    // Bob opens the review and holds it; Alice takes it over; Bob, on the
    // page already open, saves. The Save is still recognized (the buttons
    // are only hidden at render time), so it is refused with a message that
    // says who took over, not dropped without a word.
    $keys = $this->keys($this->bob, $review);
    $this->assertTrue($this->claims->takeOver((int) $review->id(), $this->alice));
    $state = $this->post($this->bob, $review, $keys + ['response' => 'Bob overwrote it.', 'new_note' => ''], 'Save draft');
    $this->assertSame('Original response.', $this->response($review));
    $this->assertStringContainsString('alice took over editing this review at', (string) $state->get('arv_refusal'));

    // A page of Bob's that was built before Alice took over still has the
    // button: the save is refused by the claim check, naming who has it.
    $review = $this->makeReview();
    [$object, $form] = $this->builtPage($this->bob, $review);
    $this->assertSame((int) $this->bob->id(), $this->claims->holder((int) $review->id())['uid']);
    $this->assertTrue($this->claims->takeOver((int) $review->id(), $this->alice));
    $state = new FormState();
    $state->setUserInput(['arv_revision' => (string) $form['arv_revision']['#value'], 'response' => 'Late.']);
    $state->setValues(['response' => 'Late.']);
    $this->setCurrentUser($this->bob);
    $this->pushRequest($review);
    $object->validateForm($form, $state);
    $this->container->get('request_stack')->pop();
    $this->assertNotSame([], $state->getErrors());
    $this->assertTrue($state->get('arv_stale'));
    $message = (string) reset($state->getErrors());
    $this->assertStringContainsString('alice took over editing this review at', $message);
    $this->assertStringContainsString('Your changes were not saved.', $message);
    $this->assertSame('Original response.', $this->response($review));
    // The claim check did not hand Bob the review.
    $this->assertSame((int) $this->alice->id(), $this->claims->holder((int) $review->id())['uid']);
  }

  /**
   * The bug: both reviewers loaded the page, one saved, the other's save is
   * refused as stale and the first one's text stays.
   */
  public function testSecondSaveFromOldPageIsRefusedAsStale(): void {
    $review = $this->makeReview();
    $keys = $this->keys($this->alice, $review);

    $state = $this->post($this->alice, $review, $keys + ['response' => 'Alice wrote this.', 'new_note' => ''], 'Save draft');
    $this->assertSame([], $state->getErrors());
    $this->assertSame('Alice wrote this.', $this->response($review));

    // Alice leaves (or the claim lapses), and Bob, whose page is the same
    // one Alice opened, saves.
    $this->claims->release((int) $review->id(), $this->alice);
    \Drupal::messenger()->deleteAll();
    $state = $this->post($this->bob, $review, $keys + ['response' => 'Bob wrote this.', 'new_note' => ''], 'Save draft');
    $this->assertContains('This review changed in another window. Reload the page to see the latest version.', array_map('strval', \Drupal::messenger()->messagesByType('error')) + array_map('strval', array_values($state->getErrors())));
    $this->assertSame('Alice wrote this.', $this->response($review));
  }

  /**
   * Start the next round checks the page is current, and the claim.
   */
  public function testStartNextRoundRefusesStalePageAndNonHolder(): void {
    $review = $this->makeReview(TRUE);
    $repo = Node::load($review->get('field_arv_repo')->target_id);
    $keys = $this->keys($this->alice, $review);

    // The review moves on in another window.
    $node = Node::load($review->id());
    $node->set('field_arv_assessment', ['value' => 'Changed elsewhere.', 'format' => 'plain_text']);
    $this->container->get('ood_software.review_saver')->save($node, 'Changed elsewhere');
    \Drupal::messenger()->deleteAll();
    $this->post($this->alice, $review, $keys + ['assessment' => 'Typed.', 'new_note' => ''], 'Start the next round');
    $this->assertContains('This review changed in another window. Reload the page to see the latest version.', array_map('strval', \Drupal::messenger()->messagesByType('error')));
    $this->assertSame('needs_adjustment', Node::load($repo->id())->get('moderation_state')->value, 'No round was started.');
    $this->assertSame('Changed elsewhere.', Node::load($review->id())->get('field_arv_assessment')->value);

    // The handler on its own, as a page built earlier reaches it, by a
    // reviewer who lost the claim.
    $this->claims->release((int) $review->id(), $this->alice);
    [$object, $form] = $this->builtPage($this->bob, $review);
    $this->assertTrue($this->claims->takeOver((int) $review->id(), $this->alice));
    $state = new FormState();
    $state->setUserInput(['arv_revision' => (string) $form['arv_revision']['#value']]);
    $state->setValues(['assessment' => 'Typed.', 'new_note' => 'A note.']);
    \Drupal::messenger()->deleteAll();
    $this->setCurrentUser($this->bob);
    $this->pushRequest($review);
    $object->startNextRound($form, $state);
    $this->container->get('request_stack')->pop();
    $errors = array_map('strval', \Drupal::messenger()->messagesByType('error'));
    $this->assertNotEmpty($errors);
    $this->assertStringContainsString('alice took over editing this review', $errors[0]);
    $this->assertSame('needs_adjustment', Node::load($repo->id())->get('moderation_state')->value);
    $this->assertSame('Changed elsewhere.', Node::load($review->id())->get('field_arv_assessment')->value);
  }

  /**
   * The take-over page is for users with the permission, on reviews only.
   */
  public function testTakeOverForm(): void {
    $review = $this->makeReview();
    $nid = (int) $review->id();
    $this->assertTrue($this->claims->claim($nid, $this->alice));
    $access = $this->container->get('access_manager');

    $this->assertFalse($access->checkNamedRoute('ood_software.review_claim_take_over', ['node' => $nid], $this->owner));
    $this->assertTrue($access->checkNamedRoute('ood_software.review_claim_take_over', ['node' => $nid], $this->bob));

    // Not a review: the form is a 404.
    $repo = Node::load($review->get('field_arv_repo')->target_id);
    $this->setCurrentUser($this->bob);
    $this->pushRequest($review);
    try {
      $this->container->get('form_builder')->getForm(ReviewClaimTakeOverForm::class, $repo);
      $this->fail('A repo is not a review.');
    }
    catch (NotFoundHttpException) {
      // Expected.
    }
    $form = $this->container->get('form_builder')->getForm(ReviewClaimTakeOverForm::class, Node::load($nid));
    $this->assertStringContainsString('alice', (string) $form['#title'] . (string) $form['description']['#markup']);

    $form_state = new FormState();
    $this->container->get('form_builder')->submitForm(ReviewClaimTakeOverForm::class, $form_state, Node::load($nid));
    $this->container->get('request_stack')->pop();
    $this->assertSame((int) $this->bob->id(), $this->claims->holder($nid)['uid']);
    $this->assertSame(['You are now editing this review.'], array_map('strval', \Drupal::messenger()->messagesByType('status')));
    // The first reviewer's page is read-only now; a save would be refused.
    $this->assertSame('bob', $this->open($this->alice, $review)['#claim']['name']);
  }

  /**
   * The decision's confirm page, opened by URL, does not send for a non-holder.
   */
  public function testDecisionConfirmRefusesNonHolder(): void {
    $review = $this->makeReview();
    $nid = (int) $review->id();
    $this->assertTrue($this->claims->claim($nid, $this->alice));

    $this->setCurrentUser($this->bob);
    $this->pushRequest($review, 'POST');
    $form = ReviewDecisionConfirmForm::create($this->container);
    // What buildForm() sets; building needs a complete decision, which the
    // refusal comes before.
    $property = new \ReflectionProperty($form, 'review');
    $property->setValue($form, Node::load($nid));
    $build = [];
    $form->submitForm($build, new FormState());
    $this->container->get('request_stack')->pop();

    $errors = array_map('strval', \Drupal::messenger()->messagesByType('error'));
    $this->assertSame(['alice is editing this review, so the decision was not sent.'], $errors);
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($nid);
    $this->assertTrue($stored->get('field_arv_decision_sent_at')->isEmpty(), 'Nothing was sent.');
    $this->assertSame((int) $this->alice->id(), $this->claims->holder($nid)['uid']);
  }

  /**
   * The ping routes: POST with a token, for those who may work a review.
   */
  public function testHeartbeatAndRelease(): void {
    $review = $this->makeReview();
    $nid = (int) $review->id();
    $repo = Node::load($review->get('field_arv_repo')->target_id);
    $controller = ReviewClaimController::create($this->container);

    $this->assertTrue($controller->access($this->alice, $review)->isAllowed());
    $this->assertFalse($controller->access($this->owner, $review)->isAllowed(), 'Not a reviewer.');
    $this->assertFalse($controller->access($this->alice, $repo)->isAllowed(), 'Not a review.');

    $this->setCurrentUser($this->alice);
    $data = json_decode((string) $controller->heartbeat($review)->getContent(), TRUE);
    $this->assertSame(['held' => TRUE, 'name' => NULL], $data);
    $this->assertSame((int) $this->alice->id(), $this->claims->holder($nid)['uid']);

    $this->setCurrentUser($this->bob);
    $data = json_decode((string) $controller->heartbeat($review)->getContent(), TRUE);
    $this->assertSame(['held' => FALSE, 'name' => 'alice'], $data);
    // The second reviewer's release gives up nothing of the first reviewer's.
    $this->assertSame(204, $controller->release($review)->getStatusCode());
    $this->assertSame((int) $this->alice->id(), $this->claims->holder($nid)['uid']);

    $this->setCurrentUser($this->alice);
    $this->assertSame(204, $controller->release($review)->getStatusCode());
    $this->assertNull($this->claims->holder($nid));

    // The routes are POST only and need a token.
    $router = $this->container->get('router.route_provider');
    foreach (['heartbeat', 'release'] as $name) {
      $route = $router->getRouteByName('ood_software.review_claim_' . $name);
      $this->assertSame(['POST'], $route->getMethods());
      $this->assertSame('TRUE', $route->getRequirement('_csrf_token'));
    }
  }

}
