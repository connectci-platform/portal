<?php

declare(strict_types=1);

namespace Drupal\ood_software\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\ood_software\Service\ReviewAssignment;
use Drupal\ood_software\Service\ReviewClaim;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The review page's pings that keep, or give up, its editing claim (D8-3094).
 *
 * The page posts a heartbeat every minute while it is open and visible, so a
 * claim lapses only when the holder has really gone, and posts a release when
 * it is closed. Both routes are POST only and need a CSRF token (the page's
 * script gets URLs that carry one), and both are open to exactly the users who
 * may work the review.
 */
final class ReviewClaimController extends ControllerBase {

  public function __construct(
    protected ReviewClaim $claim,
    protected ReviewAssignment $reviewAssignment,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('ood_software.review_claim'),
      $container->get('ood_software.review_assignment'),
    );
  }

  /**
   * Access: a review, and a user who may work it.
   *
   * The node is checked here, not only the user: without it the endpoints
   * would take any node id and write claim rows for nodes that are not
   * reviews.
   */
  public function access(AccountInterface $account, NodeInterface $node): AccessResultInterface {
    if ($node->bundle() !== 'appverse_review') {
      return AccessResult::forbidden('Not a review.')->addCacheableDependency($node);
    }
    return $this->reviewAssignment->canReview($account, $node);
  }

  /**
   * Keeps the claim alive, or says who has it now.
   *
   * Asking claim() rather than only looking at the holder also takes a review
   * back that lapsed while the tab was in the background, when nobody else
   * has taken it since.
   */
  public function heartbeat(NodeInterface $node): JsonResponse {
    $held = $this->claim->claim((int) $node->id(), $this->currentUser());
    $holder = $held ? NULL : $this->claim->holder((int) $node->id());
    $response = new JsonResponse([
      'held' => $held,
      'name' => $holder['name'] ?? NULL,
    ]);
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

  /**
   * Gives the claim up, if this user holds it. Nothing is said back.
   */
  public function release(NodeInterface $node): Response {
    $this->claim->release((int) $node->id(), $this->currentUser());
    return new Response('', Response::HTTP_NO_CONTENT);
  }

}
