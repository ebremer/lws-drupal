<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use Drupal\lws_storage\LwsResourceEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the commands for storages and their access policies.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends LwsStorageKernelTestBase {

  use ConsoleTrait;

  private const ALICE = 'https://id.example/alice';

  private const BOB = 'https://id.example/bob?a=1&b=2';

  /**
   * Tests making, listing and deleting storages.
   */
  public function testStorages(): void {
    $this->assertSame('', $this->runCommand('lws:storage:create', [
      'slug' => 'alice',
      '--label' => 'Alice, her storage',
      '--controller' => [self::ALICE, self::BOB],
      '--authorization-server' => 'test',
      '--quota' => '1000',
      '--page-size' => '7',
    ]));
    $this->assertStringContainsString('Created storage alice at ' . self::BASE . '/lws/alice/', $this->errorOutput);
    $storage = $this->loadStorage('alice');
    $this->assertSame([self::ALICE, self::BOB], $storage->getControllers());
    $this->assertSame(1000, $storage->getQuotaBytes());
    $this->assertSame(7, $storage->getPageSize());
    $this->runCommand('lws:storage:create', ['slug' => 'zoe']);
    $this->assertSame('zoe', $this->loadStorage('zoe')->label());

    $rows = $this->runList('lws:storage:list');
    $this->assertSame(['alice', 'zoe'], array_keys($rows));
    $this->assertSame([
      'slug' => 'alice',
      'label' => 'Alice, her storage',
      'uri' => self::BASE . '/lws/alice/',
      'controllers' => self::ALICE . ', ' . self::BOB,
      'authorization_server' => 'test',
      'used' => 0,
      'quota' => 1000,
      'status' => 'enabled',
    ], $rows['alice']);
    $this->assertSame('(default)', $rows['zoe']['authorization_server']);

    $csv = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim($this->runCommand('lws:storage:list', ['--format' => 'csv']))));
    $this->assertSame(['Slug', 'Label', 'Storage URI', 'Controllers', 'Authorization server', 'Used', 'Quota', 'Status'], $csv[0]);
    $this->assertSame(array_map('strval', array_values($rows['alice'])), $csv[1]);

    $table = $this->runCommand('lws:storage:list');
    $this->assertMatchesRegularExpression('~ alice +' . preg_quote(self::BASE . '/lws/alice/ ', '~') . '~', $table);
    $this->assertStringNotContainsString('Quota', $table);

    // Nobody is there to say yes.
    $this->runCommand('lws:storage:delete', ['slug' => 'alice'], 1);
    $this->assertStringContainsString('Kept storage alice.', $this->errorOutput);
    $this->loadStorage('alice');
    $this->runCommand('lws:storage:delete', ['slug' => 'alice', '--yes' => TRUE]);
    $this->assertSame(['zoe'], array_keys($this->runList('lws:storage:list')));
    $this->assertCommandFails('There is no storage alice.', 'lws:storage:delete', ['slug' => 'alice', '--yes' => TRUE]);
  }

  /**
   * Tests input a command refuses.
   */
  public function testRefusedInput(): void {
    $this->assertCommandFails('quota', 'lws:storage:create', ['slug' => 'alice', '--quota' => '1G']);
    $this->assertCommandFails('format', 'lws:storage:list', ['--format' => 'xml']);
    $this->assertSame([], $this->runList('lws:storage:list'));
  }

  /**
   * Tests sweeping content that nothing refers to.
   */
  public function testCollectGarbage(): void {
    $this->storages->createStorage('alice', 'Alice', [self::ALICE]);
    $this->agent = self::ALICE;
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/', ['Slug' => 'kept', 'Content-Type' => 'text/plain'], 'Kept')->getStatusCode());
    $stray = 'private://lws/stray';
    file_put_contents($stray, 'Stray');
    touch($stray, time() - 7200);
    $this->runCommand('lws:gc');
    $this->assertStringContainsString('Deleted 0 unused file entities and 1 stray files.', $this->errorOutput);
    $this->assertFileDoesNotExist($stray);
    $this->assertSame(200, $this->send('GET', '/lws/alice/root/kept')->getStatusCode());
  }

  /**
   * Tests adding, listing and deleting access policies.
   */
  public function testPolicies(): void {
    $this->storages->createStorage('alice', 'Alice', [self::ALICE]);
    $this->agent = self::ALICE;
    $this->assertSame(201, $this->send('POST', '/lws/alice/root/', ['Slug' => 'note', 'Content-Type' => 'text/plain'], 'Note')->getStatusCode());
    $this->agent = NULL;
    $this->assertSame(401, $this->send('GET', '/lws/alice/root/note')->getStatusCode());

    $this->runCommand('lws:policy:add', ['storage' => 'alice', 'assignee' => 'public']);
    $this->assertSame(200, $this->send('GET', '/lws/alice/root/note')->getStatusCode());
    $this->runCommand('lws:policy:add', [
      'storage' => 'alice',
      'assignee' => self::BOB,
      '--action' => ['read', 'create'],
      '--target' => [self::BASE . '/lws/alice/root/note'],
      '--until' => '2099-12-31T23:59:59Z',
      '--client' => 'https://app.example/id',
    ]);

    $rows = array_values($this->runList('lws:policy:list', ['storage' => 'alice']));
    $this->assertCount(2, $rows);
    $this->assertSame('read', $rows[0]['actions']);
    $this->assertStringContainsString(self::BASE . '/lws/alice/root/', $rows[0]['target']);
    $this->assertSame(self::BOB, $rows[1]['assignee']);
    $this->assertSame('read, create', $rows[1]['actions']);
    $this->assertStringContainsString('2099-12-31', $rows[1]['constraints']);
    $this->assertStringContainsString('https://app.example/id', $rows[1]['constraints']);
    $this->assertStringContainsString(self::BOB, $this->runCommand('lws:policy:list', ['storage' => 'alice']));

    $first = ['storage' => 'alice', 'id' => (string) $rows[0]['id']];
    $this->runCommand('lws:policy:delete', $first);
    $this->assertSame(401, $this->send('GET', '/lws/alice/root/note')->getStatusCode());
    $this->assertCommandFails('alice has no policy', 'lws:policy:delete', $first);
    $this->assertCommandFails('id', 'lws:policy:delete', ['storage' => 'alice', 'id' => 'first']);
    $this->assertCommandFails('Name the assignee', 'lws:policy:add', ['storage' => 'alice']);
    $this->assertCommandFails('There is no storage bob.', 'lws:policy:list', ['storage' => 'bob']);
  }

  /**
   * Tests adding a policy from a file.
   */
  public function testPolicyFile(): void {
    $this->storages->createStorage('alice', 'Alice', [self::ALICE]);
    $this->runCommand('lws:policy:add', ['storage' => 'alice', 'assignee' => 'authenticated', '--action' => ['modify']]);
    $storage = $this->container->get('lws_storage.storage_registry')->get('alice');
    $this->assertNotNull($storage);
    $policies = $this->container->get('lws_authz.policy_store')->forStorage($storage->id);
    $policy = reset($policies);
    $this->assertNotFalse($policy);
    $file = $this->siteDirectory . '/permission.json';
    file_put_contents($file, json_encode($policy->toPermission()->toJson(), JSON_THROW_ON_ERROR));
    $this->runCommand('lws:policy:add', ['storage' => 'alice', '--json' => $file]);
    $rows = array_values($this->runList('lws:policy:list', ['storage' => 'alice']));
    $this->assertCount(2, $rows);
    foreach (['assignee', 'actions', 'target', 'constraints'] as $field) {
      $this->assertSame($rows[0][$field], $rows[1][$field], $field);
    }
    $this->assertCommandFails('Cannot read', 'lws:policy:add', ['storage' => 'alice', '--json' => $file . '.gone']);
  }

  /**
   * Tests that what an outer transaction commits is announced at the end.
   *
   * The console ends without ending the kernel.
   */
  public function testChangesByCommands(): void {
    $root = $this->resources->findByPath($this->storages->createStorage('alice', 'Alice', [self::ALICE]), 'root/');
    $this->assertNotNull($root);
    /** @var \ArrayObject<int, string> $announced */
    $announced = new \ArrayObject();
    $this->container->get('event_dispatcher')->addListener(LwsResourceEvent::CREATED, static function (LwsResourceEvent $event) use ($announced): void {
      $announced->append($event->resource->uri);
    });
    $transaction = $this->container->get('database')->startTransaction();
    $this->storages->createContainer($root, 'notes');
    $transaction->commitOrRelease();
    // Drupal tells of the commit once the transaction's object is gone.
    unset($transaction);
    $this->assertCount(0, $announced, 'Not before the command ends.');
    $this->runCommand('lws:storage:list');
    $this->assertSame([self::BASE . '/lws/alice/root/notes/'], $announced->getArrayCopy());
  }

}
