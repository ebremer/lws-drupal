<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\lws\Database\TransactionConflict;
use Drupal\lws_storage\Entity\LwsResourceInterface;
use Drupal\lws_storage\LwsResourceEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests operations whose deadlock is on a write to the entity cache.
 *
 * The cache is in the database here, as on a site; other kernel tests have it
 * in memory.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CacheConflictTest extends LwsStorageKernelTestBase {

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
   * The resource as the database has it.
   */
  private function reload(LwsResourceInterface $resource): LwsResourceInterface {
    $current = $this->container->get('entity_type.manager')->getStorage('lws_resource')->loadUnchanged((int) $resource->id());
    $this->assertInstanceOf(LwsResourceInterface::class, $current);
    return $current;
  }

  /**
   * The bytes of a resource's content.
   */
  private function contentOf(LwsResourceInterface $resource): string {
    return (string) file_get_contents((string) $this->reload($resource)->getContentFile()?->getFileUri());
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
   * The entity cache, whose deadlocks the test sets.
   */
  private function cache(): DeadlockingCacheBackend {
    $cache = $this->container->get('cache.entity');
    $this->assertInstanceOf(DeadlockingCacheBackend::class, $cache);
    return $cache;
  }

  /**
   * Tests that the operation runs again, and is done once.
   */
  public function testOperationRunsAgain(): void {
    $storage = $this->storages->createStorage('alice', 'Alice', ['https://id.example/alice'], quotaBytes: 100);
    $root = $this->resources->root($storage);
    $resource = $this->storages->createResource($root, 'a.txt', FALSE, self::stream('first'), 'text/plain');
    /** @var \ArrayObject<int, string> $events */
    $events = new \ArrayObject();
    foreach ([LwsResourceEvent::UPDATED, LwsResourceEvent::DELETED] as $name) {
      $this->container->get('event_dispatcher')->addListener($name, static function () use ($events, $name): void {
        $events[] = $name;
      });
    }
    $cache = $this->cache();
    $versions = [$this->reload($root)->getVersion(), $this->reload($resource)->getVersion()];

    $cache->deadlocks = 1;
    $current = $this->storages->replaceContent($resource, self::stream('second'), NULL);
    $this->assertSame(1, $cache->thrown, 'The cache passes the deadlock on.');
    $this->assertSame('second', $this->contentOf($current));
    $this->assertSame($versions[0] + 1, $this->reload($root)->getVersion(), 'The change is made once.');
    $this->assertSame($versions[1] + 1, $this->reload($resource)->getVersion());
    $this->assertSame([LwsResourceEvent::UPDATED], $events->getArrayCopy(), 'The change is announced once.');

    $cache->deadlocks = 1;
    $this->storages->deleteResource($current);
    $this->assertSame(2, $cache->thrown);
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('lws_resource')->loadUnchanged((int) $current->id()));
    $this->assertSame($versions[0] + 2, $this->reload($root)->getVersion());
    $this->assertSame([LwsResourceEvent::UPDATED, LwsResourceEvent::DELETED], $events->getArrayCopy());
  }

  /**
   * Tests an operation that meets a deadlock each time.
   */
  public function testDeadlocksRunOut(): void {
    $storage = $this->storages->createStorage('alice', 'Alice', ['https://id.example/alice']);
    $resource = $this->storages->createResource($this->resources->root($storage), 'a.txt', FALSE, self::stream('first'), 'text/plain');
    $version = $this->reload($resource)->getVersion();
    $cache = $this->cache();
    $cache->deadlocks = 3;
    try {
      $this->storages->replaceContent($resource, self::stream('second'), NULL);
      $this->fail('The conflict is thrown once the attempts run out.');
    }
    catch (DatabaseExceptionWrapper $e) {
      $this->assertTrue(TransactionConflict::is($e));
    }
    $this->assertSame(3, $cache->thrown);
    $this->assertSame($version, $this->reload($resource)->getVersion());
    $this->assertSame('first', $this->contentOf($resource));
  }

}
