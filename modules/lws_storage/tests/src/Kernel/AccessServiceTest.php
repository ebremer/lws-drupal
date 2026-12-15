<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\lws_authz\AccessService\AccessRecordEvent;
use Drupal\lws_authz\Entity\LwsAccessRecordInterface;
use Drupal\lws_authz\Entity\LwsPolicyInterface;
use Drupal\lws_storage\Form\AccessRequestForm;
use Drupal\lws_storage\Form\PolicyDeleteForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the access request and access grant services (lws10-access).
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class AccessServiceTest extends LwsStorageKernelTestBase {

  private const ALICE = 'https://id.example/alice';

  private const BOB = 'https://id.example/bob';

  private const CAROL = 'https://id.example/carol';

  private const STORAGE = self::BASE . '/lws/alice/';

  private const SHARED = self::STORAGE . 'root/shared/';

  private const GRANTS = self::STORAGE . 'access/grants/';

  private const REQUESTS = self::STORAGE . 'access/requests/';

  private const PROFILE = 'https://www.w3.org/TR/lws10-odrl-profile/';

  private const ODRL_CONTEXT = 'https://www.w3.org/ns/lws/odrl/v1';

  /**
   * The events dispatched about requests and grants.
   *
   * @var list<array{string, string, string}>
   */
  private array $events = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->storages->createStorage('alice', 'Alice', [self::ALICE]);
    $this->agent = self::ALICE;
    $container = ['Link' => '<https://www.w3.org/ns/lws#Container>; rel="type"', 'Slug' => 'shared'];
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/', $container)->getStatusCode());
    $text = ['Content-Type' => 'text/plain', 'Slug' => 'a.txt'];
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/shared/', $text, 'a')->getStatusCode());
    $this->agent = NULL;
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([AccessRecordEvent::CREATED, AccessRecordEvent::DELETED] as $name) {
      $dispatcher->addListener($name, function (AccessRecordEvent $event) use ($name): void {
        $this->events[] = [$name, $event->record->getKind(), $event->uri];
      });
    }
  }

  /**
   * Sends a request as an agent, or anonymously.
   *
   * @param string|null $agent
   *   The agent; NULL for none.
   * @param string $method
   *   The method.
   * @param string $uri
   *   The URI.
   * @param array<string, mixed>|string|null $body
   *   A JSON document, or a raw body.
   * @param array<string, string> $headers
   *   Headers.
   * @param array<string, mixed> $claims
   *   Claims to add to or replace in the token.
   */
  private function as(?string $agent, string $method, string $uri, array|string|null $body = NULL, array $headers = [], array $claims = []): Response {
    if ($agent !== NULL) {
      $headers['Authorization'] = 'Bearer ' . $this->token($agent, $claims);
    }
    if (is_array($body)) {
      $headers += ['Content-Type' => 'application/ld+json; profile="https://www.w3.org/ns/lws/v1"'];
      $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    return $this->send($method, substr($uri, strlen(self::BASE)), $headers, $body);
  }

  /**
   * An access grant or request document (lws10-odrl-profile §1, §4).
   *
   * @param string $type
   *   AccessGrant or AccessRequest.
   * @param string $assignee
   *   The assignee of its one permission.
   * @param list<array<string, mixed>> $constraints
   *   The permission's constraints.
   *
   * @return array<string, mixed>
   *   The document: an Agreement, whose permission alice grants, or a Request.
   */
  private static function document(string $type, string $assignee = self::BOB, array $constraints = []): array {
    $grant = $type === 'AccessGrant';
    $permission = ['action' => ['read']];
    if ($grant) {
      $permission['assigner'] = self::ALICE;
    }
    $permission += [
      'assignee' => $assignee,
      'target' => ['type' => 'AssetCollection', 'source' => self::SHARED],
    ];
    if ($constraints !== []) {
      $permission['constraint'] = $constraints;
    }
    return [
      '@context' => ['https://www.w3.org/ns/lws/v1', self::ODRL_CONTEXT],
      'type' => [$type],
      'storage' => self::STORAGE,
      'access' => [
        [
          'type' => [$grant ? 'Agreement' : 'Request'],
          'profile' => self::PROFILE,
          'permission' => [$permission],
        ],
      ],
    ];
  }

  /**
   * A document as the server serves it: with its id, and a uid per policy.
   *
   * @param array<string, mixed> $document
   *   The document as submitted.
   * @param string $id
   *   Its URI.
   *
   * @return array<string, mixed>
   *   The document.
   */
  private static function served(array $document, string $id): array {
    $document = ['id' => $id] + $document;
    foreach ($document['access'] as $i => $policy) {
      $uid = $id . (count($document['access']) === 1 ? '#policy' : '#policy-' . ($i + 1));
      $document['access'][$i] = ['type' => $policy['type'], 'uid' => $uid] + $policy;
    }
    return $document;
  }

  /**
   * The IDs in an agent's listing of a service.
   *
   * @return list<string>
   *   The IDs.
   */
  private function listed(string $agent, string $uri): array {
    $response = $this->as($agent, 'GET', $uri);
    $this->assertSame(200, $response->getStatusCode());
    return array_column($this->json($response)['items'], 'id');
  }

  /**
   * Tests that the storage description advertises both services.
   */
  public function testDiscovery(): void {
    $services = $this->json($this->send('GET', '/lws/alice/'))['service'];
    $byType = array_column($services, NULL, 'type');
    $this->assertSame(self::REQUESTS, $byType['AccessRequestService']['serviceEndpoint']);
    $this->assertSame(self::GRANTS, $byType['AccessGrantService']['serviceEndpoint']);
    // Both conform to the ODRL access profile, by its URI (§4.3).
    $this->assertSame([self::PROFILE], $byType['AccessGrantService']['conformsTo']);
    $this->assertSame([self::PROFILE], $byType['AccessRequestService']['conformsTo']);

    // Each service is a container.
    $response = $this->as(self::ALICE, 'GET', self::GRANTS);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/ld+json; profile="https://www.w3.org/ns/lws/v1"', $response->headers->get('Content-Type'));
    $this->assertContains('<https://www.w3.org/ns/lws#Container>; rel="type"', $response->headers->all('link'));
    $this->assertSame('GET, HEAD, POST, OPTIONS', $response->headers->get('Allow'));
    $this->assertSame([
      '@context' => 'https://www.w3.org/ns/lws/v1',
      'id' => self::GRANTS,
      'type' => 'Container',
      'totalItems' => 0,
      'items' => [],
    ], $this->json($response));
    // Without a token, the storage's challenge.
    $response = $this->as(NULL, 'GET', self::GRANTS);
    $this->assertSame(401, $response->getStatusCode());
    $this->assertStringStartsWith('Bearer realm="' . self::STORAGE . '", resource_metadata="' . self::BASE . '/.well-known/oauth-protected-resource/lws/alice/access/grants/"', (string) $response->headers->get('WWW-Authenticate'));
    $this->assertContains('<' . self::STORAGE . '>; rel="https://www.w3.org/ns/lws#storage"', $response->headers->all('link'));
    $this->assertSame(405, $this->as(self::ALICE, 'PUT', self::GRANTS, '{}')->getStatusCode());
    $this->assertSame(404, $this->as(self::ALICE, 'GET', self::STORAGE . 'access/other/')->getStatusCode());
    $this->assertSame(404, $this->as(self::ALICE, 'GET', self::GRANTS . '00000000-0000-4000-8000-000000000000')->getStatusCode());
  }

  /**
   * Tests granting, reading the grant, and revoking it.
   */
  public function testGrant(): void {
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    $response = $this->as(self::ALICE, 'POST', self::GRANTS, self::document('AccessGrant') + ['urn:example:note' => 'kept']);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $grant = (string) $response->headers->get('Location');
    $this->assertMatchesRegularExpression('#^' . preg_quote(self::GRANTS, '#') . '[0-9a-f-]{36}$#', $grant);

    // It takes effect at once.
    $this->assertSame(200, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    $this->assertSame(403, $this->as(self::CAROL, 'GET', self::SHARED . 'a.txt')->getStatusCode());

    // It reads back as submitted, with its id, and a uid for its policy.
    $response = $this->as(self::ALICE, 'GET', $grant);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/ld+json; profile="https://www.w3.org/ns/lws/v1"', $response->headers->get('Content-Type'));
    $this->assertSame(self::served(self::document('AccessGrant') + ['urn:example:note' => 'kept'], $grant), $this->json($response));
    $this->assertSame('GET, HEAD, DELETE, OPTIONS', $response->headers->get('Allow'));
    $this->assertNotNull($response->getEtag());

    // Bob, whom it names, sees it; carol does not.
    $this->assertSame(200, $this->as(self::BOB, 'GET', $grant)->getStatusCode());
    $this->assertSame(403, $this->as(self::CAROL, 'GET', $grant)->getStatusCode());
    $this->assertSame([$grant], $this->listed(self::ALICE, self::GRANTS));
    $this->assertSame([$grant], $this->listed(self::BOB, self::GRANTS));
    $this->assertSame([], $this->listed(self::CAROL, self::GRANTS));

    // Only a controller revokes it, and then the access is gone.
    $this->assertSame(403, $this->as(self::BOB, 'DELETE', $grant)->getStatusCode());
    $this->assertSame(204, $this->as(self::ALICE, 'DELETE', $grant)->getStatusCode());
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    $this->assertSame(404, $this->as(self::ALICE, 'GET', $grant)->getStatusCode());
    $storage = $this->container->get('lws_storage.storage_registry')->get('alice');
    $this->assertNotNull($storage);
    $this->assertSame([], $this->container->get('lws_authz.policy_store')->forStorage($storage->id));
    $this->assertSame([
      [AccessRecordEvent::CREATED, 'grant', $grant],
      [AccessRecordEvent::DELETED, 'grant', $grant],
    ], $this->events);
  }

  /**
   * Tests a grant that ends after 2038, beyond a 32-bit integer.
   *
   * MySQL and MariaDB refused its policy for a not_after out of range.
   */
  public function testGrantEndingAfter2038(): void {
    $until = [
      'leftOperand' => 'dateTime',
      'operator' => 'lteq',
      'rightOperand' => ['@value' => '2999-12-31T23:59:59Z', 'type' => 'xsd:dateTime'],
    ];
    $response = $this->as(self::ALICE, 'POST', self::GRANTS, self::document('AccessGrant', self::BOB, [$until]));
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(200, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    $policies = $this->container->get('entity_type.manager')->getStorage('lws_policy')->loadMultiple();
    $this->assertCount(1, $policies);
    $policy = reset($policies);
    $this->assertInstanceOf(LwsPolicyInterface::class, $policy);
    // 2999-12-31T23:59:59Z.
    $this->assertSame(32503679999, $policy->getNotAfter());
  }

  /**
   * Tests who may grant, and what is refused.
   */
  public function testGrantRefused(): void {
    $this->assertSame(401, $this->as(NULL, 'POST', self::GRANTS, self::document('AccessGrant'))->getStatusCode());
    $this->assertSame(403, $this->as(self::BOB, 'POST', self::GRANTS, self::document('AccessGrant'))->getStatusCode());

    $document = self::document('AccessGrant');
    $policy = $document['access'][0];
    $permission = $policy['permission'][0];
    $with = static fn (array $permission): array => ['access' => [['permission' => [$permission]] + $policy]] + $document;
    $constraint = static fn (string $left, string $operator, string $right): array => [
      'leftOperand' => $left,
      'operator' => $operator,
      'rightOperand' => $right,
    ];
    $invalid = [
      'no type' => array_diff_key($document, ['type' => 1]),
      'a request\'s type' => ['type' => ['AccessRequest']] + $document,
      'no storage' => array_diff_key($document, ['storage' => 1]),
      'another storage' => ['storage' => self::BASE . '/lws/bob/'] + $document,
      'no access' => array_diff_key($document, ['access' => 1]),
      'empty access' => ['access' => []] + $document,
      'a policy without its type' => ['access' => [array_diff_key($policy, ['type' => 1])]] + $document,
      'a Request' => ['access' => [['type' => ['Request']] + $policy]] + $document,
      'a policy of no profile' => ['access' => [array_diff_key($policy, ['profile' => 1])]] + $document,
      'a policy without permission' => ['access' => [array_diff_key($policy, ['permission' => 1])]] + $document,
      'a prohibition' => ['access' => [['prohibition' => [$permission]] + $policy]] + $document,
      'an AccessPolicy of the earlier drafts' => [
        'access' => [
          [
            'type' => ['AccessPolicy'],
            'action' => ['read'],
            'assignee' => self::BOB,
            'target' => ['type' => 'StorageResource', 'value' => [self::SHARED]],
          ],
        ],
      ] + $document,
      'a permission without action' => $with(array_diff_key($permission, ['action' => 1])),
      'a permission without assignee' => $with(array_diff_key($permission, ['assignee' => 1])),
      'a permission without assigner' => $with(array_diff_key($permission, ['assigner' => 1])),
      'an earlier target object' => $with(['target' => ['type' => 'StorageResource', 'value' => [self::SHARED]]] + $permission),
      'a target outside the storage' => $with(['target' => 'https://elsewhere.example/'] + $permission),
      'a format constraint' => $with(['constraint' => [$constraint('format', 'eq', 'text/plain')]] + $permission),
      'a dateTime as a string' => $with(['constraint' => [$constraint('dateTime', 'lt', '2999-01-01T00:00:00Z')]] + $permission),
      'an inbox that is not a URL' => ['inbox' => 'not a uri'] + $document,
      'a context without LWS' => ['@context' => ['https://www.w3.org/ns/activitystreams', self::ODRL_CONTEXT]] + $document,
      'a context without the profile\'s' => ['@context' => ['https://www.w3.org/ns/lws/v1']] + $document,
    ];
    foreach ($invalid as $name => $body) {
      $response = $this->as(self::ALICE, 'POST', self::GRANTS, $body);
      $this->assertSame(422, $response->getStatusCode(), $name);
      $this->assertSame('application/problem+json', $response->headers->get('Content-Type'), $name);
    }
    // A client of the earlier drafts learns what changed, whatever its
    // context.
    $earlier = ['@context' => ['https://www.w3.org/ns/lws/v1']] + $invalid['an AccessPolicy of the earlier drafts'];
    $detail = $this->json($this->as(self::ALICE, 'POST', self::GRANTS, $earlier))['detail'] ?? '';
    $this->assertStringContainsString('AccessPolicy object of the drafts before 15 December 2026', $detail);
    $this->assertSame(400, $this->as(self::ALICE, 'POST', self::GRANTS, '{', ['Content-Type' => 'application/lws+json'])->getStatusCode());
    $this->assertSame(415, $this->as(self::ALICE, 'POST', self::GRANTS, '{}', ['Content-Type' => 'text/plain'])->getStatusCode());
    $this->assertSame(413, $this->as(self::ALICE, 'POST', self::GRANTS, str_repeat(' ', 70000) . '{}', ['Content-Type' => 'application/lws+json'])->getStatusCode());
    // None of them granted anything.
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    $this->assertSame([], $this->listed(self::ALICE, self::GRANTS));

    // Without an @context, it is given one: the LWS context and the
    // profile's (lws10-odrl-profile §11).
    $response = $this->as(self::ALICE, 'POST', self::GRANTS, array_diff_key($document, ['@context' => 1]));
    $this->assertSame(201, $response->getStatusCode());
    $read = $this->json($this->as(self::ALICE, 'GET', (string) $response->headers->get('Location')));
    $this->assertSame(['https://www.w3.org/ns/lws/v1', self::ODRL_CONTEXT], $read['@context']);
  }

  /**
   * Tests that a grant limited to another client is withheld from the agent.
   */
  public function testClientConstrainedGrant(): void {
    $other = [['leftOperand' => 'client', 'operator' => 'eq', 'rightOperand' => 'https://other.example/app']];
    $grant = (string) $this->as(self::ALICE, 'POST', self::GRANTS, self::document('AccessGrant', self::BOB, $other))->headers->get('Location');
    $this->assertSame(403, $this->as(self::BOB, 'GET', $grant)->getStatusCode());
    $this->assertSame([], $this->listed(self::BOB, self::GRANTS));
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    // Through that client, bob sees it, and may read.
    $claims = ['client_id' => 'https://other.example/app'];
    $this->assertSame(200, $this->as(self::BOB, 'GET', $grant, NULL, [], $claims)->getStatusCode());
    $this->assertSame(200, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt', NULL, [], $claims)->getStatusCode());
  }

  /**
   * Tests requests: submitting, seeing, cancelling.
   */
  public function testRequest(): void {
    $this->assertSame(401, $this->as(NULL, 'POST', self::REQUESTS, self::document('AccessRequest'))->getStatusCode());
    // Only for oneself.
    $response = $this->as(self::BOB, 'POST', self::REQUESTS, self::document('AccessRequest', self::CAROL));
    $this->assertSame(403, $response->getStatusCode());
    $response = $this->as(self::BOB, 'POST', self::REQUESTS, ['inbox' => 'https://id.example/bob/inbox/'] + self::document('AccessRequest'));
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $request = (string) $response->headers->get('Location');
    $this->assertStringStartsWith(self::REQUESTS, $request);
    // A request changes no access.
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());

    // As submitted, its @context first, with its id and a uid for its policy.
    $read = $this->json($this->as(self::ALICE, 'GET', $request));
    $submitted = self::document('AccessRequest');
    $submitted = ['@context' => $submitted['@context'], 'inbox' => 'https://id.example/bob/inbox/'] + $submitted;
    $this->assertSame(self::served($submitted, $request), $read);
    $this->assertSame(200, $this->as(self::BOB, 'GET', $request)->getStatusCode());
    $this->assertSame(403, $this->as(self::CAROL, 'GET', $request)->getStatusCode());
    $this->assertSame([$request], $this->listed(self::ALICE, self::REQUESTS));
    $this->assertSame([$request], $this->listed(self::BOB, self::REQUESTS));
    $this->assertSame([], $this->listed(self::CAROL, self::REQUESTS));
    // Carol cannot cancel it; bob can.
    $this->assertSame(403, $this->as(self::CAROL, 'DELETE', $request)->getStatusCode());
    $this->assertSame(204, $this->as(self::BOB, 'DELETE', $request)->getStatusCode());
    $this->assertSame([], $this->listed(self::ALICE, self::REQUESTS));
    $this->assertSame([
      [AccessRecordEvent::CREATED, 'request', $request],
      [AccessRecordEvent::DELETED, 'request', $request],
    ], $this->events);

    // Requests are rate-limited per agent.
    $this->config('lws_authz.settings')->set('rate_limits.access_requests', 1)->save();
    $this->assertSame(429, $this->as(self::BOB, 'POST', self::REQUESTS, self::document('AccessRequest'))->getStatusCode());
  }

  /**
   * Tests approving and denying requests, and revoking grants, in the UI.
   */
  public function testApproval(): void {
    $inbox = ['inbox' => 'https://id.example/bob/inbox/'];
    $response = $this->as(self::BOB, 'POST', self::REQUESTS, $inbox + self::document('AccessRequest'));
    $this->assertSame(201, $response->getStatusCode());
    $records = $this->container->get('lws_authz.access_records');
    $storage = $this->loadStorage('alice');
    $pending = $records->pending((int) $storage->id());
    $this->assertCount(1, $pending);

    $formState = (new FormState())->setValues(['confirm' => 1, 'op' => 'Approve']);
    $this->container->get('form_builder')->submitForm(AccessRequestForm::class, $formState, $storage, $pending[0], 'approve');
    $this->assertSame([], $formState->getErrors());
    $this->assertSame([], $records->pending((int) $storage->id()));
    $this->assertSame(200, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    // The grant names the request's inbox, so bob hears of it.
    $grants = $this->listed(self::BOB, self::GRANTS);
    $this->assertCount(1, $grants);
    $grant = $this->json($this->as(self::BOB, 'GET', $grants[0]));
    $this->assertSame('https://id.example/bob/inbox/', $grant['inbox']);
    $this->assertSame(['AccessGrant'], $grant['type']);
    // Its Request became an Agreement of the grant, whose permission the
    // storage's controller grants (lws10-odrl-profile §4.1, §7).
    $this->assertSame([
      [
        'type' => ['Agreement'],
        'uid' => $grants[0] . '#policy',
        'profile' => self::PROFILE,
        'permission' => [
          [
            'action' => ['read'],
            'assigner' => self::ALICE,
            'assignee' => self::BOB,
            'target' => ['type' => 'AssetCollection', 'source' => self::SHARED],
          ],
        ],
      ],
    ], $grant['access']);
    $created = array_values(array_filter($this->events, static fn (array $event): bool => $event[0] === AccessRecordEvent::CREATED && $event[1] === 'grant'));
    $this->assertSame($grants[0], $created[0][2]);

    // Removing one of its policies revokes the grant.
    $policies = $this->container->get('lws_authz.policy_store');
    $policy = current($policies->forStorage((int) $storage->id()));
    $this->assertNotFalse($policy);
    $formState = (new FormState())->setValues(['confirm' => 1, 'op' => 'Remove']);
    $this->container->get('form_builder')->submitForm(PolicyDeleteForm::class, $formState, $storage, $policy);
    $this->assertSame([], $this->listed(self::ALICE, self::GRANTS));
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());

    // Denying deletes the request, and grants nothing.
    $this->as(self::BOB, 'POST', self::REQUESTS, self::document('AccessRequest'));
    $pending = $records->pending((int) $storage->id());
    $this->assertSame(LwsAccessRecordInterface::REQUEST, $pending[0]->getKind());
    $formState = (new FormState())->setValues(['confirm' => 1, 'op' => 'Deny']);
    $this->container->get('form_builder')->submitForm(AccessRequestForm::class, $formState, $storage, $pending[0], 'deny');
    $this->assertSame([], $records->pending((int) $storage->id()));
    $this->assertSame([], $this->listed(self::ALICE, self::GRANTS));
    $this->assertSame(403, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());

    // A request's own uids and an assigner who controls nothing are not the
    // grant's: each Agreement gets a uid of the grant, and the controller
    // grants each permission.
    $request = self::document('AccessRequest');
    $request['access'][0]['uid'] = 'https://id.example/bob/requests/1#a';
    $request['access'][0]['permission'][0] = ['assigner' => self::CAROL] + $request['access'][0]['permission'][0];
    $request['access'][1] = $request['access'][0];
    $request['access'][1]['permission'][0]['action'] = ['modify'];
    $request['access'][1]['permission'][0]['assigner'] = self::ALICE;
    unset($request['access'][1]['uid']);
    $response = $this->as(self::BOB, 'POST', self::REQUESTS, $request);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('https://id.example/bob/requests/1#a', $this->json($this->as(self::BOB, 'GET', (string) $response->headers->get('Location')))['access'][0]['uid']);
    $grant = $records->approve($this->container->get('lws_storage.storage_registry')->ref($storage), $records->pending((int) $storage->id())[0], 0);
    $access = $grant->getDocument()['access'];
    $uri = $records->uri($this->container->get('lws_storage.storage_registry')->ref($storage), $grant);
    $this->assertSame([$uri . '#policy-1', $uri . '#policy-2'], array_column($access, 'uid'));
    $this->assertSame(self::ALICE, $access[0]['permission'][0]['assigner']);
    $this->assertSame(self::ALICE, $access[1]['permission'][0]['assigner']);
    $this->assertSame(200, $this->as(self::BOB, 'GET', self::SHARED . 'a.txt')->getStatusCode());
    $records->delete($this->container->get('lws_storage.storage_registry')->ref($storage), $grant);

    // A deleted storage takes its requests and grants with it.
    $this->as(self::ALICE, 'POST', self::GRANTS, self::document('AccessGrant'));
    $this->as(self::BOB, 'POST', self::REQUESTS, self::document('AccessRequest'));
    $storage->delete();
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('lws_access')->loadMultiple());
  }

  /**
   * Tests the LWS profile: a listing and an entry are in it.
   *
   * Both name it in their Content-Type, asked for or not (LWS Core, JSON-LD
   * Serialization, since the draft of 23 November 2026).
   */
  public function testProfile(): void {
    $profile = 'application/ld+json; profile="https://www.w3.org/ns/lws/v1"';
    $response = $this->as(self::ALICE, 'GET', self::GRANTS, NULL, ['Accept' => $profile]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame($profile, $response->headers->get('Content-Type'));
    $this->assertSame('Accept', $response->headers->get('Vary'));
    $this->assertSame(406, $this->as(self::ALICE, 'GET', self::GRANTS, NULL, ['Accept' => 'application/ld+json; profile="https://example.org/other"'])->getStatusCode());

    $grant = (string) $this->as(self::ALICE, 'POST', self::GRANTS, self::document('AccessGrant'))->headers->get('Location');
    foreach ([$profile, 'application/ld+json', '*/*'] as $accept) {
      $response = $this->as(self::ALICE, 'GET', $grant, NULL, ['Accept' => $accept]);
      $this->assertSame(200, $response->getStatusCode(), $accept);
      $this->assertSame($profile, $response->headers->get('Content-Type'), $accept);
    }
    $this->assertSame('application/lws+json', $this->as(self::ALICE, 'GET', $grant, NULL, ['Accept' => 'application/lws+json'])->headers->get('Content-Type'));
    $this->assertSame(406, $this->as(self::ALICE, 'GET', $grant, NULL, ['Accept' => 'application/ld+json; profile="https://example.org/other"'])->getStatusCode());
  }

}
