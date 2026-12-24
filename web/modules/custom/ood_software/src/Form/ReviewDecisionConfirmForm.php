<?php

namespace Drupal\ood_software\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\GateCheck;
use Drupal\ood_software\Service\ReviewDecision;
use Drupal\ood_software\Service\ReviewDecisionApplier;
use Drupal\ood_software\Service\DuplicateCheck;
use Drupal\ood_software\Service\ReviewClaim;
use Drupal\ood_software\Service\ReviewFloors;
use Drupal\ood_software\Service\ReviewProgress;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms sending a review's decision by previewing the email it sends.
 *
 * Reached from the review page's send button, which names the decision and
 * saves the page first. The heading says the decision whole, a sentence or
 * two say what it causes, and the email follows exactly as the contributor
 * will get it (appverse-planning#52). Confirming records the decision and
 * moves the repo and the review together (#29).
 */
final class ReviewDecisionConfirmForm extends ConfirmFormBase {

  protected NodeInterface $review;

  protected string $decision;

  protected bool $mixed = FALSE;

  /**
   * Whether this confirms an update of a sent decision (?update=1,
   * appverse-planning#56) rather than the first decision.
   */
  protected bool $updating = FALSE;

  /**
   * Whether this only shows the email, because something is still missing
   * (D8-3193, D8-3213): it is listed, and there is nothing to send with.
   */
  protected bool $previewing = FALSE;

  /**
   * Verdict id => its decision.
   *
   * @var array<string, string>
   */
  protected array $appDecisions = [];

  /**
   * The email as it will go out.
   *
   * @var array{to: string, reply_to: string, subject: string, body: array<int, \Drupal\Component\Render\MarkupInterface|string>, contributor: string}|null
   */
  protected ?array $preview = NULL;

  public function __construct(
    protected ReviewDecisionApplier $applier,
    protected ReviewClaim $claim,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('ood_software.review_decision_applier'),
      $container->get('ood_software.review_claim'),
    );
  }

  public function getFormId(): string {
    return 'ood_software_review_decision_confirm';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *
   * @return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    if ($node === NULL || $node->bundle() !== 'appverse_review') {
      throw new NotFoundHttpException();
    }
    $this->review = $node;
    $this->updating = (bool) $this->getRequest()->query->get('update');
    // Already sent, withdrawn, published, superseded by a newer review, or a
    // repo no longer awaiting review: the page hides Send decision for these,
    // and this route can be opened by URL (appverse-planning#50). An update
    // has its own rule: a sent decision, until the contributor re-submits.
    $blocker = $this->updating ? $this->applier->updateBlocker($node) : $this->applier->decisionBlocker($node);
    if ($blocker !== NULL) {
      $this->messenger()->addWarning($blocker);
      throw new EnforcedResponseException(new RedirectResponse($this->getCancelUrl()->toString()));
    }
    // Keyed by verdict, since two apps can share a name (#48).
    $appDecisions = $this->applier->appDecisions($node);
    $names = $this->applier->appNames($node);
    $duplicates = $this->applier->appDuplicateChecks($node);
    $problems = $this->problems($node);
    // An email can be shown once every app has a decision. While anything
    // else is missing this is a preview: the email, what is left, and no way
    // to send (D8-3213). An update is sent or not; it has no preview.
    $undecided = $appDecisions === [] || array_diff($appDecisions, ReviewProgress::DECISIONS) !== [];
    $this->previewing = !$this->updating && $problems !== [] && !$undecided;
    if ($problems !== [] && !$this->previewing) {
      foreach ($problems as $problem) {
        $this->messenger()->addError($problem);
      }
      // Back to the page that can put it right: for an update, the one with
      // the decisions open.
      $back = $this->getCancelUrl();
      if ($this->updating) {
        $back->setOption('query', ['update' => 1]);
      }
      throw new EnforcedResponseException(new RedirectResponse($back->toString()));
    }
    // Accepting an app marked a duplicate is the reviewer's call; say so.
    foreach (DuplicateCheck::warnings($appDecisions, $duplicates, $names) as $warning) {
      $this->messenger()->addWarning($warning);
    }
    $this->decision = (string) ReviewProgress::strictestDecision(array_values($appDecisions));
    // Apps decided differently each go their own way (#30), so the overall
    // (strictest) decision would mislabel the button.
    $this->mixed = count(array_unique(array_values($appDecisions))) > 1;

    $this->appDecisions = $appDecisions;
    $this->preview = $this->applier->previewDecision($node, $this->updating);

    $form['#attributes']['class'][] = 'arv-page';
    $form['#attached']['library'][] = 'ood_software/appverse_review';
    if ($this->preview !== NULL) {
      $headers = '';
      foreach ([
        (string) $this->t('To') => $this->preview['to'] !== '' ? $this->preview['to'] : (string) $this->t('(no address on file)'),
        (string) $this->t('Reply-To') => $this->preview['reply_to'],
        (string) $this->t('Subject') => $this->preview['subject'],
      ] as $label => $value) {
        $headers .= '<dt>' . Html::escape($label) . '</dt><dd>' . Html::escape($value) . '</dd>';
      }
      $form['preview'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['arv-email']],
        'headers' => ['#markup' => Markup::create('<dl class="arv-email__headers">' . $headers . '</dl>')],
        // The body is DecisionEmail::render()'s safe HTML, as mailed.
        'body' => ['#markup' => Markup::create('<div class="arv-email__body">' . implode('', array_map('strval', $this->preview['body'])) . '</div>')],
        '#weight' => -10,
      ];
    }
    // What sending moves, one line per thing that moves. An update says where
    // each ends up from where it is now; a send says what the decision causes.
    // Listed rather than run together (appverse-planning#53).
    $moves = $this->updating ? $this->updateMoves($node) : array_map('strval', $this->consequences($node));
    if ($moves !== []) {
      $form['moves'] = [
        '#theme' => 'item_list',
        '#items' => $moves,
        '#weight' => -15,
      ];
      if (!$this->updating) {
        $form['moves']['#title'] = $this->t('When you send this');
      }
    }
    $form = parent::buildForm($form, $form_state);
    // The review as this page shows it (validateForm()).
    $form['arv_revision'] = [
      '#type' => 'hidden',
      '#default_value' => ReviewPageForm::pageToken($node),
    ];
    if ($this->previewing) {
      unset($form['actions']['submit']);
      // Posted all the same: the page with the button was open when something
      // went missing. With no button no submit handler runs, so it is said
      // here.
      if ($this->getRequest()->isMethod('POST') && $this->getRequest()->request->get('form_id') === $this->getFormId()) {
        $this->messenger()->addWarning($this->t('Nothing was sent: there is still something to do before you can send.'));
      }
      $form['missing'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Before you can send:'),
        '#items' => $problems,
        '#attributes' => ['class' => ['arv-preview-missing']],
        '#weight' => -30,
      ];
    }
    // An update's description introduces the list of moves, so it leads.
    $form['description']['#weight'] = -20;
    if (isset($form['actions']['submit'])) {
      $form['actions']['submit']['#attributes']['class'] = ['btn', 'primary'];
    }
    $form['actions']['cancel']['#attributes']['class'] = ['btn', 'ghost'];
    return $form;
  }

  /**
   * Where an update leaves the repo, each app and the review, from where they
   * are now (appverse-planning#56). The preview below shows the email.
   *
   * @return array<int, string>
   */
  protected function updateMoves(NodeInterface $review): array {
    $state = static fn (NodeInterface $n): string => str_replace('_', ' ', (string) ($n->get('moderation_state')->value ?? ''));
    $sent = ReviewDecisionApplier::sent($review);
    $apps = $this->applier->appNodes($review);
    $repo = $review->get('field_arv_repo')->entity;
    $targets = ReviewDecision::updateTargets(
      $this->applier->appDecisions($review),
      array_map(static fn (NodeInterface $app): bool => $app->isPublished(), $apps),
      $sent['was_live'] ?? ($repo instanceof NodeInterface && $repo->isPublished()),
    );
    $move = static fn (string $from, ?string $to): string => $to === NULL || str_replace('_', ' ', $to) === $from
      ? $from . ' (no change)' : $from . ' → ' . str_replace('_', ' ', $to);
    $rows = [];
    if ($repo instanceof NodeInterface) {
      $rows[] = ['Repo', $move($state($repo), $targets['repo'])];
    }
    $names = $this->applier->appNames($review);
    foreach ($targets['apps'] as $pid => $target) {
      if (isset($apps[$pid])) {
        $rows[] = [$names[$pid] ?? 'App', $move($state($apps[$pid]), $target)];
      }
    }
    $rows[] = ['Review', $targets['review'] === 'published' ? 'Public with its summary.' : 'Not public.'];
    return array_map(static fn (array $row): string => $row[0] . ': ' . $row[1], $rows);
  }

  public function getQuestion() {
    $repo = $this->review->get('field_arv_repo')->entity;
    if ($this->updating) {
      return $this->t('Update the decision on @repo', ['@repo' => $repo instanceof NodeInterface ? $repo->label() : $this->review->label()]);
    }
    if ($this->previewing) {
      return $this->t('Email preview for @repo', ['@repo' => $repo instanceof NodeInterface ? $repo->label() : $this->review->label()]);
    }
    return ReviewDecision::headline($this->appDecisions, (string) ($repo instanceof NodeInterface ? $repo->label() : $this->review->label()));
  }

  /**
   * @return array<int, \Drupal\Core\StringTranslation\TranslatableMarkup>
   */
  protected function consequences(NodeInterface $review): array {
    $repo = $review->get('field_arv_repo')->entity;
    return ReviewDecision::consequences(
      $this->appDecisions,
      $repo instanceof NodeInterface && $repo->isPublished(),
      $this->preview['contributor'] ?? '',
    );
  }

  public function getDescription() {
    if ($this->updating) {
      return $this->t('This replaces the decision sent earlier, which stays on record, and moves the repo and the review to match.');
    }
    // The list of what sending does says it all.
    return new TranslatableMarkup('');
  }

  public function getConfirmText() {
    $name = $this->preview['contributor'] ?? '';
    if ($this->updating) {
      return $name !== '' ? $this->t('Send the update to @name', ['@name' => $name]) : $this->t('Send the update to the contributor');
    }
    return ReviewDecision::confirmLabel($this->appDecisions, $name);
  }

  public function getCancelText() {
    return $this->t('Back to the review');
  }

  public function getCancelUrl() {
    return Url::fromRoute('ood_software.review_page', ['node' => $this->review->id()]);
  }

  /**
   * {@inheritdoc}
   *
   * Sends only what this page showed: if the review was saved since, the page
   * loads again with the new decision and email, and nothing is sent.
   *
   * @param array<string, mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($this->previewing) {
      return;
    }
    // The review as it is now, not as this page has it: Drupal can hand a
    // post the copy of the page it kept from an earlier request.
    $now = Node::load($this->review->id());
    if (!$now instanceof NodeInterface) {
      throw new NotFoundHttpException();
    }
    $changed = $form_state->getValue('arv_revision') !== ReviewPageForm::pageToken($now);
    // A decision or a check is kept beside the review, so it can go missing
    // without the review itself changing.
    if (!$changed && $this->problems($now) === []) {
      return;
    }
    $this->messenger()->addWarning($changed
      ? $this->t('Nothing was sent: the review changed after you opened this page. Check the email below, then send it.')
      : $this->t('Nothing was sent: there is still something to do before you can send.'));
    $url = Url::fromRoute('ood_software.review_decision', ['node' => $this->review->id()], $this->updating ? ['query' => ['update' => 1]] : []);
    throw new EnforcedResponseException(new RedirectResponse($url->toString()));
  }

  /**
   * What stops the decisions on a review being sent, as the reviewer reads it.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup|string>
   */
  private function problems(NodeInterface $node): array {
    $appDecisions = $this->applier->appDecisions($node);
    $names = $this->applier->appNames($node);
    $response = (string) ($node->get('field_arv_contributor_response')->value ?? '');
    return array_merge(
      ReviewDecision::problems($appDecisions, $response, $names),
      // The page offers no choice below an app's floor; this catches one
      // saved before the floor existed or before a finding changed (#30).
      ReviewFloors::problems($appDecisions, ReviewFloors::forReview($node), $names),
      // A required check the tool could not run is the reviewer's to make
      // before accepting (D8-2998).
      array_map(static fn (array $gate): TranslatableMarkup => GateCheck::text($gate['name']),
        GateCheck::blocking($appDecisions, ReviewFloors::pendingGates(ReviewFloors::gates($node)))),
      // Any Accept is conditional on the duplicate check (A4).
      DuplicateCheck::problems($appDecisions, $this->applier->appDuplicateChecks($node), $names),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $response = (string) ($this->review->get('field_arv_contributor_response')->value ?? '');
    $form_state->setRedirectUrl($this->getCancelUrl());
    // A preview has no button, so this is not reached from a browser; it
    // sends nothing if it is reached another way.
    if ($this->previewing) {
      return;
    }
    // This page is reachable by URL, so it does not rely on the review page's
    // claim check: a reviewer whose review was taken over, or who never held
    // it, must not send over the holder's work (D8-3094). claim() also keeps
    // the holder's claim, which may have lapsed while they read this page.
    if (!$this->claim->claim((int) $this->review->id(), $this->currentUser())) {
      $holder = $this->claim->holder((int) $this->review->id());
      $this->messenger()->addError($this->t('@name is editing this review, so the decision was not sent.', [
        '@name' => $holder !== NULL && $holder['name'] !== '' ? $holder['name'] : $this->t('Another reviewer'),
      ]));
      return;
    }
    // send() and update() check again under a lock: the repo can move, or a
    // second submit arrive, between building the form and submitting it.
    $error = $this->updating ? $this->applier->update($this->review, $response) : $this->applier->send($this->review, $response);
    if ($error !== NULL) {
      $this->messenger()->addError($error);
      return;
    }
    // The decision is out, so this reviewer is done with the review: the next
    // one to open it does not have to wait for the claim to lapse (D8-3094).
    // Release only gives up a claim this user holds. An ordinary Save draft
    // does not come through here, because the reviewer is still on the page.
    $this->claim->release((int) $this->review->id(), $this->currentUser());
    if ($this->updating) {
      $this->messenger()->addStatus($this->t('Decision updated: @d.', ['@d' => ReviewProgress::DECISION_LABELS[$this->decision]]));
      return;
    }
    $this->messenger()->addStatus($this->mixed
      ? $this->t('Decisions sent. Overall: @d.', ['@d' => ReviewProgress::decisionLabel($this->decision)])
      : $this->t('Decision sent: @d.', ['@d' => ReviewProgress::decisionLabel($this->decision)]));
  }

}
