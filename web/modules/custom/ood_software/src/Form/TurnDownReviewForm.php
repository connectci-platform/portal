<?php

declare(strict_types=1);

namespace Drupal\ood_software\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\RepoNotificationService;
use Drupal\ood_software\Service\RepoStates;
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
    protected RepoStates $repoStates,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('ood_software.review_assignment'),
      $container->get('ood_software.repo_notifier'),
      $container->get('ood_software.repo_states'),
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
    return _ood_software_review_target($this->repo)['review']
      ? Url::fromUri('internal:/appverse/review/' . $this->repo->id())
      : $this->listUrl();
  }

  /**
   * Manage Repos for a PM; the catalog for anyone who cannot open that.
   */
  protected function listUrl(): Url {
    return Url::fromUri($this->reviewAssignment->canAssign($this->currentUser())
      ? 'internal:/appverse/manage-repos'
      : 'internal:/appverse');
  }

  /**
   * @param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl($this->listUrl());
    if (!$this->reviewAssignment->assign($this->repo, NULL)) {
      $this->messenger()->addWarning($this->t('You are no longer the reviewer of @title.', ['@title' => $this->repo->label()]));
      return;
    }
    $told = $this->notifier->notifyTurnedDown($this->repo, $this->currentUser(), $this->repoStates->isDecided($this->repo));
    $this->messenger()->addStatus($told > 0
      ? $this->t('You turned down the review of @title. The Appverse project managers have been told.', ['@title' => $this->repo->label()])
      : $this->t('You turned down the review of @title. No Appverse project manager could be emailed, so please let one know.', ['@title' => $this->repo->label()]));
  }

}
