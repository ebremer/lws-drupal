<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\lws\Database\TransactionConflict;
use Drupal\lws_storage\Entity\LwsResourceInterface;
use Drupal\lws_storage\LwsResourceEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests operations the database rolls back while they save an entity.
 *
 * The deadlocks are real ones, with a second process, on MySQL and MariaDB:
 * they roll back all of the transaction, with the savepoint of the save.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class DeadlockTest extends LwsStorageKernelTestBase {

  /**
   * What the second process runs: it holds many rows, then wants the first.
   *
   * One row at a time, as a range might have it wait for the first at once.
   */
  private const OTHER = <<<'PHP'
    $db = new PDO(getenv('LWS_DSN'), getenv('LWS_USER'), getenv('LWS_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->beginTransaction();
    for ($id = 2; $id <= 200; $id++) {
      $db->exec('UPDATE ' . getenv('LWS_TABLE') . ' SET n = n + 1 WHERE id = ' . $id);
    }
    echo "ready\n";
    $db->exec('UPDATE ' . getenv('LWS_TABLE') . ' SET n = n + 1 WHERE id = 1');
    $db->commit();
    PHP;

  /**
   * How many deadlocks there were.
   */
  private int $deadlocks = 0;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('cache.entity')
      ->setClass(DeadlockingCacheBackend::class)
      ->setFactory(NULL)
      ->setArguments([
        new Reference('database'),
        new Reference('cache_tags.invalidator.checksum'),
        'entity',
        new Reference('serialization.phpserialize'),
        new Reference('datetime.time'),
      ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $database = $this->database();
    if ($database->driver() !== 'mysql') {
      $this->markTestSkipped('Only MySQL and MariaDB roll back all of a transaction on a deadlock.');
    }
    $database->schema()->createTable('lws_deadlock', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'n' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['id'],
    ]);
    $insert = $database->insert('lws_deadlock')->fields(['id']);
    for ($id = 1; $id <= 200; $id++) {
      $insert->values([$id]);
    }
    $insert->execute();
  }

  /**
   * The database.
   */
  private function database(): Connection {
    return $this->container->get('database');
  }

  /**
   * Meets a deadlock, which this transaction loses as the smaller one.
   */
  private function deadlock(): void {
    $database = $this->database();
    $info = Database::getConnectionInfo()['default'] + ['host' => '', 'username' => '', 'password' => ''];
    $database->query('UPDATE {lws_deadlock} SET n = n + 1 WHERE id = 1');
    $process = proc_open([PHP_BINARY, '-r', self::OTHER], [1 => ['pipe', 'w']], $pipes, NULL, [
      'LWS_DSN' => sprintf('mysql:host=%s;port=%d;dbname=%s', $info['host'], $info['port'] ?? 3306, $info['database']),
      'LWS_USER' => $info['username'],
      'LWS_PASSWORD' => $info['password'],
      'LWS_TABLE' => $info['prefix'] . 'lws_deadlock',
    ]);
    $this->assertIsResource($process);
    try {
      $this->assertSame("ready\n", fgets($pipes[1]));
      // Either one may come to wait first: the other's wait is the deadlock.
      $database->query('UPDATE {lws_deadlock} SET n = n + 1 WHERE id = 2');
      $this->fail('There is a deadlock.');
    }
    catch (\Exception $e) {
      $this->assertTrue(TransactionConflict::is($e), $e->getMessage());
      $this->deadlocks++;
      throw $e;
    }
    finally {
      fclose($pipes[1]);
      $this->assertSame(0, proc_close($process));
    }
  }

  /**
   * Has the next saves meet deadlocks.
   */
  private function deadlocks(int $count): void {
    $cache = $this->container->get('cache.entity');
    $this->assertInstanceOf(DeadlockingCacheBackend::class, $cache);
    $cache->duringSave = array_fill(0, $count, fn () => $this->deadlock());
    $this->deadlocks = 0;
  }

  /**
   * The resource as the database has it; NULL if it is not there.
   */
  private function reload(LwsResourceInterface $resource): ?LwsResourceInterface {
    $current = $this->container->get('entity_type.manager')->getStorage('lws_resource')->loadUnchanged((int) $resource->id());
    return $current instanceof LwsResourceInterface ? $current : NULL;
  }

  /**
   * The bytes of a resource's content.
   */
  private function contentOf(LwsResourceInterface $resource): string {
    return (string) file_get_contents((string) $this->reload($resource)?->getContentFile()?->getFileUri());
  }

  /**
   * A readable stream of bytes.
   *
   * @return resource
   *   The stream.
   */
  private static function stream(string $content) {
    $stream = fopen('php://memory', 'w+b');
    self::assertNotFalse($stream);
    fwrite($stream, $content);
    rewind($stream);
    return $stream;
  }

  /**
   * Records the changes that are announced.
   *
   * @return \ArrayObject<int, string>
   *   Their names.
   */
  private function events(): \ArrayObject {
    /** @var \ArrayObject<int, string> $events */
    $events = new \ArrayObject();
    foreach ([LwsResourceEvent::CREATED, LwsResourceEvent::UPDATED, LwsResourceEvent::DELETED] as $name) {
      $this->container->get('event_dispatcher')->addListener($name, static function () use ($events, $name): void {
        $events[] = $name;
      });
    }
    return $events;
  }

  /**
   * Tests that each operation runs again, and is done once.
   */
  public function testOperationsRunAgain(): void {
    $storage = $this->storages->createStorage('alice', 'Alice', ['https://id.example/alice'], quotaBytes: 100);
    $root = $this->resources->root($storage);
    $events = $this->events();

    $this->deadlocks(1);
    $resource = $this->storages->createResource($root, 'a.txt', FALSE, self::stream('first'), 'text/plain');
    $this->assertSame(1, $this->deadlocks);
    $this->assertSame('first', $this->contentOf($resource));
    $this->assertSame('a.txt', $this->reload($resource)?->getName());
    $version = $resource->getVersion();

    $this->deadlocks(2);
    $this->storages->replaceContent($resource, self::stream('second'), NULL);
    $this->assertSame(2, $this->deadlocks);
    $this->assertSame('second', $this->contentOf($resource));
    $this->assertSame($version + 1, $this->reload($resource)?->getVersion());

    $this->deadlocks(1);
    $this->storages->deleteResource($resource);
    $this->assertSame(1, $this->deadlocks);
    $this->assertNull($this->reload($resource));
    $this->assertSame([LwsResourceEvent::CREATED, LwsResourceEvent::UPDATED, LwsResourceEvent::DELETED], $events->getArrayCopy());
    $this->assertFalse($this->database()->inTransaction());
  }

  /**
   * Tests that operations that fail each time change and announce nothing.
   */
  public function testDeadlocksRunOut(): void {
    $storage = $this->storages->createStorage('alice', 'Alice', ['https://id.example/alice']);
    $resource = $this->storages->createResource($this->resources->root($storage), 'a.txt', FALSE, self::stream('first'), 'text/plain');
    $version = $this->reload($resource)?->getVersion();
    $events = $this->events();
    $operations = [
      fn () => $this->storages->replaceContent($resource, self::stream('second'), NULL),
      fn () => $this->storages->deleteResource($resource),
    ];
    foreach ($operations as $operation) {
      $this->deadlocks(3);
      try {
        $operation();
        $this->fail('The conflict is thrown once the attempts run out.');
      }
      catch (\Exception $e) {
        $this->assertTrue(TransactionConflict::is($e), $e->getMessage());
      }
      $this->assertSame(3, $this->deadlocks);
      $this->storages->destruct();
      $this->assertSame([], $events->getArrayCopy(), 'Nothing is announced.');
      $this->assertSame($version, $this->reload($resource)?->getVersion());
      $this->assertSame('first', $this->contentOf($resource), 'The content is still there.');
      $this->assertFalse($this->database()->inTransaction());
    }
  }

}
