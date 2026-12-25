<?php

declare(strict_types=1);

namespace Drupal\Tests\lws\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\lws\Cache\ConflictAwareDatabaseBackend;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the database's cache bins as the module has them.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class DatabaseCacheTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['lws'];

  /**
   * Tests that the bins are the module's, and cache as core's do.
   */
  public function testBins(): void {
    $factory = $this->container->get('cache.backend.database');
    $bin = $factory->get('lws_test');
    $this->assertInstanceOf(ConflictAwareDatabaseBackend::class, $bin);
    $schema = $this->container->get('database')->schema();

    // The first writes find no table, which is core's to make.
    $bin->deleteMultiple(['a']);
    $bin->invalidateMultiple(['a']);
    $bin->set('a', ['A']);
    $this->assertTrue($schema->tableExists('cache_lws_test'));
    $item = $bin->get('a');
    $this->assertNotFalse($item);
    $this->assertSame(['A'], $item->data);

    // Inside a transaction as outside one.
    foreach ([FALSE, TRUE] as $inside) {
      $transaction = $inside ? $this->container->get('database')->startTransaction() : NULL;
      // A long ID, and one that is not ASCII, are not in the table as given.
      $ids = ['a', 'é', str_repeat('x', 300)];
      $bin->setMultiple(array_fill_keys($ids, ['data' => 'A']));
      $cids = $ids;
      $this->assertCount(3, $bin->getMultiple($cids));
      $bin->invalidateMultiple($ids);
      $this->assertFalse($bin->get('é'));
      $this->assertNotFalse($bin->get('é', TRUE));
      $bin->deleteMultiple($ids);
      $this->assertFalse($bin->get($ids[2], TRUE));
      $bin->set('b', 'B');
      $bin->deleteAll();
      $this->assertFalse($bin->get('b', TRUE));
      $bin->deleteMultiple([]);
      unset($transaction);
    }
  }

  /**
   * Tests that a missing table is made inside a transaction too.
   */
  public function testMissingTableInTransaction(): void {
    $database = $this->container->get('database');
    if (!$database->supportsTransactionalDDL()) {
      $this->markTestSkipped('Making a table ends the transaction on this database.');
    }
    $bin = $this->container->get('cache.backend.database')->get('lws_test');
    $transaction = $database->startTransaction();
    $bin->deleteAll();
    $bin->set('a', 'A');
    unset($transaction);
    $item = $bin->get('a');
    $this->assertNotFalse($item);
    $this->assertSame('A', $item->data);
  }

}
