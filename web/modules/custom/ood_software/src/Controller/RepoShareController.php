<?php

declare(strict_types=1);

namespace Drupal\ood_software\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\path_alias\AliasManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shareable landing page for a Repo in the Appverse catalog.
 *
 * The catalog is a hash-routed SPA (/appverse#/repo/<slug>) and link
 * previewers drop the fragment. This route, /appverse/repo/<slug>, renders a
 * real page with Open Graph metadata (see ood_software_metatags_alter()) and
 * sends browsers on to the SPA.
 */
final class RepoShareController extends ControllerBase {

  /**
   * Request attribute holding the resolved repo for metatag generation.
   */
  public const REQUEST_ATTRIBUTE = '_ood_software_share_repo';

  /**
   * Constructs the controller.
   */
  public function __construct(
    protected AliasManagerInterface $aliasManager,
    protected RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('path_alias.manager'),
      $container->get('request_stack'),
    );
  }

  /**
   * Resolves a slug to a published, viewable repo node.
   *
   * @param string $slug
   *   The slug, i.e. the alias /repo/<slug> without its prefix.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Optional; collects the view-access result's cacheability.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The repo, or NULL when none matches or it is not viewable.
   */
  public function resolveRepo(string $slug, ?CacheableMetadata $cacheability = NULL): ?NodeInterface {
    $path = $this->aliasManager->getPathByAlias('/repo/' . $slug);
    if (!preg_match('#^/node/(\d+)$#', $path, $matches)) {
      return NULL;
    }
    $node = $this->entityTypeManager()->getStorage('node')->load($matches[1]);
    if (!$node instanceof NodeInterface
      || $node->bundle() !== 'appverse_repo'
      || !$node->isPublished()) {
      return NULL;
    }
    $access = $node->access('view', NULL, TRUE);
    $cacheability?->addCacheableDependency($access);
    return $access->isAllowed() ? $node : NULL;
  }

  /**
   * Title callback.
   */
  public function title(string $slug): string {
    $repo = $this->resolveRepo($slug);
    return $repo ? (string) $repo->label() : '';
  }

  /**
   * Renders the share page.
   *
   * @param string $slug
   *   The repo slug.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function view(string $slug): array {
    $cacheability = new CacheableMetadata();
    $repo = $this->resolveRepo($slug, $cacheability);
    if (!$repo) {
      throw new NotFoundHttpException();
    }
    $request = $this->requestStack->getCurrentRequest();
    $request?->attributes->set(self::REQUEST_ATTRIBUTE, $repo);

    $target = '/appverse#/repo/' . rawurlencode($slug);
    $app = $request?->query->get('app');
    if (is_string($app) && preg_match('/^[A-Za-z0-9_\-\.]+$/', $app)) {
      $target .= '?app=' . rawurlencode($app);
    }
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    $build = [
      '#type' => 'container',
      'description' => [
        '#markup' => '<p>' . htmlspecialchars(_ood_software_repo_share_description($repo)) . '</p>',
      ],
      'link' => [
        '#type' => 'link',
        '#title' => $this->t('View in the Appverse catalog'),
        '#url' => Url::fromUri('base:appverse', ['fragment' => '/repo/' . rawurlencode($slug)]),
      ],
      '#attached' => [
        'html_head' => [
          [
            [
              '#type' => 'html_tag',
              '#tag' => 'script',
              '#value' => 'window.location.replace(' . json_encode($target, $flags) . ');',
            ],
            'appverse_repo_redirect',
          ],
        ],
      ],
    ];
    CacheableMetadata::createFromRenderArray($build)
      ->merge($cacheability)
      ->addCacheableDependency($repo)
      ->addCacheContexts(['url.query_args:app', 'user.permissions'])
      ->applyTo($build);
    return $build;
  }

}
