<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\lws_authz\Policy\AccessPolicy;
use Drupal\lws_storage\Description\AuxiliaryDescriptions;
use Ebremer\Lws\Http\LinkHeader;
use Ebremer\Lws\Json\JsonPatch;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the auxiliary description resources of resources (LWS Core §8.2).
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class AuxiliaryDescriptionTest extends LwsStorageKernelTestBase {

  private const STORAGE = self::BASE . '/lws/alice/';

  private const ROOT = self::STORAGE . 'root/';

  private const ALICE = 'https://id.example/alice';

  private const TURTLE = "@prefix dct: <http://purl.org/dc/terms/> .\n<../root/notes/a.txt> dct:title \"Groceries\"@en ;\n  dct:subject <https://topics.example/food> .\n";

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->storages->createStorage('alice', 'Alice', [self::ALICE], quotaBytes: 4096);
    $this->agent = self::ALICE;
  }

  /**
   * Creates a resource and returns its URI.
   */
  private function create(string $container, string $slug, bool $asContainer = FALSE, string $body = 'x'): string {
    $headers = ['Slug' => $slug, 'Content-Type' => 'text/plain'];
    if ($asContainer) {
      $headers['Link'] = '<https://www.w3.org/ns/lws#Container>; rel="type"';
    }
    $response = $this->send('POST', $this->path($container), $headers, $asContainer ? NULL : $body);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    return (string) $response->headers->get('Location');
  }

  /**
   * The path of a URI on the test site.
   */
  private function path(string $uri): string {
    return substr($uri, strlen(self::BASE));
  }

  /**
   * The target of a relation in a response's Link headers.
   */
  private function link(Response $response, string $rel): ?string {
    foreach (LinkHeader::parse(array_filter($response->headers->all('link'), 'is_string')) as $link) {
      if ($link->rel === $rel) {
        return $link->href;
      }
    }
    return NULL;
  }

  /**
   * The URI of a resource's auxiliary description.
   */
  private function descriptionOf(string $uri): string {
    $description = $this->link($this->send('HEAD', $this->path($uri)), 'describedby');
    $this->assertNotNull($description);
    return $description;
  }

  /**
   * Replaces a description.
   *
   * @param string $description
   *   Its URI.
   * @param string $turtle
   *   The body.
   * @param array<string, string> $headers
   *   Further headers.
   */
  private function put(string $description, string $turtle, array $headers = []): Response {
    return $this->send('PUT', $this->path($description), $headers + ['Content-Type' => 'text/turtle'], $turtle);
  }

  /**
   * The bytes a storage uses.
   */
  private function used(): int {
    return $this->loadStorage('alice')->getUsedBytes();
  }

  /**
   * Tests reading and replacing a description.
   */
  public function testReadAndReplace(): void {
    $notes = $this->create(self::ROOT, 'notes', TRUE);
    $uri = $this->create($notes, 'a.txt');
    $description = $this->descriptionOf($uri);
    $this->assertMatchesRegularExpression('#^' . preg_quote(self::STORAGE, '#') . 'description/[0-9a-f-]{36}$#', $description);
    // Containers have one too, and the root, each its own.
    $this->assertNotSame($description, $this->descriptionOf($notes));
    $this->assertNotSame($this->descriptionOf($notes), $this->descriptionOf(self::ROOT));

    // Until a client writes one, it is the empty graph.
    $read = $this->send('GET', $this->path($description));
    $this->assertSame(200, $read->getStatusCode());
    // Turtle is UTF-8, which Symfony says of every text type.
    $this->assertSame('text/turtle; charset=utf-8', $read->headers->get('Content-Type'));
    $this->assertSame('', $read->getContent());
    $this->assertSame('GET, HEAD, PUT, OPTIONS', $read->headers->get('Allow'));
    $this->assertSame($uri, $this->link($read, 'describes'));
    $this->assertSame(self::STORAGE, $this->link($read, 'https://www.w3.org/ns/lws#storage'));
    $this->assertNotNull($read->getEtag());
    $this->assertNotNull($read->headers->get('Last-Modified'));
    $empty = (string) $read->getEtag();

    $response = $this->put($description, self::TURTLE, ['If-Match' => $empty]);
    $this->assertSame(204, $response->getStatusCode(), (string) $response->getContent());
    $etag = (string) $response->getEtag();
    $this->assertNotSame($empty, $etag);
    $read = $this->send('GET', $this->path($description), ['Accept' => 'text/turtle']);
    $this->assertSame(self::TURTLE, $read->getContent());
    $this->assertSame($etag, $read->getEtag());
    $this->assertSame(304, $this->send('GET', $this->path($description), ['If-None-Match' => $etag])->getStatusCode());
    $head = $this->send('HEAD', $this->path($description));
    $this->assertSame(200, $head->getStatusCode());
    $this->assertSame('', $head->getContent());
    $this->assertSame($etag, $head->getEtag());

    // A stale tag, and one that a write of the same Turtle keeps.
    $this->assertProblem($this->put($description, '', ['If-Match' => $empty]), 412, $description);
    $this->assertSame($etag, $this->put($description, self::TURTLE, ['If-Match' => $etag])->getEtag());
    // The description is not the resource: its content is as it was.
    $this->assertSame('x', $this->body($this->send('GET', $this->path($uri))));
    // An empty document is the empty graph again.
    $this->assertSame(204, $this->put($description, '')->getStatusCode());
    $this->assertSame('', $this->send('GET', $this->path($description))->getContent());
    $this->assertSame($empty, $this->send('GET', $this->path($description))->getEtag());
  }

  /**
   * Tests the requests a description refuses.
   */
  public function testRefused(): void {
    $uri = $this->create(self::ROOT, 'r.txt');
    $description = $this->descriptionOf($uri);
    // Turtle only, in and out.
    $this->assertProblem($this->send('GET', $this->path($description), ['Accept' => 'application/ld+json']), 406, $description);
    $this->assertProblem($this->put($description, '{}', ['Content-Type' => 'application/ld+json']), 415, $description);
    $this->assertProblem($this->put($description, '<a> <b> .'), 400, $description);
    $this->assertProblem($this->put($description, "<a> <b> \"\xff\" ."), 400, $description);
    // A graph of its own is TriG, not Turtle.
    $this->assertProblem($this->put($description, '<g> { <a> <b> <c> . }'), 400, $description);
    $this->assertProblem($this->put($description, str_repeat('#', AuxiliaryDescriptions::MAX_BYTES + 1)), 413, $description);
    // It lives as long as its resource: it is neither created, patched nor
    // deleted on its own.
    foreach (['POST', 'PATCH', 'DELETE'] as $method) {
      $response = $this->send($method, $this->path($description), ['Content-Type' => 'application/json-patch+json'], (string) new JsonPatch());
      $this->assertSame(405, $response->getStatusCode(), $method);
      $this->assertSame('GET, HEAD, PUT, OPTIONS', $response->headers->get('Allow'));
    }
    // A description of nothing.
    $missing = self::STORAGE . 'description/00000000-0000-4000-8000-000000000000';
    $this->assertProblem($this->send('GET', $this->path($missing)), 404, $missing);
    $this->assertProblem($this->put($missing, ''), 404, $missing);
    $this->assertSame('', $this->send('GET', $this->path($description))->getContent());
  }

  /**
   * Tests that access to a description is access to its resource.
   */
  public function testAccess(): void {
    $uri = $this->create(self::ROOT, 'shared.txt');
    $description = $this->descriptionOf($uri);
    $this->assertSame(204, $this->put($description, self::TURTLE)->getStatusCode());

    // Nobody else may read it, nor learn whether it exists.
    $this->agent = NULL;
    $this->assertSame(401, $this->send('GET', $this->path($description))->getStatusCode());
    $this->agent = 'https://id.example/bob';
    $this->assertSame(403, $this->send('GET', $this->path($description))->getStatusCode());

    // Bob may read the resource, so its description too, but not write it.
    $storage = $this->container->get('lws_storage.storage_registry')->get('alice');
    $this->assertNotNull($storage);
    $policy = $this->container->get('lws_authz.policy_parser')->parse(AccessPolicy::document('https://id.example/bob', ['read'], 'DataResource', [$uri]), $storage);
    $this->container->get('lws_authz.policy_store')->add($storage, $policy);
    $read = $this->send('GET', $this->path($description));
    $this->assertSame(200, $read->getStatusCode());
    $this->assertSame(self::TURTLE, $read->getContent());
    $this->assertSame(403, $this->put($description, '')->getStatusCode());
    $this->agent = self::ALICE;
    $this->assertSame(self::TURTLE, $this->send('GET', $this->path($description))->getContent());
  }

  /**
   * Tests that descriptions count towards the quota, and go with resources.
   */
  public function testQuotaAndLifetime(): void {
    $folder = $this->create(self::ROOT, 'folder', TRUE);
    $one = $this->create($folder, 'one.txt');
    $two = $this->create($folder, 'two.txt');
    $base = $this->used();
    $this->assertSame(204, $this->put($this->descriptionOf($one), self::TURTLE)->getStatusCode());
    $this->assertSame($base + strlen(self::TURTLE), $this->used());
    $short = "<../root/folder/two.txt> <https://p.example/p> 1 .\n";
    $this->assertSame(204, $this->put($this->descriptionOf($two), $short)->getStatusCode());
    $this->assertSame($base + strlen(self::TURTLE) + strlen($short), $this->used());
    // Replacing one charges the difference.
    $this->assertSame(204, $this->put($this->descriptionOf($two), $short . $short)->getStatusCode());
    $this->assertSame($base + strlen(self::TURTLE) + 2 * strlen($short), $this->used());

    // Beyond the quota, nothing changes.
    $big = '# ' . str_repeat('x', 4096) . "\n";
    $response = $this->put($this->descriptionOf($two), $big);
    $this->assertSame(507, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($short . $short, $this->send('GET', $this->path($this->descriptionOf($two)))->getContent());

    // A move keeps the description where it is, and its URL.
    $description = $this->descriptionOf($one);
    $linkset = $this->link($this->send('HEAD', $this->path($one)), 'linkset');
    $this->assertNotNull($linkset);
    $moved = $this->send('PATCH', $this->path($linkset), ['Content-Type' => 'application/json-patch+json'], (string) (new JsonPatch())->replace('/linkset/0/up/0/href', self::ROOT));
    $this->assertSame(200, $moved->getStatusCode(), (string) $moved->getContent());
    $this->assertSame($description, $this->descriptionOf(self::ROOT . 'one.txt'));
    $this->assertSame(self::TURTLE, $this->send('GET', $this->path($description))->getContent());
    $this->assertSame(self::ROOT . 'one.txt', $this->link($this->send('GET', $this->path($description)), 'describes'));

    // A delete takes the description, and its bytes.
    $twoDescription = $this->descriptionOf($two);
    $this->assertSame(204, $this->send('DELETE', $this->path($folder), ['Depth' => 'infinity'])->getStatusCode());
    $this->assertProblem($this->send('GET', $this->path($twoDescription)), 404, $twoDescription);
    $this->assertSame(204, $this->send('DELETE', $this->path(self::ROOT . 'one.txt'))->getStatusCode());
    $this->assertProblem($this->send('GET', $this->path($description)), 404, $description);
    $this->assertSame(0, (int) $this->container->get('database')->select(AuxiliaryDescriptions::TABLE)->countQuery()->execute()?->fetchField());
    $this->assertSame($base - 2 * strlen('x'), $this->used());
  }

  /**
   * Tests that deleting a storage takes its descriptions.
   */
  public function testDeleteStorage(): void {
    $this->assertSame(204, $this->put($this->descriptionOf(self::ROOT), self::TURTLE)->getStatusCode());
    $this->loadStorage('alice')->delete();
    $this->assertSame(0, (int) $this->container->get('database')->select(AuxiliaryDescriptions::TABLE)->countQuery()->execute()?->fetchField());
  }

  /**
   * Tests the update that moves "describedby" links clients set.
   *
   * Until the drafts of 14 December 2026 clients could set them; now the
   * server manages the relation, and their targets are kept in the
   * description, as wdrs:describedby triples about the resource.
   */
  public function testAdoptDescribedbyLinks(): void {
    // A name that its URI encodes.
    $root = $this->resources->root($this->loadStorage('alice'));
    $this->storages->createContainer($root, 'my folder');
    $folder = self::ROOT . 'my%20folder/';
    $uri = $this->create($folder, 'a.txt');
    $database = $this->container->get('database');
    $links = [
      'describedby' => [['href' => 'https://shapes.example/one'], ['href' => 'https://shapes.example/two']],
      'license' => [['href' => 'https://licenses.example/cc0']],
    ];
    $database->update('lws_resource')->fields(['links' => json_encode($links, JSON_UNESCAPED_SLASHES)])->condition('path', 'root/my folder/a.txt')->execute();
    $database->update('lws_resource')->fields(['links' => json_encode(['DescribedBy' => [['href' => 'https://shapes.example/folder']]], JSON_UNESCAPED_SLASHES)])->condition('path', 'root/my folder/')->execute();
    $base = $this->used();

    $descriptions = $this->container->get('lws_storage.auxiliary_descriptions');
    $this->assertSame(2, $descriptions->adoptDescribedbyLinks(1767225600));
    $this->container->get('entity_type.manager')->getStorage('lws_resource')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('lws_storage')->resetCache();
    $this->assertSame(0, $descriptions->adoptDescribedbyLinks(1767225600));

    $turtle = (string) $this->send('GET', $this->path($this->descriptionOf($uri)))->getContent();
    $this->assertStringContainsString("<../root/my%20folder/a.txt> <http://www.w3.org/2007/05/powder-s#describedby> <https://shapes.example/one> .\n", $turtle);
    $this->assertStringContainsString("<../root/my%20folder/a.txt> <http://www.w3.org/2007/05/powder-s#describedby> <https://shapes.example/two> .\n", $turtle);
    $folderTurtle = (string) $this->send('GET', $this->path($this->descriptionOf($folder)))->getContent();
    $this->assertStringContainsString("<../root/my%20folder/> <http://www.w3.org/2007/05/powder-s#describedby> <https://shapes.example/folder> .\n", $folderTurtle);
    $this->assertSame($base + strlen($turtle) + strlen($folderTurtle), $this->used());
    // It is Turtle, whose relative IRIs name the resource.
    AuxiliaryDescriptions::validate($turtle, $this->descriptionOf($uri));

    // The other links stay; "describedby" is the server's now.
    $linkset = $this->link($this->send('HEAD', $this->path($uri)), 'linkset');
    $this->assertNotNull($linkset);
    $document = $this->json($this->send('GET', $this->path($linkset)));
    $this->assertSame([['href' => 'https://licenses.example/cc0']], $document['linkset'][0]['license']);
    $this->assertSame([['href' => $this->descriptionOf($uri), 'type' => 'text/turtle']], $document['linkset'][0]['describedby']);
  }

}
