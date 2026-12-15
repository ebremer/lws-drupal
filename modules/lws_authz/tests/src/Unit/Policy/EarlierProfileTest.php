<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_authz\Unit\Policy;

use Drupal\lws\Routing\LwsUrlGenerator;
use Drupal\lws\Routing\LwsUrlParser;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws_authz\Policy\Constraint;
use Drupal\lws_authz\Policy\EarlierProfile;
use Drupal\lws_authz\Policy\OdrlProfile;
use Drupal\lws_authz\Policy\PolicyParser;
use Drupal\lws_authz\Policy\Target;
use Drupal\Tests\UnitTestCase;
use Ebremer\Lws\ResourceType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests what update 11006 makes of the access profile of earlier drafts.
 */
#[CoversClass(EarlierProfile::class)]
#[Group('lws')]
final class EarlierProfileTest extends UnitTestCase {

  private const STORAGE = 'https://storage.example/lws/alice/';

  private const ROOT = self::STORAGE . 'root/';

  /**
   * Tests the targets of stored policies.
   */
  public function testTargets(): void {
    // A container, and the storage, covered all below them; a data resource,
    // itself.
    $values = [self::STORAGE, rtrim(self::STORAGE, '/'), self::ROOT . 'shared/', self::ROOT . 'a.txt'];
    $this->assertEquals([
      Target::collection(self::ROOT),
      Target::collection(self::ROOT),
      Target::collection(self::ROOT . 'shared/'),
      Target::asset(self::ROOT . 'a.txt'),
    ], EarlierProfile::targets(ResourceType::STORAGE_RESOURCE, $values, self::STORAGE));
    // A target type is a type refinement of the collections.
    $container = [new Constraint('type', 'eq', ResourceType::CONTAINER)];
    $data = [new Constraint('type', 'eq', ResourceType::DATA_RESOURCE)];
    $this->assertEquals(
      [Target::collection(self::ROOT, $container), Target::collection(self::ROOT . 'x/', $container)],
      EarlierProfile::targets('Container', [self::STORAGE, self::ROOT . 'x/'], self::STORAGE),
    );
    $this->assertEquals(
      [Target::collection(self::ROOT . 'x/', $data), Target::asset(self::ROOT . 'y')],
      EarlierProfile::targets(ResourceType::DATA_RESOURCE, [self::ROOT . 'x/', self::ROOT . 'y'], self::STORAGE),
    );
    // A storage that is gone: no storage URI to compare with.
    $this->assertEquals([Target::collection(self::STORAGE)], EarlierProfile::targets('StorageResource', [self::STORAGE], ''));
  }

  /**
   * Tests documents: their AccessPolicy items become ODRL policies.
   */
  public function testDocuments(): void {
    $request = [
      'id' => self::STORAGE . 'access/requests/1',
      '@context' => ['https://www.w3.org/ns/lws/v1'],
      'type' => ['AccessRequest'],
      'storage' => self::STORAGE,
      'inbox' => 'https://id.example/bob/inbox/',
      'access' => [
        [
          'type' => ['AccessPolicy', 'https://type.example/Trial'],
          'action' => ['read'],
          'assignee' => 'https://id.example/bob',
          'target' => ['type' => 'StorageResource', 'value' => [self::ROOT . 'photos/', self::ROOT . 'a.txt']],
          'constraint' => [
            ['leftOperand' => 'dateTime', 'operator' => 'lteq', 'rightOperand' => '2027-06-09T10:00:00Z'],
            ['leftOperand' => 'purpose', 'operator' => 'eq', 'rightOperand' => 'https://purpose.example/collaboration'],
            ['leftOperand' => 'format', 'operator' => 'isAnyOf', 'rightOperand' => ['image/png']],
          ],
        ],
        [
          'type' => 'AccessPolicy',
          'action' => ['create'],
          'assignee' => 'https://id.example/bob',
          'target' => ['type' => 'Container', 'value' => [self::STORAGE]],
        ],
      ],
    ];
    $converted = EarlierProfile::document($request, OdrlProfile::REQUEST, self::STORAGE, NULL);
    $this->assertSame([
      'id' => self::STORAGE . 'access/requests/1',
      '@context' => ['https://www.w3.org/ns/lws/v1', OdrlProfile::CONTEXT],
      'type' => ['AccessRequest'],
      'storage' => self::STORAGE,
      'inbox' => 'https://id.example/bob/inbox/',
      'access' => [
        [
          'type' => ['Request', 'https://type.example/Trial'],
          'uid' => self::STORAGE . 'access/requests/1#policy-1',
          'profile' => OdrlProfile::URI,
          'permission' => [[
            'action' => ['read'],
            'assignee' => 'https://id.example/bob',
            'target' => [
              [
                'type' => 'AssetCollection',
                'source' => self::ROOT . 'photos/',
                'refinement' => [
                  ['leftOperand' => 'format', 'operator' => 'isAnyOf', 'rightOperand' => ['image/png']],
                ],
              ],
              self::ROOT . 'a.txt',
            ],
            'constraint' => [
              [
                'leftOperand' => 'dateTime',
                'operator' => 'lteq',
                'rightOperand' => ['@value' => '2027-06-09T10:00:00Z', 'type' => 'xsd:dateTime'],
              ],
              [
                'leftOperand' => 'purpose',
                'operator' => 'eq',
                'rightOperand' => ['id' => 'https://purpose.example/collaboration'],
              ],
            ],
          ],
          ],
        ],
        [
          'type' => ['Request'],
          'uid' => self::STORAGE . 'access/requests/1#policy-2',
          'profile' => OdrlProfile::URI,
          'permission' => [[
            'action' => ['create'],
            'assignee' => 'https://id.example/bob',
            'target' => [
              'type' => 'AssetCollection',
              'source' => self::ROOT,
              'refinement' => [
                ['leftOperand' => 'type', 'operator' => 'eq', 'rightOperand' => ['id' => ResourceType::CONTAINER]],
              ],
            ],
          ],
          ],
        ],
      ],
    ], $converted);

    // What it becomes is valid, and a grant's permissions name the assigner.
    $config = $this->getConfigFactoryStub([
      'lws.settings' => ['prefix' => '/lws', 'base_url' => 'https://storage.example'],
    ]);
    $urls = new LwsUrlParser($config);
    $parser = new PolicyParser($urls, new LwsUrlGenerator($urls, $config, new RequestStack()));
    $storage = new StorageRef(1, 'alice', self::STORAGE, ['https://id.example/alice']);
    foreach ($converted['access'] as $policy) {
      $this->assertNotEmpty($parser->parsePolicy($policy, $storage, OdrlProfile::REQUEST));
    }
    $grant = array_diff_key($request, ['id' => 1, 'type' => 1]);
    $grant = ['id' => self::STORAGE . 'access/grants/1', 'type' => ['AccessGrant']] + $grant;
    $converted = EarlierProfile::document($grant, OdrlProfile::AGREEMENT, self::STORAGE, 'https://id.example/alice');
    $this->assertSame(['Agreement', 'https://type.example/Trial'], $converted['access'][0]['type']);
    foreach ($converted['access'] as $policy) {
      $this->assertSame('https://id.example/alice', $policy['permission'][0]['assigner']);
      $this->assertNotEmpty($parser->parsePolicy($policy, $storage, OdrlProfile::AGREEMENT));
    }

    // A document of the profile is left as it is.
    $this->assertFalse(EarlierProfile::isAccessPolicy($converted['access'][0]));
    $this->assertTrue(EarlierProfile::isAccessPolicy(['type' => 'https://www.w3.org/ns/lws#AccessPolicy']));
  }

}
