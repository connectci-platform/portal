<?php

namespace Drupal\ood_software\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\ReviewClaim;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms taking over the editing of a review from another reviewer.
 *
 * The review page is read-only for everyone but the reviewer who opened it
 * first (D8-3094). When that reviewer has walked away but their claim has not
 * lapsed, a user with the review permission can take it over here. The holder
 * is told on their next heartbeat, and their save is refused, so nothing they
 * type afterwards overwrites the new holder's work.
 */
final class ReviewClaimTakeOverForm extends ConfirmFormBase {

  /**
   * The review being taken over.
   */
  protected NodeInterface $review;

  public function __construct(protected ReviewClaim $claim) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('ood_software.review_claim'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ood_software_review_claim_take_over';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *
   * @return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    // The route is open by permission alone, so the node is checked here: any
    // other node id is not a review.
    if ($node === NULL || $node->bundle() !== 'appverse_review') {
      throw new NotFoundHttpException();
    }
    $this->review = $node;
    return parent::buildForm($form, $form_state);
  }

  /**
   * The current holder, or NULL when nobody holds the review.
   *
   * @return array{uid: int, claimed: int, seen: int, name: string}|null
   *   As ReviewClaim::holder() returns it.
   */
  protected function holder(): ?array {
    return $this->claim->holder((int) $this->review->id());
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    $holder = $this->holder();
    if ($holder === NULL) {
      return $this->t('Start editing this review?');
    }
    return $this->t('Take over editing this review from @name?', ['@name' => $holder['name'] !== '' ? $holder['name'] : $this->t('another reviewer')]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    $holder = $this->holder();
    if ($holder === NULL) {
      return $this->t('Nobody is editing this review now. You will be the one editing it.');
    }
    return $this->t('Anything @name has typed and not saved will be lost: their next save is refused, and their page tells them you took over.', ['@name' => $holder['name'] !== '' ? $holder['name'] : $this->t('they')]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Take over editing');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelText() {
    return $this->t('Back to the review');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('ood_software.review_page', ['node' => $this->review->id()]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl($this->getCancelUrl());
    // Whoever holds it now, which may differ from who held it when the page
    // was shown. With nobody holding it this is a plain claim.
    if (!$this->claim->takeOver((int) $this->review->id(), $this->currentUser())) {
      $this->messenger()->addError($this->t('You cannot take over this review.'));
      return;
    }
    $this->messenger()->addStatus($this->t('You are now editing this review.'));
  }

}
