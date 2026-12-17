<?php

declare(strict_types=1);

namespace Drupal\ood_software\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\RepoNotificationService;
use Drupal\ood_software\Service\ReviewAssignment;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A repo's assigned reviewer turns the review down (D8-3196).
 *
 * The assignment email links here. Any active user can be assigned without
 * having been asked, and only a PM can change the reviewer, so this is the
 * assignee's own way out. The route lets in nobody else.
 */
final class TurnDownReviewForm extends ConfirmFormBase {

  protected NodeInterface $repo;

  public function __construct(
    protected ReviewAssignment $reviewAssignment,
    protected RepoNotificationService $notifier,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('ood_software.review_assignment'),
      $container->get('ood_software.repo_notifier'),
    );
  }

  public function getFormId(): string {
    return 'ood_software_turn_down_review';
  }

  /**
   * @param array<string, mixed> $form
   * @return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    if ($node === NULL) {
      throw new \InvalidArgumentException('Expected a repo.');
    }
    $this->repo = $node;
    return parent::buildForm($form, $form_state);
  }

  public function getQuestion(): TranslatableMarkup {
    return $this->t('Turn down the review of %title?', ['%title' => $this->repo->label()]);
  }

  public function getDescription(): TranslatableMarkup {
    return $this->t('You will no longer be its reviewer. The Appverse project managers are told, so they can assign someone else. Anything already saved on the review stays.');
  }

  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Turn down');
  }

  public function getCancelUrl(): Url {
    // The review, or the queue before there is one.
    return Url::fromUri(_ood_software_review_target($this->repo)['review']
      ? 'internal:/appverse/review/' . $this->repo->id()
      : 'internal:/appverse');
  }

  /**
   * @param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->reviewAssignment->assign($this->repo, NULL)) {
      $this->notifier->notifyTurnedDown($this->repo, $this->currentUser());
    }
    $this->messenger()->addStatus($this->t('You turned down the review of @title. The Appverse project managers have been told.', ['@title' => $this->repo->label()]));
    $form_state->setRedirectUrl(Url::fromUri('internal:/appverse'));
  }

}
