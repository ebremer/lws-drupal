<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_authz\Unit\Policy;

use Drupal\lws\Routing\LwsUrlGenerator;
use Drupal\lws\Routing\LwsUrlParser;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws_authz\Policy\Constraint;
use Drupal\lws_authz\Policy\InvalidPolicyException;
use Drupal\lws_authz\Policy\OdrlProfile;
use Drupal\lws_authz\Policy\Permission;
use Drupal\lws_authz\Policy\PolicyParser;
use Drupal\lws_authz\Policy\Target;
use Drupal\Tests\UnitTestCase;
use Ebremer\Lws\Json\Json;
use Ebremer\Lws\ResourceType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests reading ODRL policies and permissions (lws10-odrl-profile).
 */
#[CoversClass(PolicyParser::class)]
#[CoversClass(Permission::class)]
#[CoversClass(Target::class)]
#[CoversClass(Constraint::class)]
#[Group('lws')]
final class PolicyParserTest extends UnitTestCase {

  private const STORAGE = 'https://storage.example/lws/alice/';

  private const ROOT = self::STORAGE . 'root/';

  /**
   * The parser.
   */
  private PolicyParser $parser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $config = $this->getConfigFactoryStub([
      'lws.settings' => ['prefix' => '/lws', 'base_url' => 'https://storage.example'],
    ]);
    $urls = new LwsUrlParser($config);
    $this->parser = new PolicyParser($urls, new LwsUrlGenerator($urls, $config, new RequestStack()));
  }

  /**
   * Alice's storage.
   */
  private static function storage(): StorageRef {
    return new StorageRef(1, 'alice', self::STORAGE, ['https://id.example/alice']);
  }

  /**
   * Reads a permission of alice's storage.
   *
   * @param array<string, mixed> $json
   *   Members to add or replace; NULL removes one.
   */
  private function parse(array $json): Permission {
    $json += [
      'action' => ['read'],
      'assignee' => 'https://id.example/bob',
      'target' => ['type' => 'AssetCollection', 'source' => self::ROOT . 'shared/'],
    ];
    return $this->parser->parse(array_filter($json, static fn ($value) => $value !== NULL), self::storage());
  }

  /**
   * Reads a Request of alice's storage.
   *
   * @param array<string, mixed> $json
   *   Members to add or replace; NULL removes one.
   * @param string $type
   *   The ODRL class it must be.
   *
   * @return list<\Drupal\lws_authz\Policy\Permission>
   *   Its permissions.
   */
  private function parsePolicy(array $json, string $type = OdrlProfile::REQUEST): array {
    $json += [
      'type' => [$type],
      'uid' => 'https://storage.example/lws/alice/access/requests/1#policy',
      'profile' => OdrlProfile::URI,
      'permission' => [[
        'action' => ['read'],
        'assignee' => 'https://id.example/bob',
        'target' => self::ROOT . 'a.txt',
      ],
      ],
    ];
    return $this->parser->parsePolicy(array_filter($json, static fn ($value) => $value !== NULL), self::storage(), $type);
  }

  /**
   * Tests the profile's examples of a Request and an Agreement (§1, §9.4).
   */
  public function testExamples(): void {
    $request = Json::decode(<<<'JSON'
      {
        "type": ["Request"],
        "uid": "https://storage.example/lws/alice/access/requests/1#policy",
        "profile": "https://www.w3.org/TR/lws10-odrl-profile/",
        "permission": [{
          "action": ["read", "create"],
          "assignee": "https://id.example/agent",
          "target": {
            "type": "AssetCollection",
            "source": "https://storage.example/lws/alice/root/projects/"
          },
          "constraint": [{
            "leftOperand": "purpose",
            "operator": "eq",
            "rightOperand": { "id": "https://purpose.example/collaboration" }
          }, {
            "leftOperand": "dateTime",
            "operator": "lteq",
            "rightOperand": {
              "@value": "2027-06-01T00:00:00Z",
              "type": "xsd:dateTime"
            }
          }]
        }]
      }
      JSON);
    [$permission] = $this->parser->parsePolicy($request, self::storage(), OdrlProfile::REQUEST);
    $this->assertSame(['read', 'create'], $permission->actions);
    $this->assertSame('https://id.example/agent', $permission->assignee);
    $this->assertNull($permission->assigner);
    $this->assertEquals([Target::collection(self::ROOT . 'projects/')], $permission->targets);
    $this->assertEquals([
      new Constraint('purpose', 'eq', 'https://purpose.example/collaboration'),
      new Constraint('dateTime', 'lteq', '2027-06-01T00:00:00Z'),
    ], $permission->constraints);
    $this->assertSame(strtotime('2027-06-01T00:00:00Z'), $permission->notAfter());
    // The JSON-LD forms of the right operands survive a round trip.
    $this->assertSame($request['permission'][0], $permission->toJson());

    $grant = Json::decode(<<<'JSON'
      {
        "type": ["Agreement"],
        "uid": "https://storage.example/lws/alice/access/grants/1#policy",
        "profile": "https://www.w3.org/TR/lws10-odrl-profile/",
        "permission": [{
          "action": ["read"],
          "assigner": "https://id.example/owner",
          "assignee": "https://id.example/agent",
          "target": {
            "type": "AssetCollection",
            "source": "https://storage.example/lws/alice/root/projects/"
          },
          "constraint": [{
            "leftOperand": "dateTime",
            "operator": "lteq",
            "rightOperand": {
              "@value": "2027-06-09T10:00:00Z",
              "type": "xsd:dateTime"
            }
          }, {
            "leftOperand": "client",
            "operator": "eq",
            "rightOperand": "https://app.example/client-id"
          }]
        }]
      }
      JSON);
    [$permission] = $this->parser->parsePolicy($grant, self::storage(), OdrlProfile::AGREEMENT);
    $this->assertSame('https://id.example/owner', $permission->assigner);
    $this->assertSame($grant['permission'][0], $permission->toJson());
    // An Agreement is not a Request.
    $this->expectException(InvalidPolicyException::class);
    $this->parser->parsePolicy($grant, self::storage(), OdrlProfile::REQUEST);
  }

  /**
   * Tests targets: several, of both kinds, refined, made canonical (§8, §10).
   */
  public function testTargets(): void {
    $permission = $this->parse([
      'action' => ['delete', 'read', 'read'],
      'target' => [
        self::ROOT . 'notes/note1',
        self::ROOT . 'a%7eb/',
        ['type' => ['AssetCollection'], 'source' => self::ROOT . '2026/'],
        // A container without its slash, as only a collection's source may
        // name one, and the storage, for its root container.
        ['type' => 'http://www.w3.org/ns/odrl/2/AssetCollection', 'source' => self::ROOT . 'shared'],
        ['type' => 'AssetCollection', 'source' => self::STORAGE],
        ['type' => 'AssetCollection', 'source' => rtrim(self::STORAGE, '/')],
        [
          'type' => 'AssetCollection',
          'source' => self::ROOT . 'music/',
          'refinement' => [
            [
              'leftOperand' => 'type',
              'operator' => 'isAnyOf',
              'rightOperand' => [['id' => 'https://type.example/Playlist'], ['@id' => 'https://type.example/Song']],
            ],
            ['leftOperand' => 'format', 'operator' => 'eq', 'rightOperand' => 'Audio/MPEG'],
          ],
        ],
        self::ROOT . 'notes/note1',
      ],
    ]);
    // In the profile's order, once each.
    $this->assertSame(['read', 'delete'], $permission->actions);
    $this->assertEquals([
      Target::asset(self::ROOT . 'notes/note1'),
      Target::asset(self::ROOT . 'a~b/'),
      Target::collection(self::ROOT . '2026/'),
      Target::collection(self::ROOT . 'shared/'),
      Target::collection(self::ROOT),
      Target::collection(self::ROOT . 'music/', [
        new Constraint('type', 'isAnyOf', ['https://type.example/Playlist', 'https://type.example/Song']),
        new Constraint('format', 'eq', 'audio/mpeg'),
      ]),
    ], $permission->targets);
    // A single resource is named exactly: "notes" is not "notes/".
    $this->assertEquals([Target::asset(self::ROOT . 'notes')], $this->parse(['target' => self::ROOT . 'notes'])->targets);
    $this->assertEquals([Target::asset(self::ROOT)], $this->parse(['target' => [self::ROOT]])->targets);

    $again = $this->parser->parse(Json::decode(Json::encode($permission->toJson())), self::storage());
    $this->assertEquals($permission, $again);
  }

  /**
   * Tests the right operands of constraints, in their JSON-LD forms (§9).
   */
  public function testConstraints(): void {
    $constraint = fn (string $left, string $operator, mixed $right): Constraint => $this->parse([
      'constraint' => [['leftOperand' => $left, 'operator' => $operator, 'rightOperand' => $right]],
    ])->constraints[0];
    $app = 'https://app.example/id';
    $this->assertEquals(new Constraint('client', 'eq', $app), $constraint('client', 'eq', $app));
    $this->assertEquals(new Constraint('client', 'eq', $app), $constraint('client', 'eq', ['id' => $app]));
    $this->assertEquals(
      new Constraint('client', 'isNoneOf', ['https://a.example/', 'https://b.example/']),
      $constraint('client', 'isNoneOf', ['https://a.example/', ['id' => 'https://b.example/']]),
    );
    $research = 'https://purpose.example/research';
    $this->assertEquals(new Constraint('purpose', 'isAnyOf', [$research]), $constraint('purpose', 'isAnyOf', [['id' => $research]]));
    $time = '2027-03-09T12:00:00+01:00';
    $this->assertEquals(
      new Constraint('dateTime', 'gteq', $time),
      $constraint('dateTime', 'gteq', ['@value' => $time, '@type' => 'http://www.w3.org/2001/XMLSchema#dateTime']),
    );
  }

  /**
   * Tests a permission from what an administrator chooses.
   */
  public function testDocument(): void {
    $targets = [self::ROOT . 'shared/', self::ROOT . 'a.txt', self::STORAGE];
    $document = Permission::document(Permission::PUBLIC, ['read'], 'DataResource', $targets, '2027-01-01T00:00:00Z', 'https://app.example/id');
    $permission = $this->parser->parse($document, self::storage());
    $data = [new Constraint('type', 'eq', ResourceType::DATA_RESOURCE)];
    $this->assertEquals([
      Target::collection(self::ROOT . 'shared/', $data),
      Target::asset(self::ROOT . 'a.txt'),
      Target::collection(self::ROOT, $data),
    ], $permission->targets);
    $this->assertEquals([
      new Constraint('dateTime', 'lteq', '2027-01-01T00:00:00Z'),
      new Constraint('client', 'eq', 'https://app.example/id'),
    ], $permission->constraints);
    // Containers only: every name is a container's, with or without its
    // slash.
    $document = Permission::document(Permission::PUBLIC, ['read'], ResourceType::CONTAINER, [self::ROOT . 'shared']);
    $containers = [new Constraint('type', 'eq', ResourceType::CONTAINER)];
    $this->assertEquals([Target::collection(self::ROOT . 'shared/', $containers)], $this->parser->parse($document, self::storage())->targets);
    $document = Permission::document(Permission::PUBLIC, ['read'], 'StorageResource', [self::ROOT . 'shared']);
    $this->assertEquals([Target::asset(self::ROOT . 'shared')], $this->parser->parse($document, self::storage())->targets);
  }

  /**
   * Tests stored targets and constraints that cannot be read: they fail.
   */
  public function testUnreadable(): void {
    $this->assertEquals(Target::asset(''), Target::fromJson(['type' => 'Thing', 'source' => self::ROOT]));
    $this->assertEquals(Target::asset(''), Target::fromJson(42));
    $this->assertEquals(new Constraint('', '', ''), Constraint::fromJson('client'));
    $json = static fn (string $left, string $operator, mixed $right): array => [
      'leftOperand' => $left,
      'operator' => $operator,
      'rightOperand' => $right,
    ];
    $this->assertEquals(new Constraint('client', 'eq', ''), Constraint::fromJson($json('client', 'eq', 42)));
    $list = ['https://a.example/', 42];
    $this->assertEquals(new Constraint('client', 'isAnyOf', ''), Constraint::fromJson($json('client', 'isAnyOf', $list)));
    // As before 15 December 2026, with plain strings.
    $time = '2027-01-01T00:00:00Z';
    $this->assertEquals(new Constraint('dateTime', 'lt', $time), Constraint::fromJson($json('dateTime', 'lt', $time)));
  }

  /**
   * Tests what makes a permission invalid.
   *
   * @param array<string, mixed> $json
   *   Members to add or replace; NULL removes one.
   * @param string $message
   *   A fragment of the message.
   */
  #[DataProvider('invalidProvider')]
  public function testInvalid(array $json, string $message): void {
    $this->expectException(InvalidPolicyException::class);
    $this->expectExceptionMessage($message);
    $this->parse($json);
  }

  /**
   * Data provider for testInvalid().
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   The members and a fragment of the message.
   */
  public static function invalidProvider(): array {
    $c = static fn (string $left, string $operator, mixed $right): array => [
      'leftOperand' => $left,
      'operator' => $operator,
      'rightOperand' => $right,
    ];
    $constraint = static fn (string $left, string $operator, mixed $right): array => [
      'constraint' => [$c($left, $operator, $right)],
    ];
    $collection = static fn (string $source, array $more = []): array => [
      'target' => ['type' => 'AssetCollection', 'source' => $source] + $more,
    ];
    $refinement = static fn (string $left, string $operator, mixed $right): array => $collection(self::ROOT, [
      'refinement' => [$c($left, $operator, $right)],
    ]);
    $time = static fn (string $value, string $type = 'xsd:dateTime'): array => ['@value' => $value, 'type' => $type];
    $linkset = self::STORAGE . 'meta/0e0d8c2e-44b0-4d70-8f13-5a7c1b756117';
    $app = 'https://app.example/id';
    return [
      'no actions' => [['action' => []], '"action"'],
      'an unknown action' => [['action' => ['read', 'control']], '"action"'],
      'an action as a string' => [['action' => 'read'], '"action"'],
      'no assignee' => [['assignee' => NULL], '"assignee"'],
      'an assignee that is no URI' => [['assignee' => 'bob'], '"assignee"'],
      'an assigner that is no URI' => [['assigner' => 'alice'], '"assigner"'],
      'a duty' => [['duty' => [['action' => 'compensate']]], '"duty"'],
      'no target' => [['target' => NULL], '"target"'],
      'no targets' => [['target' => []], '"target"'],
      'a target object of another type' => [['target' => ['type' => 'Asset', 'source' => self::ROOT]], 'Collection'],
      'an earlier target object' => [['target' => ['type' => 'StorageResource', 'value' => [self::ROOT]]], 'Collection'],
      'a collection without a source' => [['target' => ['type' => 'AssetCollection']], '"source"'],
      'refinements not a list' => [$collection(self::ROOT, ['refinement' => ['operator' => 'eq']]), '"refinement"'],
      'another storage' => [['target' => 'https://storage.example/lws/bob/root/'], 'not in the storage'],
      'another site' => [['target' => 'https://other.example/lws/alice/root/'], 'not in the storage'],
      'the storage, as a resource' => [['target' => self::STORAGE], 'is the storage, which is no resource'],
      'the storage without its slash' => [['target' => rtrim(self::STORAGE, '/')], 'is the storage'],
      'a linkset' => [['target' => $linkset], 'not a container or data resource'],
      'a query' => [['target' => self::ROOT . '?page=x'], 'not in the storage'],
      'a dot segment' => [['target' => self::ROOT . '../'], 'not a container or data resource'],
      'a collection of another storage' => [$collection('https://storage.example/lws/bob/'), 'not in the storage'],
      'a collection of no container' => [$collection(self::STORAGE . 'access/grants/'), 'not a container or data'],
      'constraints not a list' => [['constraint' => ['leftOperand' => 'client']], '"constraint"'],
      'an unknown operand' => [$constraint('spatial', 'eq', 'x:y'), '"leftOperand"'],
      'a format constraint' => [$constraint('format', 'eq', 'image/png'), 'refinement'],
      'a type constraint' => [$constraint('type', 'eq', ['id' => 'https://type.example/T']), 'refinement'],
      'a client refinement' => [$refinement('client', 'eq', $app), 'not a refinement'],
      'a dateTime refinement' => [$refinement('dateTime', 'lt', $time('2027-01-01T00:00:00Z')), 'not a refinement'],
      'an operator the operand lacks' => [$constraint('dateTime', 'neq', $time('2026-01-01T00:00:00Z')), '"operator"'],
      'a list for eq' => [$constraint('client', 'eq', [$app]), 'not a valid right operand'],
      'a string for isAnyOf' => [$constraint('client', 'isAnyOf', $app), 'needs a list'],
      'an empty list' => [$refinement('format', 'isAnyOf', []), 'needs a list'],
      'a client that is no URI' => [$constraint('client', 'eq', 'app'), 'right operand of a client'],
      'a purpose as a string' => [$constraint('purpose', 'eq', 'https://purpose.example/research'), 'node object'],
      'a type as a string' => [$refinement('type', 'eq', 'https://type.example/T'), 'node object'],
      'a type term' => [$refinement('type', 'eq', ['id' => 'DataResource']), 'node object'],
      'a format that is no media type' => [$refinement('format', 'eq', 'png'), 'media type'],
      'a format as a node object' => [$refinement('format', 'eq', ['id' => 'https://media.example/png']), 'media type'],
      'a dateTime as a string' => [$constraint('dateTime', 'lteq', '2026-12-31T23:59:59Z'), 'value object'],
      'a dateTime of another type' => [$constraint('dateTime', 'lteq', $time('2026-12-31', 'xsd:date')), 'value object'],
      'a dateTime without a time zone' => [$constraint('dateTime', 'lteq', $time('2026-12-31T23:59:59')), 'time zone'],
    ];
  }

  /**
   * Tests what makes a policy invalid.
   *
   * @param array<string, mixed> $json
   *   Members to add or replace; NULL removes one.
   * @param string $message
   *   A fragment of the message.
   * @param string $type
   *   The ODRL class it must be.
   */
  #[DataProvider('invalidPolicyProvider')]
  public function testInvalidPolicy(array $json, string $message, string $type = OdrlProfile::REQUEST): void {
    $this->expectException(InvalidPolicyException::class);
    $this->expectExceptionMessage($message);
    $this->parsePolicy($json, $type);
  }

  /**
   * Data provider for testInvalidPolicy().
   *
   * @return array<string, array{0: array<string, mixed>, 1: string, 2?: string}>
   *   The members, a fragment of the message and the class it must be.
   */
  public static function invalidPolicyProvider(): array {
    $permission = ['action' => ['read'], 'assignee' => 'https://id.example/bob', 'target' => self::ROOT];
    $agreement = 'Permission 1: The permission of an Agreement needs an "assigner"';
    return [
      'no type' => [['type' => NULL], 'Request'],
      'an Agreement for a Request' => [['type' => ['Agreement']], 'Request'],
      'an AccessPolicy of the earlier drafts' => [['type' => ['AccessPolicy']], 'AccessPolicy object of the drafts'],
      'a uid that is no URI' => [['uid' => 'policy-1'], '"uid"'],
      'a uid that is no string' => [['uid' => ['https://a.example/p']], '"uid"'],
      'no profile' => [['profile' => NULL], '"profile"'],
      'another profile' => [['profile' => 'https://www.w3.org/ns/lws#AccessProfile'], '"profile"'],
      'no permission' => [['permission' => NULL], '"permission"'],
      'no permissions' => [['permission' => []], '"permission"'],
      'a prohibition' => [['prohibition' => [$permission]], '"prohibition"'],
      'an obligation' => [['obligation' => [$permission]], '"obligation"'],
      'a target for all its rules' => [['target' => self::ROOT], '"target" of its own'],
      'an assignee for all its rules' => [['assignee' => 'https://id.example/bob'], '"assignee" of its own'],
      'a constraint for all its rules' => [['constraint' => []], '"constraint" of its own'],
      'an invalid permission' => [['permission' => [$permission, ['action' => ['read']]]], 'Permission 2: '],
      'an Agreement without an assigner' => [['type' => ['Agreement']], $agreement, OdrlProfile::AGREEMENT],
    ];
  }

  /**
   * Tests valid policies: types, profiles and permissions in other forms.
   */
  public function testPolicy(): void {
    $this->assertCount(1, $this->parsePolicy(['uid' => NULL]));
    $profiles = [OdrlProfile::URI, 'https://profile.example/'];
    $this->assertCount(1, $this->parsePolicy(['type' => 'http://www.w3.org/ns/odrl/2/Request', 'profile' => $profiles]));
    $this->assertCount(1, $this->parsePolicy(['type' => ['Request', 'https://type.example/Trial']]));
    $alice = 'https://id.example/alice';
    $one = ['action' => ['read'], 'assigner' => $alice, 'assignee' => 'https://id.example/bob', 'target' => self::ROOT];
    $carol = 'https://id.example/carol';
    $two = ['action' => ['modify'], 'assigner' => $alice, 'assignee' => $carol, 'target' => self::ROOT . 'a/'];
    $permissions = $this->parsePolicy(['permission' => [$one, $two]], OdrlProfile::AGREEMENT);
    $assignees = array_map(static fn (Permission $permission): string => $permission->assignee, $permissions);
    $this->assertSame(['https://id.example/bob', 'https://id.example/carol'], $assignees);
    // A lone permission object, as JSON-LD lets a set of one be written.
    $this->assertCount(1, $this->parsePolicy(['permission' => $one], OdrlProfile::AGREEMENT));
  }

}
