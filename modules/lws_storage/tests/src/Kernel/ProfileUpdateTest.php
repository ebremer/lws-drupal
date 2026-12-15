<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lws_authz\Entity\LwsPolicyInterface;
use Drupal\lws_authz\Policy\Constraint;
use Drupal\lws_authz\Policy\Target;
use Ebremer\Lws\ResourceType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests update 11006: the ODRL access profile of 15 December 2026 (R6).
 *
 * A site of R5 stored policies with a target type and values, and access
 * requests and grants with AccessPolicy items. The update rewrites both as
 * the profile has them now, and they permit what they did.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class ProfileUpdateTest extends LwsStorageKernelTestBase {

  private const ALICE = 'https://id.example/alice';

  private const BOB = 'https://id.example/bob';

  private const CAROL = 'https://id.example/carol';

  private const STORAGE = self::BASE . '/lws/alice/';

  private const ROOT = self::STORAGE . 'root/';

  private const GRANT = 'b3a1c2d4-5e6f-4a7b-8c9d-0e1f2a3b4c5d';

  private const REQUEST = 'c4b2d3e5-6f7a-4b8c-9d0e-1f2a3b4c5d6e';

  /**
   * The database.
   */
  private function database(): Connection {
    return $this->container->get('database');
  }

  /**
   * Gives the policies the schema of R5, without the "targets" field.
   */
  private function earlierSchema(): void {
    $updates = $this->container->get('entity.definition_update_manager');
    $targets = $updates->getFieldStorageDefinition('targets', 'lws_policy');
    $this->assertNotNull($targets);
    $updates->uninstallFieldStorageDefinition($targets);
    $updates->installFieldStorageDefinition('target_type', 'lws_policy', 'lws_authz', BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Target type'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 64)
      ->setSetting('is_ascii', TRUE));
    $updates->installFieldStorageDefinition('target_values', 'lws_policy', 'lws_authz', BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Targets'))
      ->setRequired(TRUE)
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED));
    $this->assertFalse($this->database()->schema()->fieldExists('lws_policy', 'targets'));
  }

  /**
   * Stores a policy as R5 did.
   *
   * @param string $source
   *   Its source.
   * @param string $assignee
   *   Its assignee.
   * @param list<string> $actions
   *   Its actions.
   * @param string $targetType
   *   Its target type, as a URI.
   * @param list<string> $values
   *   Its target values.
   * @param list<array<string, mixed>> $constraints
   *   Its constraints, with plain right operands.
   * @param int|null $notAfter
   *   When its dateTime constraints end it.
   *
   * @return int
   *   Its ID.
   */
  private function earlierPolicy(string $source, string $assignee, array $actions, string $targetType, array $values, array $constraints = [], ?int $notAfter = NULL): int {
    $database = $this->database();
    $id = (int) $database->insert('lws_policy')->fields([
      'uuid' => $this->container->get('uuid')->generate(),
      'uid' => 0,
      'storage' => $this->loadStorage('alice')->id(),
      'source' => $source,
      'assignee' => $assignee,
      'target_type' => $targetType,
      'constraints' => json_encode($constraints, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'not_after' => $notAfter,
      'created' => time(),
    ])->execute();
    $fields = ['bundle' => 'lws_policy', 'deleted' => 0, 'entity_id' => $id, 'revision_id' => $id, 'langcode' => 'und'];
    foreach ($actions as $delta => $action) {
      $database->insert('lws_policy__actions')->fields($fields + ['delta' => $delta, 'actions_value' => $action])->execute();
    }
    foreach ($values as $delta => $value) {
      $row = $fields + ['delta' => $delta, 'target_values_value' => $value];
      $database->insert('lws_policy__target_values')->fields($row)->execute();
    }
    return $id;
  }

  /**
   * Stores an access request or grant as R5 did.
   *
   * @param string $kind
   *   The kind: "request" or "grant".
   * @param string $uuid
   *   Its UUID.
   * @param string|null $creator
   *   The agent who submitted it.
   * @param array<string, mixed> $document
   *   Its document, with its id.
   * @param string $assignee
   *   The assignee of its policy.
   */
  private function earlierRecord(string $kind, string $uuid, ?string $creator, array $document, string $assignee): void {
    $database = $this->database();
    $id = (int) $database->insert('lws_access')->fields([
      'uuid' => $uuid,
      'uid' => 0,
      'kind' => $kind,
      'storage' => $this->loadStorage('alice')->id(),
      'creator' => $creator,
      'client' => NULL,
      'inbox' => $document['inbox'] ?? NULL,
      'document' => json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'created' => time(),
    ])->execute();
    $database->insert('lws_access__assignees')->fields([
      'bundle' => 'lws_access',
      'deleted' => 0,
      'entity_id' => $id,
      'revision_id' => $id,
      'langcode' => 'und',
      'delta' => 0,
      'assignees_value' => $assignee,
    ])->execute();
  }

  /**
   * Tests the update on a site of R5.
   */
  public function testUpdate(): void {
    $this->storages->createStorage('alice', 'Alice', [self::ALICE]);
    $this->agent = self::ALICE;
    $folder = ['Link' => '<https://www.w3.org/ns/lws#Container>; rel="type"'];
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/', $folder + ['Slug' => 'shared'])->getStatusCode());
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/shared/', $folder + ['Slug' => 'deep'])->getStatusCode());
    $text = ['Content-Type' => 'text/plain'];
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/shared/', $text + ['Slug' => 'a.txt'], 'a')->getStatusCode());
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/', $text + ['Slug' => 'b.txt'], 'b')->getStatusCode());
    $binary = ['Content-Type' => 'application/octet-stream', 'Slug' => 'c.bin'];
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/', $binary, 'c')->getStatusCode());
    $this->agent = NULL;

    $this->earlierSchema();
    $everyone = $this->earlierPolicy('admin', 'http://xmlns.com/foaf/0.1/Agent', ['read'], ResourceType::CONTAINER, [self::STORAGE]);
    $text = [['leftOperand' => 'format', 'operator' => 'eq', 'rightOperand' => 'text/plain']];
    $values = [self::ROOT . 'shared/', self::ROOT . 'b.txt'];
    $carol = $this->earlierPolicy('admin', self::CAROL, ['read'], ResourceType::DATA_RESOURCE, $values, $text);
    $until = ['leftOperand' => 'dateTime', 'operator' => 'lteq', 'rightOperand' => '2999-12-31T23:59:59Z'];
    $grantPolicy = $this->earlierPolicy('grant:' . self::GRANT, self::BOB, ['read'], ResourceType::STORAGE_RESOURCE, [self::ROOT . 'shared/'], [$until], 32503679999);
    $earlier = [
      'type' => ['AccessPolicy'],
      'action' => ['read'],
      'assignee' => self::BOB,
      'target' => ['type' => 'StorageResource', 'value' => [self::ROOT . 'shared/']],
      'constraint' => [$until],
    ];
    $grant = self::STORAGE . 'access/grants/' . self::GRANT;
    $this->earlierRecord('grant', self::GRANT, self::ALICE, [
      'id' => $grant,
      '@context' => ['https://www.w3.org/ns/lws/v1'],
      'type' => ['AccessGrant'],
      'storage' => self::STORAGE,
      'access' => [$earlier],
    ], self::BOB);
    $request = self::STORAGE . 'access/requests/' . self::REQUEST;
    $this->earlierRecord('request', self::REQUEST, self::CAROL, [
      'id' => $request,
      '@context' => ['https://www.w3.org/ns/lws/v1'],
      'type' => ['AccessRequest'],
      'storage' => self::STORAGE,
      'access' => [
        [
          'assignee' => self::CAROL,
          'target' => ['type' => 'StorageResource', 'value' => [self::STORAGE]],
          'constraint' => [],
        ] + $earlier,
      ],
    ], self::CAROL);

    $updates = $this->container->get('entity.definition_update_manager');
    $this->assertArrayHasKey('lws_policy', $updates->getChangeList());
    $this->container->get('module_handler')->loadInclude('lws_authz', 'install');
    $this->assertStringContainsString('3 stored policies and 2 access requests and grants were rewritten', lws_authz_update_11006());

    // The schema is the code's: the targets field, without the old ones.
    $schema = $this->database()->schema();
    $this->assertTrue($schema->fieldExists('lws_policy', 'targets'));
    $this->assertFalse($schema->fieldExists('lws_policy', 'target_type'));
    $this->assertFalse($schema->tableExists('lws_policy__target_values'));
    $this->assertArrayNotHasKey('lws_policy', $updates->getChangeList());

    // Each policy permits what it did.
    $storage = $this->container->get('entity_type.manager')->getStorage('lws_policy');
    $policies = $storage->loadMultiple([$everyone, $carol, $grantPolicy]);
    $permission = static fn (int $id): mixed => $policies[$id] instanceof LwsPolicyInterface ? $policies[$id]->toPermission() : NULL;
    $this->assertEquals([Target::collection(self::ROOT, [new Constraint('type', 'eq', ResourceType::CONTAINER)])], $permission($everyone)?->targets);
    $this->assertEquals([
      Target::collection(self::ROOT . 'shared/', [new Constraint('type', 'eq', ResourceType::DATA_RESOURCE)]),
      Target::asset(self::ROOT . 'b.txt'),
    ], $permission($carol)?->targets);
    $this->assertEquals([new Constraint('format', 'eq', 'text/plain')], $permission($carol)?->constraints);
    $this->assertEquals([new Constraint('dateTime', 'lteq', '2999-12-31T23:59:59Z')], $permission($grantPolicy)?->constraints);
    $this->assertSame(32503679999, $policies[$grantPolicy] instanceof LwsPolicyInterface ? $policies[$grantPolicy]->getNotAfter() : NULL);
    $as = function (?string $agent, string $path): int {
      $this->agent = $agent;
      $status = $this->send('GET', $path)->getStatusCode();
      $this->agent = NULL;
      return $status;
    };
    $this->assertSame(200, $as(NULL, '/lws/alice/root/shared/deep/'));
    $this->assertSame(401, $as(NULL, '/lws/alice/root/shared/a.txt'));
    $this->assertSame(200, $as(self::CAROL, '/lws/alice/root/shared/a.txt'));
    $this->assertSame(200, $as(self::CAROL, '/lws/alice/root/b.txt'));
    $this->assertSame(200, $as(self::BOB, '/lws/alice/root/shared/a.txt'));
    $this->assertSame(403, $as(self::BOB, '/lws/alice/root/b.txt'));

    // The grant reads as the profile has it, granted by alice.
    $this->agent = self::BOB;
    $document = $this->json($this->send('GET', '/lws/alice/access/grants/' . self::GRANT));
    $this->agent = NULL;
    $this->assertSame(['https://www.w3.org/ns/lws/v1', 'https://www.w3.org/ns/lws/odrl/v1'], $document['@context']);
    $this->assertSame([
      [
        'type' => ['Agreement'],
        'uid' => $grant . '#policy',
        'profile' => 'https://www.w3.org/TR/lws10-odrl-profile/',
        'permission' => [
          [
            'action' => ['read'],
            'assigner' => self::ALICE,
            'assignee' => self::BOB,
            'target' => ['type' => 'AssetCollection', 'source' => self::ROOT . 'shared/'],
            'constraint' => [
              [
                'leftOperand' => 'dateTime',
                'operator' => 'lteq',
                'rightOperand' => ['@value' => '2999-12-31T23:59:59Z', 'type' => 'xsd:dateTime'],
              ],
            ],
          ],
        ],
      ],
    ], $document['access']);

    // The request can be granted, as a Request now.
    $records = $this->container->get('lws_authz.access_records');
    $ref = $this->container->get('lws_storage.storage_registry')->ref($this->loadStorage('alice'));
    $pending = $records->load($ref, 'request', self::REQUEST);
    $this->assertNotNull($pending);
    $this->assertSame(['Request'], $pending->getDocument()['access'][0]['type']);
    $this->assertSame(403, $as(self::CAROL, '/lws/alice/root/c.bin'));
    $records->approve($ref, $pending, 0);
    $this->assertSame(200, $as(self::CAROL, '/lws/alice/root/c.bin'));

    // Run again, it changes nothing.
    $this->assertStringContainsString('0 stored policies and 0 access requests and grants were rewritten', lws_authz_update_11006());
  }

}
