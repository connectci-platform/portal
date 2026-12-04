<?php

declare(strict_types=1);

namespace Drupal\Tests\ood_software\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\ood_software\Kernel\Traits\ProdConfigTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shareable /appverse/repo/{slug} landing page and its metatags.
 *
 * @group ood_software
 */
class RepoShareControllerTest extends KernelTestBase {

  use ProdConfigTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'options',
    'datetime', 'link', 'taxonomy', 'path', 'path_alias', 'file',
    'content_moderation', 'workflows', 'key', 'flag', 'token', 'metatag',
    'metatag_open_graph', 'ood_software',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('metatag_defaults');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'filter', 'user', 'node', 'content_moderation', 'workflows']);
    $this->importProdConfig([
      'node.type.appverse_repo',
      'node.type.appverse_app',
      'node.type.appverse_software',
      'workflows.workflow.appverse_editorial',
      'field.storage.node.field_repo_url',
      'field.field.node.appverse_repo.field_repo_url',
      'field.storage.node.field_repo_description',
      'field.field.node.appverse_repo.field_repo_description',
    ]);
    $this->config('system.site')->set('name', 'Test Site')->save();
    // The prod global default's domain share image token is not available
    // here; mirror the rest of it so we can prove our values win.
    $this->config('metatag.metatag_defaults.global')->setData([
      'id' => 'global',
      'label' => 'Global',
      'tags' => [
        'canonical_url' => '[current-page:url]',
        'description' => '[site:name]',
        'og_description' => '[site:name]',
        'og_image' => '[site:url]sites/default/files/global.png',
        'og_title' => '[current-page:title] | [site:name]',
        'og_type' => 'website',
        'og_url' => '[current-page:url]',
        'title' => '[current-page:title] | [site:name]',
      ],
    ])->save();
    $this->createUser([], 'admin');
    $this->setCurrentUser(User::getAnonymousUser());
    user_role_grant_permissions('anonymous', ['access content']);
  }

  /**
   * Creates a repo with an alias.
   */
  protected function makeRepo(string $title, string $slug, string $description = '', bool $published = TRUE): NodeInterface {
    $repo = Node::create([
      'type' => 'appverse_repo',
      'title' => $title,
      'field_repo_url' => 'https://github.com/example/app',
      'field_repo_description' => $description,
      'moderation_state' => $published ? 'published' : 'draft',
    ]);
    $repo->save();
    PathAlias::create(['path' => '/node/' . $repo->id(), 'alias' => '/repo/' . $slug])->save();
    return $repo;
  }

  /**
   * Requests a path through the full HTTP kernel.
   */
  protected function get(string $path): Response {
    // Metatag memoizes in a static for the length of one PHP request; real
    // requests get a fresh process, so reset it between simulated requests.
    drupal_static_reset('metatag_attachments');
    return $this->container->get('http_kernel')->handle(Request::create($path));
  }

  /**
   * Extracts content values of a meta tag attribute.
   *
   * @return string[]
   *   The values, one per tag emitted.
   */
  protected function meta(string $html, string $property): array {
    $found = [];
    foreach (['property', 'name'] as $attr) {
      if (preg_match_all('~<meta ' . $attr . '="' . preg_quote($property, '~') . '" content="([^"]*)"~', $html, $m)) {
        $found = array_merge($found, array_map('html_entity_decode', $m[1]));
      }
    }
    return $found;
  }

  /**
   * A published repo renders with its own metatags and a redirect script.
   */
  public function testPublishedRepoMetatagsAndRedirect(): void {
    $this->makeRepo('RStudio Server', 'rstudio-server', '<p>Run <b>RStudio</b>   in the browser.</p>');
    $response = $this->get('/appverse/repo/rstudio-server');
    $this->assertSame(200, $response->getStatusCode());
    $html = (string) $response->getContent();

    $this->assertSame(['RStudio Server | Appverse'], $this->meta($html, 'og:title'));
    $this->assertSame(['Run RStudio in the browser.'], $this->meta($html, 'og:description'));
    $this->assertSame(['Run RStudio in the browser.'], $this->meta($html, 'description'));
    $image = $this->meta($html, 'og:image');
    $this->assertCount(1, $image, 'Exactly one og:image.');
    $this->assertStringEndsWith('/ood_software/images/appverse-share-1200x630.png', $image[0]);
    $this->assertStringStartsWith('http', $image[0]);
    $this->assertSame(['1200'], $this->meta($html, 'og:image:width'));
    $this->assertSame(['630'], $this->meta($html, 'og:image:height'));
    $this->assertSame(['image/png'], $this->meta($html, 'og:image:type'));
    $url = $this->meta($html, 'og:url');
    $this->assertCount(1, $url);
    $this->assertStringEndsWith('/appverse/repo/rstudio-server', $url[0]);
    $this->assertSame(['website'], $this->meta($html, 'og:type'));
    $this->assertMatchesRegularExpression('~<link rel="canonical" href="[^"]*/appverse/repo/rstudio-server"~', $html);
    $this->assertSame(1, substr_count($html, 'rel="canonical"'));

    $this->assertStringContainsString('window.location.replace("\/appverse#\/repo\/rstudio-server");', $html);
    $this->assertStringContainsString('View in the Appverse catalog', $html);
  }

  /**
   * The page varies per slug and per app param.
   */
  public function testVariesBySlug(): void {
    $this->makeRepo('Repo One', 'repo-one', 'First.');
    $this->makeRepo('Repo Two', 'repo-two', 'Second.');
    $one = (string) $this->get('/appverse/repo/repo-one')->getContent();
    $two = (string) $this->get('/appverse/repo/repo-two')->getContent();
    // Warm caches, then request again.
    $oneAgain = (string) $this->get('/appverse/repo/repo-one')->getContent();
    $this->assertSame(['Repo One | Appverse'], $this->meta($one, 'og:title'));
    $this->assertSame(['Repo Two | Appverse'], $this->meta($two, 'og:title'));
    $this->assertSame(['Repo One | Appverse'], $this->meta($oneAgain, 'og:title'));
    $this->assertSame(['Second.'], $this->meta($two, 'og:description'));
  }

  /**
   * An empty description falls back to the generic tagline.
   */
  public function testEmptyDescriptionFallback(): void {
    $this->makeRepo('No Desc', 'no-desc', '   ');
    $html = (string) $this->get('/appverse/repo/no-desc')->getContent();
    $fallback = 'Enhance your Open OnDemand installation with apps from the community';
    $this->assertSame([$fallback], $this->meta($html, 'og:description'));
    $this->assertSame([$fallback], $this->meta($html, 'description'));
  }

  /**
   * Unknown slugs, unpublished repos, and non-repo aliases are 404.
   */
  public function testNotFound(): void {
    $this->assertSame(404, $this->get('/appverse/repo/nope')->getStatusCode());
    $this->makeRepo('Draft Repo', 'draft-repo', 'x', FALSE);
    $this->assertSame(404, $this->get('/appverse/repo/draft-repo')->getStatusCode());
    // An alias under /repo/ that is not a repo node.
    $other = Node::create(['type' => 'appverse_app', 'title' => 'An app']);
    $other->save();
    PathAlias::create(['path' => '/node/' . $other->id(), 'alias' => '/repo/not-a-repo'])->save();
    $this->assertSame(404, $this->get('/appverse/repo/not-a-repo')->getStatusCode());
    // An alias that points at something other than a node.
    PathAlias::create(['path' => '/user/1', 'alias' => '/repo/a-user'])->save();
    $this->assertSame(404, $this->get('/appverse/repo/a-user')->getStatusCode());
  }

  /**
   * The app param is validated and encoded; hostile values are not reflected.
   */
  public function testAppParamIsSafe(): void {
    $this->makeRepo('Safe Repo', 'safe-repo', 'x');
    $html = (string) $this->get('/appverse/repo/safe-repo?app=my-app.1')->getContent();
    $this->assertStringContainsString('window.location.replace("\/appverse#\/repo\/safe-repo?app=my-app.1");', $html);

    $evil = '"</script><script>alert(1)</script>';
    $html = (string) $this->get('/appverse/repo/safe-repo?app=' . rawurlencode($evil))->getContent();
    $this->assertStringNotContainsString('alert(1)', $html);
    $this->assertStringNotContainsString('?app=', $html);
    $this->assertStringContainsString('window.location.replace("\/appverse#\/repo\/safe-repo");', $html);
  }

  /**
   * Software nodes without a logo get the default share image.
   */
  public function testMetatagsAlterFallbackImageForSoftwareWithoutLogo(): void {
    $software = Node::create(['type' => 'appverse_software', 'title' => 'Logoless']);
    $software->save();
    $metatags = ['og_image' => 'hub-logo'];
    $context = ['entity' => $software];
    ood_software_metatags_alter($metatags, $context);
    $this->assertStringEndsWith('/images/appverse-share-1200x630.png', $metatags['og_image']);
    $this->assertSame('1200', $metatags['og_image_width']);
    $this->assertSame('630', $metatags['og_image_height']);
    $this->assertSame('image/png', $metatags['og_image_type']);
  }

}
